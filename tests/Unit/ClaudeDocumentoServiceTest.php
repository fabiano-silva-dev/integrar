<?php

namespace Tests\Unit;

use App\Services\Documentos\AnalisadorDocumentoIaService;
use App\Services\Documentos\ClaudeDocumentoService;
use App\Services\Documentos\CredenciaisIaDocumentoService;
use App\Services\Documentos\TestarCredencialIaDocumentoService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ClaudeDocumentoServiceTest extends TestCase
{
    public function test_envia_mensagem_e_ignora_blocos_nao_textuais(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.anthropic.com/v1/messages' => Http::response([
            'stop_reason' => 'end_turn', 'content' => [
                ['type' => 'thinking', 'thinking' => 'interno'],
                ['type' => 'text', 'text' => '{"ok":true}'],
            ],
        ])]);
        $service = new ClaudeDocumentoService;
        $r = $service->enviar('fixture', 'claude-sonnet-5-5', 'Teste');
        $this->assertSame('{"ok":true}', $service->texto($r));
        Http::assertSent(fn ($request) => $request->hasHeader('x-api-key', 'fixture')
            && $request->hasHeader('anthropic-version', '2026-10-21')
            && $request['model'] === 'claude-sonnet-5-5');
    }

    public function test_claude_tem_prioridade(): void
    {
        Cache::flush();
        $this->mock(CredenciaisIaDocumentoService::class, function ($mock) {
            $mock->shouldReceive('credenciais')->andReturn(['claude' => 'fixture-claude', 'gemini' => 'fixture-gemini', 'groq' => '']);
        });
        config(['documentos.ia.claude_modelos' => ['claude-sonnet-5-5'], 'documentos.ia.gemini_modelos' => ['fixture']]);
        $service = app(AnalisadorDocumentoIaService::class);
        Http::preventStrayRequests();
        Http::fake(['https://api.anthropic.com/v1/messages' => Http::response([
            'stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{"tipo_documento":"boleto"}']],
        ])]);
        $this->assertSame('ia_claude', $service->analisar(10, '%PDF-fixture', 'application/pdf', 'teste.pdf')['origem']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['messages'][0]['content'][0]['type'] === 'document');
    }

    public function test_gemini_e_reserva_quando_claude_falha(): void
    {
        Cache::flush();
        $this->mock(CredenciaisIaDocumentoService::class, function ($mock) {
            $mock->shouldReceive('credenciais')->andReturn(['claude' => 'fixture-claude', 'gemini' => 'fixture-gemini', 'groq' => '']);
        });
        config(['documentos.ia.claude_modelos' => ['claude-sonnet-5-5'], 'documentos.ia.gemini_modelos' => ['fixture']]);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.anthropic.com/v1/messages' => Http::response([], 401),
            '*googleapis.com*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => '{"tipo_documento":"boleto"}']]]]]]),
        ]);
        $service = app(AnalisadorDocumentoIaService::class);
        $this->assertSame('ia_gemini', $service->analisar(11, '', 'text/plain', 'teste.txt', 'boleto')['origem']);
        Http::assertSentCount(2);
    }

    public function test_rejeita_resposta_truncada(): void
    {
        Http::fake(['https://api.anthropic.com/v1/messages' => Http::response([
            'stop_reason' => 'max_tokens', 'content' => [['type' => 'text', 'text' => '{}']],
        ])]);
        $service = new ClaudeDocumentoService;
        $this->assertNull($service->texto($service->enviar('fixture', 'fixture', 'Teste')));
    }

    public function test_credencial_invalida_nao_expoe_a_chave(): void
    {
        Http::fake(['https://api.anthropic.com/v1/messages' => Http::response(['error' => 'fixture'], 401)]);
        $resultado = (new TestarCredencialIaDocumentoService)->testar('claude', 'fixture');
        $this->assertFalse($resultado['ok']);
        $this->assertStringNotContainsString('fixture', $resultado['mensagem']);
    }
}
