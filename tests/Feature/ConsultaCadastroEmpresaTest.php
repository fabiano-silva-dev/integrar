<?php

namespace Tests\Feature;

use App\Services\AutomacaoFiscal\ConsultaCadastroEmpresa;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ConsultaCadastroEmpresaTest extends TestCase
{
    public function test_consulta_publica_normaliza_dados_sem_expor_socios(): void
    {
        Http::fake(['https://brasilapi.com.br/api/cnpj/v1/04252011000110' => Http::response([
            'cnpj' => '04252011000110', 'razao_social' => 'Empresa Exemplo LTDA',
            'municipio' => 'SANTA MARIA', 'uf' => 'RS', 'cep' => '97010000',
            'opcao_pelo_simples' => true, 'qsa' => [['nome_socio' => 'Exemplo']],
        ])]);
        $dados = app(ConsultaCadastroEmpresa::class)->consultarPublico('04.252.011/0001-10');
        $this->assertSame('Empresa Exemplo LTDA', $dados['razao_social']);
        $this->assertSame('4316907', $dados['codigo_municipio_ibge']);
        $this->assertSame('Simples Nacional', $dados['enquadramento_cadastral']);
        $this->assertArrayNotHasKey('qsa', $dados);
    }

    public function test_nao_aceita_cnpj_divergente(): void
    {
        Http::fake(['https://brasilapi.com.br/*' => Http::response(['cnpj' => '00000000000000'])]);
        $this->expectException(\RuntimeException::class);
        app(ConsultaCadastroEmpresa::class)->consultarPublico('04252011000110');
    }

    public function test_interpreta_apenas_inscricao_ativa_do_cnpj_correto(): void
    {
        $xml = '<retConsCad xmlns="http://www.portalfiscal.inf.br/nfe"><infCons><cStat>111</cStat><infCad><IE>1234567890</IE><CNPJ>04252011000110</CNPJ><UF>RS</UF><cSit>1</cSit></infCad></infCons></retConsCad>';
        $this->assertSame(['inscricao_estadual' => '1234567890'], app(ConsultaCadastroEmpresa::class)->interpretarEstadual($xml, '04252011000110'));
    }
}
