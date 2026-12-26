<?php

namespace Tests\Feature;

use App\Models\EmissorVirtual\ConsumoIa;
use App\Models\EmissorVirtual\Solicitacao;
use App\Models\EmpresasOperadora;
use App\Services\EmissorVirtual\ClienteIaEmissorVirtual;
use App\Services\EmissorVirtual\Escopo;
use App\Services\EmissorVirtual\HomologacaoIaEmissorVirtual;
use App\Services\Plataforma\CredenciaisPlataforma;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmissorVirtualHomologacaoIaTenantTest extends TestCase
{
    use DatabaseTransactions;

    public function test_ensaio_isolado_contabiliza_consumo_sem_fallback_ou_solicitacao(): void
    {
        $escritorio = EmpresasOperadora::factory()->create(['ativo' => true]);
        $credenciais = app(CredenciaisPlataforma::class);
        $credenciais->definir(CredenciaisPlataforma::IA_CLAUDE, 'claude-teste', null);
        $credenciais->definir(CredenciaisPlataforma::IA_GEMINI, 'gemini-teste', null);
        $modelo = config('emissor_virtual.ia.claude_modelo_decisao');
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push([
            'model' => $modelo, 'content' => [['type' => 'text', 'text' => json_encode([
                'caminho' => 'cumprimento', 'dados' => [], 'parece_confirmacao' => false, 'confianca' => 'alta',
            ])]],
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 50, 'cache_creation_input_tokens' => 100, 'cache_read_input_tokens' => 500],
        ])->push([], 503)->push([], 503)->push([], 503)]);
        $r = app(HomologacaoIaEmissorVirtual::class)->executar($escritorio->id, 1);
        $this->assertSame(1, $r['avaliados']);
        $this->assertSame(1.0, (float) $r['taxa_caminhos']);
        $this->assertSame(500, $r['tokens']['cache_leitura']);
        $this->assertFalse($r['aprovado']);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'api.anthropic.com')
            && ! isset($request['fallbacks']) && $request['model'] === $modelo && isset($request['output_config']));
        $consumo = ConsumoIa::withoutGlobalScopes()->where('empresa_operadora_id', $escritorio->id)->sole();
        $this->assertNull($consumo->empresa_id);
        $this->assertNull($consumo->solicitacao_id);
        $this->assertSame('sucesso', $consumo->status);
        $this->assertSame(0, Solicitacao::withoutGlobalScopes()->where('empresa_operadora_id', $escritorio->id)->count());

        $r = app(HomologacaoIaEmissorVirtual::class)->executar($escritorio->id, 5);
        $this->assertSame(3, $r['avaliados']);
        $this->assertSame('tres_falhas_consecutivas', $r['interrupcao']);
        $this->assertFalse($r['aprovado']);
        $this->assertSame(4, ConsumoIa::withoutGlobalScopes()->where('empresa_operadora_id', $escritorio->id)->count());
    }

    public function test_ensaio_nao_aceita_escopo_de_empresa(): void
    {
        Http::fake();
        $this->expectException(\LogicException::class);
        try {
            app(ClienteIaEmissorVirtual::class)->homologarDecisao(new Escopo(1, 2), 'Teste', []);
        } finally {
            Http::assertNothingSent();
        }
    }
}
