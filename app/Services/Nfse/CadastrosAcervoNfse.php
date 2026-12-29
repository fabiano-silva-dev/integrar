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
            $evidencia = $notas->get($grupo->origem)?->nfse_evidencia ?? [];
            $servico = $evidencia['servico'] ?? null;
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
            $nomeTomador = trim((string) ($evidencia['tomador']['nome'] ?? ''));
            $familia['descricoes'][$chaveDescricao] ??= ['texto' => $texto, 'texto_ia' => $texto, 'quantidade' => 0, 'grupos' => []];
            if (mb_strlen($nomeTomador) >= 3) {
                $familia['descricoes'][$chaveDescricao]['texto_ia'] = preg_replace('/'.preg_quote($nomeTomador, '/').'/iu', '[cliente]', $familia['descricoes'][$chaveDescricao]['texto_ia']) ?? $texto;
            }
            $familia['descricoes'][$chaveDescricao]['quantidade'] += (int) $grupo->quantidade;
            $familia['descricoes'][$chaveDescricao]['grupos'][] = $grupo->nfse_grupo;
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

    /** Identifica a fotografia da revisão para não vincular descrições que mudaram durante o cadastro. */
    public function versaoFamilia(array $familia): string
    {
        return hash('sha256', json_encode([$familia['chave'], $familia['descricoes']], JSON_THROW_ON_ERROR));
    }

    /** Catálogo existente com a mesma classificação; nunca sugere serviço de outra empresa. */
    public function existentesFamilia(Empresa $empresa, array $codigos, bool $somenteAtivos = true): Collection
    {
        $codigo = (string) ($codigos['codigo_tributacao_nacional'] ?? '');

        return Servico::daEmpresa($empresa)->when($somenteAtivos, fn ($q) => $q->where('ativo', true))->where('codigo_tributacao_nacional', $codigo)
            ->orderBy('nome')->orderBy('id')->get()->filter(fn ($servico) =>
                self::codigoOpcional($servico->codigo_tributacao_municipal) === self::codigoOpcional($codigos['codigo_tributacao_municipal'] ?? null)
                && self::codigoOpcional($servico->nbs) === self::codigoOpcional($codigos['nbs'] ?? null))->values();
    }

    public function equivalentes(Collection $existentes, string $nome, string $descricao): Collection
    {
        $normalizar = fn ($s) => \Illuminate\Support\Str::lower(\Illuminate\Support\Str::ascii(trim(preg_replace('/\s+/u', ' ', (string) $s))));

        return $existentes->filter(fn ($s) => ($nome !== '' && $normalizar($s->nome) === $normalizar($nome))
            || ($descricao !== '' && $normalizar($s->descricao) === $normalizar($descricao)))->values();
    }

    /**
     * Cada descrição pendente é atribuída a no máximo um cadastro. O lote é atômico; notas vinculadas,
     * canceladas, de outra família ou empresa jamais são reclassificadas pela sugestão.
     */
    public function confirmarDivisao(Empresa $empresa, string $chave, string $versao, array $codigos, array $itens, array $atribuicoes): Collection
    {
        abort_unless($this->preparo->podeConfigurar(), 403);
        $empresa = app(AcervoHistoricoNfse::class)->empresaSelecionada($empresa->id);

        return DB::transaction(function () use ($empresa, $chave, $versao, $codigos, $itens, $atribuicoes) {
            $this->bloquear($empresa);
            $familia = $this->familias($empresa)->firstWhere('chave', $chave);
            if (! $familia || $this->versaoFamilia($familia) !== $versao) {
                throw ValidationException::withMessages(['servico' => 'As notas da família mudaram. Feche e abra novamente a revisão.']);
            }
            $codigos = \Illuminate\Support\Facades\Validator::make($codigos, [
                'codigo_tributacao_nacional' => 'required|digits:6',
                'codigo_tributacao_municipal' => 'nullable|string|max:30',
                'nbs' => 'nullable|digits:9',
            ])->validate();
            $porItem = [];
            foreach ($atribuicoes as $indice => $destino) {
                if ($destino === '' || $destino === null) {
                    continue;
                }
                if (! isset($familia['descricoes'][$indice]) || (! is_int($destino) && (! is_string($destino) || ! ctype_digit($destino))) || ! isset($itens[$destino])) {
                    throw ValidationException::withMessages(['servico' => 'Revise a distribuição das descrições.']);
                }
                $porItem[$destino] = array_merge($porItem[$destino] ?? [], $familia['descricoes'][$indice]['grupos']);
            }
            if ($porItem === [] || count($porItem) > 12) {
                throw ValidationException::withMessages(['servico' => 'Distribua as descrições entre 1 e 12 serviços por vez.']);
            }
            $salvos = collect();
            foreach ($porItem as $destino => $grupos) {
                $item = $itens[$destino];
                $existentes = $this->existentesFamilia($empresa, $codigos, false);
                if (filled($item['existente_id'] ?? null)) {
                    $servico = $existentes->firstWhere('id', (int) $item['existente_id']);
                    if (! $servico || ! $servico->ativo) {
                        throw ValidationException::withMessages(['servico' => 'O serviço existente não possui os códigos fiscais selecionados ou não está ativo.']);
                    }
                } else {
                    $nome = trim((string) ($item['nome'] ?? ''));
                    $descricao = trim((string) ($item['descricao'] ?? ''));
                    if ($this->equivalentes($existentes, $nome, $descricao)->isNotEmpty()) {
                        throw ValidationException::withMessages(['servico' => 'Já existe um serviço equivalente a '.$nome.'. Selecione um cadastro ativo equivalente, revise os inativos ou ajuste o nome e a descrição.']);
                    }
                    $base = 'SERV-'.$codigos['codigo_tributacao_nacional'];
                    $codigo = $base;
                    for ($n = 2; Servico::daEmpresa($empresa)->where('codigo', $codigo)->exists(); $n++) {
                        $codigo = $base.'-'.$n;
                    }
                    $servico = $this->preparo->salvarServico($empresa->id, null, $codigos + [
                        'nome' => $nome, 'descricao' => $descricao, 'codigo' => $codigo, 'ativo' => true,
                    ]);
                }
                $quantidade = $this->emitidas($empresa)->whereIn('nfse_grupo', $grupos)
                    ->whereNull('nfse_servico_id')->update(['nfse_servico_id' => $servico->id]);
                app(HistoricoNfse::class)->registrar($empresa, 'vincular_servico', 'nfse_servicos', $servico->id,
                    ['familia' => $chave, 'grupos' => count($grupos), 'notas' => $quantidade]);
                $salvos->push($servico);
            }

            return $salvos->unique('id')->values();
        });
    }

    /** Com $familia, vincula também as notas de outras descrições com os mesmos códigos fiscais. */
    /** Serviços ativos que podem receber as notas de uma família: mesmo código nacional, como na emissão. */
    public function servicosParaVincular(Empresa $empresa, array $codigosNacionais): Collection
    {
        return Servico::daEmpresa($empresa)->where('ativo', true)->whereIn('codigo_tributacao_nacional', $codigosNacionais)
            ->orderBy('nome')->orderBy('id')->get(['id', 'codigo', 'nome', 'codigo_tributacao_nacional', 'codigo_tributacao_municipal', 'nbs']);
    }

    /**
     * Encerra a revisão de uma família sem criar cadastro: as notas passam a pertencer a um serviço já cadastrado.
     * A família precisa estar como foi revisada, e o serviço, ativo e com o mesmo código nacional.
     */
    public function vincularFamilia(Empresa $empresa, string $chave, string $versao, int $servicoId): array
    {
        return DB::transaction(function () use ($empresa, $chave, $versao, $servicoId) {
            $this->bloquear($empresa);
            $familia = $this->familias($empresa)->firstWhere('chave', $chave);
            if (! $familia || ! hash_equals($this->versaoFamilia($familia), $versao)) {
                throw ValidationException::withMessages(['servico' => 'As notas deste grupo mudaram. Atualize a lista e revise novamente.']);
            }
            $servico = $this->servicosParaVincular($empresa, [$familia['codigo']])->firstWhere('id', $servicoId);
            if (! $servico) {
                throw ValidationException::withMessages(['servico' => 'Escolha um serviço ativo com o mesmo código nacional das notas.']);
            }
            $notas = $this->emitidas($empresa)->whereIn('nfse_grupo', $familia['grupos'])->whereNull('nfse_servico_id')
                ->update(['nfse_servico_id' => $servico->id]);
            app(HistoricoNfse::class)->registrar($empresa, 'vincular_servico', 'nfse_servicos', $servico->id,
                ['notas' => $notas, 'grupos' => count($familia['grupos']), 'familia' => $chave, 'origem' => 'servico_existente']);

            return ['servico' => $servico, 'notas' => $notas];
        });
    }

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
