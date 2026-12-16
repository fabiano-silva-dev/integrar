<?php

namespace App\Services\AutomacaoFiscal\Sefaz;

use RuntimeException;

class NfseConsultaXmlException extends RuntimeException
{
    public function __construct(
        public readonly string $codigoTecnico,
        string $mensagem,
        public readonly bool $transitorio = false,
        public readonly ?int $http = null,
        public readonly ?int $curl = null,
    ) {
        parent::__construct($mensagem);
    }
}
