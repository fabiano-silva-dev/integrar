<?php

namespace App\Console\Commands;

use App\Jobs\AutomacaoFiscal\ExecutarAutomacaoPortalJob;
use App\Models\AutomacaoExecucao;
use App\Models\EmpresaIntegracaoRecurso;
use App\Services\AutomacaoFiscal\AgendaAutomacaoProximaExecucaoService;
use App\Services\AutomacaoFiscal\RecuperacaoFilaAutomacoes;
use App\Services\OperadoraContext;
use App\Services\Nfse\CargaInicialNfse;
use App\Services\Nfse\EnriquecimentoAcervoNfse;
use Illuminate\Console\Command;

class AutomacoesDespacharCommand extends Command
{
    protected $signature = 'automacoes:despachar';

    protected $description = 'Despacha execuções de automação fiscal vencidas para a fila';

    public function handle(AgendaAutomacaoProximaExecucaoService $proximas): int
    {
        OperadoraContext::disableScope();

        try {
            $recuperadas = app(RecuperacaoFilaAutomacoes::class)->reconciliar();
            $agora = now();
            $vinculos = EmpresaIntegracaoRecurso::withoutGlobalScope('operadora')
                ->with(['empresaIntegracao', 'agenda'])
                ->where('ativo', true)
                ->whereNotNull('agenda_automacao_id')
                ->where(function ($q) use ($agora) {
                    $q->whereNull('next_run_at')
                        ->orWhere('next_run_at', '<=', $agora);
                })
                ->whereHas('empresaIntegracao', fn ($q) => $q->where('ativo', true))
                ->whereHas('agenda', fn ($q) => $q->where('ativo', true)->where('frequencia', '!=', 'manual'))
                ->whereHas('empresaOperadora', fn ($q) => $q->where('ativo', true))
                ->limit(100)
                ->get();

            $despachadas = app(CargaInicialNfse::class)->reconciliar();

            foreach ($vinculos as $vinculo) {
                // Não duplicar consultas periódicas do mesmo recurso durante
                // uma janela histórica já em fila ou execução.
                if (AutomacaoExecucao::withoutGlobalScope('operadora')
                    ->where('empresa_operadora_id', $vinculo->empresa_operadora_id)
                    ->where('empresa_integracao_id', $vinculo->empresa_integracao_id)
                    ->where('portal_recurso_id', $vinculo->portal_recurso_id)
                    ->where('gatilho', CargaInicialNfse::GATILHO)
                    ->whereIn('status', ['na_fila', 'executando'])->exists()) {
                    continue;
                }
                $agenda = $vinculo->agenda;
                if (! $agenda) {
                    continue;
                }

                $parametrosBase = (array) ($vinculo->parametros ?? []);
                $modos = $proximas->modosPeriodoDoVinculo($parametrosBase);
                $criouAlguma = false;

                foreach ($modos as $modo) {
                    [$periodoInicio, $periodoFim] = $proximas->periodoConsultaPorModo(
                        (int) $vinculo->empresa_operadora_id,
                        $agora,
                        $modo
                    );

                    $idempotency = sprintf(
                        'agenda:%d:%s:%s',
                        $vinculo->id,
                        $modo,
                        $agora->format('YmdHi')
                    );

                    $existe = AutomacaoExecucao::withoutGlobalScope('operadora')
                        ->where('empresa_operadora_id', $vinculo->empresa_operadora_id)
                        ->where('idempotency_key', $idempotency)
                        ->exists();

                    if ($existe) {
                        continue;
                    }

                    $parametros = $parametrosBase;
                    $parametros['periodo_modo'] = $modo;

                    $execucao = AutomacaoExecucao::create([
                        'empresa_operadora_id' => $vinculo->empresa_operadora_id,
                        'empresa_id' => $vinculo->empresaIntegracao->empresa_id,
                        'empresa_integracao_id' => $vinculo->empresa_integracao_id,
                        'portal_recurso_id' => $vinculo->portal_recurso_id,
                        'agenda_automacao_id' => $vinculo->agenda_automacao_id,
                        'gatilho' => 'agendado',
                        'periodo_inicio' => $periodoInicio->toDateString(),
                        'periodo_fim' => $periodoFim->toDateString(),
                        'status' => 'na_fila',
                        'mensagem_usuario' => 'Execução agendada enfileirada.',
                        'etapa_atual' => 'na_fila',
                        'parametros' => $parametros,
                        'idempotency_key' => $idempotency,
                    ]);

                    ExecutarAutomacaoPortalJob::dispatch($execucao->id)->onQueue('automacoes');
                    $criouAlguma = true;
                    $despachadas++;
                }

                if ($criouAlguma) {
                    $vinculo->update([
                        'last_run_at' => $agora,
                        'next_run_at' => $proximas->calcular($agenda, $agora),
                    ]);
                }
            }

            $despachadas += app(EnriquecimentoAcervoNfse::class)->reconciliar();

            $this->info("Despachadas {$despachadas} execução(ões). Recuperados {$recuperadas} bloqueio(s) antigos.");

            return self::SUCCESS;
        } finally {
            OperadoraContext::enableScope();
        }
    }
}
