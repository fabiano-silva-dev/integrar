<?php

namespace App\Services\EmissorVirtual;

/** Identificação explícita do escritório e da empresa em rotinas sem sessão web. */
final class Escopo
{
    public function __construct(
        public readonly int $operadoraId,
        public readonly ?int $empresaId = null,
        public readonly ?int $solicitacaoId = null,
        public readonly ?int $mensagemId = null,
    ) {}
}
