<?php

namespace App\Services\Nfse;

use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

class SessaoPortalNfse
{
    private ?Process $processo = null;

    private ?InputStream $entrada = null;

    private string $buffer = '';

    private bool $encerrada = false;

    private bool $reutilizavel = true;

    private int $duracaoMaxima = 300;

    public function __construct(int $duracaoMaxima = 300)
    {
        $this->duracaoMaxima = max(300, min(880, $duracaoMaxima));
    }

    public function podeReutilizar(): bool
    {
        return ! $this->encerrada && $this->reutilizavel
            && ($this->processo === null || $this->processo->isRunning());
    }

    protected function criarProcesso(InputStream $entrada): Process
    {
        $runner = base_path('scripts/automacao-fiscal/runner');

        return new Process(['node', $runner.'/dist/nfse-note-session-cli.js'], $runner, [
            'PLAYWRIGHT_BROWSERS_PATH' => config('automacao_fiscal.playwright_browsers_path', '/var/cache/integrar-playwright'),
            'DEBUG' => false, 'PWDEBUG' => false, 'NODE_OPTIONS' => false,
            'NFSE_SESSION_TIMEOUT_MS' => (string) (($this->duracaoMaxima - 15) * 1000),
        ], $entrada, $this->duracaoMaxima);
    }

    public function executar(#[\SensitiveParameter] array $dados, callable $evento): array
    {
        $resultado = ['ok' => false, 'code' => 'UNAVAILABLE', 'started' => false];
        try {
            if ($this->encerrada) {
                return $resultado;
            }
            if ($this->processo === null) {
                $this->entrada = new InputStream;
                $this->processo = $this->criarProcesso($this->entrada);
                $this->processo->start();
            } elseif (! $this->processo->isRunning()) {
                $this->encerrar();

                return $resultado;
            }
            $this->entrada->write(json_encode($dados, JSON_THROW_ON_ERROR)."\n");
            $limite = microtime(true) + 150;
            do {
                $rodando = $this->processo->isRunning();
                $this->processo->checkTimeout();
                $this->buffer .= $this->processo->getIncrementalOutput();
                $this->processo->clearOutput();
                $this->processo->clearErrorOutput();
                if (strlen($this->buffer) > 1000000) {
                    break;
                }
                while (($fim = strpos($this->buffer, "\n")) !== false) {
                    $linha = json_decode(substr($this->buffer, 0, $fim), true);
                    $this->buffer = substr($this->buffer, $fim + 1);
                    if (! is_array($linha)) {
                        continue;
                    }
                    if (($linha['event'] ?? '') === 'result') {
                        $this->reutilizavel = ($linha['sessionReusable'] ?? false) === true;
                        if (($linha['ok'] ?? false) !== true && ! $this->reutilizavel) {
                            $this->encerrar();
                        }
                        return $linha + ['started' => $resultado['started']];
                    }
                    if ((($linha['event'] ?? '') === 'draft' && preg_match('/^[A-Za-z0-9+=\/_-]{8,500}$/D', $linha['id'] ?? ''))
                        || ($linha['event'] ?? '') === 'started') {
                        $resultado['started'] = true;
                        $evento($linha);
                    } elseif (($linha['event'] ?? '') === 'issuing') {
                        $resultado['attempted'] = true;
                        $evento($linha);
                    }
                }
                // Sem espera fixa entre etapas: apenas ceder CPU enquanto não chega uma mensagem.
                usleep(10000);
            } while ($rodando && microtime(true) < $limite);
        } catch (\Throwable) {
            // Não expor credenciais, dados de stdin ou detalhes de exceções do navegador.
        }
        $this->encerrar();

        return $resultado;
    }

    public function encerrar(): void
    {
        $this->encerrada = true;
        $this->entrada?->close();
        if ($this->processo !== null) {
            // EOF permite ao navegador descartar a sessão antes de finalizar o processo.
            $limite = microtime(true) + 1;
            while ($this->processo->isRunning() && microtime(true) < $limite) {
                $this->processo->getIncrementalOutput();
                usleep(10000);
            }
            $this->processo->stop(0.2);
            $this->processo->setInput(null);
            $this->processo->clearOutput();
            $this->processo->clearErrorOutput();
        }
        $this->entrada = null;
        $this->processo = null;
        $this->buffer = '';
    }

    public function __destruct()
    {
        $this->encerrar();
    }
}
