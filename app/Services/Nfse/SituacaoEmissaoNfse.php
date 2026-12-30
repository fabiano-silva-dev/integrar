<?php

namespace App\Services\Nfse;

use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;

/**
 * Situação de uma nota interna do ponto de vista do usuário: pronta para emitir, em andamento, emitida ou
 * precisando de atenção. Usada pelas rotinas que emitem com lote interno (recorrências e planilha).
 */
final class SituacaoEmissaoNfse
{
    /** Situação detalhada → grupo exibido. */
    public const GRUPOS = [
        'pendente' => 'emitir', 'rascunho' => 'emitir', 'preparada' => 'emitir',
        'emitindo' => 'andamento', 'faturada' => 'faturado', 'faturada_fora' => 'faturado',
        'incerta' => 'atencao', 'erro' => 'atencao', 'cadastro' => 'atencao', 'duplicidade' => 'atencao',
        'pausada' => 'fora', 'descartada' => 'fora', 'cancelada' => 'fora',
    ];

    /** @return array{0: string, 1: ?string} situação detalhada e texto para o usuário */
    public static function daNota(Nota $nota, ?Lote $lote): array
    {
        $portal = $nota->portal ?? [];
        $estado = $portal['estado'] ?? '';
        $item = $lote?->emissao['itens'][$nota->id] ?? [];
        $itemStatus = $item['status'] ?? '';

        return match (true) {
            $nota->status === 'emitida' => ($portal['cancelamento']['estado'] ?? null) === 'cancelada'
                ? ['cancelada', 'NFS-e cancelada']
                : ['faturada', filled($portal['numero_nfse'] ?? null) ? 'NFS-e nº '.$portal['numero_nfse'] : 'NFS-e emitida'],
            $nota->status === 'descartada' => ['descartada', 'Nota descartada'],
            $itemStatus === 'incerta' || $estado === 'incerta' => ['incerta', 'Aguardando confirmação da emissão. Não emita novamente.'],
            $itemStatus === 'erro' => ['erro', (string) ($item['mensagem'] ?? 'Emissão não concluída. Abra a nota para corrigir.')],
            in_array($estado, ['salvando', 'emitindo'], true) || $lote?->status === 'emitindo' => ['emitindo', 'Emissão em andamento'],
            $estado === 'erro' || $nota->status === 'rejeitada' => ['erro', (string) ($portal['mensagem'] ?? 'Emissão não concluída. Abra a nota para corrigir.')],
            $nota->status === 'rascunho' && $nota->lote_id === null => ['rascunho', null],
            $nota->status === 'em_lote' && $lote?->status === 'preparado' && empty($lote->emissao['token'])
                && in_array($itemStatus, ['', 'pendente'], true) && empty($portal['tentativa_emissao'])
                && empty($portal['comando_emissao_registrado']) && empty($portal['chave']) => ['preparada', null],
            default => ['erro', 'Emissão não concluída. Abra a nota para continuar.'],
        };
    }
}
