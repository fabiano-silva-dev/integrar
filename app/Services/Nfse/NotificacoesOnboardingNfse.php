<?php

namespace App\Services\Nfse;

use App\Services\OperadoraContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class NotificacoesOnboardingNfse
{
    private function consulta(): Builder
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
        $op = OperadoraContext::requireId();
        $usuario = auth()->id();
        $cargas = DB::table('automacao_execucoes')
            ->where('empresa_operadora_id', $op)->where('gatilho', CargaInicialNfse::GATILHO)
            ->groupBy('empresa_id')
            ->selectRaw('empresa_id, MIN(periodo_inicio) as inicio, MAX(periodo_fim) as fim, MAX(finalizada_em) as concluida_em')
            ->havingRaw("COUNT(*) = SUM(CASE WHEN status = 'sucesso' AND finalizada_em IS NOT NULL THEN 1 ELSE 0 END)");

        $query = DB::query()->fromSub($cargas, 'carga')
            ->join('empresas as empresa', 'empresa.id', '=', 'carga.empresa_id')
            ->join('nfse_acessos_emissao as acesso', 'acesso.empresa_id', '=', 'carga.empresa_id')
            ->where('empresa.empresa_operadora_id', $op)
            ->whereIn('empresa.id', \App\Models\Empresa::query()->emissorasNfse()->select('empresas.id'))
            ->where('acesso.empresa_operadora_id', $op)->where('acesso.usuario_id', $usuario)
            ->leftJoin('nfse_onboarding_leituras as leitura', function ($join) use ($op, $usuario) {
                $join->on('leitura.empresa_id', '=', 'carga.empresa_id')->on('leitura.periodo_fim', '=', 'carga.fim')
                    ->where('leitura.empresa_operadora_id', $op)->where('leitura.usuario_id', $usuario);
            })
            ->whereNotExists(function ($q) use ($op) {
                $q->selectRaw('1')->from('documentos_fiscais as documento')
                    ->where('documento.empresa_operadora_id', $op)
                    ->whereColumn('documento.empresa_id', 'carga.empresa_id')
                    ->where('documento.tipo_documento', 'nfse')->where('documento.entrada_saida', 'S')
                    ->where(function ($q) {
                        $q->where(fn ($q) => $q->whereColumn('documento.data_emissao', '>=', 'carga.inicio')
                            ->whereColumn('documento.data_emissao', '<=', 'carga.fim'))
                            ->orWhereNull('documento.data_emissao');
                    })
                    ->where(function ($q) {
                        $q->whereNull('documento.nfse_enriquecimento_status')
                            ->orWhereIn('documento.nfse_enriquecimento_status', ['pendente', 'na_fila', 'executando'])
                            ->orWhere(fn ($q) => $q->where('documento.nfse_enriquecimento_status', 'detalhes_portal')
                                ->where(fn ($q) => $q->where('documento.nfse_enriquecimento_tentativas', 0)->orWhereNotNull('documento.nfse_enriquecimento_repetir_em')))
                            ->orWhere(fn ($q) => $q->where('documento.nfse_enriquecimento_status', 'xml_confirmado')
                                ->where('documento.nfse_xml_validacao', 'confirmado')->where('documento.situacao', 'P100_GERADA')
                                ->whereNull('documento.cancelado_em')->whereNull('documento.nfse_cadastro'));
                    });
            })
            ->select('carga.*', 'empresa.nome', 'empresa.razao_social', 'leitura.lida_em');
        \App\Services\AcessoEmpresas::filtrar($query, 'empresa.id');

        return $query;
    }

    public function naoLidas(): int
    {
        return $this->consulta()->whereNull('leitura.lida_em')->count();
    }

    public function recentes(): Collection
    {
        return $this->consulta()->orderByDesc('carga.concluida_em')->limit(20)->get()->map(function ($item) {
            $notas = DB::table('documentos_fiscais')->where('empresa_operadora_id', OperadoraContext::requireId())
                ->where('empresa_id', $item->empresa_id)->where('tipo_documento', 'nfse')->where('entrada_saida', 'S')
                ->whereBetween('data_emissao', [$item->inicio, $item->fim]);
            $item->notas = (clone $notas)->count();
            $item->xmls = (clone $notas)->where('nfse_xml_validacao', 'confirmado')->whereNotNull('xml_storage_path')->count();
            $item->tomadores = (clone $notas)->whereIn('nfse_cadastro', ['criado', 'complementado', 'vinculado'])->distinct()->count('nfse_tomador_id');
            $item->servicos = (clone $notas)->whereNotNull('nfse_grupo')->whereNull('nfse_servico_id')->distinct()->count('nfse_grupo');
            $item->pendencias = (clone $notas)->where(function ($q) {
                $q->whereIn('nfse_enriquecimento_status', ['falha', 'acesso_pendente', 'detalhes_portal'])
                    ->orWhereIn('nfse_cadastro', ['revisar', 'divergente', 'incompleto', 'inativo', 'ambiguo']);
            })->count();

            return $item;
        });
    }

    public function marcarLidas(): void
    {
        $op = OperadoraContext::requireId();
        $usuario = auth()->id();
        $this->consulta()->whereNull('leitura.lida_em')->get()->each(function ($item) use ($op, $usuario) {
            DB::table('nfse_onboarding_leituras')->insertOrIgnore([
                'empresa_operadora_id' => $op, 'empresa_id' => $item->empresa_id,
                'usuario_id' => $usuario, 'periodo_fim' => $item->fim, 'lida_em' => now(),
            ]);
        });
    }
}
