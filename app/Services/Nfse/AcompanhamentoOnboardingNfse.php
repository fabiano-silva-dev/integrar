<?php

namespace App\Services\Nfse;

use App\Models\AutomacaoExecucao;
use App\Models\CertificadoDigital;
use App\Models\Empresa;
use App\Models\Nfse\AcessoEmissao;
use App\Services\AutomacaoFiscal\MonitorOperacionalAutomacoes;
use App\Services\AutomacaoFiscal\RecuperacaoFilaAutomacoes;
use App\Services\OperadoraContext;

class AcompanhamentoOnboardingNfse
{
    public function consultar(Empresa $empresa): array
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir()
            && OperadoraContext::requireId() === (int) $empresa->empresa_operadora_id, 403);

        $acesso = AcessoEmissao::daEmpresa($empresa)->first(['id', 'modo', 'certificado_digital_id', 'procuracao_ate', 'status_validacao']);
        $automacao = app(OnboardingAutomacaoNfse::class)->situacao($empresa);
        $janelas = AutomacaoExecucao::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('empresa_id', $empresa->id)->where('gatilho', CargaInicialNfse::GATILHO)
            ->orderByDesc('periodo_fim')->get(['gatilho', 'status', 'etapa_atual', 'tentativa', 'periodo_inicio', 'periodo_fim', 'iniciada_em', 'finalizada_em', 'created_at', 'updated_at']);
        $total = $janelas->count();
        $prontas = $janelas->where('status', 'sucesso')->count();
        $erros = $janelas->whereIn('status', ['falha', 'sucesso_parcial'])->count();
        $executando = $janelas->where('status', 'executando')->isNotEmpty();
        $naFila = $janelas->where('status', 'na_fila')->isNotEmpty();
        $inicio = $janelas->last()?->periodo_inicio;
        $fim = $janelas->first()?->periodo_fim;
        $atualizacao = $janelas->max('updated_at');
        $novaTentativa = $janelas->map(fn ($j) => CargaInicialNfse::proximaTentativa($j))->filter()->min();
        $concluida = $total > 0 && $prontas === $total;
        $documentos = $concluida ? app(AcervoHistoricoNfse::class)->resumo($empresa) : null;
        $preparando = $concluida && $documentos['pendentes'] > 0;
        $incompleto = $concluida && $documentos['xml'] < $documentos['total'];
        $simulacao = (bool) config('automacao_fiscal.fake_mode', true);
        $certificado = $acesso?->certificado_digital_id
            ? CertificadoDigital::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
                ->whereKey($acesso->certificado_digital_id)->where(fn ($q) => $q->whereNull('empresa_id')->orWhere('empresa_id', $empresa->id))
                ->first(['ativo', 'valido_ate'])
            : null;
        $procuracaoExpirada = $acesso?->procuracao_ate && $acesso->procuracao_ate->toDateString() < now()->toDateString();
        $certificadoInvalido = $acesso && str_starts_with($acesso->modo, 'certificado_')
            && (! $certificado?->ativo || ($certificado->valido_ate && $certificado->valido_ate->isPast()));

        $estado = match (true) {
            ! $acesso => 'sem_acesso',
            ($preparando || $incompleto) && $simulacao => 'simulacao',
            ($preparando || $incompleto) && $procuracaoExpirada => 'procuracao_expirada',
            ($preparando || $incompleto) && $certificadoInvalido => 'certificado_indisponivel',
            ($preparando || $incompleto) && $automacao !== 'configurada' => $automacao,
            $preparando => 'preparando_documentos',
            $incompleto => 'documentos_incompletos',
            $concluida => 'consulta_concluida',
            $simulacao => 'simulacao',
            $procuracaoExpirada => 'procuracao_expirada',
            $certificadoInvalido => 'certificado_indisponivel',
            $executando => 'executando',
            $naFila => 'na_fila',
            $automacao !== 'configurada' => $automacao,
            $erros > 0 => $janelas->where('status', 'sucesso_parcial')->isNotEmpty() || $prontas > 0 ? 'parcial' : 'falha',
            $total > 0 => 'registrada',
            default => 'configurada',
        };

        $titulo = match ($estado) {
            'sem_acesso' => 'Acesso ainda não configurado',
            'preparando_documentos' => $documentos['executando'] ? 'Consultando XMLs das notas' : ($documentos['na_fila'] ? 'XMLs encaminhados para processamento' : 'XMLs aguardando processamento'),
            'documentos_incompletos' => 'Histórico consultado, XMLs ainda pendentes',
            'consulta_concluida' => 'Consulta histórica concluída',
            'simulacao' => 'Modo de simulação ativo',
            'procuracao_expirada' => 'Procuração expirada',
            'certificado_indisponivel' => 'Certificado indisponível ou vencido',
            'executando' => 'Busca automática de NFS-e em execução',
            'na_fila' => 'Consulta encaminhada para a fila',
            'pausada' => 'Automação pausada ou sem agenda ativa',
            'indisponivel' => 'Automação fiscal indisponível',
            'parcial' => 'Consulta histórica incompleta',
            'falha' => 'Consulta histórica com falha',
            'registrada' => 'Consulta registrada, aguardando despacho',
            'pendente' => 'Integração pendente',
            default => 'Automação configurada',
        };

        $mensagem = match ($estado) {
            'sem_acesso' => 'Configure o acesso para preparar a empresa.',
            'preparando_documentos' => 'Histórico concluído. A recuperação dos XMLs deve continuar automaticamente em segundo plano.',
            'documentos_incompletos' => 'Todos os períodos foram consultados, mas nem todos os XMLs foram recuperados. Confira as notas pendentes e as novas tentativas abaixo.',
            'consulta_concluida' => 'Todos os períodos foram consultados e os XMLs conferidos. Confira as sugestões de cadastro.',
            'simulacao' => 'Novas consultas históricas reais não são despachadas enquanto a simulação estiver ativa.',
            'procuracao_expirada', 'certificado_indisponivel' => 'Revise a configuração do acesso antes de retomar as consultas.',
            'executando' => 'Recuperando o histórico de NFS-e. Você pode continuar utilizando o sistema normalmente.',
            'na_fila', 'registrada' => 'A solicitação está registrada. Você pode continuar utilizando o sistema normalmente.',
            'parcial', 'falha' => $novaTentativa
                ? 'O Portal Nacional ficou instável em um período. Uma nova tentativa automática está prevista para '.$novaTentativa->format('d/m/Y H:i').'.'
                : 'Confira os períodos e revise o acesso antes de tentar novamente.',
            'pausada', 'indisponivel', 'pendente' => 'Confira a configuração da automação fiscal.',
            default => 'A automação está configurada, mas ainda não há consulta histórica registrada.',
        };

        $avisos = [];
        $operacao = $acesso && ! $simulacao ? app(MonitorOperacionalAutomacoes::class)->consultar() : null;
        if ($simulacao && $estado !== 'simulacao') {
            $avisos[] = 'Modo de simulação ativo: novas consultas históricas reais não são despachadas.';
        }
        if ($operacao && (in_array($estado, ['registrada', 'na_fila', 'executando', 'preparando_documentos'], true)
            || ($estado === 'documentos_incompletos' && $documentos['novas_tentativas'] > 0))) {
            if (! in_array($operacao['worker'], ['disponivel', 'ocupado'], true)) {
                $avisos[] = 'Não conseguimos confirmar que o processador automático está disponível. Se não houver progresso, solicite a verificação pelo suporte.';
            }
            if ($operacao['agendador'] !== 'recente') {
                $avisos[] = 'Não há confirmação de verificação automática nos últimos 12 minutos. Novos despachos podem ficar em espera. Se o processamento não avançar, solicite revisão do agendador ao suporte.';
            }
            if ($operacao['retry_inadequado']) {
                $avisos[] = 'A configuração da fila requer revisão técnica para evitar interrupções.';
            }
            if (! $concluida && $atualizacao && $atualizacao->lt(now()->subMinutes(20))) {
                $avisos[] = 'Nenhuma atualização dos períodos nos últimos 20 minutos. Verifique a fila e o agendador; isso não confirma uma interrupção.';
            }
        }
        if ($acesso && $acesso->status_validacao !== 'portal_confirmado') {
            $avisos[] = 'A configuração de acesso ainda não possui confirmação de teste do Emissor Web.';
        }

        $motivoDocumentos = null;
        $bloqueios = null;
        if ($preparando && $documentos['aguardando'] && !$documentos['na_fila'] && !$documentos['executando']) {
            $enriquecimento = app(EnriquecimentoAcervoNfse::class);
            $op = (int) $empresa->empresa_operadora_id;
            if ($enriquecimento->consultaAtiva($op) || $enriquecimento->ocupado($op)) {
                $bloqueios = app(RecuperacaoFilaAutomacoes::class)->bloqueios($op);
            }
            $motivoDocumentos = match (true) {
                $simulacao => 'Modo de simulação ativo.',
                $procuracaoExpirada || $certificadoInvalido => 'Corrija o acesso fiscal antes de continuar.',
                $automacao !== 'configurada' => 'Ative a integração e a agenda da empresa.',
                $documentos['bloqueio_acesso'] > 0 => 'Há uma pendência de acesso ao Portal Nacional. Revise o acesso e tente novamente.',
                $enriquecimento->consultaAtiva($op) || $enriquecimento->ocupado($op) => 'Há uma consulta do escritório marcada como ativa. Use Continuar processamento para verificar bloqueios antigos. Consulte o diagnóstico para identificar a consulta.',
                default => 'As notas estão registradas, mas ainda aguardam envio à fila. Use Continuar processamento se a recuperação não iniciar.',
            };
        }

        return [
            'motivo_documentos' => $motivoDocumentos, 'bloqueios' => $bloqueios,
            'estado' => $estado, 'titulo' => $titulo, 'mensagem' => $mensagem,
            'operacao' => $operacao, 'avisos' => $avisos, 'acesso_configurado' => $acesso !== null, 'automacao' => $automacao,
            'total' => $total, 'prontas' => $prontas, 'erros' => $erros,
            'inicio' => $inicio?->format('d/m/Y'), 'fim' => $fim?->format('d/m/Y'),
            'registrada_em' => $janelas->min('created_at')?->format('d/m/Y H:i'),
            'iniciada_em' => $janelas->whereNotNull('iniciada_em')->min('iniciada_em')?->format('d/m/Y H:i'),
            'atualizada_em' => $atualizacao?->format('d/m/Y H:i'),
            'consulta_concluida_em' => $concluida ? $janelas->max('finalizada_em')?->format('d/m/Y H:i') : null,
            'acompanhar' => $acesso !== null || $total > 0,
            'nova_tentativa_em' => $novaTentativa?->format('d/m/Y H:i'),
            'em_curso' => in_array($estado, ['registrada', 'na_fila', 'executando', 'preparando_documentos'], true)
                || ($estado === 'documentos_incompletos' && $documentos['novas_tentativas'] > 0 && ! $simulacao && $automacao === 'configurada'),
        ];
    }
}
