<?php

namespace App\Services\AutomacaoFiscal;

use App\Models\AgendaAutomacao;
use App\Models\CertificadoDigital;
use App\Models\Empresa;
use App\Models\EmpresaIntegracao;
use App\Models\EmpresaIntegracaoRecurso;
use App\Models\Nfse\AcessoEmissao;
use App\Models\PortalIntegracao;
use App\Models\PortalRecurso;
use App\Services\Nfse\OnboardingAutomacaoNfse;
use App\Services\OperadoraContext;
use Illuminate\Support\Facades\DB;

class EmpresaIntegracaoService
{
    public function __construct(
        private readonly AgendaAutomacaoProximaExecucaoService $proximas
    ) {
    }

    /**
     * @param  array<int, array{portal_codigo: string, ativo: bool, certificado_digital_id?: int|null, recursos: array<string, array{ativo: bool, agenda_automacao_id?: int|null, parametros?: array<string, mixed>}>}>  $portais
     */
    public function sincronizar(Empresa $empresa, array $portais): void
    {
        $operadoraId = (int) $empresa->empresa_operadora_id;
        $contextoId = OperadoraContext::id();

        if ($contextoId !== null && $operadoraId !== (int) $contextoId) {
            abort(403, 'Empresa fora do escritório atual.');
        }

        DB::transaction(function () use ($empresa, $portais, $operadoraId) {
            // Coordenar alterações manuais e o provisionamento do acesso da Central.
            $empresa = Empresa::query()->where('empresa_operadora_id', $operadoraId)
                ->lockForUpdate()->findOrFail($empresa->id);
            foreach ($portais as $portalConfig) {
                $portal = PortalIntegracao::query()
                    ->where('codigo', $portalConfig['portal_codigo'])
                    ->where('ativo', true)
                    ->first();

                if (! $portal) {
                    continue;
                }

                $integracao = EmpresaIntegracao::query()->firstOrNew([
                    'empresa_operadora_id' => $operadoraId,
                    'empresa_id' => $empresa->id,
                    'portal_integracao_id' => $portal->id,
                ]);
                $acessoNfse = $portal->codigo === OnboardingAutomacaoNfse::PORTAL
                    ? AcessoEmissao::daEmpresa($empresa)->first()
                    : null;
                $integracao->fill([
                    'ativo' => (bool) ($portalConfig['ativo'] ?? false),
                    'status_configuracao' => ($portalConfig['ativo'] ?? false) ? 'configurado' : 'pendente',
                ]);
                if ($acessoNfse) {
                    $fallback = $portalConfig['certificado_digital_id'] ?? null;
                    $fallback = $fallback ? (int) $fallback : null;
                    $integracao->fill(app(OnboardingAutomacaoNfse::class)->atributosAcesso(
                        $empresa, $integracao, $acessoNfse, $fallback
                    ));
                } else {
                    $integracao->fill([
                        'modo_autenticacao' => 'certificado_a1',
                        'certificado_digital_id' => $this->resolverCertificadoId(
                            $portalConfig['certificado_digital_id'] ?? null, $operadoraId
                        ),
                    ]);
                }
                $integracao->save();

                $recursosInput = $portalConfig['recursos'] ?? [];

                foreach ($portal->recursos()->where('ativo', true)->get() as $recurso) {
                    /** @var PortalRecurso $recurso */
                    if ($recurso->codigo === 'validar_acesso'
                        || ($acessoNfse && ! array_key_exists($recurso->codigo, $recursosInput))) {
                        continue;
                    }

                    $cfg = $recursosInput[$recurso->codigo] ?? ['ativo' => false];
                    $ativo = (bool) ($cfg['ativo'] ?? false);
                    $agendaId = $this->resolverAgendaId(
                        $cfg['agenda_automacao_id'] ?? null,
                        $operadoraId
                    );

                    $existente = EmpresaIntegracaoRecurso::query()
                        ->where('empresa_integracao_id', $integracao->id)
                        ->where('portal_recurso_id', $recurso->id)
                        ->first();

                    $payload = [
                        'empresa_operadora_id' => $empresa->empresa_operadora_id,
                        'ativo' => $ativo,
                        'agenda_automacao_id' => $agendaId,
                        'parametros' => array_key_exists('parametros', $cfg)
                            ? $cfg['parametros']
                            : ($existente?->parametros),
                    ];

                    $payload['next_run_at'] = $this->resolverNextRunAt(
                        $ativo,
                        $agendaId,
                        $existente
                    );

                    EmpresaIntegracaoRecurso::query()->updateOrCreate(
                        [
                            'empresa_integracao_id' => $integracao->id,
                            'portal_recurso_id' => $recurso->id,
                        ],
                        $payload
                    );
                }
            }
        });
    }

    private function resolverNextRunAt(bool $ativo, ?int $agendaId, ?EmpresaIntegracaoRecurso $existente): ?\Carbon\Carbon
    {
        if (! $ativo || $agendaId === null) {
            return null;
        }

        $agendaMudou = ! $existente || (int) $existente->agenda_automacao_id !== $agendaId;
        if (! $agendaMudou && $existente->next_run_at !== null) {
            return $existente->next_run_at;
        }

        $agenda = AgendaAutomacao::query()->find($agendaId);
        if (! $agenda) {
            return null;
        }

        return $this->proximas->calcular($agenda, now());
    }

    private function resolverCertificadoId(mixed $id, int $operadoraId): ?int
    {
        if ($id === null || $id === '' || $id === false) {
            return null;
        }

        return CertificadoDigital::query()
            ->where('empresa_operadora_id', $operadoraId)
            ->where('ativo', true)
            ->where('tipo', 'A1')
            ->where(function ($q) {
                $q->whereNull('valido_de')->orWhere('valido_de', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('valido_ate')->orWhere('valido_ate', '>=', now());
            })
            ->findOrFail((int) $id)
            ->id;
    }

    private function resolverAgendaId(mixed $id, int $operadoraId): ?int
    {
        if ($id === null || $id === '' || $id === false) {
            return null;
        }

        return AgendaAutomacao::query()
            ->where('empresa_operadora_id', $operadoraId)
            ->findOrFail((int) $id)
            ->id;
    }
}
