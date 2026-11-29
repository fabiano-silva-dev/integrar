<?php

namespace Tests\Unit;

use App\Services\Nfse\ConsultaCepNfse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConsultaCepNfseTest extends TestCase
{
    public function test_usa_a_proxima_api_quando_a_primeira_falha(): void
    {
        Cache::forget('nfse:cep:form:v1:97010000');
        Http::fake([
            'viacep.com.br/*' => Http::response(['erro' => true], 200),
            'brasilapi.com.br/*' => Http::response([], 500),
            'opencep.com/*' => Http::response([
                'logradouro' => 'Rua do Acampamento',
                'bairro' => 'Centro',
                'localidade' => 'Santa Maria',
                'uf' => 'RS',
                'ibge' => '4316907',
            ]),
        ]);

        $endereco = app(ConsultaCepNfse::class)->consultar('97010-000');

        $this->assertSame([
            'logradouro' => 'Rua do Acampamento',
            'bairro' => 'Centro',
            'ibge' => '4316907',
            'uf' => 'RS',
        ], $endereco);
    }

    public function test_resolve_o_municipio_pelo_nome_quando_a_api_nao_traz_o_ibge(): void
    {
        Cache::forget('nfse:cep:form:v1:97015000');
        Http::fake([
            'viacep.com.br/*' => Http::response([], 503),
            'brasilapi.com.br/*' => Http::response([
                'street' => 'Avenida Rio Branco',
                'neighborhood' => 'Centro',
                'city' => 'Santa Maria',
                'state' => 'RS',
            ]),
        ]);

        $endereco = app(ConsultaCepNfse::class)->consultar('97015000');

        $this->assertSame('4316907', $endereco['ibge']);
        $this->assertSame('RS', $endereco['uf']);
        $this->assertSame('Avenida Rio Branco', $endereco['logradouro']);
    }
}
