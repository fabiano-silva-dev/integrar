<?php

namespace App\Services\Nfse;

use App\Jobs\AutomacaoFiscal\ExecutarAutomacaoPortalJob;
use App\Models\AutomacaoConfiguracao;
use App\Models\AutomacaoExecucao;
use App\Models\EmpresaIntegracao;
use App\Models\EmpresaIntegracaoRecurso;
use App\Models\EmpresasOperadora;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

class CargaInicialNfse
{
    public const GATILHO = 'onboarding_nfse';

    /** Etapa gravada quando o portal ficou instável; o agendador repete a janela. */
    public const FALHA_TEMPORARIA = 'falha_temporaria';

    /** Tentativas automáticas por janela, contando a primeira execução. */
    public const MAX_TENTATIVAS = 4;

    /** Minutos de espera multiplicados pela tentativa: 10, 20, 30. */
    public const INTERVALO_MINUTOS = 10;

    /** @return list<array{0: string, 1: string}> */
    public static function janelas(CarbonImmutable $referencia): array
    {
        $fim = $referencia->startOfDay();
        $inicio = $fim->subMonthsNoOverflow(6);
        $janelas = [];
        while ($fim->gte($inicio)) {
            $primeiro = $fim->subDays(29)->max($inicio);
            $janelas[] = [$primeiro->toDateString(), $fim->toDateString()];
            $fim = $primeiro->subDay();
        }

        return $janelas;
    }

    /**
     * Chamado dentro da transação de provisionamento, com o escritório bloqueado.
     * A data da primeira carga nunca é recalculada ao alterar o acesso.
     */
    public function registrar(EmpresaIntegracao $integracao, EmpresaIntegracaoRecurso $vinculo, bool $acessoAlterado): void
    {
        $operadoraId = (int) $integracao->empresa_operadora_id;
        abort_unless($operadoraId === (int) $vinculo->empresa_operadora_id
            && (int) $integracao->id === (int) $vinculo->empresa_integracao_id, 403);
        $config = (array) $integracao->configuracoes;
        $referencia = data_get($config, 'onboarding_nfse.referencia');
        if (! $referencia) {
            $timezone = AutomacaoConfiguracao::query()->where('empresa_operadora_id', $operadoraId)->value('timezone')
                ?: AutomacaoConfiguracao::defaults()['timezone'];
            $referencia = CarbonImmutable::now($timezone)->toDateString();
            $config['onboarding_nfse'] = ['referencia' => $referencia, 'timezone' => $timezone];
            $integracao->update(['configuracoes' => $config]);
        }

        foreach (self::janelas(CarbonImmutable::parse($referencia, $config['onboarding_nfse']['timezone'])) as [$inicio, $fim]) {
            AutomacaoExecucao::query()->firstOrCreate([
                'empresa_operadora_id' => $operadoraId,
                'idempotency_key' => self::GATILHO.':'.$integracao->id.':'.$inicio.':'.$fim,
            ], [
                'empresa_id' => $integracao->empresa_id,
                'empresa_integracao_id' => $integracao->id,
                'portal_recurso_id' => $vinculo->portal_recurso_id,
                'gatilho' => self::GATILHO,
                'periodo_inicio' => $inicio,
                'periodo_fim' => $fim,
                'status' => 'pendente',
                'etapa_atual' => 'aguardando_fila',
                'mensagem_usuario' => 'Consulta inicial de NFS-e aguardando processamento.',
                'parametros' => [],
            ]);
        }
        if ($acessoAlterado) {
            $this->execucoes($operadoraId)->where('empresa_integracao_id', $integracao->id)
                ->whereIn('status', ['falha', 'sucesso_parcial'])->update([
                    'status' => 'pendente',
                    'etapa_atual' => 'aguardando_fila',
                    'mensagem_usuario' => 'Acesso atualizado. Aguardando nova consulta.',
                    'iniciada_em' => null,
                    'finalizada_em' => null,
                    'tentativa' => DB::raw('tentativa + 1'),
                ]);
        }

        // Nunca executar o portal na requisição web. Se o despacho falhar, a
        // solicitação já está persistida e o scheduler tentará novamente.
        DB::afterCommit(function () use ($operadoraId) {
            try {
                $this->despachar($operadoraId);
            } catch (\Throwable $e) {
                report($e);
            }
        });
    }

    /** Despacha no máximo uma janela por escritório, usando a mesma fila do worker atual. */
    public function despachar(int $operadoraId): bool
    {
        if (config('automacao_fiscal.fake_mode', true)) {
            // Uma simulação nunca comprova cobertura do acervo fiscal real.
            return false;
        }
        // O enfileiramento e a atualização de estado precisam ser atômicos.
        // O worker instalado pelo projeto consome a conexão database.
        if ((config('queue.connections.database.connection') ?: DB::getDefaultConnection()) !== DB::getDefaultConnection()) {
            throw new RuntimeException('A fila database deve usar a mesma conexão da automação NFS-e.');
        }

        return DB::transaction(function () use ($operadoraId) {
            if (! EmpresasOperadora::query()->where('ativo', true)->lockForUpdate()->find($operadoraId)) {
                return false;
            }
            if ($this->execucoes($operadoraId)->whereIn('status', ['na_fila', 'executando'])->exists()) {
                return false;
            }

            $execucao = $this->elegiveis($operadoraId)->where('status', 'pendente')
                // Uma falha exige correção antes de continuar as janelas da mesma empresa.
                ->whereNotExists(function ($q) {
                    $q->selectRaw('1')->from('automacao_execucoes as falhas')
                        ->whereColumn('falhas.empresa_operadora_id', 'automacao_execucoes.empresa_operadora_id')
                        ->whereColumn('falhas.empresa_integracao_id', 'automacao_execucoes.empresa_integracao_id')
                        ->where('falhas.gatilho', self::GATILHO)
                        ->whereIn('falhas.status', ['falha', 'sucesso_parcial']);
                })
                ->orderByDesc('periodo_fim')->orderBy('id')->lockForUpdate()->first();
            if (! $execucao) {
                return false;
            }

            $execucao->update([
                'status' => 'na_fila',
                'etapa_atual' => 'na_fila',
                'mensagem_usuario' => 'Consulta inicial de NFS-e enfileirada.',
            ]);
            // beforeCommit aqui é intencional: a transação do acesso já foi
            // concluída e a tabela jobs participa desta segunda transação.
            $job = (new ExecutarAutomacaoPortalJob($execucao->id))->onConnection('database')->onQueue('automacoes')->beforeCommit();
            Queue::connection('database')->push($job, '', 'automacoes');

            return true;
        }, 3);
    }

    /** Momento da próxima tentativa automática, ou null quando a janela exige correção. */
    public static function proximaTentativa(AutomacaoExecucao $execucao): ?\Illuminate\Support\Carbon
    {
        if ($execucao->gatilho !== self::GATILHO || $execucao->status !== 'falha'
            || $execucao->etapa_atual !== self::FALHA_TEMPORARIA || (int) $execucao->tentativa >= self::MAX_TENTATIVAS
            || ! $execucao->finalizada_em) {
            return null;
        }

        return $execucao->finalizada_em->copy()->addMinutes(self::INTERVALO_MINUTOS * max(1, (int) $execucao->tentativa));
    }

    /** Devolve à fila as janelas com falha temporária cujo intervalo de espera já passou. */
    public function repetirFalhasTemporarias(): int
    {
        $total = 0;
        AutomacaoExecucao::withoutGlobalScope('operadora')->where('gatilho', self::GATILHO)
            ->where('status', 'falha')->where('etapa_atual', self::FALHA_TEMPORARIA)
            ->where('tentativa', '<', self::MAX_TENTATIVAS)->whereNotNull('finalizada_em')
            ->orderBy('id')->limit(100)->get()
            ->each(function (AutomacaoExecucao $execucao) use (&$total) {
                if (self::proximaTentativa($execucao)?->isFuture() !== false) {
                    return;
                }
                // A condição no update evita repetir uma janela já retomada por outra via.
                $total += AutomacaoExecucao::withoutGlobalScope('operadora')->whereKey($execucao->id)
                    ->where('status', 'falha')->where('etapa_atual', self::FALHA_TEMPORARIA)
                    ->where('tentativa', $execucao->tentativa)->update([
                        'status' => 'pendente',
                        'etapa_atual' => 'aguardando_fila',
                        'mensagem_usuario' => 'Nova tentativa automática após instabilidade do Portal Nacional.',
                        'iniciada_em' => null,
                        'finalizada_em' => null,
                        'tentativa' => DB::raw('tentativa + 1'),
                    ]);
            });

        return $total;
    }

    public function reconciliar(): int
    {
        try {
            $this->repetirFalhasTemporarias();
        } catch (\Throwable $e) {
            report($e);
        }
        $total = 0;
        $operadoras = AutomacaoExecucao::withoutGlobalScope('operadora')->where('gatilho', self::GATILHO)
            ->where('status', 'pendente')->distinct()->pluck('empresa_operadora_id');
        foreach ($operadoras as $id) {
            try {
                $total += (int) $this->despachar((int) $id);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $total;
    }

    public function habilitada(AutomacaoExecucao $execucao): bool
    {
        return $this->elegiveis((int) $execucao->empresa_operadora_id)->whereKey($execucao->id)->exists();
    }

    private function execucoes(int $operadoraId): Builder
    {
        return AutomacaoExecucao::withoutGlobalScope('operadora')->where('empresa_operadora_id', $operadoraId)
            ->where('gatilho', self::GATILHO);
    }

    private function elegiveis(int $operadoraId): Builder
    {
        return $this->execucoes($operadoraId)
            ->whereHas('empresa', fn ($q) => $q->withoutGlobalScope('operadora')->where('ativo', true)
                ->where('empresa_operadora_id', $operadoraId))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('nfse_acessos_emissao as acessos')
                ->where('acessos.empresa_operadora_id', $operadoraId)
                ->whereColumn('acessos.empresa_id', 'automacao_execucoes.empresa_id'))
            ->whereHas('empresaOperadora', fn ($q) => $q->where('ativo', true))
            ->whereHas('portalRecurso', fn ($q) => $q->where('ativo', true)->where('codigo', OnboardingAutomacaoNfse::RECURSO)
                ->whereHas('portal', fn ($q) => $q->where('ativo', true)->where('codigo', OnboardingAutomacaoNfse::PORTAL)))
            ->whereHas('empresaIntegracao', fn ($q) => $q->withoutGlobalScope('operadora')->where('ativo', true)
                ->where('empresa_operadora_id', $operadoraId)
                ->whereColumn('empresa_integracoes.empresa_id', 'automacao_execucoes.empresa_id'))
            ->whereExists(function ($q) use ($operadoraId) {
                $q->selectRaw('1')->from('empresa_integracao_recursos as vinculos')
                    ->where('vinculos.empresa_operadora_id', $operadoraId)->where('vinculos.ativo', true)
                    ->whereColumn('vinculos.empresa_integracao_id', 'automacao_execucoes.empresa_integracao_id')
                    ->whereColumn('vinculos.portal_recurso_id', 'automacao_execucoes.portal_recurso_id')
                    ->where(function ($q) {
                        $q->whereNull('vinculos.agenda_automacao_id')->orWhereExists(fn ($q) => $q->selectRaw('1')
                            ->from('agendas_automacao as agendas')->whereColumn('agendas.id', 'vinculos.agenda_automacao_id')
                            ->whereColumn('agendas.empresa_operadora_id', 'vinculos.empresa_operadora_id')->where('agendas.ativo', true));
                    });
            });
    }
}
