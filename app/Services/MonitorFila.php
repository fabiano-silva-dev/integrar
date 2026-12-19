<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class MonitorFila
{
    public static function sinalizar(string $conexao, string $filas, bool $ocupado = false, int $timeout = 30): void
    {
        try {
            $id = hash('sha256', gethostname().'|'.getmypid().'|'.$conexao);
            Cache::lock('fila:monitor:lock', 3)->get(function () use ($id, $conexao, $filas, $ocupado, $timeout) {
                $agora = time();
                $workers = array_filter(Cache::get('fila:monitor', []), fn ($w) => ($w['expira'] ?? 0) > $agora);
                // Eventos de job informam apenas a fila atual; preservar as filas
                // assinadas que o evento de looping informou para este processo.
                $anteriores = explode(',', (string) ($workers[$id]['filas'] ?? ''));
                if (! str_contains($filas, ',') && in_array($filas, $anteriores, true)) {
                    $filas = implode(',', $anteriores);
                }
                $workers[$id] = ['conexao'=>$conexao, 'filas'=>$filas, 'ocupado'=>$ocupado, 'sinal'=>$agora,
                    'expira'=>$agora + ($ocupado ? max(60, min(3600, $timeout) + 60) : 30)];
                Cache::put('fila:monitor', $workers, 3700);
            });
        } catch (\Throwable) {
            // Monitoramento auxiliar não pode interromper um trabalho da fila.
        }
    }

    public static function consultar(): array
    {
        return array_values(array_filter(Cache::get('fila:monitor', []), fn ($w) => ($w['expira'] ?? 0) > time()));
    }
}
