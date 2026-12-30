<?php

namespace App\Services\Nfse;

final class DescricaoNfse
{
    public static function temConteudo(string $modelo): bool
    {
        return (bool) preg_match('/\p{L}/u', str_replace(['{mes}', '{ano}'], '', $modelo));
    }

    public static function validarModelo(string $atributo, mixed $valor, \Closure $falhar): void
    {
        if (is_string($valor) && ! self::temConteudo($valor)) {
            $falhar('Descreva o serviço por escrito. Apenas símbolos, números ou datas não identificam o serviço.');
        }
    }

    public static function renderizar(string $modelo, ?string $competencia): string
    {
        if (! $competencia || ! preg_match('/^([1-9]\d{3})-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/D', $competencia, $partes)
            || ! checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1])) {
            return $modelo;
        }

        return strtr($modelo, ['{mes}' => $partes[2], '{ano}' => $partes[1]]);
    }

    public static function incluirReferencia(string $modelo): string
    {
        $faltantes = array_filter(['{mes}', '{ano}'], fn ($campo) => ! str_contains($modelo, $campo));

        return $faltantes ? trim($modelo.' '.implode('/', $faltantes)) : $modelo;
    }
}
