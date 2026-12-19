<?php

namespace App\Services\Nfse;

use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\RegraRetencao;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class RetencaoAcervoNfse
{
    public const OPCOES = ['0' => 'Sem retenção', '2' => 'Tomador', '3' => 'Intermediário', 'herdar' => 'Herdar', 'revisar' => 'Exigir revisão'];

    public function __construct(private CadastrosAcervoNfse $cadastros) {}

    public function historico(Empresa $empresa, DocumentoFiscal $nota): array
    {
        if (! $nota->nfse_servico_id || ! $nota->nfse_tomador_id || ! $nota->nfse_evidencia) {
            return [];
        }
        $iss = $nota->nfse_evidencia['iss'];
        $grupos = [];
        $notas = $this->cadastros->emitidas($empresa)->where('nfse_tomador_id', $nota->nfse_tomador_id)
            ->where('nfse_servico_id', $nota->nfse_servico_id)->where('nfse_grupo', $nota->nfse_grupo)
            ->orderByDesc('data_emissao')->cursor();
        foreach ($notas as $outra) {
            $dados = $outra->nfse_evidencia['iss'];
            foreach (['municipio', 'incidencia', 'tributacao', 'regime', 'simples'] as $campo) {
                if ($dados[$campo] !== $iss[$campo]) {
                    continue 2;
                }
            }
            $tipo = match ($dados['retencao']) {
                '1' => 'Sem retenção', '2' => 'Tomador', '3' => 'Intermediário', default => 'Indefinido',
            };
            $taxa = $dados['aplicada'] ?? $dados['aliquota'] ?? null;
            $chave = $tipo.' · '.($taxa === null ? 'alíquota não informada' : $taxa.'%');
            $grupos[$chave] ??= ['total' => 0, 'id' => $outra->id, 'numero' => $outra->numero, 'data' => $outra->data_emissao?->format('d/m/Y')];
            $grupos[$chave]['total']++;
        }

        return $grupos;
    }

    public function resumoHistorico(Empresa $empresa): array
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir()
            && \App\Services\OperadoraContext::requireId() === (int) $empresa->empresa_operadora_id, 403);

        $resumo = ['notas' => 0, 'retidas' => 0, 'sem_retencao' => 0, 'indefinidas' => 0,
            'sem_aliquota' => 0, 'sem_contexto' => 0, 'contextos' => 0, 'conflitos' => 0,
            'regras_registradas' => RegraRetencao::daEmpresa($empresa)->count(), 'distribuicao' => []];
        $contextos = [];
        $notas = $this->cadastros->emitidas($empresa)->whereNotNull('nfse_evidencia')
            ->select(['id', 'nfse_evidencia', 'nfse_tomador_id', 'nfse_servico_id', 'nfse_grupo'])->lazyById(200);
        foreach ($notas as $nota) {
            $resumo['notas']++;
            try {
                $iss = $nota->nfse_evidencia['iss'] ?? [];
            } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                $iss = [];
            }
            $retencao = $iss['retencao'] ?? null;
            $tipo = match ($retencao) {
                '1' => 'Sem retenção', '2' => 'Retido pelo tomador', '3' => 'Retido pelo intermediário', default => 'Indefinido',
            };
            $campo = match ($retencao) {
                '1' => 'sem_retencao', '2', '3' => 'retidas', default => 'indefinidas',
            };
            $resumo[$campo]++;
            $aplicada = $iss['aplicada'] ?? null;
            $declarada = $iss['aliquota'] ?? null;
            $taxa = $aplicada ?? $declarada;
            $taxa = is_numeric($taxa) && (float) $taxa >= 0 ? rtrim(rtrim(number_format((float) $taxa, 6, '.', ''), '0'), '.') : null;
            if ($taxa === null) {
                $resumo['sem_aliquota']++;
            }
            $rotulo = $tipo.' · '.($taxa === null ? 'alíquota não informada' : $taxa.'% '.($aplicada !== null ? '(aplicada)' : '(declarada)'));
            $resumo['distribuicao'][$rotulo] = ($resumo['distribuicao'][$rotulo] ?? 0) + 1;

            if (! $nota->nfse_tomador_id || ! $nota->nfse_servico_id || ! $nota->nfse_grupo || empty($iss['municipio'])) {
                $resumo['sem_contexto']++;

                continue;
            }
            $chave = json_encode([$nota->nfse_tomador_id, $nota->nfse_servico_id, $nota->nfse_grupo,
                $iss['municipio'], $iss['incidencia'] ?? null, $iss['tributacao'] ?? null, $iss['regime'] ?? null, $iss['simples'] ?? null], JSON_THROW_ON_ERROR);
            $contextos[$chave] ??= ['retencao' => [], 'aplicada' => [], 'declarada' => []];
            if (in_array($retencao, ['1', '2', '3'], true)) {
                $contextos[$chave]['retencao'][$retencao] = true;
            }
            if ($taxa !== null) {
                $contextos[$chave][$aplicada !== null ? 'aplicada' : 'declarada'][$taxa] = true;
            }
        }
        $resumo['contextos'] = count($contextos);
        $resumo['conflitos'] = count(array_filter($contextos, fn ($c) => count($c['retencao']) > 1
            || count($c['aplicada']) > 1 || count($c['declarada']) > 1));
        arsort($resumo['distribuicao']);

        return $resumo;
    }

    public function confirmar(Empresa $empresa, int $id, string $escopo, string $decisao, string $vigencia, int $versao): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeGerenciarPerfis(), 403);
        Validator::make(compact('escopo', 'decisao', 'vigencia'), [
            'escopo' => 'required|in:empresa,servico,tomador,combinacao',
            'decisao' => 'required|in:0,2,3,herdar,revisar',
            'vigencia' => 'required|date_format:Y-m-d',
        ])->validate();
        DB::transaction(function () use ($empresa, $id, $escopo, $decisao, $vigencia, $versao) {
            Empresa::where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            if ($this->versao($empresa) !== $versao) {
                throw ValidationException::withMessages(['decisao' => 'As regras mudaram. Reabra os detalhes.']);
            }
            $nota = $this->cadastros->emitidas($empresa)->whereNotNull('nfse_servico_id')
                ->whereIn('nfse_cadastro', ['criado', 'vinculado', 'complementado'])->lockForUpdate()->findOrFail($id);
            $municipio = $nota->nfse_evidencia['iss']['municipio'] ?? '';
            if (! app(MunicipiosIbge::class)->uf($municipio)) {
                throw ValidationException::withMessages(['decisao' => 'A origem não informa município de prestação válido.']);
            }
            $tomador = Tomador::daEmpresa($empresa)->where('ativo', true)->findOrFail($nota->nfse_tomador_id);
            $servico = Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($nota->nfse_servico_id);
            if ($tomador->documento !== $nota->nfse_evidencia['tomador']['documento']
                || $servico->codigo_tributacao_nacional !== $nota->nfse_evidencia['servico']['codigo_tributacao_nacional']) {
                throw ValidationException::withMessages(['decisao' => 'Cadastro divergente da nota de origem.']);
            }
            $regra = new RegraRetencao;
            $regra->empresa_operadora_id = $empresa->empresa_operadora_id;
            $regra->empresa_id = $empresa->id;
            $regra->tomador_id = in_array($escopo, ['tomador', 'combinacao']) ? $tomador->id : null;
            $regra->servico_id = in_array($escopo, ['servico', 'combinacao']) ? $servico->id : null;
            $regra->documento_fiscal_id = $id;
            $regra->usuario_id = auth()->id();
            $regra->municipio = $municipio;
            $regra->vigencia = $vigencia;
            $regra->decisao = $decisao;
            $regra->contexto = $this->contexto($empresa, $regra->servico_id, $vigencia);
            $regra->save();
            app(HistoricoNfse::class)->registrar($empresa, 'confirmar_retencao', 'nfse_regras_retencao', $regra->id, $regra->toArray());
        }, 3);
    }

    public function versao(Empresa $empresa): int
    {
        return (int) RegraRetencao::daEmpresa($empresa)->max('id');
    }

    private function contexto(Empresa $empresa, ?int $servico, string $data): array
    {
        $refs = app(PerfisTributariosNfse::class)->referenciasParaNota($empresa, $servico ?? 0, $data);
        if (! $servico) {
            unset($refs['servico'], $refs['servico_revisao']);
        }

        return ['regime' => Configuracao::daEmpresa($empresa)->value('regime_tributario'), 'perfis' => $refs];
    }

    public function resolver(Empresa $empresa, int $tomador, int $servico, string $data, string $municipio): ?string
    {
        if (! $tomador || ! $servico || ! $municipio || ! preg_match('/^\d{4}-\d{2}-\d{2}$/D', $data)) {
            return null;
        }
        $regras = RegraRetencao::daEmpresa($empresa)->where('municipio', $municipio)->where('vigencia', '<=', $data)
            ->where(fn ($q) => $q->whereNull('tomador_id')->orWhere('tomador_id', $tomador))
            ->where(fn ($q) => $q->whereNull('servico_id')->orWhere('servico_id', $servico))
            ->orderByRaw('tomador_id IS NULL, servico_id IS NULL')->orderByDesc('vigencia')->orderByDesc('id')->get()
            ->unique(fn ($r) => $r->tomador_id.':'.$r->servico_id);
        foreach ($regras as $regra) {
            if ($regra->decisao === 'herdar') {
                continue;
            }
            $origem = $this->cadastros->emitidas($empresa)->whereKey($regra->documento_fiscal_id)
                ->whereIn('nfse_cadastro', ['criado', 'complementado', 'vinculado'])->first();
            if (! $origem || $origem->nfse_evidencia['iss']['municipio'] !== $municipio
                || ($regra->tomador_id && Tomador::daEmpresa($empresa)->whereKey($tomador)->where('ativo', true)->value('documento') !== $origem->nfse_evidencia['tomador']['documento'])
                || ($regra->servico_id && Servico::daEmpresa($empresa)->whereKey($servico)->where('ativo', true)->value('codigo_tributacao_nacional') !== $origem->nfse_evidencia['servico']['codigo_tributacao_nacional'])
                || ($regra->tomador_id && $origem->nfse_tomador_id != $tomador)
                || ($regra->servico_id && $origem->nfse_servico_id != $servico)
                || $regra->contexto != $this->contexto($empresa, $regra->servico_id, $data)) {
                return 'revisar';
            }
            if ($regra->tomador_id && ! $regra->servico_id) {
                $padraoServico = $regras->first(fn ($item) => $item->servico_id && ! $item->tomador_id);
                if ($padraoServico && ! in_array($padraoServico->decisao, ['herdar', $regra->decisao], true)) {
                    return 'revisar';
                }
                $perfis = app(PerfisTributariosNfse::class);
                if ((! $padraoServico || $padraoServico->decisao === 'herdar')
                    && $perfis->referenciasParaNota($empresa, $servico, $data)['servico']) {
                    $valor = $perfis->dadosParaNota($empresa, $servico, $data)['iss_retido'] ?? null;
                    if ($valor !== null && $valor !== $regra->decisao) {
                        return 'revisar';
                    }
                }
            }
            if (! $regra->servico_id && ! $regra->tomador_id && app(PerfisTributariosNfse::class)->referenciasParaNota($empresa, $servico, $data)['servico']) {
                return null;
            }

            return $regra->decisao;
        }

        return null;
    }
}
