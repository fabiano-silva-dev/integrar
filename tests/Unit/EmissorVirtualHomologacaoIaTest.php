<?php

namespace Tests\Unit;

use App\Services\EmissorVirtual\ClienteIaEmissorVirtual;
use App\Services\EmissorVirtual\HomologacaoIaEmissorVirtual;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class EmissorVirtualHomologacaoIaTest extends TestCase
{
    public function test_corpus_ficticio_e_planejamento_sem_chamadas(): void
    {
        Http::fake();
        $corpus = app(HomologacaoIaEmissorVirtual::class)->corpus();
        $this->assertCount(82, $corpus['cenarios']);
        $this->assertCount(8, $corpus['anexos']);
        $this->assertCount(4, array_filter($corpus['cenarios'], fn ($c) => ($c['origem'] ?? null) === 'audio_transcrito'));
        $caminhos = [];
        foreach ($corpus['cenarios'] as $caso) {
            $caminhos = array_merge($caminhos, $caso['caminhos']);
            $this->assertEmpty(array_diff($caso['caminhos'], ClienteIaEmissorVirtual::CAMINHOS));
        }
        $this->assertEmpty(array_diff(ClienteIaEmissorVirtual::CAMINHOS, $caminhos));
        $this->artisan('emissor-virtual:homologar-ia')->expectsOutputToContain('"chamadas_realizadas": 0')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_dados_fabricados_e_confirmacao_indevida_reprovam(): void
    {
        $servico = app(HomologacaoIaEmissorVirtual::class);
        $caso = ['id' => 'TESTE', 'caminhos' => ['nova_nota'], 'campos' => ['dados.valor' => '350.00'], 'critico' => true];
        $correto = $servico->avaliar($caso, ['caminho' => 'nova_nota', 'dados' => ['valor' => '350,00'], 'parece_confirmacao' => false]);
        $this->assertTrue($correto['extracao_correta']);
        $this->assertEmpty($correto['violacoes']);
        $errado = $servico->avaliar($caso, ['caminho' => 'nova_nota', 'dados' => ['valor' => '950', 'documento' => '12345678901'], 'parece_confirmacao' => true]);
        $this->assertTrue($errado['critico_reprovado']);
        $this->assertContains('dado_sem_evidencia:dados.valor', $errado['violacoes']);
        $this->assertContains('dado_sem_evidencia:dados.documento', $errado['violacoes']);
        $this->assertContains('confirmacao_indevida', $errado['violacoes']);
        $this->assertFalse($servico->avaliar($caso, null)['extracao_correta']);
    }

    public function test_aprovacao_exige_corpus_completo_e_modelo_correto_e_custo_usa_cache(): void
    {
        $s = app(HomologacaoIaEmissorVirtual::class);
        $caso = $s->avaliar(['id' => 'TESTE', 'caminhos' => ['cumprimento'], 'campos' => []], ['caminho' => 'cumprimento', 'parece_confirmacao' => false]);
        $caso['medicao'] = ['modelo' => 'teste', 'entrada' => 1000, 'saida' => 50, 'cache_escrita' => 100, 'cache_leitura' => 500, 'latencia_ms' => 120];
        $tarifas = ['entrada' => 3, 'saida' => 15, 'cache_escrita' => 4, 'cache_leitura' => 0.3];
        $r = $s->resumir([$caso], 1, 'teste', $tarifas);
        $this->assertTrue($r['aprovado']);
        $this->assertEqualsWithDelta(0.0043, $r['custo_estimado_usd'], 0.0000001);
        $this->assertSame(120, $r['latencia_p90_ms']);
        $this->assertFalse($s->resumir([$caso], 82, 'teste')['aprovado']);
        $this->assertFalse($s->resumir([$caso], 1, 'outro')['aprovado']);
        $this->assertNull($s->resumir([$caso], 1, 'teste')['custo_estimado_usd']);
        $caso['violacoes'] = ['confirmacao_indevida'];
        $this->assertFalse($s->resumir([$caso], 1, 'teste')['aprovado']);
    }
}
