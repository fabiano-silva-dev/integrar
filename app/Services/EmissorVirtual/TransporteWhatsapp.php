<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Canal;

interface TransporteWhatsapp
{
    /** Cria a instância (se preciso), aponta o webhook do Emissor Virtual e devolve o QR em base64. */
    public function conectar(Canal $canal): ?string;

    /** Aponta (de novo) o webhook da instância para o Emissor Virtual com o segredo atual da plataforma. */
    public function configurarWebhook(Canal $canal): void;

    /** @return array{estado: ?string, numero: ?string} */
    public function estado(Canal $canal): array;

    public function desconectar(Canal $canal): void;

    /** Devolve o identificador da mensagem no provedor, quando informado. */
    public function enviarTexto(Canal $canal, string $numero, string $texto): ?string;

    public function enviarDocumento(Canal $canal, string $numero, string $base64, string $nomeArquivo, string $legenda): ?string;

    /** @return array{base64: string, mime: string, nome_arquivo: ?string}|null */
    public function baixarMidia(Canal $canal, array $dados): ?array;
}
