<?php

namespace App\Services\Nfse;

use App\Models\Nfse\Nota;
use App\Models\Nfse\Recorrencia;
use Illuminate\Support\Facades\Validator;

class InicioNfse
{
    public function dados(int $empresaId, string $mes): array
    {
        $empresa = app(PreparacaoNfse::class)->empresa($empresaId);
        Validator::make(['mes' => $mes], ['mes' => 'required|date_format:Y-m'])->validate();
        $inicio = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $mes);
        $notas = Nota::daEmpresa($empresa)->whereBetween('competencia', [$inicio->toDateString(), $inicio->endOfMonth()->toDateString()])->get(['status', 'portal']);
        $indicadores = [
            'Emitidas no portal' => $notas->filter(fn ($n) => ($n->portal['estado'] ?? '') === 'emitida')->count(),
            'Rascunhos' => $notas->where('status', 'rascunho')->count(),
            'Em lote' => $notas->where('status', 'em_lote')->count(),
            'Erros e resultados incertos' => $notas->filter(fn ($n) => in_array($n->portal['estado'] ?? '', ['erro', 'rejeitada', 'incerta'], true))->count(),
            'Recorrências vigentes' => Recorrencia::daEmpresa($empresa)->where('inicio', '<=', $inicio->toDateString())->where(fn ($q) => $q->whereNull('fim')->orWhere('fim', '>=', $inicio->toDateString()))->count(),
        ];
        $etapas = app(ChecklistPreparacaoNfse::class)->etapas($empresa->id, $inicio->toDateString());

        return compact('indicadores', 'etapas');
    }
}
