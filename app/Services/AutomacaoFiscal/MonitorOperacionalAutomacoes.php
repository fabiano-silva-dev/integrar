<?php

namespace App\Services\AutomacaoFiscal;

use App\Services\MonitorFila;
use Illuminate\Support\Facades\Cache;

class MonitorOperacionalAutomacoes
{
    private const AGENDADOR = 'automacoes:monitor:ultimo_despacho_agendado';

    public static function sinalizarAgendador(): void
    {
        try {
            Cache::put(self::AGENDADOR, now()->timestamp, 86400);
        } catch (\Throwable) {
            // Monitoramento auxiliar não deve interromper o agendamento.
        }
    }

    public function consultar(): array
    {
        $resultado = ['worker' => 'sem_sinal', 'agendador' => 'sem_sinal',
            'retry_inadequado' => (int) config('queue.connections.database.retry_after', 960) <= 900];
        try {
            $workers = array_filter(MonitorFila::consultar(), fn ($w) => ($w['conexao'] ?? '') === 'database'
                && in_array('automacoes', array_map('trim', explode(',', $w['filas'] ?? '')), true));
            if ($workers) {
                $resultado['worker'] = collect($workers)->contains(fn ($w) => ! ($w['ocupado'] ?? false)) ? 'disponivel' : 'ocupado';
            }
            $ultimo = Cache::get(self::AGENDADOR);
            if (is_numeric($ultimo)) {
                $resultado['agendador'] = (int) $ultimo >= now()->subMinutes(12)->timestamp ? 'recente' : 'atrasado';
            }
        } catch (\Throwable) {
            $resultado['worker'] = $resultado['agendador'] = 'indisponivel';
        }

        return $resultado;
    }
}
