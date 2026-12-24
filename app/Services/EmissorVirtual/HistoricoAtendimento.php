<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Atendimento;

/**
 * Histórico curto do atendimento aberto, enviado à IA junto com a mensagem atual (etapa 6b).
 * Só o atendimento atual, até 8 trocas; o que o solicitante escreveu com CPF/CNPJ mascarados
 * (já lidos por regra na mensagem em que chegaram) e a resposta do sistema só como rótulo da etapa.
 */
class HistoricoAtendimento
{
    public const LIMITE = 8;

    public const TAMANHO = 300;

    /** Acrescenta uma troca ao atendimento (sem salvar) e mantém só as últimas. */
    public static function registrar(Atendimento $atendimento, string $recebido, string $resposta): void
    {
        $historico = (array) ($atendimento->historico ?? []);
        $historico[] = ['solicitante' => self::textoSolicitante($recebido), 'atendimento' => $resposta];
        $atendimento->historico = array_slice($historico, -self::LIMITE);
    }

    /** Texto da mensagem como entra no histórico: documentos mascarados, espaços simples e até 300 caracteres. */
    public static function textoSolicitante(string $texto): string
    {
        $texto = trim((string) preg_replace('/\s+/u', ' ', self::mascarar($texto)));

        return mb_strlen($texto) > self::TAMANHO ? rtrim(mb_substr($texto, 0, self::TAMANHO - 1)).'…' : $texto;
    }

    /** CNPJ antes do CPF, para os 11 primeiros dígitos de um CNPJ não virarem um CPF. */
    public static function mascarar(string $texto): string
    {
        $texto = (string) preg_replace('/(?<!\d)\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}(?!\d)/', '[CNPJ informado]', $texto);

        return (string) preg_replace('/(?<!\d)\d{3}\.?\d{3}\.?\d{3}-?\d{2}(?!\d)/', '[CPF informado]', $texto);
    }

    /** Histórico pronto para a IA, das trocas mais antigas para as mais recentes; vazio no início do atendimento. */
    public static function paraIa(?Atendimento $atendimento): string
    {
        $linhas = [];
        foreach ((array) ($atendimento?->historico ?? []) as $troca) {
            $linhas[] = 'Solicitante: '.$troca['solicitante'];
            $linhas[] = 'Atendimento: '.$troca['atendimento'];
        }

        return implode("\n", $linhas);
    }
}
