<?php

namespace App\Services\EmissorVirtual;

class NumeroWhatsapp
{
    /** Número com DDI, somente dígitos; números brasileiros sem DDI recebem 55. */
    public static function normalizar(?string $numero): ?string
    {
        $digitos = preg_replace('/\D+/', '', (string) $numero) ?? '';
        if (strlen($digitos) === 10 || strlen($digitos) === 11) {
            $digitos = '55'.$digitos;
        }

        return strlen($digitos) >= 12 && strlen($digitos) <= 15 ? $digitos : null;
    }

    /**
     * Número vindo do provedor (JID): já está no formato internacional, então nunca recebe DDI.
     * Preencher 55 aqui faria um número estrangeiro de 10 ou 11 dígitos se passar por um brasileiro.
     */
    public static function deJid(?string $numero): ?string
    {
        $digitos = preg_replace('/\D+/', '', (string) $numero) ?? '';

        return strlen($digitos) >= 12 && strlen($digitos) <= 15 ? $digitos : null;
    }

    /**
     * O WhatsApp pode identificar celulares brasileiros com ou sem o nono dígito.
     *
     * @return list<string>
     */
    public static function variantes(?string $numero): array
    {
        $numero = self::normalizar($numero);
        if ($numero === null) {
            return [];
        }
        $variantes = [$numero];
        if (str_starts_with($numero, '55')) {
            $local = substr($numero, 4);
            if (strlen($numero) === 13 && $local[0] === '9') {
                $variantes[] = substr($numero, 0, 4).substr($local, 1);
            } elseif (strlen($numero) === 12 && in_array($local[0], ['6', '7', '8', '9'], true)) {
                $variantes[] = substr($numero, 0, 4).'9'.$local;
            }
        }

        return $variantes;
    }

    /** Mesma chave para as variantes com e sem o nono dígito: agrupa o mesmo celular. */
    public static function chave(?string $numero): string
    {
        $variantes = self::variantes($numero);
        sort($variantes);

        return $variantes[0] ?? (string) $numero;
    }

    public static function mascarar(?string $numero): string
    {
        $numero = (string) $numero;

        return strlen($numero) > 4 ? str_repeat('•', strlen($numero) - 4).substr($numero, -4) : $numero;
    }

    public static function formatar(?string $numero): string
    {
        $n = (string) $numero;
        if (str_starts_with($n, '55') && in_array(strlen($n), [12, 13], true)) {
            $local = substr($n, 4);

            return '('.substr($n, 2, 2).') '.substr($local, 0, -4).'-'.substr($local, -4);
        }

        return $n;
    }
}
