<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\Services\EmissorVirtual\TransporteWhatsapp::class, \App\Services\EmissorVirtual\TransporteEvolution::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Livewire\Livewire::addPersistentMiddleware([\App\Http\Middleware\ExigirAcessoIntegralEmpresas::class]);

        // Emissor Virtual: a Evolution envia tudo de um único IP, então o limite autenticado é por número de atendimento;
        // chamadas sem token válido têm um limite baixo por IP e não consomem o limite dos escritórios.
        \Illuminate\Support\Facades\RateLimiter::for('emissor-virtual-webhook', function (\Illuminate\Http\Request $request) {
            $instancia = \App\Http\Controllers\Webhooks\WebhookEmissorVirtualController::instancia($request);
            $valido = app(\App\Services\Plataforma\CredenciaisPlataforma::class)
                ->tokenWebhookValido($instancia, $request->header('x-emissor-virtual-token'));

            return $valido
                ? \Illuminate\Cache\RateLimiting\Limit::perMinute(600)->by('ev-instancia:'.sha1((string) $instancia))
                : \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by('ev-invalido:'.$request->ip());
        });

        if ($this->app->runningInConsole()) {
            \Illuminate\Support\Facades\Queue::looping(fn ($e) => \App\Services\MonitorFila::sinalizar($e->connectionName, (string) $e->queue));
            \Illuminate\Support\Facades\Queue::before(fn ($e) => \App\Services\MonitorFila::sinalizar($e->connectionName, $e->job->getQueue(), true, (int) ($e->job->timeout() ?? 900)));
            \Illuminate\Support\Facades\Queue::after(fn ($e) => \App\Services\MonitorFila::sinalizar($e->connectionName, $e->job->getQueue()));
            \Illuminate\Support\Facades\Queue::exceptionOccurred(fn ($e) => \App\Services\MonitorFila::sinalizar($e->connectionName, $e->job->getQueue()));
        }
        // Detecta se está atrás de um proxy HTTPS
        if (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') {
            \URL::forceScheme('https');
        }
        
        // Ou force sempre HTTPS se você sabe que sempre será HTTPS
        // \URL::forceScheme('https');
    }
}
