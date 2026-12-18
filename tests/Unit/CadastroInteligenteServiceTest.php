<?php

namespace Tests\Unit;

use App\Services\CadastroInteligenteService;
use App\Services\Documentos\CredenciaisIaDocumentoService;
use App\Services\Nfse\ConsultaCepNfse;
use App\Services\Nfse\MunicipiosIbge;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class CadastroInteligenteServiceTest extends TestCase
{
    private function service(?array $postal = null, ?array $chaves = null, ?string $cepEsperado = null): CadastroInteligenteService
    {
        $credenciais = Mockery::mock(CredenciaisIaDocumentoService::class);
        $credenciais->shouldReceive('credenciais')->once()->with(42)->andReturn($chaves ?? ['gemini' => 'fixture']);
        $cep = Mockery::mock(ConsultaCepNfse::class);
        if ($cepEsperado !== null) {
            $cep->shouldReceive('consultar')->once()->with($cepEsperado)->andReturn($postal);
        } else {
            $cep->shouldNotReceive('consultar');
        }
        config(['documentos.ia.gemini_modelos' => ['fixture'], 'documentos.ia.groq_modelos' => ['fixture']]);
        return new CadastroInteligenteService($credenciais, $cep, app(MunicipiosIbge::class));
    }

    private function resposta(array $dados): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode($dados)]]]]]];
    }

    public function test_extrai_dados_cadastrais_e_complementa_cep_com_catalogo(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://generativelanguage.googleapis.com/*' => Http::response($this->resposta([
            'nome' => 'Pessoa de Teste', 'documento' => '52998224725', 'telefone' => '55999990000',
            'email' => 'teste@example.com', 'cep' => '97010000', 'numero' => '100', 'complemento' => 'sala 2',
        ]))]);
        $resultado = $this->service([
            'logradouro' => 'Rua de Teste', 'bairro' => 'Centro', 'ibge' => '4316907', 'uf' => 'RS',
        ], null, '97010000')->interpretar(42, 'Pessoa de Teste, CPF 529.982.247-25, telefone (55) 99999-0000, teste@example.com, CEP 97010-000, nº 100, sala 2');

        $this->assertSame('52998224725', $resultado['campos']['documento']);
        $this->assertSame('Pessoa de Teste', $resultado['campos']['nome']);
        $this->assertSame('55999990000', $resultado['campos']['telefone']);
        $this->assertSame('teste@example.com', $resultado['campos']['email']);
        $this->assertSame('4316907', $resultado['campos']['codigo_municipio_ibge']);
        $this->assertSame('Santa Maria', $resultado['campos']['municipio']);
        $this->assertSame('Rua de Teste', $resultado['campos']['logradouro']);
        $this->assertSame('100', $resultado['campos']['numero']);
        $this->assertSame('sala 2', $resultado['campos']['complemento']);
        $this->assertSame([], $resultado['avisos']);
    }

    public function test_descarta_dados_inventados_documentos_invalidos_e_campos_fora_da_lista(): void
    {
        Http::fake(['https://generativelanguage.googleapis.com/*' => Http::response($this->resposta([
            'nome' => 'Empresa Teste', 'documento' => '11111111111', 'email' => 'inventado@example.com',
            'codigo_municipio_ibge' => '1234567', 'ativo' => 'false',
        ]))]);
        $resultado = $this->service()->interpretar(42, 'Empresa Teste, CPF 111.111.111-11');
        $this->assertSame(['nome' => 'Empresa Teste'], $resultado['campos']);
        $this->assertNotEmpty($resultado['avisos']);
    }

    public function test_cep_divergente_nao_substitui_a_cidade_informada(): void
    {
        Http::fake(['https://generativelanguage.googleapis.com/*' => Http::response($this->resposta([
            'cep' => '97010000', 'municipio' => 'Porto Alegre', 'uf' => 'RS',
        ]))]);
        $resultado = $this->service([
            'logradouro' => 'Rua de Teste', 'bairro' => 'Centro', 'ibge' => '4316907', 'uf' => 'RS',
        ], null, '97010000')->interpretar(42, 'Porto Alegre/RS CEP 97010-000');
        $this->assertSame('Porto Alegre', $resultado['campos']['municipio']);
        $this->assertSame('4314902', $resultado['campos']['codigo_municipio_ibge']);
        $this->assertArrayNotHasKey('logradouro', $resultado['campos']);
        $this->assertStringContainsString('diverge', implode(' ', $resultado['avisos']));
    }

    public function test_tenta_outro_provedor_quando_o_primeiro_falha(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([], 503),
            'https://api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => '{"razao_social":"Empresa Teste","documento":"11222333000181"}']]]]),
        ]);
        $resultado = $this->service(null, ['gemini' => 'fixture', 'groq' => 'fixture'])
            ->interpretar(42, 'Empresa Teste CNPJ 11.222.333/0001-81');
        $this->assertSame('11222333000181', $resultado['campos']['documento']);
        $this->assertSame('Empresa Teste', $resultado['campos']['razao_social']);
        Http::assertSentCount(2);
    }

    public function test_sem_provedor_nao_altera_dados(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $resultado = $this->service(null, [])->interpretar(42, 'Pessoa de Teste');
        $this->assertSame([], $resultado['campos']);
        $this->assertNotEmpty($resultado['avisos']);
        Http::assertNothingSent();
    }
}
