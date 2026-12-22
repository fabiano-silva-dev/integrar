<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Mensagem;

final class ContextoConversa
{
    public function __construct(
        public readonly int $operadoraId,
        public readonly string $numero,
        public readonly ?Canal $canal,
        public readonly ?Mensagem $mensagem,
        public readonly bool $simulacao,
        public readonly ?string $textoSimulado = null,
    ) {}
}
