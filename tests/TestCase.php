<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    public function createApplication(): Application
    {
        $app = require Application::inferBasePath().'/bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        if ($this->usesMysqlDatabase()) {
            $app['config']->set('database.default', 'mysql');
            $app['config']->set('database.connections.mysql.host', env('DB_HOST', '127.0.0.1'));
            $app['config']->set('database.connections.mysql.port', env('DB_PORT', '3306'));
            $app['config']->set('database.connections.mysql.database', $this->resolveMysqlDatabaseName());
            $app['config']->set('database.connections.mysql.username', env('DB_USERNAME', 'root'));
            $app['config']->set('database.connections.mysql.password', env('DB_PASSWORD', ''));
            $app['config']->set('queue.connections.database.connection', 'mysql');
            $app['config']->set('queue.batching.database', 'mysql');
            $app['config']->set('queue.failed.database', 'mysql');
        }

        return $app;
    }

    protected function normalizarObjetoJson(array $dados): array
    {
        // O banco pode reorganizar chaves de objetos JSON. Preservar tipos
        // escalares e a ordem das listas; ordenar somente chaves associativas.
        if (! array_is_list($dados)) {
            ksort($dados);
        }
        foreach ($dados as $chave => $valor) {
            if (is_array($valor)) {
                $dados[$chave] = $this->normalizarObjetoJson($valor);
            }
        }

        return $dados;
    }

    protected function usesMysqlDatabase(): bool
    {
        return str_contains(static::class, 'Tenant');
    }

    protected function resolveMysqlDatabaseName(): string
    {
        $fromCi = env('MYSQL_DATABASE');
        if (is_string($fromCi) && $fromCi !== '' && $fromCi !== ':memory:') {
            if (! str_ends_with($fromCi, '_test') && ! str_ends_with($fromCi, '_testing')) {
                throw new \RuntimeException('Os testes exigem banco exclusivo com sufixo _test ou _testing.');
            }

            return $fromCi;
        }

        return 'integrar_test';
    }
}
