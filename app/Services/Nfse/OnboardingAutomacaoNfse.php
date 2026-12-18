<?php

namespace App\Services\Nfse;

use App\Models\AgendaAutomacao;
use App\Models\AutomacaoConfiguracao;
use App\Models\CertificadoDigital;
use App\Models\Empresa;
use App\Models\EmpresaIntegracao;
use App\Models\EmpresaIntegracaoRecurso;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\AcessoEmissao;
use App\Models\PortalRecurso;
use App\Services\AutomacaoFiscal\AgendaAutomacaoProximaExecucaoService;
use App\Services\OperadoraContext;
use Illuminate\Support\Facades\DB;

class OnboardingAutomacaoNfse
{
    public const PORTAL = 'nfse_nacional';

    public const RECURSO = 'nfse_emitidas';

    public const AGENDA_PADRAO = 'NFS-e emitidas - acompanhamento diário';

    public function __construct(private AgendaAutomacaoProximaExecucaoService $proximas) {}

    /**
     * Provisiona o recurso existente, sem consultar o portal nem alterar os demais recursos.
     * O salvamento do acesso é o ponto de entrada autorizado.
     */
    public function provisionar(Empresa $empresa, AcessoEmissao $acesso, bool $acessoAlterado): ?EmpresaIntegracaoRecurso
    {
        $operadoraId = OperadoraContext::requireId();
        abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa()
            && $operadoraId === (int) $empresa->empresa_operadora_id, 403);

        return DB::transaction(function () use ($empresa, $acesso, $acessoAlterado, $operadoraId) {
            $empresa = Empresa::query()->where('empresa_operadora_id', $operadoraId)
                ->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            EmpresasOperadora::query()->where('ativo', true)->lockForUpdate()->findOrFail($operadoraId);
            $acesso = AcessoEmissao::daEmpresa($empresa)->lockForUpdate()->findOrFail($acesso->id);

            $recurso = $this->recurso();
            if (! $recurso) {
                // O acesso pode ser salvo mesmo se o catálogo ainda não estiver instalado.
                return null;
            }

            $integracao = EmpresaIntegracao::query()->firstOrNew([
                'empresa_operadora_id' => $operadoraId,
                'empresa_id' => $empresa->id,
                'portal_integracao_id' => $recurso->portal_integracao_id,
            ]);
            if (! $integracao->exists) {
                $integracao->ativo = true;
            }

            // Preservar A1 independente de consulta XML no acesso por senha, mas não
            // reaproveitar silenciosamente o certificado de uma modalidade anterior.
            $jaProvisionado = (bool) data_get($integracao->configuracoes, 'acesso_emissao_id');
            $fallback = $integracao->certificado_digital_id;
            if ($jaProvisionado
                && str_starts_with((string) $integracao->modo_autenticacao, 'certificado_')) {
                $fallback = null;
            }
            $integracao->fill($this->atributosAcesso($empresa, $integracao, $acesso, $fallback));
            if ($acessoAlterado) {
                $integracao->fill([
                    'ultima_validacao_em' => null,
                    'ultima_validacao_status' => null,
                    'ultima_validacao_mensagem' => null,
                ]);
            }
            $integracao->status_configuracao = $integracao->ativo ? 'configurado' : 'pendente';
            $mudouIntegracao = $integracao->isDirty();
            $integracao->save();

            $vinculo = EmpresaIntegracaoRecurso::query()->firstOrNew([
                'empresa_operadora_id' => $operadoraId,
                'empresa_integracao_id' => $integracao->id,
                'portal_recurso_id' => $recurso->id,
            ]);

            if (! $vinculo->exists) {
                // Vínculos e agendas já existentes, inclusive pausados, são escolhas do escritório.
                $agenda = $this->agendaPadrao($operadoraId);
                $vinculo->fill([
                    'ativo' => (bool) $integracao->ativo,
                    'agenda_automacao_id' => $agenda->id,
                    'parametros' => ['periodo_modos' => ['mes_atual', 'mes_anterior']],
                    'next_run_at' => $integracao->ativo ? $this->proximas->calcular($agenda, now()) : null,
                ]);
            } elseif (! $jaProvisionado && $integracao->ativo && $vinculo->ativo && ! $vinculo->agenda_automacao_id) {
                $agenda = $this->agendaPadrao($operadoraId);
                $vinculo->agenda_automacao_id = $agenda->id;
                $vinculo->next_run_at = $this->proximas->calcular($agenda, now());
            }

            $mudouVinculo = $vinculo->isDirty();
            $vinculo->save();
            if ($mudouIntegracao || $mudouVinculo) {
                app(HistoricoNfse::class)->registrar($empresa, 'provisionar_automacao_nfse', 'empresa_integracao', $integracao->id, [
                    'recurso_id' => $vinculo->id,
                    'agenda_id' => $vinculo->agenda_automacao_id,
                    'ativo' => $integracao->ativo && $vinculo->ativo,
                    'modo' => $acesso->modo,
                ]);
            }

            app(CargaInicialNfse::class)->registrar($integracao, $vinculo, $acessoAlterado);
            if ($acessoAlterado) {
                app(EnriquecimentoAcervoNfse::class)->retomarAcesso($empresa);
            }

            return $vinculo;
        });
    }

    /**
     * A Central é a fonte do acesso ao Emissor; um A1 extra é aceito
     * somente para consulta XML em modalidade por senha.
     */
    public function atributosAcesso(Empresa $empresa, EmpresaIntegracao $integracao, AcessoEmissao $acesso, ?int $fallback): array
    {
        $operadoraId = (int) $empresa->empresa_operadora_id;
        abort_unless((int) $acesso->empresa_operadora_id === $operadoraId
            && (int) $acesso->empresa_id === (int) $empresa->id
            && (int) $integracao->empresa_operadora_id === $operadoraId
            && (int) $integracao->empresa_id === (int) $empresa->id, 403);

        $certificadoId = $acesso->certificado_digital_id;
        if (str_starts_with($acesso->modo, 'senha_')) {
            $certificadoId = $fallback ? CertificadoDigital::query()
                ->where('empresa_operadora_id', $operadoraId)
                ->where('ativo', true)->where('tipo', 'A1')
                ->where(fn ($q) => $q->whereNull('empresa_id')->orWhere('empresa_id', $empresa->id))
                ->where('valido_de', '<=', now())->where('valido_ate', '>', now())
                ->whereKey($fallback)->value('id') : null;
        }

        return [
            'modo_autenticacao' => $acesso->modo,
            'certificado_digital_id' => $certificadoId,
            'configuracoes' => array_replace((array) $integracao->configuracoes, [
                'acesso_emissao_id' => $acesso->id,
            ]),
        ];
    }

    public function situacao(Empresa $empresa): string
    {
        abort_unless(OperadoraContext::requireId() === (int) $empresa->empresa_operadora_id, 403);

        $recurso = $this->recurso();
        if (! $recurso) {
            return 'indisponivel';
        }
        $integracao = EmpresaIntegracao::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('empresa_id', $empresa->id)->where('portal_integracao_id', $recurso->portal_integracao_id)->first();
        $vinculo = $integracao?->recursos()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('portal_recurso_id', $recurso->id)->with('agenda')->first();

        if (! $integracao || ! $vinculo) {
            return 'pendente';
        }

        return $integracao->ativo && $vinculo->ativo && $vinculo->agenda?->ativo
            && $vinculo->agenda->frequencia !== 'manual' ? 'configurada' : 'pausada';
    }

    private function recurso(): ?PortalRecurso
    {
        return PortalRecurso::query()->where('codigo', self::RECURSO)->where('ativo', true)
            ->whereHas('portal', fn ($q) => $q->where('codigo', self::PORTAL)->where('ativo', true))->first();
    }

    private function agendaPadrao(int $operadoraId): AgendaAutomacao
    {
        // Serializar a criação da agenda compartilhada entre empresas do escritório.
        EmpresasOperadora::query()->where('ativo', true)->lockForUpdate()->findOrFail($operadoraId);
        $agenda = AgendaAutomacao::query()->where('empresa_operadora_id', $operadoraId)
            ->where('nome', self::AGENDA_PADRAO)->orderBy('id')->lockForUpdate()->first();
        if ($agenda) {
            return $agenda;
        }

        $timezone = AutomacaoConfiguracao::query()->where('empresa_operadora_id', $operadoraId)->value('timezone')
            ?: AutomacaoConfiguracao::defaults()['timezone'];

        return AgendaAutomacao::create([
            'empresa_operadora_id' => $operadoraId,
            'nome' => self::AGENDA_PADRAO,
            'ativo' => true,
            'timezone' => $timezone,
            'frequencia' => 'diaria',
            'horarios' => ['06:00'],
        ]);
    }
}
