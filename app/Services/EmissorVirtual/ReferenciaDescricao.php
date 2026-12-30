<?php

namespace App\Services\EmissorVirtual;

use Carbon\CarbonInterface;

/**
 * Mês de referência para {mes}/{ano} na descrição da nota pedida pelo WhatsApp. Não altera a competência.
 * Sem referência explícita, do dia 20 ao fim do mês: o próprio mês. Do dia 1 ao 15: o mês anterior. Do 16 ao 19: o solicitante escolhe.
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

    /** @return list<string> Mês anterior e mês do pedido, inclusive na virada de ano. */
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

    public static function semReferencias(string $texto): string
    {
        return preg_replace(self::padrao(), ' ', $texto) ?? $texto;
    }

    private static function padrao(): string
    {
        $nomes = implode('|', self::MESES);

        return '/(?<![\w\/@])(?:('.$nomes.'|marco)\b(?![\w.]*@)(?:\s*(?:\/\s*|de\s+)(\d{4}|\d{2})\b|\s+((?:19|20)\d{2})\b(?![.,]\d))?|(0?[1-9]|1[0-2])\/(\d{4})\b)/iu';
    }

    /** Meses expressos no pedido. Uma referência fora das opções exige escolha, sem substituir o ano. */
    public static function mencoes(string $texto): array
    {
        // Evita interpretar o nome do tomador ou um logradouro como mês do serviço.
        $texto = preg_replace('/\b(?:para|pra|pro|cliente)\s+(?:o\s+)?marco\b|\b(?:rua|avenida|av\.)\s+\d{1,2}\s+de\s+\p{L}+/iu', ' ', $texto) ?? $texto;
        $texto = mb_strtolower($texto);
        preg_match_all(self::padrao(), $texto, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        $referencias = [];
        foreach ($matches as $m) {
            $mes = $m[4] ?? array_search($m[1] === 'marco' ? 'março' : $m[1], self::MESES, true);
            $ano = $m[5] ?? $m[3] ?? $m[2] ?? '';
            $referencias[] = ($ano === '' ? '' : (strlen($ano) === 2 ? '20' : '').$ano).sprintf('-%02d', $mes);
        }

        return array_values(array_unique($referencias));
    }

    /** Só aceita um mês inequívoco dentre os oferecidos. */
    public static function escolher(string $texto, array $opcoes, ?int $escolhaNumerica): ?string
    {
        if ($escolhaNumerica !== null) {
            return $opcoes[$escolhaNumerica - 1] ?? null;
        }
        $meses = self::mencoes($texto);
        if (count($meses) === 1) {
            foreach ($opcoes as $opcao) {
                if (str_ends_with($opcao, $meses[0])) {
                    return $opcao;
                }
            }
        }

        return null;
    }
}
