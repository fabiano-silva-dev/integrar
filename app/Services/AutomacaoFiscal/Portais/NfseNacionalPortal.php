<?php

namespace App\Services\AutomacaoFiscal\Portais;

use App\Models\AutomacaoExecucao;
use App\Models\Empresa;
use App\Models\EmpresaIntegracao;
use App\Services\AutomacaoFiscal\AutomacaoArtefatoService;
use App\Services\AutomacaoFiscal\Contratos\PortalAutomacao;
use App\Services\AutomacaoFiscal\Contratos\ResultadoAutomacao;
use App\Services\AutomacaoFiscal\Contratos\ResultadoValidacao;
use App\Services\AutomacaoFiscal\ImportadorExtratoNfseService;
use App\Services\AutomacaoFiscal\Logs\AutomacaoLogService;
use App\Services\Nfse\CargaInicialNfse;

class NfseNacionalPortal implements PortalAutomacao
{
    public function __construct(
        private readonly AutomacaoLogService $logs,
        private readonly AutomacaoArtefatoService $artefatos
    ) {
    }

    public function codigo(): string
    {
        return 'nfse_nacional';
    }

    public function validarConfiguracao(EmpresaIntegracao $integracao): ResultadoValidacao
    {
        if (! $integracao->ativo) {
            return ResultadoValidacao::falha('Integração NFS-e Nacional inativa.');
        }
        $acesso = \App\Models\Nfse\AcessoEmissao::withoutGlobalScope('operadora')
            ->where('empresa_operadora_id', $integracao->empresa_operadora_id)
            ->where('empresa_id', $integracao->empresa_id)->exists();
        return $acesso ? ResultadoValidacao::sucesso()
            : ResultadoValidacao::falha('Configure o acesso em Emissão de NFS-e > Acesso para emissão.');
    }

    public function executar(AutomacaoExecucao $execucao): ResultadoAutomacao
    {
        $execucao->loadMissing(['empresaIntegracao', 'portalRecurso']);
        $integracao = $execucao->empresaIntegracao;
        $recurso = $execucao->portalRecurso?->codigo;
        if (! $integracao || ! $integracao->ativo
            || (int) $integracao->empresa_operadora_id !== (int) $execucao->empresa_operadora_id
            || (int) $integracao->empresa_id !== (int) $execucao->empresa_id
            || (int) $execucao->portalRecurso?->portal_integracao_id !== (int) $integracao->portal_integracao_id
            || ! in_array($recurso, ['validar_acesso', 'nfse_emitidas', 'nfse_recebidas'], true)) {
            return ResultadoAutomacao::falha('Integração ou recurso NFS-e inválido para esta empresa.');
        }
        $empresa = Empresa::withoutGlobalScope('operadora')
            ->where('empresa_operadora_id', $execucao->empresa_operadora_id)
            ->where('ativo', true)->find($execucao->empresa_id);
        if (! $empresa) {
            return ResultadoAutomacao::falha('Empresa indisponível para consulta NFS-e.');
        }
        $onboarding = $execucao->gatilho === CargaInicialNfse::GATILHO;
        if ($onboarding && ! app(CargaInicialNfse::class)->habilitada($execucao)) {
            return new ResultadoAutomacao('pendente', 'Consulta inicial pausada.');
        }
        $operation = $recurso === 'validar_acesso' ? 'validate-access' : 'extract-nfse';
        try {
            $access = app(\App\Services\Nfse\ValidacaoPortalNfse::class)->entradaParaConsulta(
                (int) $execucao->empresa_operadora_id, (int) $execucao->empresa_id,
                $execucao->solicitado_por_user_id ? (int) $execucao->solicitado_por_user_id : null,
                in_array($execucao->gatilho, ['agendado', CargaInicialNfse::GATILHO], true)
            );
            $representante = str_ends_with($access['mode'], '_representante');
            $this->logs->registrar($execucao, 'info', 'Autenticando com o acesso configurado para emissão de NFS-e.', 'AUTHENTICATION_STARTED');
            $params = $this->montarParams($execucao, $operation, $recurso);
            if ($onboarding && $recurso === 'nfse_emitidas') {
                try {
                    if (app(\App\Services\AutomacaoFiscal\NfseXmlDownloadService::class)->prepararDistribuicao($empresa, $execucao->solicitado_por_user_id)) {
                        $this->logs->registrar($execucao, 'info', 'Preparação em lotes pelo ADN solicitada antes da conferência pelo Emissor Web.', 'ADN_PREPARADO');
                    }
                } catch (\Throwable) {
                    $this->logs->registrar($execucao, 'warn', 'Distribuição ADN indisponível neste momento; conferindo o período pelo Emissor Web.', 'ADN_INDISPONIVEL');
                }
            }
            // O cursor NSU não comprova por si só a cobertura do intervalo nem os eventos de cancelamento.
            $runner = app(\App\Services\Nfse\PortalWebNfseRunner::class);
            $result = $operation === 'validate-access'
                ? $runner->testar($access)
                : $runner->consultar(['access' => $access, 'params' => $params]);
            unset($access);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ResultadoAutomacao::falha($e->errors()['acesso'][0] ?? 'Acesso para emissão de NFS-e inválido.');
        } catch (\Throwable) {
            return $this->falha('Não foi possível preparar ou executar o acesso à NFS-e.', $onboarding);
        }
        if (($result['code'] ?? '') !== 'ACCESS_CONFIRMED'
            || ($result['identityConfirmed'] ?? false) !== true
            || ($result['representationConfirmed'] ?? null) !== $representante) {
            $mensagem = match ($result['code'] ?? '') {
                'REPRESENTATION_NOT_CONFIRMED' => 'A representação da empresa não foi confirmada. Verifique a procuração no Portal Nacional.',
                'IDENTITY_MISMATCH' => 'A identidade ativa no Portal Nacional não corresponde à empresa selecionada.',
                'LOGIN_REJECTED' => 'O Portal Nacional recusou a credencial de emissão.',
                'MANUAL_REQUIRED' => 'O Portal Nacional exige confirmação manual.',
                'LAYOUT_CHANGED' => 'Não foi possível confirmar a listagem de NFS-e no Portal Nacional.',
                default => 'Não foi possível confirmar a consulta ao Portal Nacional da NFS-e.',
            };
            // Credencial, identidade, confirmação manual ou modo de acesso divergente exigem correção.
            $temporaria = ! in_array($result['code'] ?? '', ['LOGIN_REJECTED', 'IDENTITY_MISMATCH', 'MANUAL_REQUIRED', 'ACCESS_CONFIRMED', 'INVALID_INPUT'], true);

            return $this->falha($mensagem, $onboarding && $temporaria);
        }
        $this->logs->registrar($execucao, 'info', 'Identidade da empresa confirmada.', 'AUTHENTICATION_CONFIRMED');
        if ($representante) {
            $this->logs->registrar($execucao, 'info', 'Representação da empresa confirmada.', 'ROLE_SELECTION_CONFIRMED');
        }
        if ($operation === 'validate-access') {
            return ResultadoAutomacao::sucesso('Acesso ao Portal Nacional validado.');
        }
        if (! is_string($result['extrato'] ?? null) || $result['extrato'] === ''
            || ! is_int($result['quantidade'] ?? null) || $result['quantidade'] < 0) {
            return $this->falha('O coletor não retornou um extrato válido.', $onboarding);
        }
        try {
            // Não importar linhas de outro tipo/período; um extrato apenas com
            // chaves pode ser útil, mas não comprova a cobertura da janela.
            $linhasCompletas = true;
            if ($onboarding) {
                $parsed = app(\App\Services\AutomacaoFiscal\ExtratoNfseParser::class)->parse($result['extrato']);
                foreach ($parsed['documentos'] as $doc) {
                    $data = $doc['data_emissao'];
                    if ($doc['entrada_saida'] !== 'S' || ($data && ($data < $params['periodoInicial'] || $data > $params['periodoFinal']))) {
                        return ResultadoAutomacao::falha('O extrato retornou documentos fora da consulta solicitada.');
                    }
                    if (! $data || ! $doc['chave_acesso']) {
                        $linhasCompletas = false;
                    }
                }
                if (! app(CargaInicialNfse::class)->habilitada($execucao)) {
                    return new ResultadoAutomacao('pendente', 'Consulta inicial pausada.');
                }
            }
            $arquivo = $this->artefatos->gravar($execucao, 'download', 'extratonfse.txt', $result['extrato'], 'text/plain');
            $caminho = $this->artefatos->caminhoAbsoluto($arquivo);
            if (! $caminho || ! is_readable($caminho)) {
                return ResultadoAutomacao::falha('Não foi possível ler o extrato NFS-e coletado.');
            }
            $import = app(ImportadorExtratoNfseService::class)->importarArquivo($empresa, $caminho, 'extratonfse.txt', $execucao->id, $recurso);
            $imp = $import['resumo']['importacao'] ?? [];
            $novos = (int) ($imp['novos'] ?? 0);
            $atualizados = (int) ($imp['atualizados'] ?? 0);
            $ignorados = (int) ($imp['ignorados'] ?? 0);
            $total = (int) ($import['coleta']->quantidade_documentos ?? ($novos + $atualizados + $ignorados));
            $mensagem = "Extrato NFS-e importado: {$total} documento(s) ({$novos} novos, {$atualizados} atualizados).";
            $this->logs->registrar($execucao, 'info', $mensagem, 'IMPORT_FINISHED');
            if ($onboarding && (($result['coberturaConfirmada'] ?? false) !== true || ! $linhasCompletas || $total !== $result['quantidade'])) {
                return new ResultadoAutomacao('sucesso_parcial', 'Extrato importado, mas a cobertura completa do período não foi confirmada.', $total, $novos + $atualizados, $ignorados, 1);
            }

            return new ResultadoAutomacao('sucesso', $mensagem, $total, $novos + $atualizados, $ignorados);
        } catch (\Throwable) {
            return ResultadoAutomacao::falha('Consulta concluída, mas a importação do extrato NFS-e falhou.');
        }
    }

    /**
     * Instabilidades do portal na carga inicial são repetidas pelo agendador
     * (CargaInicialNfse::repetirFalhasTemporarias); as demais aguardam correção.
     */
    private function falha(string $mensagem, bool $temporaria): ResultadoAutomacao
    {
        return $temporaria
            ? new ResultadoAutomacao('falha', $mensagem, quantidadeErros: 1, metadados: ['etapa_final' => CargaInicialNfse::FALHA_TEMPORARIA])
            : ResultadoAutomacao::falha($mensagem);
    }

    /**
     * @return array<string, mixed>
     */
    private function montarParams(AutomacaoExecucao $execucao, string $operation, ?string $recurso): array
    {
        if ($operation !== 'extract-nfse') {
            return [];
        }

        $p = (array) ($execucao->parametros ?? []);

        $tipo = match ($recurso) {
            'nfse_recebidas' => 'recebidas',
            default => 'emitidas',
        };

        $usarPeriodoExecucao = in_array($execucao->gatilho, ['agendado', CargaInicialNfse::GATILHO], true);

        $periodoInicial = $usarPeriodoExecucao
            ? optional($execucao->periodo_inicio)->format('Y-m-d')
            : ($p['periodo_inicial']
                ?? $p['periodo_inicio']
                ?? optional($execucao->periodo_inicio)->format('Y-m-d'));
        $periodoFinal = $usarPeriodoExecucao
            ? optional($execucao->periodo_fim)->format('Y-m-d')
            : ($p['periodo_final']
                ?? $p['periodo_fim']
                ?? optional($execucao->periodo_fim)->format('Y-m-d'));

        if ($execucao->gatilho === CargaInicialNfse::GATILHO) {
            if (! $periodoInicial || ! $periodoFinal || $periodoInicial > $periodoFinal
                || \Carbon\Carbon::parse($periodoInicial)->diffInDays(\Carbon\Carbon::parse($periodoFinal)) > 29) {
                throw new \RuntimeException('Janela inicial de consulta inválida.');
            }

            return ['tipo' => 'emitidas', 'periodoInicial' => $periodoInicial, 'periodoFinal' => $periodoFinal, 'busca' => ''];
        }

        // Portal Nacional: períodos superiores a 30 dias são rejeitados.
        if ($periodoInicial && $periodoFinal) {
            $inicio = \Carbon\Carbon::parse($periodoInicial)->startOfDay();
            $fim = \Carbon\Carbon::parse($periodoFinal)->startOfDay();
            if ($inicio->diffInDays($fim) > 30) {
                $periodoInicial = $fim->copy()->subDays(30)->toDateString();
            }
        }

        return [
            'tipo' => $tipo,
            'periodoInicial' => $periodoInicial,
            'periodoFinal' => $periodoFinal,
            'busca' => trim((string) ($p['busca'] ?? '')),
        ];
    }
}
