<?php

namespace Tests\Unit;

use App\Services\Documentos\CredenciaisIaDocumentoService;
use App\Services\Nfse\MapeamentoIaPlanilhaNfse;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

class NfseMapeamentoIaPlanilhaTest extends TestCase
{
    private function service(): MapeamentoIaPlanilhaNfse
    {
        $credenciais = Mockery::mock(CredenciaisIaDocumentoService::class);
        $credenciais->shouldReceive('credenciais')->with(42)->andReturn(['gemini' => 'fixture', 'groq' => '']);
        config(['documentos.ia.gemini_modelos' => ['fixture']]);
        return new MapeamentoIaPlanilhaNfse($credenciais);
    }

    private function resposta(array $mapa): array
    {
        return ['candidates' => [['content' => ['parts' => [['text' => json_encode(['mapa' => $mapa])]]]]]];
    }

    public function test_mapeia_conteudo_sem_enviar_valores_reais(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://generativelanguage.googleapis.com/*' => Http::response($this->resposta(['coluna_nome' => 0, 'coluna_tomador' => 1, 'coluna_valor' => 2]))]);
        $r = $this->service()->sugerir(42, [
            'colunas' => ['Beneficiário', 'Identificação', 'Vlr. recebido'],
            'linhas' => [2 => ['Nome Privado', '52998224725', 'R$ 1.299,42']],
        ]);
        $this->assertSame('ia', $r['origem']);
        $this->assertSame(['coluna_nome' => 0, 'coluna_tomador' => 1, 'coluna_valor' => 2], $r['mapa']);
        Http::assertSent(function ($req) {
            $body = $req->body();
            return str_contains($body, 'cpf_cnpj_valido') && ! str_contains($body, '52998224725')
                && str_contains($body, 'valor_monetario') && ! str_contains($body, 'Nome Privado')
                && ! str_contains($body, '1.299,42');
        });
    }

    public function test_nome_ambiguo_fica_para_escolha_manual_mesmo_com_sugestao_da_ia(): void
    {
        Http::fake(['*' => Http::response($this->resposta(['coluna_nome' => 0]))]);
        $r = $this->service()->sugerir(42, [
            'colunas' => ['Nome completo', 'Cliente (contratante)', 'CPF', 'Valor pago'],
            'linhas' => [2 => ['Pessoa A', 'Pessoa B', '52998224725', 'R$ 100,00']],
        ]);

        $this->assertSame(['coluna_tomador' => 2, 'coluna_valor' => 3], $r['mapa']);
        Http::assertSentCount(1);
    }

    public function test_rejeita_indices_duplicados_inexistentes_e_campos_invalidos(): void
    {
        Http::fake(['*' => Http::response($this->resposta([
            'coluna_nome' => 0, 'coluna_descricao' => 0, 'coluna_tomador' => 1, 'coluna_valor' => 2,
            'coluna_cep' => 99, 'campo_invalido' => 3,
        ]))]);
        $r = $this->service()->sugerir(42, [
            'colunas' => ['Pessoa', 'Número', 'Pagamento', 'Extra'],
            'linhas' => [2 => ['Nome Privado', '1234', '99,00', 'x']],
        ]);
        $this->assertSame(['coluna_numero' => 1, 'coluna_valor' => 2], $r['mapa']);
    }

    public function test_falha_do_provedor_preserva_cabecalhos_reconhecidos(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $r = $this->service()->sugerir(42, ['colunas' => ['CPF', 'Valor', 'Extra'], 'linhas' => [2 => ['52998224725', '10,00', 'x']]]);
        $this->assertSame('cabecalho', $r['origem']);
        $this->assertSame(['coluna_tomador' => 0, 'coluna_valor' => 1], $r['mapa']);
        $this->assertNotEmpty($r['aviso']);
    }

    public function test_utiliza_groq_quando_gemini_falha(): void
    {
        $credenciais = Mockery::mock(CredenciaisIaDocumentoService::class);
        $credenciais->shouldReceive('credenciais')->with(42)->andReturn(['gemini' => 'fixture', 'groq' => 'fixture']);
        config(['documentos.ia.gemini_modelos' => ['fixture'], 'documentos.ia.groq_modelos' => ['fixture']]);
        Http::preventStrayRequests();
        Http::fake([
            'https://generativelanguage.googleapis.com/*' => Http::response([], 503),
            'https://api.groq.com/*' => Http::response(['choices' => [['message' => ['content' => '{"mapa":{"coluna_tomador":0,"coluna_valor":1}}']]]]),
        ]);
        $r = (new MapeamentoIaPlanilhaNfse($credenciais))->sugerir(42, [
            'colunas' => ['Identificação', 'Pagamento'],
            'linhas' => [2 => ['52998224725', '20,00']],
        ]);
        $this->assertSame('ia', $r['origem']);
        $this->assertSame(['coluna_tomador' => 0, 'coluna_valor' => 1], $r['mapa']);
        Http::assertSentCount(2);
    }
}
