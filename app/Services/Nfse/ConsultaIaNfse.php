<?php

namespace App\Services\Nfse;

use App\Services\Documentos\ClaudeDocumentoService;
use App\Services\Documentos\CredenciaisIaDocumentoService;
use Illuminate\Support\Facades\Http;

/**
 * Consulta à IA com as chaves e modelos configurados para o escritório (mesma ordem de provedores do onboarding fiscal).
 * Devolve o JSON da resposta e quem respondeu; nunca registra prompt, chave ou resposta.
 */
class ConsultaIaNfse
{
    private const PROVEDORES = ['claude', 'gemini', 'groq'];

    public function __construct(private CredenciaisIaDocumentoService $credenciais) {}

    public function disponivel(int $operadoraId): bool
    {
        return $this->configurados($operadoraId) !== [];
    }

    /** @return array{dados: array, provedor: string, modelo: string}|null */
    public function consultar(int $operadoraId, string $instrucao, array $dados, int $timeout = 30): ?array
    {
        $prompt = $instrucao.' Dados: '.json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        foreach ($this->configurados($operadoraId) as $provedor => [$chave, $modelo]) {
            try {
                $http = Http::acceptJson()->connectTimeout(3)->timeout($timeout);
                if ($provedor === 'claude') {
                    $claude = app(ClaudeDocumentoService::class);
                    $r = $claude->enviar($chave, $modelo, $prompt, [], $timeout);
                    $texto = $claude->texto($r);
                } elseif ($provedor === 'gemini') {
                    $r = $http->withHeaders(['x-goog-api-key' => $chave])->post('https://generativelanguage.googleapis.com/v1beta/models/'.$modelo.':generateContent', [
                        'contents' => [['parts' => [['text' => $prompt]]]],
                        'generationConfig' => ['temperature' => 0, 'responseMimeType' => 'application/json'],
                    ]);
                    $texto = $r->json('candidates.0.content.parts.0.text');
                } else {
                    $r = $http->withToken($chave)->post('https://api.groq.com/openai/v1/chat/completions', [
                        'model' => $modelo, 'temperature' => 0, 'messages' => [['role' => 'user', 'content' => $prompt]],
                        'response_format' => ['type' => 'json_object'],
                    ]);
                    $texto = $r->json('choices.0.message.content');
                }
                if ($r->successful() && is_string($texto) && strlen($texto) <= 32000) {
                    $resultado = json_decode(trim(preg_replace('/^\x60{3}(?:json)?\s*|\s*\x60{3}$/i', '', trim($texto))), true);
                    if (is_array($resultado)) {
                        return ['dados' => $resultado, 'provedor' => $provedor, 'modelo' => $modelo];
                    }
                }
            } catch (\Throwable) {
                // Não registrar chaves nem respostas: segue para o próximo provedor.
            }
        }

        return null;
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function configurados(int $operadoraId): array
    {
        try {
            $chaves = $this->credenciais->credenciais($operadoraId);
        } catch (\Throwable) {
            return [];
        }
        $prontos = [];
        foreach (self::PROVEDORES as $provedor) {
            $modelo = config('documentos.ia.'.$provedor.'_modelos.0');
            if (($chaves[$provedor] ?? '') !== '' && is_string($modelo) && preg_match('/^[a-zA-Z0-9._\/-]+$/D', $modelo)) {
                $prontos[$provedor] = [$chaves[$provedor], $modelo];
            }
        }

        return $prontos;
    }
}
