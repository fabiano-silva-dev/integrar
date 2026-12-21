<?php

namespace App\Services\AutomacaoFiscal;

use App\Jobs\AutomacaoFiscal\EnriquecerAcervoNfseJob;
use App\Jobs\AutomacaoFiscal\ExecutarAutomacaoPortalJob;
use App\Models\AutomacaoExecucao;
use App\Models\DocumentoFiscal;
use App\Models\EmpresasOperadora;
use App\Services\Nfse\CargaInicialNfse;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RecuperacaoFilaAutomacoes
{
    private function suportada(): bool
    {
        // A ausência de um job só é verificável na mesma fila database usada pelo worker.
        return config('queue.default') === 'database'
            && (config('queue.connections.database.connection') ?: DB::getDefaultConnection()) === DB::getDefaultConnection()
            && in_array(config('cache.stores.'.config('cache.default').'.driver'), ['database', 'redis', 'file'], true)
            && !config('automacao_fiscal.fake_mode', true);
    }

    private function limite()
    {
        // O maior timeout é 900s. Aguardar também o prazo de devolução à fila.
        return now()->subSeconds(max(1800, (int) config('queue.connections.database.retry_after', 960) + 900));
    }

    private function consultas(int $op)
    {
        return AutomacaoExecucao::withoutGlobalScope('operadora')->where('empresa_operadora_id', $op)
            ->whereIn('status', ['na_fila', 'executando']);
    }

    private function xmls(int $op)
    {
        return DocumentoFiscal::withoutGlobalScope('operadora')->where('empresa_operadora_id', $op)
            ->where('tipo_documento', 'nfse')->where('entrada_saida', 'S')
            ->whereIn('nfse_enriquecimento_status', ['na_fila', 'executando']);
    }

    public function bloqueios(int $op): array
    {
        // O escopo de acesso por empresa continua aplicado na interface.
        return [
            'consultas' => $this->consultas($op)->with('empresa:id,nome,razao_social')
                ->oldest('updated_at')->limit(10)->get(['id','empresa_id','status','updated_at']),
            'xmls' => $this->xmls($op)->with('empresa:id,nome,razao_social')
                ->oldest('updated_at')->limit(10)->get(['id','empresa_id','nfse_enriquecimento_status','updated_at']),
        ];
    }

    private function jobsPresentes(): array
    {
        $ids = ['consultas'=>[], 'xmls'=>[]];
        foreach (DB::connection(config('queue.connections.database.connection'))
            ->table(config('queue.connections.database.table', 'jobs'))
            ->where(fn ($q) => $q->where('payload', 'like', '%ExecutarAutomacaoPortalJob%')
                ->orWhere('payload', 'like', '%EnriquecerAcervoNfseJob%'))
            ->select('payload')->cursor() as $job) {
            if (strlen($job->payload) > 1000000) {
                throw new RuntimeException('Tarefa de automação excede o limite de inspeção.');
            }
            $payload = json_decode($job->payload, true, 32, JSON_THROW_ON_ERROR);
            $classe = $payload['displayName'] ?? null;
            [$grupo, $campo] = match ($classe) {
                ExecutarAutomacaoPortalJob::class => ['consultas','execucaoId'],
                EnriquecerAcervoNfseJob::class => ['xmls','documentoId'],
                default => throw new RuntimeException('Não foi possível identificar tarefa de automação.'),
            };
            $comando = (array) @unserialize($payload['data']['command'] ?? '', ['allowed_classes'=>false, 'max_depth'=>16]);
            if (($comando['__PHP_Incomplete_Class_Name'] ?? null) !== $classe || ! is_int($comando[$campo] ?? null)) {
                throw new RuntimeException('Não foi possível conferir a fila de automações.');
            }
            $ids[$grupo][$comando[$campo]] = true;
        }
        return $ids;
    }

    public function recuperar(int $op): int
    {
        if (!$this->suportada()) return 0;
        $limite = $this->limite();
        if (!$this->consultas($op)->where('updated_at', '<', $limite)->exists()
            && !$this->xmls($op)->where('updated_at', '<', $limite)->exists()) return 0;

        // Mesmo bloqueio usado pelos dois jobs. Se estiver ocupado, nenhuma recuperação é realizada.
        $middleware = (new WithoutOverlapping('automacao-portal-'.$op))->shared();
        $chave = $middleware->getLockKey(new ExecutarAutomacaoPortalJob(0));
        $lock = Cache::lock($chave, 900);
        if (!$lock->get()) return 0;
        try {
            return DB::transaction(function () use ($op, $limite) {
                if (!EmpresasOperadora::where('ativo', true)->lockForUpdate()->find($op)) return 0;
                $jobs = $this->jobsPresentes();
                $quantidade = 0;
                foreach ($this->consultas($op)->where('updated_at', '<', $limite)->lockForUpdate()->get() as $consulta) {
                    if (isset($jobs['consultas'][$consulta->id])) continue;
                    // Protege também a execução direta do serviço, fora do middleware da fila.
                    $execucaoLock = Cache::lock('automacao-execucao:'.$consulta->id, 900);
                    if (!$execucaoLock->get()) continue;
                    try {
                        $historica = $consulta->gatilho === CargaInicialNfse::GATILHO;
                        $consulta->update([
                            'status' => $historica ? 'pendente' : 'falha',
                            'etapa_atual' => $historica ? 'aguardando_fila' : 'erro',
                            'mensagem_usuario' => 'Execução antiga sem tarefa correspondente na fila. Recuperação de bloqueio registrada.',
                            'quantidade_erros' => $historica ? 0 : 1,
                            'finalizada_em' => $historica ? null : now(),
                            'iniciada_em' => $historica ? null : $consulta->iniciada_em,
                        ]);
                        $quantidade++;
                    } finally {
                        $execucaoLock->release();
                    }
                }
                foreach ($this->xmls($op)->where('updated_at', '<', $limite)->lockForUpdate()->get() as $nota) {
                    if (isset($jobs['xmls'][$nota->id])) continue;
                    $nota->update(['nfse_enriquecimento_status'=>'pendente', 'nfse_enriquecimento_erro'=>null]);
                    DB::afterCommit(fn () => \App\Services\Nfse\MonitorAcervo::registrar($nota, 'Recuperado após interrupção da fila'));
                    $quantidade++;
                }
                return $quantidade;
            }, 3);
        } finally {
            $lock->release();
        }
    }

    public function reconciliar(): int
    {
        if (!$this->suportada()) return 0;
        $op = AutomacaoExecucao::withoutGlobalScope('operadora')->whereIn('status', ['na_fila','executando'])
            ->where('updated_at', '<', $this->limite())->distinct()->pluck('empresa_operadora_id')
            ->merge(DocumentoFiscal::withoutGlobalScope('operadora')->where('tipo_documento', 'nfse')
                ->where('entrada_saida', 'S')->whereIn('nfse_enriquecimento_status', ['na_fila','executando'])
                ->where('updated_at', '<', $this->limite())->distinct()->pluck('empresa_operadora_id'))->unique();
        $total = 0;
        foreach ($op as $id) {
            try {
                $total += $this->recuperar((int) $id);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        return $total;
    }
}
