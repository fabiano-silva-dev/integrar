<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Mensagem;
use App\Models\EmissorVirtual\Solicitacao;

/**
 * Retenção (D-09): metadados de mídia por 7 dias, texto das conversas por 90 dias.
 * Resumo e eventos de solicitações com nota são mantidos para auditoria.
 * Rotina global do agendador: percorre todos os escritórios sem depender de sessão.
 */
class LimpezaEmissorVirtual
{
    /** @return array<string, int> */
    public function executar(): array
    {
        $agora = now();
        $midia = $agora->copy()->subDays((int) config('emissor_virtual.retencao_midia_dias', 7));
        $texto = $agora->copy()->subDays((int) config('emissor_virtual.retencao_texto_dias', 90));

        return [
            'expiradas' => Solicitacao::withoutGlobalScopes()->whereIn('estado', Solicitacao::ATIVOS)
                ->where('expira_em', '<', $agora)->update(['estado' => 'expirada', 'updated_at' => $agora]),
            'simulacoes' => Solicitacao::withoutGlobalScopes()->where('simulacao', true)
                ->where('created_at', '<', $agora->copy()->subDay())->delete(),
            'midias' => Mensagem::withoutGlobalScopes()->whereNotNull('midia')->where('created_at', '<', $midia)
                ->update(['midia' => null, 'updated_at' => $agora]),
            'textos' => Mensagem::withoutGlobalScopes()->whereNotNull('texto')->where('created_at', '<', $texto)
                ->update(['texto' => null, 'updated_at' => $agora]),
            'solicitacoes' => Solicitacao::withoutGlobalScopes()->whereNull('nota_id')->where('created_at', '<', $texto)
                ->whereNotIn('estado', Solicitacao::ATIVOS)->where(fn ($q) => $q->whereNotNull('dados')->orWhereNotNull('resumo'))
                ->update(['dados' => null, 'resumo' => null, 'updated_at' => $agora]),
        ];
    }
}
