<?php

namespace App\Jobs\AutomacaoFiscal;

use App\Models\AutomacaoExecucao;
use App\Services\AutomacaoFiscal\AutomacaoExecucaoService;
use App\Services\Nfse\CargaInicialNfse;
use App\Services\Nfse\EnriquecimentoAcervoNfse;
use App\Services\OperadoraContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;

class ExecutarAutomacaoPortalJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 900;

    public int $tries = 5;

    public function __construct(public readonly int $execucaoId)
    {
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        $operadoraId = AutomacaoExecucao::withoutGlobalScope('operadora')
            ->whereKey($this->execucaoId)
            ->value('empresa_operadora_id') ?? 'global';

        // Certificado/sessão e-CAC: uma execução por escritório por vez.
        return [
            (new WithoutOverlapping('automacao-portal-'.$operadoraId))
                ->shared()
                ->releaseAfter(180)
                ->expireAfter($this->timeout),
        ];
    }

    public function handle(AutomacaoExecucaoService $service): void
    {
        OperadoraContext::disableScope();

        try {
            $execucao = AutomacaoExecucao::withoutGlobalScope('operadora')->find($this->execucaoId);
            if (!$execucao) {
                return;
            }

            if ($execucao->gatilho === CargaInicialNfse::GATILHO) {
                if (! in_array($execucao->status, ['na_fila', 'executando'], true)) {
                    return;
                }
                if (config('automacao_fiscal.fake_mode', true) || ! app(CargaInicialNfse::class)->habilitada($execucao)) {
                    $execucao->update(['status' => 'pendente', 'etapa_atual' => 'aguardando_fila',
                        'mensagem_usuario' => 'Consulta inicial pausada ou coleta real indisponível.']);

                    return;
                }
            }

            $resultado = $service->executar($execucao);

            // A importação registra os XMLs enquanto a consulta ainda está
            // executando. O despacho só é elegível após persistir o resultado.
            if (in_array($resultado->status, ['sucesso', 'sucesso_parcial', 'falha'], true)) {
                $operadoraId = (int) $resultado->empresa_operadora_id;
                if ($resultado->gatilho === CargaInicialNfse::GATILHO) {
                    try {
                        app(CargaInicialNfse::class)->despachar($operadoraId);
                    } catch (\Throwable $e) {
                        report($e); // O agendador pode recuperar o despacho pendente.
                    }
                }
                app(EnriquecimentoAcervoNfse::class)->tentarDespachar($operadoraId);
            }
        } finally {
            OperadoraContext::enableScope();
        }
    }

    public function failed(?\Throwable $exception): void
    {
        // Uma tentativa esgotada não pode encerrar outra execução ainda protegida.
        $lock = Cache::lock('automacao-execucao:'.$this->execucaoId, 30);
        if (!$lock->get()) return;
        try {
            AutomacaoExecucao::withoutGlobalScope('operadora')->whereKey($this->execucaoId)
                ->whereIn('status', ['na_fila', 'executando'])
                ->update(['status' => 'falha', 'etapa_atual' => 'erro', 'quantidade_erros' => 1,
                    'mensagem_usuario' => 'O processamento em fila foi interrompido. Revise o acesso e tente novamente.',
                    'finalizada_em' => now()]);
        } finally {
            $lock->release();
        }
    }
}
