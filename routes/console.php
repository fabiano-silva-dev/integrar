<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('automacoes:despachar')->everyFiveMinutes()
    ->onSuccess(fn () => \App\Services\AutomacaoFiscal\MonitorOperacionalAutomacoes::sinalizarAgendador());
Schedule::command('automacao-fiscal:limpar-temporarios')->dailyAt('03:15');
Schedule::call(function () {
    \App\Models\Nfse\Exportacao::withoutGlobalScope('operadora')->where('expira_em', '<', now())
        ->chunkById(100, function ($exportacoes) {
            foreach ($exportacoes as $e) {
                if ($e->batch_id) \Illuminate\Support\Facades\Bus::findBatch($e->batch_id)?->cancel();
                \Illuminate\Support\Facades\Storage::deleteDirectory($e->diretorio());
                $e->delete();
            }
        });
})->name('nfse-limpar-exportacoes')->dailyAt('03:30')->withoutOverlapping();
Schedule::call(fn () => app(\App\Services\EmissorVirtual\LimpezaEmissorVirtual::class)->executar())
    ->name('emissor-virtual-limpeza')->dailyAt('03:45')->withoutOverlapping();
