<?php

namespace App\Services\Nfse;

use Illuminate\Support\Str;

class ComboboxNfse
{
    public static function filtrar(iterable $itens, string $busca, callable $valor, callable $titulo, ?callable $detalhe = null, int $limite = 30): array
    {
        $termo = Str::ascii(mb_strtolower(trim($busca)));
        // Documento digitado com máscara, inteiro ou em parte, compara somente pelos dígitos.
        $digitos = preg_match('/^[\d.\/\-\s]+$/D', $termo) ? (string) preg_replace('/\D/', '', $termo) : '';
        $saida = [];
        foreach ($itens as $item) {
            $tituloItem = (string) $titulo($item);
            $detalheItem = $detalhe ? (string) $detalhe($item) : '';
            $codigo = (string) $valor($item);
            $alvo = Str::ascii(mb_strtolower($tituloItem.' '.$detalheItem.' '.$codigo));
            $documentoConfere = $digitos !== '' && str_contains((string) preg_replace('/\D/', '', $detalheItem), $digitos);
            if ($termo !== '' && ! str_contains($alvo, $termo) && ! $documentoConfere) {
                continue;
            }
            $saida[] = ['valor' => $codigo, 'titulo' => $tituloItem, 'detalhe' => $detalheItem];
            if (count($saida) >= $limite) {
                break;
            }
        }

        return $saida;
    }
}
