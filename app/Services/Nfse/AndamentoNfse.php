<?php

namespace App\Services\Nfse;

use App\Services\OperadoraContext;
use Illuminate\Support\Facades\Cache;

class AndamentoNfse
{
    private static function chave(int $empresa, string $token): string
    {
        return 'nfse:andamento:'.OperadoraContext::id().':'.$empresa.':'.auth()->id().':'.$token;
    }

    public static function informar(int $empresa, string $token, string $etapa, ?int $concluidos = null, ?int $total = null): void
    {
        try {
            Cache::put(self::chave($empresa, $token), compact('etapa', 'concluidos', 'total'), now()->addMinutes(10));
        } catch (\Throwable) {
            // A indisponibilidade do acompanhamento não pode impedir a operação fiscal.
        }
    }

    public static function consultar(int $empresa, string $token): array
    {
        abort_unless((int) session('empresa_selecionada_id', $empresa) === $empresa, 403);
        app(PreparacaoNfse::class)->empresaEmissora($empresa);
        try {
            return Cache::get(self::chave($empresa, $token), []);
        } catch (\Throwable) {
            return [];
        }
    }

    public static function limpar(int $empresa, string $token): void
    {
        try {
            Cache::forget(self::chave($empresa, $token));
        } catch (\Throwable) {
        }
    }

    public const ETAPAS_NOTA = [
        'conferir_nota' => 'Conferindo as informações da nota',
        'acessar_portal' => 'Acessando o Portal Nacional',
        'pessoas' => 'Preenchendo os dados do prestador e do cliente',
        'servico' => 'Preenchendo os dados do serviço',
        'tributacao' => 'Preenchendo os valores e tributos',
        'resumo' => 'Conferindo o resumo da nota',
        'enviar' => 'Enviando a nota e aguardando confirmação',
        'confirmar' => 'Conferindo a confirmação da emissão',
    ];
}
