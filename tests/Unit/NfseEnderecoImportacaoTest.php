<?php

namespace Tests\Unit;

use App\Services\Documentos\CredenciaisIaDocumentoService;
use App\Services\Nfse\EnderecoImportacaoNfse;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NfseEnderecoImportacaoTest extends TestCase
{
    private function servico(string $gemini = '', string $groq = ''): EnderecoImportacaoNfse
    {
        $credenciais = $this->createMock(CredenciaisIaDocumentoService::class);
        $credenciais->method('credenciais')->with(12)->willReturn(['gemini' => $gemini, 'groq' => $groq, 'llama_cloud' => '']);

        return new EnderecoImportacaoNfse($credenciais);
    }

    public function test_separa_endereco_integral_preservando_numero_e_complemento(): void
    {
        $r = $this->servico()->local('Rua das Flores, nº 120, apto 21, Edifício Azul, Centro, Santa Maria – RS, CEP 97010-000');
        $this->assertSame('97010000', $r['cep']);
        $this->assertSame('RS', $r['uf']);
        $this->assertSame('Santa Maria', $r['municipio']);
        $this->assertSame('Rua das Flores', $r['logradouro']);
        $this->assertSame('120', $r['numero']);
        $this->assertSame('Centro', $r['bairro']);
        $this->assertSame('apto 21, Edifício Azul', $r['complemento']);
        $this->assertSame('', $r['codigo_municipio_ibge']);
        $this->assertSame('999', $this->servico()->local('Rua 7 de Setembro, 120, Santa Maria – RS, CEP 97010-000', ['numero' => '999'])['numero']);
    }

    public function test_reconhece_numero_agrupado_e_complementos_abreviados_sem_ia(): void
    {
        $svc = $this->servico();
        $a = $svc->local('R. do Cedro, nº 1.040, Bairro Brandalise - CAXIAS DO SUL/RS - CEP 95046-214');
        $this->assertSame('1040', $a['numero']);
        $this->assertSame('Brandalise', $a['bairro']);
        $this->assertSame('95046214', $a['cep']);
        $b = $svc->local('AV ANTONIO FREDERICO OZANAN 2311 BL 1 AP 508 PTE S JOAO - JUNDIAI/SP - CEP 13218-000');
        $this->assertSame('2311', $b['numero']);
        $this->assertSame('BL 1 AP 508', $b['complemento']);
        $this->assertSame('AV ANTONIO FREDERICO OZANAN', $b['logradouro']);
        $this->assertSame('', $b['bairro']);
    }

    public function test_ia_tenta_segundo_provedor_quando_primeiro_retorna_campos_insuficientes(): void
    {
        Cache::forget('nfse:cep:v1:97010000');
        config(['documentos.ia.gemini_modelos' => ['gemini-teste'], 'documentos.ia.groq_modelos' => ['groq-teste']]);
        Http::preventStrayRequests();
        Http::fake([
            'https://viacep.com.br/ws/97010000/json/' => Http::response([
                'cep' => '97010-000', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
                'logradouro' => 'Rua do Sol', 'bairro' => 'Centro',
            ]),
            'https://generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['linhas' => [
                ['linha' => 2, 'numero' => '508', 'complemento' => 'inventado'],
            ]])]]]]]]),
            'https://api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['linhas' => [
                ['linha' => 2, 'numero' => 1040, 'complemento' => 'apartamento 508'],
            ]])]]]]),
        ]);
        $svc = $this->servico('gemini-teste', 'groq-teste');
        $texto = 'Rua do Sol 1.040 fundos AP 508, Santa Maria – RS, CEP 97010-000';
        $r = $svc->completar(12, [2 => ['texto' => $texto, 'campos' => $svc->local($texto)]])[2];
        $this->assertSame('1040', $r['numero']);
        $this->assertSame('apartamento 508', $r['complemento']);
        Http::assertSentCount(3);
        Cache::forget('nfse:cep:v1:97010000');
    }

    public function test_ia_e_acionada_quando_apenas_complemento_esta_ausente(): void
    {
        Cache::forget('nfse:cep:v1:97010000');
        config(['documentos.ia.gemini_modelos' => ['gemini-teste']]);
        Http::preventStrayRequests();
        Http::fake([
            'https://viacep.com.br/ws/97010000/json/' => Http::response([
                'cep' => '97010-000', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
                'logradouro' => 'Rua do Sol', 'bairro' => 'Centro',
            ]),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(['linhas' => [
                    ['linha' => 2, 'complemento' => 'apartamento 508'],
                ]])]]]]],
            ]),
        ]);
        $svc = $this->servico('chave-teste');
        $texto = 'Rua do Sol, 120, AP 508, Centro, Santa Maria - RS, CEP 97010-000';
        $campos = $svc->local($texto);
        $campos['complemento'] = '';
        $r = $svc->completar(12, [2 => ['texto' => $texto, 'campos' => $campos]])[2];
        $this->assertSame('120', $r['numero']);
        $this->assertSame('apartamento 508', $r['complemento']);
        Http::assertSentCount(2);
        Cache::forget('nfse:cep:v1:97010000');
    }

    public function test_cep_completa_ibge_e_ia_extrai_apenas_trechos_do_texto(): void
    {
        Cache::forget('nfse:cep:v1:97010000');
        config(['documentos.ia.gemini_modelos' => ['gemini-teste']]);
        Http::preventStrayRequests();
        Http::fake([
            'https://viacep.com.br/ws/97010000/json/' => Http::response([
                'cep' => '97010-000', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
                'logradouro' => 'Rua do Sol', 'bairro' => 'Centro',
            ]),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(['linhas' => [
                    ['linha' => 2, 'logradouro' => 'Rua do Sol', 'numero' => '84', 'bairro' => 'Centro', 'complemento' => 'fundos'],
                    ['linha' => 3, 'logradouro' => 'Rua inventada', 'numero' => '9876', 'bairro' => 'Inventado', 'complemento' => 'Inexistente'],
                ]])]]]]],
            ]),
        ]);
        $svc = $this->servico('chave-teste');
        $a = 'Rua do Sol 84 fundos, Santa Maria – RS, CEP 97010-000';
        $b = 'Rua do Sol, Santa Maria – RS, CEP 97010-000';
        $r = $svc->completar(12, [
            2 => ['texto' => $a, 'campos' => $svc->local($a)],
            3 => ['texto' => $b, 'campos' => $svc->local($b)],
        ]);
        $this->assertSame('4316907', $r[2]['codigo_municipio_ibge']);
        $this->assertSame('84', $r[2]['numero']);
        $this->assertSame('fundos', $r[2]['complemento']);
        $this->assertSame('Centro', $r[2]['bairro']);
        $this->assertSame('', $r[3]['numero']);
        $this->assertSame('', $r[3]['complemento']);
        $this->assertStringContainsString('IA', $r[2]['origem']);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $req) => str_contains($req->url(), 'generativelanguage.googleapis.com')
            && ! str_contains($req->url(), 'chave-teste')
            && str_contains($req->body(), 'Rua do Sol')
            && ! str_contains($req->body(), '52998224725'));
        Cache::forget('nfse:cep:v1:97010000');
    }

    public function test_cep_divergente_nao_substitui_municipio_ou_inventa_ibge(): void
    {
        Cache::forget('nfse:cep:v1:97010000');
        Http::preventStrayRequests();
        Http::fake(['https://viacep.com.br/ws/97010000/json/' => Http::response([
            'cep' => '97010-000', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
            'logradouro' => 'Rua do Sol', 'bairro' => 'Centro',
        ])]);
        $svc = $this->servico();
        $texto = 'Rua das Flores, 12, Centro, Florianópolis – SC, CEP 97010-000';
        $r = $svc->completar(12, [2 => ['texto' => $texto, 'campos' => $svc->local($texto)]])[2];
        $this->assertSame('SC', $r['uf']);
        $this->assertSame('', $r['codigo_municipio_ibge']);
        $this->assertStringContainsString('diverge', $r['aviso']);
        Cache::forget('nfse:cep:v1:97010000');
    }

    public function test_resolve_ibge_local_com_cep_nao_confirmado_sem_ia(): void
    {
        Cache::forget('nfse:cep:v1:98160000');
        Http::preventStrayRequests();
        Http::fake(['https://viacep.com.br/ws/98160000/json/' => Http::response(['erro' => true])]);
        $svc = $this->servico();
        $e = $svc->local('', ['municipio' => 'IVORA', 'uf' => 'RS', 'cep' => '98160000',
            'logradouro' => 'Av General Osorio', 'bairro' => 'Centro', 'numero' => '977']);
        $r = $svc->completar(12, [2 => ['texto' => '', 'campos' => $e]])[2];
        $this->assertSame('4310751', $r['codigo_municipio_ibge']);
        $this->assertSame('Ivorá', $r['municipio']);
        $this->assertSame('98160000', $r['cep']);
        $this->assertSame('Av General Osorio', $r['logradouro']);
        $this->assertStringContainsString('CEP não confirmado', $r['aviso']);
        Http::assertSentCount(1);
    }

    public function test_candidato_grafia_restringe_uf_e_nao_altera_codigo_sem_confirmacao(): void
    {
        $municipios = app(\App\Services\Nfse\MunicipiosIbge::class);
        $this->assertSame('4316907', $municipios->candidatoGrafia('Santa Marria', 'RS'));
        $this->assertNull($municipios->candidatoGrafia('Santa Marria', 'MG'));
        $r = $this->servico()->resolverMunicipioLocal(['municipio' => 'Santa Marria', 'uf' => 'RS', 'codigo_municipio_ibge' => '']);
        $this->assertSame('', $r['codigo_municipio_ibge']);
    }

    public function test_localiza_cep_sem_inventar_e_preserva_numero(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://viacep.com.br/ws/RS/*' => Http::response([[
            'cep' => '97010-000', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
            'logradouro' => 'Avenida Presidente Vargas', 'bairro' => 'Centro', 'complemento' => '',
        ]])]);
        $svc = $this->servico();
        $e = $svc->local('', ['municipio' => 'Santa Maria', 'uf' => 'RS', 'logradouro' => 'Av. Pres. Vargas', 'bairro' => 'Centro', 'numero' => '120', 'complemento' => 'Sala 2']);
        $r = $svc->completar(12, [2 => ['texto' => '', 'campos' => $e]])[2];
        $this->assertSame('97010000', $r['cep']);
        $this->assertSame('Avenida Presidente Vargas', $r['logradouro']);
        $this->assertSame('120', $r['numero']);
        $this->assertSame('Sala 2', $r['complemento']);
        $this->assertSame('4316907', $r['codigo_municipio_ibge']);
    }

    public function test_nao_escolhe_cep_quando_ha_trechos_distintos(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://viacep.com.br/ws/RS/*' => Http::response([
            ['cep' => '97010-000', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907', 'logradouro' => 'Rua do Sol', 'bairro' => 'Centro', 'complemento' => 'até 100'],
            ['cep' => '97010-001', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907', 'logradouro' => 'Rua do Sol', 'bairro' => 'Centro', 'complemento' => 'de 101 ao fim'],
        ])]);
        $r = $this->servico()->localizarCeps(12, [2 => ['municipio' => 'Santa Maria', 'uf' => 'RS', 'logradouro' => 'Rua do Sol', 'bairro' => 'Centro', 'numero' => '80']])[2];
        $this->assertNull($r['seguro']);
        $this->assertCount(2, $r['opcoes']);
    }

    public function test_sugestao_ia_apenas_consulta_cep_e_exige_revisao_de_grafia_divergente(): void
    {
        config(['documentos.ia.gemini_modelos' => ['gemini-teste']]);
        Http::preventStrayRequests();
        Http::fake([
            'https://viacep.com.br/ws/RS/*' => fn (Request $r) => str_contains(rawurldecode($r->url()), 'Bozano')
                ? Http::response([['cep' => '97010-000', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907', 'logradouro' => 'Rua Doutor Bozano', 'bairro' => 'Centro', 'complemento' => '']])
                : Http::response([]),
            'https://generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['linhas' => [['linha' => 2, 'variantes' => ['Rua Doutor Bozano']]]])]]]]]]),
        ]);
        $r = $this->servico('chave-teste')->localizarCeps(12, [2 => ['municipio' => 'Santa Maria', 'uf' => 'RS', 'logradouro' => 'Dr. Bosano', 'bairro' => 'Centro']])[2];
        $this->assertNull($r['seguro']);
        $this->assertSame('97010000', $r['opcoes'][0]['cep']);
    }

    public function test_busca_nacional_geoapify_confirma_cep_mas_exige_escolha_da_cidade(): void
    {
        config(['services.geoapify.key' => 'chave-teste']);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.geoapify.com/*' => Http::response(['results' => [
                ['street' => 'Rua Doutor Bozano', 'suburb' => 'Centro', 'city' => 'Santa Maria', 'state_code' => 'RS', 'postcode' => '97010-000', 'country_code' => 'br'],
            ]]),
            'https://viacep.com.br/ws/97010000/json/' => Http::response([
                'cep' => '97010-000', 'logradouro' => 'Rua Doutor Bozano', 'bairro' => 'Centro', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
            ]),
        ]);
        $r = $this->servico()->localizarCeps(12, [2 => ['logradouro' => 'R. Dr. Bozano', 'bairro' => 'Centro', 'numero' => '120']])[2];
        $this->assertNull($r['seguro']);
        $this->assertSame('Santa Maria', $r['opcoes'][0]['municipio']);
        $this->assertSame('RS', $r['opcoes'][0]['uf']);
        $this->assertSame('97010000', $r['opcoes'][0]['cep']);
        $this->assertSame('Geoapify', $r['opcoes'][0]['fonte']);
    }

    public function test_cnpj_com_endereco_identico_e_cep_confirmado_completa_cidade(): void
    {
        config(['services.geoapify.key' => null]);
        Http::preventStrayRequests();
        Http::fake([
            'https://brasilapi.com.br/api/cnpj/v1/11222333000181' => Http::response([
                'cnpj' => '11222333000181', 'descricao_tipo_de_logradouro' => 'RUA', 'logradouro' => 'DO SOL', 'numero' => '120',
                'bairro' => 'Centro', 'municipio' => 'Santa Maria', 'uf' => 'RS', 'cep' => '97010000',
            ]),
            'https://viacep.com.br/ws/97010000/json/' => Http::response([
                'cep' => '97010-000', 'logradouro' => 'Rua do Sol', 'bairro' => 'Centro', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
            ]),
        ]);
        $svc = $this->servico();
        $e = $svc->local('', ['logradouro' => 'R. do Sol', 'bairro' => 'Centro', 'numero' => '120']);
        $r = $svc->completar(12, [2 => ['texto' => '', 'campos' => $e, 'documento' => '11.222.333/0001-81']])[2];
        $this->assertSame('97010000', $r['cep']);
        $this->assertSame('Santa Maria', $r['municipio']);
        $this->assertSame('120', $r['numero']);
        $this->assertStringContainsString('BrasilAPI', $r['origem']);
    }

    public function test_busca_nacional_sem_chave_nao_inventa_cidade(): void
    {
        config(['services.geoapify.key' => null]);
        Http::preventStrayRequests();
        Http::fake();
        $r = $this->servico()->localizarCeps(12, [2 => ['logradouro' => 'Rua das Flores', 'bairro' => 'Centro']])[2];
        $this->assertNull($r['seguro']);
        $this->assertSame([], $r['opcoes']);
        $this->assertStringContainsString('não configurada', $r['aviso']);
        Http::assertNothingSent();
    }

    public function test_separa_rua_numero_bairro_mesmo_sem_cidade(): void
    {
        $e = $this->servico()->local('Rua Doutor Bozano, 120, Centro');
        $this->assertSame('Rua Doutor Bozano', $e['logradouro']);
        $this->assertSame('120', $e['numero']);
        $this->assertSame('Centro', $e['bairro']);
        $this->assertSame('', $e['municipio']);
    }

    public function test_separa_municipio_com_hifen_e_cep_sem_numero(): void
    {
        $svc = $this->servico();
        $casos = [
            ['R. Cel. Benjamin Branco, nº 1173, Centro - RESERVA/PR - CEP', 'R. Cel. Benjamin Branco', '1173', 'Centro', 'RESERVA', 'PR', ''],
            ['R. Antônio Mourthe Sampaio, nº 302, AP A, Curiango - CURVELO/MG -', 'R. Antônio Mourthe Sampaio', '302', 'Curiango', 'CURVELO', 'MG', 'AP A'],
            ['Rua 7 de Setembro, 120, Centro, Santa Maria – RS, CEP', 'Rua 7 de Setembro', '120', 'Centro', 'Santa Maria', 'RS', ''],
        ];
        foreach ($casos as [$texto, $rua, $numero, $bairro, $cidade, $uf, $complemento]) {
            $r = $svc->local($texto);
            $this->assertSame([$rua, $numero, $bairro, $cidade, $uf, $complemento, ''], [
                $r['logradouro'], $r['numero'], $r['bairro'], $r['municipio'], $r['uf'], $r['complemento'], $r['cep'],
            ]);
        }
    }

    public function test_municipio_e_ibge_sao_identificados_mesmo_sem_cep_encontrado(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://viacep.com.br/ws/PR/*' => Http::response([])]);
        $svc = $this->servico();
        $texto = 'R. Cel. Benjamin Branco, nº 1173, Centro - RESERVA/PR - CEP';
        $r = $svc->completar(12, [2 => ['texto' => $texto, 'campos' => $svc->local($texto)]])[2];
        $this->assertSame('Reserva', $r['municipio']);
        $this->assertSame('PR', $r['uf']);
        $this->assertSame(app(\App\Services\Nfse\MunicipiosIbge::class)->porNome('Reserva', 'PR'), $r['codigo_municipio_ibge']);
        $this->assertNotEmpty($r['codigo_municipio_ibge']);
        $this->assertSame('', $r['cep']);
        Http::assertSent(fn (Request $req) => str_contains(rawurldecode($req->url()), '/PR/Reserva/'));
    }

    public function test_ia_extrai_cidade_e_uf_literais_sem_aceitar_inventadas(): void
    {
        config(['documentos.ia.gemini_modelos' => ['gemini-teste'], 'services.geoapify.key' => null]);
        Http::preventStrayRequests();
        Http::fake([
            'https://viacep.com.br/ws/PR/*' => Http::response([]),
            'https://generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(['linhas' => [
                    ['linha' => 2, 'municipio' => 'Reserva', 'uf' => 'PR', 'logradouro' => 'Rua das Flores', 'numero' => '120', 'bairro' => 'Centro'],
                    ['linha' => 3, 'municipio' => 'Curvelo', 'uf' => 'MG', 'logradouro' => 'Rua inventada', 'numero' => '999', 'bairro' => 'Inventado'],
                ]])]]]]],
            ]),
        ]);
        $svc = $this->servico('chave-teste');
        $a = 'Rua das Flores 120 Centro Reserva PR';
        $b = 'Rua do Sol 84';
        $r = $svc->completar(12, [2 => ['texto' => $a, 'campos' => $svc->local($a)], 3 => ['texto' => $b, 'campos' => $svc->local($b)]]);
        $this->assertSame('Reserva', $r[2]['municipio']);
        $this->assertSame('PR', $r[2]['uf']);
        $this->assertNotEmpty($r[2]['codigo_municipio_ibge']);
        $this->assertSame('', $r[3]['municipio']);
        $this->assertSame('', $r[3]['uf']);
        $this->assertSame('', $r[3]['codigo_municipio_ibge']);
    }
}
