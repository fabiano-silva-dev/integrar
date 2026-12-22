<?php

namespace App\Services\EmissorVirtual;

class LimiteIaAtingido extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('Limite diário de leituras inteligentes atingido.');
    }
}
