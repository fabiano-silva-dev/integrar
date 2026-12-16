<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Atividade;

class HistoricoNfse
{
    public function registrar(Empresa $empresa, string $acao, string $entidade, int $id, array $dados = [], ?int $usuarioId = null): void
    {
        $registro = new Atividade(['usuario_id' => auth()->id() ?? $usuarioId, 'acao' => $acao,
            'entidade' => $entidade, 'registro_id' => $id, 'dados' => $dados]);
        $registro->empresa_id = $empresa->id;
        $registro->empresa_operadora_id = $empresa->empresa_operadora_id;
        $registro->save();
    }
}
