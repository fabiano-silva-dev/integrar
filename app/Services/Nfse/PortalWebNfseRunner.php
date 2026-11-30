<?php

namespace App\Services\Nfse;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class PortalWebNfseRunner
{
    public const CODIGOS = ['ACCESS_CONFIRMED', 'INVALID_INPUT', 'LOGIN_REJECTED', 'IDENTITY_MISMATCH',
        'REPRESENTATION_NOT_CONFIRMED', 'MANUAL_REQUIRED', 'LAYOUT_CHANGED', 'UNAVAILABLE'];

    public function executarNota(#[\SensitiveParameter] array $entrada, callable $evento, ?SessaoPortalNfse $sessao = null): array
    {
        if ($sessao !== null) {
            return $sessao->executar($entrada, $evento);
        }
        $runner = base_path('scripts/automacao-fiscal/runner');
        if (! is_file($runner.'/dist/nfse-note-cli.js')) {
            return ['ok' => false, 'code' => 'UNAVAILABLE', 'started' => false, 'attempted' => false, 'stage' => 'entrada_runner'];
        }
        $process = new Process(['node', $runner.'/dist/nfse-note-cli.js'], $runner, [
            'PLAYWRIGHT_BROWSERS_PATH' => config('automacao_fiscal.playwright_browsers_path', '/var/cache/integrar-playwright'),
            'DEBUG' => false, 'PWDEBUG' => false, 'NODE_OPTIONS' => false,
        ]);
        $process->setTimeout(150);
        $process->setInput(json_encode($entrada, JSON_THROW_ON_ERROR));
        $buffer = '';
        $resultado = ['ok' => false, 'code' => 'UNAVAILABLE', 'started' => false];
        try {
            $process->run(function ($tipo, $saida) use (&$buffer, &$resultado, $evento) {
                if ($tipo !== Process::OUT || strlen($buffer) > 1000000) {
                    return;
                }
                $buffer .= $saida;
                while (($fim = strpos($buffer, "\n")) !== false) {
                    $linha = json_decode(substr($buffer, 0, $fim), true);
                    $buffer = substr($buffer, $fim + 1);
                    if (! is_array($linha)) {
                        continue;
                    }
                    if (($linha['event'] ?? '') === 'draft' && preg_match('/^[A-Za-z0-9+=\/_-]{8,500}$/D', $linha['id'] ?? '')) {
                        $resultado['started'] = true;
                        $evento($linha);
                    } elseif (($linha['event'] ?? '') === 'started') {
                        $resultado['started'] = true;
                        $evento($linha);
                    } elseif (($linha['event'] ?? '') === 'issuing') {
                        $resultado['attempted'] = true;
                        $evento($linha);
                    } elseif (($linha['event'] ?? '') === 'result') {
                        $resultado = $linha + ['started' => $resultado['started']];
                    }
                }
            });
        } catch (ProcessTimedOutException) {
            $resultado['ok'] = false;
            $resultado['message'] = 'O Portal Nacional não respondeu dentro do tempo de espera.';
        } catch (\Throwable) {
            $resultado['ok'] = false;
        } finally {
            $process->setInput(null);
            $process->clearOutput();
            $process->clearErrorOutput();
        }

        return $resultado;
    }

    public function consultar(#[\SensitiveParameter] array $entrada): array
    {
        return $this->executarLeitura($entrada, 'nfse-query-cli.js');
    }

    public function baixarXml(#[\SensitiveParameter] array $entrada): array
    {
        return $this->executarLeitura($entrada, 'nfse-xml-cli.js');
    }

    public function lerVisualizacao(#[\SensitiveParameter] array $entrada): array
    {
        return $this->executarLeitura($entrada, 'nfse-view-cli.js');
    }

    private function executarLeitura(#[\SensitiveParameter] array $entrada, string $arquivo): array
    {
        $runner = base_path('scripts/automacao-fiscal/runner');
        if (! is_file($runner.'/dist/'.$arquivo)) {
            return ['code' => 'UNAVAILABLE'];
        }
        $process = new Process(['node', $runner.'/dist/'.$arquivo], $runner, [
            'PLAYWRIGHT_BROWSERS_PATH' => config('automacao_fiscal.playwright_browsers_path', '/var/cache/integrar-playwright'),
            'DEBUG' => false, 'PWDEBUG' => false, 'NODE_OPTIONS' => false,
        ]);
        $process->setTimeout(150);
        $process->setInput(json_encode($entrada, JSON_THROW_ON_ERROR));
        try {
            $process->run();
            $result = json_decode($process->getOutput(), true, 16);
            if (! $process->isSuccessful() || ! is_array($result) || ! in_array($result['code'] ?? '', self::CODIGOS, true)) {
                return ['code' => 'UNAVAILABLE'];
            }
            return $result;
        } catch (\Throwable) {
            return ['code' => 'UNAVAILABLE'];
        } finally {
            $process->setInput(null);
            $process->clearOutput();
            $process->clearErrorOutput();
        }
    }

    public function testar(#[\SensitiveParameter] array $entrada): array
    {
        // Processo separado do coletor: não gera input.json, stdout.log, trace ou screenshots.
        $runner = base_path('scripts/automacao-fiscal/runner');
        if (! is_file($runner.'/dist/nfse-access-cli.js')) {
            return $this->indisponivel('RUNNER_AUSENTE');
        }
        $process = new Process(['node', $runner.'/dist/nfse-access-cli.js'], $runner, [
            'PLAYWRIGHT_BROWSERS_PATH' => config('automacao_fiscal.playwright_browsers_path', '/var/cache/integrar-playwright'),
            'DEBUG' => false, 'PWDEBUG' => false, 'NODE_OPTIONS' => false,
        ]);
        $process->setTimeout(90);
        $process->setInput(json_encode($entrada, JSON_THROW_ON_ERROR));
        try {
            $process->run();
            $result = json_decode($process->getOutput(), true, 8);
            if (! $process->isSuccessful() || ! is_array($result) || ! in_array($result['code'] ?? '', self::CODIGOS, true)) {
                return $this->indisponivel($process->isSuccessful() ? 'RUNNER_RESPOSTA_INVALIDA' : 'RUNNER_FALHOU', $process->getExitCode());
            }

            return ['code' => $result['code'], 'identityConfirmed' => ($result['identityConfirmed'] ?? null) === true,
                'representationConfirmed' => ($result['representationConfirmed'] ?? null) === true,
                'diagnostico' => LogTesteAcessoNfse::filtrar(['etapa' => $result['stage'] ?? 'validar_retorno', 'codigo' => $result['code'], 'http' => $result['httpStatus'] ?? null])];
        } catch (ProcessTimedOutException) {
            return $this->indisponivel('RUNNER_TIMEOUT');
        } catch (\Throwable) {
            return $this->indisponivel('RUNNER_FALHOU');
        } finally {
            $process->setInput(null);
            $process->clearOutput();
            $process->clearErrorOutput();
        }
    }

    private function indisponivel(string $codigo, ?int $exit = null): array
    {
        return ['code' => 'UNAVAILABLE', 'identityConfirmed' => false, 'representationConfirmed' => false,
            'diagnostico' => LogTesteAcessoNfse::filtrar(['etapa' => 'iniciar_runner', 'codigo' => $codigo, 'exit_code' => $exit])];
    }
}
