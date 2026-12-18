<?php

namespace Tests\Feature;

use App\Livewire\Nfse\CentralEmissao;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Atividade;
use App\Models\Nfse\Nota;
use App\Models\User;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class NfseDocumentosAutorizadosTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private Nota $nota;
    private array $dados;

    protected function setUp(): void
    {
        parent::setUp();
        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $op->id, 'role' => 'admin', 'ativo' => true]));
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true, 'regime_tributario' => 'normal']);
        $t = $preparo->salvarTomador($this->empresa->id, null, ['documento' => '52998224725', 'nome' => 'Tomador', 'ativo' => true]);
        $s = $preparo->salvarServico($this->empresa->id, null, ['codigo' => '1', 'nome' => 'Serviço', 'descricao' => 'Serviço', 'codigo_tributacao_nacional' => '171901', 'ativo' => true]);
        $this->dados = ['tomador_id' => $t->id, 'servico_id' => $s->id, 'competencia' => '2026-12-16', 'descricao' => 'Rascunho para excluir', 'valor' => '10.00'];
        $this->nota = $preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), $this->dados);
        $this->nota->status = 'emitida';
        $this->nota->portal = ['estado' => 'emitida', 'chave' => str_repeat('1', 45).'D0KS3'];
        $this->nota->save();
        \Illuminate\Support\Facades\Storage::fake('local');
        session(['empresa_selecionada_id' => $this->empresa->id]);
    }

    private function xmlAssinado(): string
    {
        $key = $this->nota->portal['chave'];
        $cnpj = preg_replace('/\D/', '', $this->empresa->cnpj);
        $ns = 'http://www.w3.org/2000/09/xmldsig#';
        $canonical = 'http://www.w3.org/2001/10/xml-exc-c14n#WithComments';
        $doc = new \DOMDocument;
        $doc->loadXML('<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.$key.'"><nNFSe>57</nNFSe><cStat>100</cStat><dhProc>2026-12-16T16:05:34-03:00</dhProc><emit><CNPJ>'.$cnpj.'</CNPJ></emit><DPS><infDPS><tpAmb>1</tpAmb><dCompet>2026-12-16</dCompet><prest><CNPJ>'.$cnpj.'</CNPJ></prest><toma><CPF>52998224725</CPF></toma><valores><vServPrest><vServ>10.00</vServ></vServPrest></valores></infDPS></DPS></infNFSe></NFSe>');
        $inf = $doc->documentElement->firstChild;
        $digest = base64_encode(hash('sha256', $inf->C14N(true, true), true));
        $fragment = $doc->createDocumentFragment();
        $fragment->appendXML('<Signature xmlns="'.$ns.'"><SignedInfo><CanonicalizationMethod Algorithm="'.$canonical.'"/><SignatureMethod Algorithm="http://www.w3.org/2001/04/xmldsig-more#rsa-sha256"/><Reference URI="#NFS'.$key.'"><Transforms><Transform Algorithm="'.$ns.'enveloped-signature"/><Transform Algorithm="'.$canonical.'"/></Transforms><DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/><DigestValue>'.$digest.'</DigestValue></Reference></SignedInfo><SignatureValue/><KeyInfo><X509Data><X509Certificate/></X509Data></KeyInfo></Signature>');
        $doc->documentElement->appendChild($fragment);
        $xp = new \DOMXPath($doc); $xp->registerNamespace('s', $ns);
        $private = openssl_pkey_new(['private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'Fixture de integridade'], $private);
        $cert = openssl_csr_sign($csr, null, $private, 1);
        openssl_x509_export($cert, $pem);
        openssl_sign($xp->query('//s:SignedInfo')->item(0)->C14N(true, true), $signature, $private, OPENSSL_ALGO_SHA256);
        $xp->query('//s:SignatureValue')->item(0)->textContent = base64_encode($signature);
        $xp->query('//s:X509Certificate')->item(0)->textContent = preg_replace('/-----[^-]+-----|\s/', '', $pem);
        return $doc->saveXML();
    }

    public function test_preserva_xml_original_e_baixa_sem_acessar_portal(): void
    {
        $xml = $this->xmlAssinado();
        $this->mock(\App\Services\Nfse\ValidacaoPortalNfse::class)->shouldNotReceive('entradaParaConsulta');
        $docs = app(\App\Services\Nfse\DocumentosAutorizadosNfse::class);
        $docs->guardarOriginal($this->empresa, $this->nota, $xml);
        $this->assertSame($xml, $docs->xml($this->empresa, $this->nota, auth()->id()));
        $this->get(route('nfse.notas.xml', [$this->empresa->id, $this->nota->id]))->assertOk()
            ->assertHeader('Content-Type', 'application/xml; charset=UTF-8')->assertContent($xml);
        $this->mock(\App\Services\Nfse\PortalWebNfseRunner::class)->shouldNotReceive('lerVisualizacao');
        $this->get(route('nfse.notas.danfse', [$this->empresa->id, $this->nota->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertTrue(Atividade::where('acao', 'guardar_xml_autorizado')->where('registro_id', $this->nota->id)->exists());
    }

    public function test_automacao_reaproveita_xml_da_central_sem_certificado_ou_navegador(): void
    {
        config(['automacao_fiscal.fake_mode' => false]);
        $xml = $this->xmlAssinado();
        app(\App\Services\Nfse\DocumentosAutorizadosNfse::class)->guardarOriginal($this->empresa, $this->nota, $xml);
        $chave = $this->nota->portal['chave'];
        $doc = new \App\Models\DocumentoFiscal([
            'empresa_id' => $this->empresa->id, 'tipo_documento' => 'nfse',
            'chave_acesso' => $chave, 'competencia' => '2026-12', 'valor_total' => 10,
            'entrada_saida' => 'S', 'origem' => 'nfse_nacional_extrato_txt',
        ]);
        $doc->empresa_operadora_id = $this->empresa->empresa_operadora_id;
        $doc->save();
        $this->mock(\App\Services\Nfse\PortalWebNfseRunner::class)->shouldNotReceive('baixarXml');
        $this->mock(\App\Services\AutomacaoFiscal\Sefaz\NfseSefinNacionalClient::class)->shouldNotReceive('baixarXmlPorChave', 'baixarXmlNoAdn');
        $service = app(\App\Services\AutomacaoFiscal\NfseXmlDownloadService::class);
        $this->assertTrue($service->documentoElegivel($doc));
        $ret = $service->baixar($doc);
        $this->assertSame(\App\Services\AutomacaoFiscal\NfseXmlDownloadService::FONTE_CENTRAL, $ret['fonte']);
        $this->assertSame($xml, \Illuminate\Support\Facades\Storage::get($doc->fresh()->xml_storage_path));
    }

    public function test_importacao_na_automacao_disponibiliza_xml_e_pdf_na_central_sem_certificado(): void
    {
        $xml = $this->xmlAssinado();
        $doc = \App\Models\DocumentoFiscal::create([
            'empresa_operadora_id' => $this->empresa->empresa_operadora_id,
            'empresa_id' => $this->empresa->id, 'tipo_documento' => 'nfse',
            'chave_acesso' => $this->nota->portal['chave'], 'competencia' => '2026-12',
            'valor_total' => 10, 'entrada_saida' => 'S', 'origem' => 'nfse_nacional_extrato_txt',
        ]);
        $this->mock(\App\Services\Nfse\ValidacaoPortalNfse::class)->shouldNotReceive('entradaParaConsulta');
        $this->mock(\App\Services\AutomacaoFiscal\Sefaz\NfseSefinNacionalClient::class)->shouldNotReceive('baixarXmlPorChave', 'baixarXmlNoAdn');

        $service = app(\App\Services\AutomacaoFiscal\NfseXmlDownloadService::class);
        try {
            $service->importarXml($doc, str_replace('<nNFSe>57</nNFSe>', '<nNFSe>99</nNFSe>', $xml));
            $this->fail('XML adulterado foi aceito.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('assinatura', $e->getMessage());
        }
        $this->assertFalse($doc->fresh()->temXmlPersistido());

        $service->importarXml($doc, $xml);
        $this->assertSame('importacao-xml-nfse', $doc->fresh()->xml_fonte);
        $this->assertSame($xml, \Illuminate\Support\Facades\Storage::get($doc->fresh()->xml_storage_path));
        $this->get(route('nfse.notas.xml', [$this->empresa->id, $this->nota->id]))->assertOk()->assertContent($xml);
        $this->get(route('nfse.notas.danfse', [$this->empresa->id, $this->nota->id]))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_rejeita_xml_sem_assinatura_ou_adulterado(): void
    {
        $xml = str_replace('<nNFSe>57</nNFSe>', '<nNFSe>58</nNFSe>', $this->xmlAssinado());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('assinatura');
        app(\App\Services\Nfse\DocumentosAutorizadosNfse::class)->guardarOriginal($this->empresa, $this->nota, $xml);
    }

    public function test_rejeita_xml_de_outro_valor(): void
    {
        $xml = str_replace('<vServ>10.00</vServ>', '<vServ>20.00</vServ>', $this->xmlAssinado());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('não corresponde');
        app(\App\Services\Nfse\DocumentosAutorizadosNfse::class)->guardarOriginal($this->empresa, $this->nota, $xml);
    }

    public function test_nao_aceita_arquivo_com_doctype(): void
    {
        $this->expectException(\RuntimeException::class);
        app(\App\Services\Nfse\DocumentosAutorizadosNfse::class)->guardarOriginal($this->empresa, $this->nota, '<!DOCTYPE NFSe [<!ENTITY x SYSTEM "file:///etc/passwd">]><NFSe/>');
    }

    public function test_outro_escritorio_nao_pode_baixar_documento(): void
    {
        $docs = app(\App\Services\Nfse\DocumentosAutorizadosNfse::class);
        $docs->guardarOriginal($this->empresa, $this->nota, $this->xmlAssinado());
        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $op->id, 'role' => 'admin', 'ativo' => true]));
        $this->get(route('nfse.notas.xml', [$this->empresa->id, $this->nota->id]))->assertForbidden();
    }

    public function test_tela_oferece_importacao_e_download_local(): void
    {
        Livewire::test(CentralEmissao::class)->call('mudarAba', 'notas')->call('abrirNota', $this->nota->id)
            ->assertSee('Importar XML autorizado')->assertSee(route('nfse.notas.xml', [$this->empresa->id, $this->nota->id]));
    }
    public function test_falha_e2406_mostra_orientacao_nos_dois_downloads(): void
    {
        $this->mock(\App\Services\Nfse\DocumentosAutorizadosNfse::class)->shouldReceive('xml')->twice()
            ->andThrow(new \App\Services\AutomacaoFiscal\Sefaz\NfseChaveNaoSuportadaException);
        $this->mock(\App\Services\AutomacaoFiscal\NfseDanfseGenerator::class)->shouldNotReceive('gerarPdf');
        foreach (['nfse.notas.xml', 'nfse.notas.danfse'] as $route) {
            $this->get(route($route, [$this->empresa->id, $this->nota->id]))->assertStatus(422)
                ->assertSee('E2406')->assertSee('Importe o XML original autorizado')
                ->assertSee('para importar o XML autorizado')->assertDontSee('Oops!');
        }
    }

    public function test_atalho_da_falha_abre_a_nota_correta(): void
    {
        Livewire::withQueryParams(['aba' => 'notas', 'nota' => (string) $this->nota->id])
            ->test(CentralEmissao::class)->assertSet('notaId', $this->nota->id)->assertSee('Importar XML autorizado');
    }

}
