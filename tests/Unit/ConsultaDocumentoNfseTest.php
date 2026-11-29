<?php

namespace Tests\Unit;

use App\Services\Nfse\ConsultaDocumentoNfse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConsultaDocumentoNfseTest extends TestCase
{
    public function test_usa_a_proxima_api_publica_quando_a_primeira_falha(): void
    {
        Cache::forget('nfse:doc:v1:23531703000141');
        Http::fake([
            'brasilapi.com.br/*' => Http::response([], 503),
            'minhareceita.org/*' => Http::response([], 404),
            'api.opencnpj.org/*' => Http::response([
                'razao_social' => 'Escritório Fictício Ltda',
                'email' => 'contato@example.com',
                'telefones' => [['ddd' => '55', 'numero' => '999998888']],
                'cep' => '97010000',
                'logradouro' => 'Rua do Acampamento',
                'numero' => '100',
                'bairro' => 'Centro',
                'municipio' => 'Santa Maria',
                'uf' => 'RS',
            ]),
        ]);

        $cadastro = app(ConsultaDocumentoNfse::class)->consultar('23.531.703/0001-41');

        $this->assertSame('Escritório Fictício Ltda', $cadastro['nome']);
        $this->assertSame('contato@example.com', $cadastro['email']);
        $this->assertSame('55999998888', $cadastro['telefone']);
        $this->assertSame('4316907', $cadastro['ibge']);
        $this->assertSame('RS', $cadastro['uf']);
        $this->assertSame('Rua do Acampamento', $cadastro['logradouro']);
    }

    public function test_cnpj_recente_usa_a_base_que_ja_publicou_o_nome(): void
    {
        Cache::forget('nfse:doc:v1:70308196000161');
        Http::fake([
            'brasilapi.com.br/*' => Http::response(['message' => 'não encontrado'], 404),
            'minhareceita.org/*' => Http::response(['message' => 'não encontrado'], 404),
            'api.opencnpj.org/*' => Http::response(['error' => 'not found'], 404),
            'publica.cnpj.ws/*' => Http::response([
                'razao_social' => '70.308.196 LIDIANE RIBEIRO FERRO DA SILVA',
                'estabelecimento' => [
                    'email' => null,
                    'cep' => null,
                    'logradouro' => null,
                    'numero' => null,
                    'bairro' => null,
                    'estado' => ['sigla' => 'RS'],
                    'cidade' => null,
                ],
            ]),
        ]);

        $cadastro = app(ConsultaDocumentoNfse::class)->consultar('70.308.196/0001-61');

        $this->assertSame('70.308.196 LIDIANE RIBEIRO FERRO DA SILVA', $cadastro['nome']);
        $this->assertSame('RS', $cadastro['uf']);
        $this->assertSame('', $cadastro['ibge']);
        $this->assertSame('', $cadastro['logradouro']);
    }

    public function test_brasilapi_preenche_o_municipio_pelo_codigo(): void
    {
        Cache::forget('nfse:doc:v1:23531703000141');
        Http::fake([
            'brasilapi.com.br/*' => Http::response([
                'razao_social' => 'Escritório Fictício Ltda',
                'cep' => '97015000',
                'logradouro' => 'Avenida Rio Branco',
                'numero' => '10',
                'bairro' => 'Centro',
                'municipio' => 'Santa Maria',
                'uf' => 'RS',
                'codigo_municipio_ibge' => 4316907,
            ]),
        ]);

        $cadastro = app(ConsultaDocumentoNfse::class)->consultar('23531703000141');

        $this->assertSame('4316907', $cadastro['ibge']);
        $this->assertSame('97015000', $cadastro['cep']);
        Http::assertNotSent(fn ($pedido) => str_contains($pedido->url(), 'opencnpj'));
    }
}
