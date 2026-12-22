<?php

namespace App\Services\Nfse;

use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CadastrosAcervoNfse
{
    public function __construct(private EvidenciaNfse $extrator, private PreparacaoNfse $preparo) {}

    public function emitidas(Empresa $empresa): Builder
    {
        return app(AcervoHistoricoNfse::class)->notas($empresa)
            ->where('situacao', 'P100_GERADA')->whereNull('cancelado_em')
            ->where('nfse_xml_validacao', 'confirmado')->where('nfse_enriquecimento_status', 'xml_confirmado');
    }

    public function processar(Empresa $empresa, int $id): void
    {
        DB::transaction(function () use ($empresa, $id) {
            $this->bloquear($empresa);
            $nota = $this->emitidas($empresa)->whereKey($id)->lockForUpdate()->first();
            if (! $nota) {
                return;
            }
            $xmls = app(XmlAcervoNfse::class);
            $xml = $xmls->ler($empresa, $nota);
            if (! $xml || $xmls->verificar($empresa, $nota, $xml) !== XmlAcervoNfse::CONFIRMADO) {
                $nota->nfse_xml_validacao = 'inconclusivo';
                $nota->nfse_enriquecimento_status = 'falha';
                $nota->nfse_enriquecimento_erro = 'XML_NAO_CONFIRMADO';
                $nota->save();

                return;
            }
            $this->registrar($empresa, $nota, $xml);
        }, 3);
    }

    private function registrar(Empresa $empresa, DocumentoFiscal $nota, string $xml): void
    {
        $grupoAnterior = $nota->nfse_grupo;
        $servicoAnterior = $nota->nfse_servico_id;
        $nota->nfse_tomador_id = $nota->nfse_servico_id = $nota->nfse_grupo = $nota->nfse_evidencia = null;
        try {
            $dados = $this->extrator->extrair($xml);
            $dados['perfil_fiscal']['versao_xml'] = EvidenciaNfse::versaoXml($nota);
            $grupo = $this->extrator->grupo($dados['servico']);
            if ($grupo) {
                $nota->nfse_grupo = $grupo;
                $vinculos = $this->emitidas($empresa)->where('nfse_grupo', $grupo)->whereNotNull('nfse_servico_id')
                    ->distinct()->limit(2)->pluck('nfse_servico_id');
                $vinculo = $grupoAnterior === $grupo && $servicoAnterior ? $servicoAnterior
                    : ($vinculos->count() === 1 ? $vinculos->first() : null);
                $servico = $vinculo ? Servico::daEmpresa($empresa)->where('ativo', true)->find($vinculo) : null;
                $servico ??= $this->correspondente($empresa, $dados['servico']);
                $nota->nfse_servico_id = $servico?->ativo ? $servico->id : null;
            }
            $nota->nfse_cadastro = $this->tomador($empresa, $nota, $dados);
            $nota->nfse_evidencia = $dados;
        } catch (InvalidArgumentException) {
            $nota->nfse_cadastro = 'ambiguo';
        }
        $nota->save();
    }

    private function tomador(Empresa $empresa, DocumentoFiscal $nota, array &$dados): string
    {
        $campos = array_filter($dados['tomador'], fn ($v) => $v !== null);
        $documento = $campos['documento'] ?? '';
        if (! preg_match('/^(?:[0-9]{11}|[0-9]{14})$/D', $documento)
            || $documento === preg_replace('/\D/', '', (string) $empresa->cnpj) || empty($campos['nome'])) {
            return 'incompleto';
        }
        if (isset($campos['codigo_municipio_ibge'])) {
            $uf = app(MunicipiosIbge::class)->uf($campos['codigo_municipio_ibge']);
            if (! $uf) {
                return 'incompleto';
            }
            $campos['uf'] = $uf;
        }
        $encontrados = Tomador::daEmpresa($empresa)->whereIn('documento', [$documento, \App\Rules\CnpjOuCpfValido::format($documento)])
            ->lockForUpdate()->limit(2)->get();
        if ($encontrados->count() > 1) {
            return 'ambiguo';
        }
        $atual = $encontrados->first();
        if ($atual) {
            $nota->nfse_tomador_id = $atual->id;
            if (! $atual->ativo) {
                return 'inativo';
            }
            $novos = [];
            foreach ($campos as $campo => $valor) {
                if (blank($atual->$campo)) {
                    $novos[$campo] = $valor;
                } elseif (mb_strtolower(trim($atual->$campo)) !== mb_strtolower($valor)) {
                    $dados['divergencias'][] = $campo;
                }
            }
            if (! empty($dados['divergencias'])) {
                return 'divergente';
            }
            if (! $novos) {
                return 'vinculado';
            }
            $campos = $novos + $atual->only($atual->getFillable());
        }
        try {
            $tomador = $this->preparo->importarTomador($empresa, $atual?->id, $campos + ['ativo' => true], $nota->id);
        } catch (ValidationException $e) {
            $dados['divergencias'] = array_keys($e->errors());

            return 'revisar';
        }
        $nota->nfse_tomador_id = $tomador->id;

        return $atual ? 'complementado' : 'criado';
    }

    private function bloquear(Empresa $empresa): void
    {
        Empresa::where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
    }

    private function correspondente(Empresa $empresa, array $dados, bool $confirmando = false): ?Servico
    {
        $grupo = $this->extrator->grupo($dados);
        if (! $grupo) {
            return null;
        }
        $candidatos = Servico::daEmpresa($empresa)->where('codigo_tributacao_nacional', $dados['codigo_tributacao_nacional'])
            ->get()->filter(fn ($s) => $this->extrator->grupo($s->only(array_keys($dados))) === $grupo);

        if ($candidatos->count() > 1) {
            if (! $confirmando) {
                return null;
            }
            throw ValidationException::withMessages(['servico' => 'Há vários serviços equivalentes. Revise os cadastros existentes.']);
        }

        return $candidatos->first();
    }

    public function grupos(Empresa $empresa): Builder
    {
        return $this->emitidas($empresa)->whereNotNull('nfse_grupo')->whereNull('nfse_servico_id')
            ->selectRaw('nfse_grupo, MAX(id) as origem, COUNT(*) as quantidade, MIN(valor_total) as minimo, MAX(valor_total) as maximo')
            ->groupBy('nfse_grupo')->orderByDesc('quantidade')->orderBy('nfse_grupo');
    }

    /**
     * Agrupa as sugestões pendentes pelos códigos fiscais (nacional, municipal e NBS), reunindo
     * as diferentes descrições livres usadas nas notas para o mesmo serviço.
     */
    public function familias(Empresa $empresa): Collection
    {
        $grupos = $this->grupos($empresa)->get();
        $notas = $this->emitidas($empresa)->whereIn('id', $grupos->pluck('origem'))->get()->keyBy('id');
        $normalizar = function (string $texto): string {
            $texto = class_exists(\Normalizer::class) ? (\Normalizer::normalize($texto) ?: $texto) : $texto;

            return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $texto), " .;,:-"));
        };
        $familias = [];
        foreach ($grupos as $grupo) {
            $servico = $notas->get($grupo->origem)?->nfse_evidencia['servico'] ?? null;
            $codigo = $servico['codigo_tributacao_nacional'] ?? null;
            if (! is_string($codigo) || ! preg_match('/^[0-9]{6}$/D', $codigo)) {
                continue;
            }
            $chave = self::chaveFamilia($servico);
            // Os grupos chegam ordenados por quantidade: a origem da família é a descrição mais usada.
            $familia = $familias[$chave] ?? ['chave' => $chave, 'codigo' => $codigo,
                'municipal' => self::codigoOpcional($servico['codigo_tributacao_municipal'] ?? null),
                'nbs' => self::codigoOpcional($servico['nbs'] ?? null),
                'origem' => (int) $grupo->origem, 'quantidade' => 0, 'grupos' => [], 'descricoes' => []];
            $familia['quantidade'] += (int) $grupo->quantidade;
            $familia['grupos'][] = $grupo->nfse_grupo;
            $texto = trim(preg_replace('/\s+/u', ' ', (string) $servico['descricao']));
            $chaveDescricao = $normalizar($texto);
            $familia['descricoes'][$chaveDescricao] ??= ['texto' => $texto, 'quantidade' => 0];
            $familia['descricoes'][$chaveDescricao]['quantidade'] += (int) $grupo->quantidade;
            $familias[$chave] = $familia;
        }

        return collect($familias)->map(fn (array $familia) => [
            'descricoes' => collect($familia['descricoes'])->sortByDesc('quantidade')->values()->all(),
            'municipais' => $familia['municipal'] === null ? [] : [['codigo' => $familia['municipal'], 'quantidade' => $familia['quantidade']]],
        ] + $familia)->sortBy([['quantidade', 'desc'], ['codigo', 'asc'], ['chave', 'asc']])->values();
    }

    /** Notas só pertencem ao mesmo serviço quando os três códigos fiscais coincidem. */
    private static function chaveFamilia(array $servico): string
    {
        return substr(hash('sha256', json_encode([
            (string) ($servico['codigo_tributacao_nacional'] ?? ''),
            self::codigoOpcional($servico['codigo_tributacao_municipal'] ?? null),
            self::codigoOpcional($servico['nbs'] ?? null),
        ], JSON_THROW_ON_ERROR)), 0, 16);
    }

    private static function codigoOpcional(mixed $codigo): ?string
    {
        return is_scalar($codigo) && trim((string) $codigo) !== '' ? trim((string) $codigo) : null;
    }

    /**
     * Sugestão de cadastro para todas as notas com os mesmos códigos. O código municipal das notas
     * pode pertencer a outro município (ISS devido no local da obra, por exemplo): só é sugerido
     * quando consta na lista de serviços do município da empresa.
     */
    public function sugestaoFamilia(Empresa $empresa, DocumentoFiscal $nota, array $familia): array
    {
        $dados = $this->sugestao($nota);
        $aceitos = collect(app(CatalogoMunicipalNfse::class)->consultar($empresa->id, $familia['codigo']))
            ->pluck('municipal')->map(fn ($c) => (string) $c)->all();
        $dados['codigo_tributacao_municipal'] = collect($familia['municipais'])->pluck('codigo')
            ->first(fn ($c) => in_array($c, $aceitos, true));
        $base = 'SERV-'.$familia['codigo'];
        $dados['codigo'] = $base;
        for ($n = 2; Servico::daEmpresa($empresa)->where('codigo', $dados['codigo'])->exists(); $n++) {
            $dados['codigo'] = $base.'-'.$n;
        }
        if (filled($dados['nbs'] ?? null) && app(CatalogoServicosNfse::class)->descricao('nbs', (string) $dados['nbs']) === null) {
            $dados['nbs'] = null;
        }

        return $dados;
    }

    public function sugestao(DocumentoFiscal $nota): array
    {
        $s = $nota->nfse_evidencia['servico'];

        return $s + ['nome' => mb_substr($s['descricao'], 0, 100), 'codigo' => 'HIST-'.$nota->id];
    }

    /** Com $familia, vincula também as notas de outras descrições com os mesmos códigos fiscais. */
    public function confirmar(Empresa $empresa, int $id, array $edicao, bool $familia = false): Servico
    {
        return DB::transaction(function () use ($empresa, $id, $edicao, $familia) {
            $this->bloquear($empresa);
            $nota = $this->emitidas($empresa)->whereNull('nfse_servico_id')->whereNotNull('nfse_grupo')
                ->lockForUpdate()->find($id);
            if (! $nota) {
                throw ValidationException::withMessages(['servico' => 'A sugestão mudou. Atualize a lista.']);
            }
            $dados = array_replace($this->sugestao($nota), array_intersect_key($edicao, $this->sugestao($nota)));
            $chaves = $nota->nfse_evidencia['servico'];
            $identidade = array_intersect_key($dados, $chaves);
            foreach ($identidade as $valor) {
                if (! is_string($valor) && $valor !== null) {
                    throw ValidationException::withMessages(['servico' => 'Revise os campos do serviço.']);
                }
            }
            $servico = $this->correspondente($empresa, $identidade, true);
            if ($servico && ! $servico->ativo) {
                throw ValidationException::withMessages(['servico' => 'Serviço inativo. Revise o cadastro antes de vincular.']);
            }
            $servico ??= $this->preparo->salvarServico($empresa->id, null, $dados + ['ativo' => true]);
            $grupos = [$nota->nfse_grupo];
            if ($familia) {
                $grupos = $this->familias($empresa)->firstWhere('chave', self::chaveFamilia($chaves))['grupos'] ?? $grupos;
            }
            $this->emitidas($empresa)->whereIn('nfse_grupo', $grupos)
                ->whereNull('nfse_servico_id')->update(['nfse_servico_id' => $servico->id]);
            app(HistoricoNfse::class)->registrar($empresa, 'vincular_servico', 'nfse_servicos', $servico->id,
                ['documento_fiscal_id' => $id, 'grupo' => $nota->nfse_grupo] + ($familia ? ['grupos' => count($grupos)] : []));

            return $servico;
        });
    }
}
