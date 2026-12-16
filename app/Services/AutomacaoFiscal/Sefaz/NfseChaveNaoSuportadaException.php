<?php

namespace App\Services\AutomacaoFiscal\Sefaz;

use RuntimeException;

class NfseChaveNaoSuportadaException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('A API da Sefin recusou a chave alfanumérica desta nota (E2406). Importe o XML original autorizado para liberar os downloads de XML e PDF. Não é necessário emitir a nota novamente.');
    }
}
