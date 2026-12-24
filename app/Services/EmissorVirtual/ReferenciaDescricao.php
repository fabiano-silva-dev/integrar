<?php

namespace App\Services\EmissorVirtual;

use Carbon\CarbonInterface;

/**
 * Mês de referência para {mes}/{ano} na descrição da nota pedida pelo WhatsApp. Não altera a competência.
 * Pedido do dia 20 ao fim do mês: o próprio mês. Do dia 1 ao 15: o mês anterior. Do 16 ao 19: o solicitante escolhe.
 */
final class ReferenciaDescricao
{
    private const MESES = [1 => 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

    public static function nomeMes(int $mes): string
    {
        return self::MESES[$mes];
    }

    public static function usaReferencia(string $modelo): bool
    {
        return str_contains($modelo, '{mes}') || str_contains($modelo, '{ano}');
    }

    /** @return ?string mês no formato AAAA-MM; null quando é preciso perguntar */
    public static function sugerida(CarbonInterface $pedido): ?string
    {
        $dia = (int) $pedido->day;

        return match (true) {
            $dia >= 20 => $pedido->format('Y-m'),
            $dia <= 15 => $pedido->copy()->startOfMonth()->subMonth()->format('Y-m'),
            default => null,
        };
    }

    /** @return list<string> as duas opções do dia 16 ao 19: mês anterior e mês do pedido */
    public static function opcoes(CarbonInterface $pedido): array
    {
        return [$pedido->copy()->startOfMonth()->subMonth()->format('Y-m'), $pedido->format('Y-m')];
    }

    /** "dezembro/2026" */
    public static function rotulo(string $referencia): string
    {
        [$ano, $mes] = explode('-', $referencia);

        return self::MESES[(int) $mes].'/'.$ano;
    }

    /** Resposta "1", "2", "dezembro", "12/2026" ou "dezembro/2026" para uma das opções. */
    public static function escolher(string $texto, array $opcoes, ?int $escolhaNumerica): ?string
    {
        if ($escolhaNumerica !== null) {
            return $opcoes[$escolhaNumerica - 1] ?? null;
        }
        $normalizado = InterpretadorMensagem::normalizar($texto);
        $encontradas = array_values(array_filter($opcoes, function (string $opcao) use ($normalizado) {
            [$ano, $mes] = explode('-', $opcao);
            $nome = InterpretadorMensagem::normalizar(self::MESES[(int) $mes]);

            return str_contains($normalizado, $nome) || preg_match('/(?<!\d)0?'.(int) $mes.'\s*\/\s*('.$ano.'|'.substr($ano, 2).')(?!\d)/', $normalizado);
        }));

        return count($encontradas) === 1 ? $encontradas[0] : null;
    }
}
