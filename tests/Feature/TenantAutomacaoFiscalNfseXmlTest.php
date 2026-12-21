<?php

namespace Tests\Feature;

use App\Jobs\AutomacaoFiscal\BaixarDocumentoFiscalXmlJob;
use App\Jobs\AutomacaoFiscal\BaixarNfseXmlJob;
use App\Livewire\AutomacaoFiscal\ResumoFiscalDocumentos;
use App\Models\CertificadoDigital;
use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Models\EmpresaIntegracao;
use App\Models\EmpresasOperadora;
use App\Models\PortalIntegracao;
use App\Models\User;
use App\Services\AutomacaoFiscal\ConsultaAvulsa\ConsultaAvulsaCatalogo;
use App\Services\AutomacaoFiscal\ImportadorExtratoNfseService;
use App\Services\AutomacaoFiscal\NfseXmlDownloadService;
use App\Services\OperadoraStorage;
use Database\Seeders\PortaisIntegracaoSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class TenantAutomacaoFiscalNfseXmlTest extends TestCase
{
    use DatabaseTransactions;

    private EmpresasOperadora $operadora;
    private User $user;
    private Empresa $empresa;
    private PortalIntegracao $portal;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(PortaisIntegracaoSeeder::class);
        Storage::fake('local');

        $this->operadora = EmpresasOperadora::factory()->create();
        $this->user = User::factory()->create([
            'empresa_operadora_id' => $this->operadora->id,
            'role' => 'admin',
        ]);
        $this->empresa = Empresa::factory()->create([
            'empresa_operadora_id' => $this->operadora->id,
            'cnpj' => '16.679.526/0001-80',
            'nome' => 'Prestador NFS-e',
        ]);
        $this->portal = PortalIntegracao::query()->where('codigo', 'nfse_nacional')->firstOrFail();
        $this->actingAs($this->user);
    }

    public function test_importacao_enfileira_download_so_de_nfse_sem_xml(): void
    {
        config(['automacao_fiscal.fake_mode' => false]);
        Queue::fake();

        $this->criarIntegracaoComCertificado();

        $chaveNova = '43080031216679526000180000000000001726066074736113';
        $chaveJaBaixada = '43080031295070777000139000000000008626066548202908';

        DocumentoFiscal::create([
            'empresa_operadora_id' => $this->operadora->id,
            'empresa_id' => $this->empresa->id,
            'portal_integracao_id' => $this->portal->id,
            'tipo_documento' => 'nfse',
            'chave_acesso' => $chaveJaBaixada,
            'identificador_externo' => $chaveJaBaixada,
            'numero' => '18',
            'competencia' => '2026-06',
            'valor_total' => 10,
            'entrada_saida' => 'S',
            'origem' => 'nfse_nacional_extrato_txt',
            'xml_storage_path' => OperadoraStorage::put(
                'automacao-fiscal/nfse/'.$this->empresa->id,
                $chaveJaBaixada.'.xml',
                '<NFSe/>',
                $this->operadora->id
            ),
            'xml_baixado_em' => now(),
            'xml_fonte' => 'ws-sefin-nacional',
        ]);

        $path = $this->gravarExtrato([
            ['25/06/2026', '06/2026', '95591764000105', 'UFSM', 'Faxinal do Soturno/RS', '1.558,70', 'P100_GERADA', 'NFS-e emitida', 'emitidas', '17', $chaveNova],
            ['26/06/2026', '06/2026', '95591764000105', 'UFSM', 'Faxinal do Soturno/RS', '10,00', 'P100_GERADA', 'NFS-e emitida', 'emitidas', '18', $chaveJaBaixada],
        ]);

        app(ImportadorExtratoNfseService::class)->importarArquivo(
            $this->empresa,
            $path,
            'extratonfse.txt'
        );

        Queue::assertPushed(BaixarNfseXmlJob::class, 1);
        Queue::assertPushed(
            BaixarNfseXmlJob::class,
            fn (BaixarNfseXmlJob $job) => DocumentoFiscal::withoutGlobalScope('operadora')
                ->whereKey($job->documentoId)
                ->value('chave_acesso') === $chaveNova
        );
    }

    public function test_importacao_nao_enfileira_em_fake_mode(): void
    {
        config(['automacao_fiscal.fake_mode' => true]);
        Queue::fake();
        $this->criarIntegracaoComCertificado();

        $chave = '43080031216679526000180000000000001726066074736113';
        $path = $this->gravarExtrato([
            ['25/06/2026', '06/2026', '95591764000105', 'UFSM', 'Faxinal do Soturno/RS', '1.558,70', 'P100_GERADA', 'NFS-e emitida', 'emitidas', '17', $chave],
        ]);

        app(ImportadorExtratoNfseService::class)->importarArquivo(
            $this->empresa,
            $path,
            'extratonfse.txt'
        );

        Queue::assertNothingPushed();
    }

    public function test_resolve_certificado_nfse_substitui_vinculo_inativo_e_vencido(): void
    {
        $vencido = CertificadoDigital::create([
            'empresa_operadora_id' => $this->operadora->id,
            'empresa_id' => $this->empresa->id,
            'nome' => 'A1 antigo vencido',
            'tipo' => 'A1',
            'arquivo_path' => 'antigo.pfx',
            'senha_criptografada' => 'x',
            'ativo' => false,
            'valido_de' => now()->subYears(2),
            'valido_ate' => now()->subDay(),
        ]);

        $ativo = CertificadoDigital::create([
            'empresa_operadora_id' => $this->operadora->id,
            'empresa_id' => $this->empresa->id,
            'nome' => 'A1 atual',
            'tipo' => 'A1',
            'arquivo_path' => 'atual.pfx',
            'senha_criptografada' => 'x',
            'ativo' => true,
            'valido_de' => now()->subMonth(),
            'valido_ate' => now()->addYear(),
        ]);

        $integracao = EmpresaIntegracao::create([
            'empresa_operadora_id' => $this->operadora->id,
            'empresa_id' => $this->empresa->id,
            'portal_integracao_id' => $this->portal->id,
            'ativo' => true,
            'modo_autenticacao' => 'certificado_a1',
            'certificado_digital_id' => $vencido->id,
            'status_configuracao' => 'configurado',
        ]);

        $documento = DocumentoFiscal::create([
            'empresa_operadora_id' => $this->operadora->id,
            'empresa_id' => $this->empresa->id,
            'portal_integracao_id' => $this->portal->id,
            'tipo_documento' => 'nfse',
            'chave_acesso' => '43080031216679526000180000000000001726066074736113',
            'competencia' => '2026-06',
            'valor_total' => 1,
            'origem' => 'nfse_nacional_extrato_txt',
        ]);

        $resolvido = app(NfseXmlDownloadService::class)->resolverCertificadoEmpresa($documento);

        $this->assertNotNull($resolvido);
        $this->assertSame($ativo->id, $resolvido->id);
        $this->assertSame($ativo->id, $integracao->fresh()->certificado_digital_id);
    }

    public function test_botao_avulso_rejeita_nfe_no_fluxo_nfse_e_vice_versa(): void
    {
        Queue::fake();

        $nfse = DocumentoFiscal::create([
            'empresa_operadora_id' => $this->operadora->id,
            'empresa_id' => $this->empresa->id,
            'portal_integracao_id' => $this->portal->id,
            'tipo_documento' => 'nfse',
            'chave_acesso' => '43080031216679526000180000000000001726066074736113',
            'competencia' => '2026-06',
            'valor_total' => 1,
            'origem' => 'nfse_nacional_extrato_txt',
        ]);

        $nfe = DocumentoFiscal::create([
            'empresa_operadora_id' => $this->operadora->id,
            'empresa_id' => $this->empresa->id,
            'tipo_documento' => 'nfe',
            'modelo' => '55',
            'chave_acesso' => '43260616679526000180550100000003431735351222',
            'competencia' => '2026-06',
            'valor_total' => 1,
            'origem' => 'ecac_rs_extrato_txt',
        ]);

        $this->assertTrue(app(NfseXmlDownloadService::class)->chaveNfseValida($nfse));
        $this->assertFalse(app(NfseXmlDownloadService::class)->chaveNfseValida($nfe));

        Livewire::test(ResumoFiscalDocumentos::class)
            ->call('baixarXml', $nfe->id);

        Queue::assertNotPushed(BaixarNfseXmlJob::class);
        Queue::assertPushed(BaixarDocumentoFiscalXmlJob::class);
    }

    public function test_catalogo_avulsa_tem_xml_nfse_por_chave(): void
    {
        $tipo = ConsultaAvulsaCatalogo::porCodigo('xml_nfse_por_chave');
        $this->assertNotNull($tipo);
        $this->assertTrue(ConsultaAvulsaCatalogo::rolePodeAcessar('xml_nfse_por_chave', 'super_admin'));
    }

    public function test_download_com_senha_sem_certificado_nao_abre_navegador(): void
    {
        config(['automacao_fiscal.fake_mode' => false]);
        $doc = $this->documentoComAcessoPortal();
        $this->mock(\App\Services\Nfse\PortalWebNfseRunner::class)->shouldNotReceive('baixarXml');

        $this->assertFalse(app(NfseXmlDownloadService::class)->documentoElegivel($doc));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('CAPTCHA');
        app(NfseXmlDownloadService::class)->baixar($doc);
    }

    public function test_download_api_adn_quando_sefin_nao_suporta_chave(): void
    {
        config(['automacao_fiscal.fake_mode' => false]);
        $doc = $this->documentoComAcessoPortal();
        $certificado = $this->criarIntegracaoComCertificado();
        $chave = str_repeat('1', 45).'D0KS3';
        $doc->update(['chave_acesso' => $chave]);
        $xml = '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.$chave.'"/></NFSe>';
        $this->mock(\App\Services\Nfse\PortalWebNfseRunner::class)->shouldNotReceive('baixarXml');
        $this->mock(\App\Services\AutomacaoFiscal\Sefaz\NfseSefinNacionalClient::class, function ($mock) use ($chave, $xml, $certificado) {
            $mock->shouldReceive('normalizarChave')->once()->with($chave)->andReturn($chave);
            $mock->shouldReceive('montarUrl')->once()->with($chave)->andReturn('https://sefin.nfse.gov.br/SefinNacional/nfse/'.$chave);
            $mock->shouldReceive('baixarXmlPorChave')->once()->andThrow(new \App\Services\AutomacaoFiscal\Sefaz\NfseChaveNaoSuportadaException);
            $mock->shouldReceive('baixarXmlNoAdn')->once()->withArgs(fn ($key, $cnpj, $cert) =>
                $key === $chave && $cnpj === '16679526000180' && $cert->id === $certificado->id
            )->andReturn($xml);
        });

        $resultado = app(NfseXmlDownloadService::class)->baixar($doc);
        $this->assertSame(NfseXmlDownloadService::FONTE_ADN, $resultado['fonte']);
        $this->assertSame($xml, Storage::get($doc->fresh()->xml_storage_path));
    }

    public function test_acervo_prioriza_distribuicao_adn_antes_da_sefin(): void
    {
        config(['automacao_fiscal.fake_mode' => false]);
        $doc = $this->documentoComAcessoPortal();
        $certificado = $this->criarIntegracaoComCertificado();
        $xml = '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.$doc->chave_acesso.'"/></NFSe>';
        $this->mock(\App\Services\AutomacaoFiscal\Sefaz\NfseSefinNacionalClient::class, function ($mock) use ($doc, $certificado, $xml) {
            $mock->shouldReceive('baixarXmlNoAdn')->once()->withArgs(fn ($key, $cnpj, $cert) =>
                $key === $doc->chave_acesso && $cnpj === '16679526000180' && $cert->id === $certificado->id
            )->andReturn($xml);
            $mock->shouldNotReceive('baixarXmlPorChave');
        });
        $resultado = app(NfseXmlDownloadService::class)->baixar($doc, priorizarAdn: true);
        $this->assertSame(NfseXmlDownloadService::FONTE_ADN, $resultado['fonte']);
    }

    public function test_download_api_rejeita_xml_de_outra_chave(): void
    {
        config(['automacao_fiscal.fake_mode' => false]);
        $doc = $this->documentoComAcessoPortal();
        $this->criarIntegracaoComCertificado();
        $xml = '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.str_repeat('1', 50).'"/></NFSe>';
        $this->mock(\App\Services\Nfse\PortalWebNfseRunner::class)->shouldNotReceive('baixarXml');
        $this->mock(\App\Services\AutomacaoFiscal\Sefaz\NfseSefinNacionalClient::class, function ($mock) use ($doc, $xml) {
            $mock->shouldReceive('normalizarChave')->once()->andReturn($doc->chave_acesso);
            $mock->shouldReceive('montarUrl')->once()->andReturn('https://sefin.nfse.gov.br');
            $mock->shouldReceive('baixarXmlPorChave')->once()->andReturn($xml);
            $mock->shouldNotReceive('baixarXmlNoAdn');
        });

        try {
            app(NfseXmlDownloadService::class)->baixar($doc);
            $this->fail('XML de outra chave foi aceito.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('chave de acesso solicitada', $e->getMessage());
            $this->assertFalse($doc->fresh()->temXmlPersistido());
        }
    }

    public function test_automacao_reutiliza_xml_coletado_em_lote_adn_antes_de_consultar_sefin(): void
    {
        config(['automacao_fiscal.fake_mode' => false]);
        $doc = $this->documentoComAcessoPortal();
        $certificado = $this->criarIntegracaoComCertificado();
        $xml = '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.$doc->chave_acesso.'"><emit><CNPJ>16679526000180</CNPJ></emit></infNFSe></NFSe>';
        $acervo = new \App\Services\AutomacaoFiscal\Sefaz\NfseAdnAcervo($certificado, '16679526000180');
        $acervo->guardar($doc->chave_acesso, $xml);
        $this->mock(\App\Services\AutomacaoFiscal\Sefaz\NfseSefinNacionalClient::class)->shouldNotReceive('baixarXmlPorChave', 'baixarXmlNoAdn');

        $ret = app(NfseXmlDownloadService::class)->baixar($doc);
        $this->assertSame(NfseXmlDownloadService::FONTE_ADN, $ret['fonte']);
        $this->assertSame($xml, Storage::get($doc->fresh()->xml_storage_path));
    }

    private function documentoComAcessoPortal(): DocumentoFiscal
    {
        $acesso = new \App\Models\Nfse\AcessoEmissao([
            'modo' => 'senha_propria', 'canal' => 'portal', 'documento_prestador' => '16679526000180',
            'usuario_criptografado' => '16679526000180', 'senha_criptografada' => 'senha-fixture',
            'usuario_id' => $this->user->id, 'status_validacao' => 'pendente',
        ]);
        $acesso->empresa_operadora_id = $this->operadora->id;
        $acesso->empresa_id = $this->empresa->id;
        $acesso->save();
        return DocumentoFiscal::create([
            'empresa_operadora_id' => $this->operadora->id, 'empresa_id' => $this->empresa->id,
            'portal_integracao_id' => $this->portal->id, 'tipo_documento' => 'nfse',
            'chave_acesso' => '43080031216679526000180000000000001726066074736113',
            'competencia' => '2026-06', 'valor_total' => 1, 'origem' => 'nfse_nacional_extrato_txt',
        ]);
    }

    public function test_completa_endereco_por_xml_local_localizando_nome_sem_cpf_na_listagem(): void
    {
        $doc = $this->documentoComAcessoPortal();
        $tomador = new \App\Models\Nfse\Tomador(['documento' => '52998224725', 'nome' => 'Pessoa Teste', 'ativo' => true, 'numero' => '10']);
        $tomador->empresa_operadora_id = $this->operadora->id;
        $tomador->empresa_id = $this->empresa->id;
        $tomador->save();
        $doc->update(['entrada_saida' => 'S', 'nome_destinatario' => 'Pessoa Teste']);
        $xml = '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.$doc->chave_acesso.'"><emit><CNPJ>16679526000180</CNPJ></emit><DPS><infDPS><tpAmb>1</tpAmb><toma><CPF>52998224725</CPF><end><endNac><cMun>4308003</cMun><CEP>97220000</CEP></endNac><xLgr>Rua Teste</xLgr><nro>10</nro><xBairro>Centro</xBairro></end></toma></infDPS></DPS></infNFSe></NFSe>';
        app(NfseXmlDownloadService::class)->persistirXml($doc, $xml, 'portal-nacional-nfse');
        $this->mock(\App\Services\Nfse\PortalWebNfseRunner::class, fn ($mock) => $mock->shouldNotReceive('baixarXml'));
        $ret = app(\App\Services\Nfse\CompletarEnderecoTomadorNfse::class)->processar($this->operadora->id, $this->empresa->id, $this->user->id, $tomador->id);
        $this->assertSame('completo', $ret);
        $this->assertSame('97220000', $tomador->fresh()->cep);
        $this->assertSame('10', $tomador->fresh()->numero);
        $this->assertSame('52998224725', preg_replace('/\D/', '', $doc->fresh()->cnpj_destinatario));
    }

    public function test_busca_endereco_por_documento_sem_cadastrar_tomador(): void
    {
        $doc = $this->documentoComAcessoPortal();
        $doc->update(['entrada_saida' => 'S', 'cnpj_destinatario' => '52998224725']);
        $xml = '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.$doc->chave_acesso.'"><emit><CNPJ>16679526000180</CNPJ></emit><DPS><infDPS><tpAmb>1</tpAmb><toma><CPF>52998224725</CPF><end><endNac><cMun>4308003</cMun><CEP>97220000</CEP></endNac><xLgr>Rua Teste</xLgr><nro>10</nro><xBairro>Centro</xBairro></end></toma></infDPS></DPS></infNFSe></NFSe>';
        app(NfseXmlDownloadService::class)->persistirXml($doc, $xml, 'portal-nacional-nfse');
        $service = app(\App\Services\Nfse\CompletarEnderecoTomadorNfse::class);
        $ret = $service->processarDocumento($this->operadora->id, $this->empresa->id, $this->user->id, '52998224725', 'Pessoa Teste', ['numero' => '10']);
        $this->assertSame('completo', $ret['status']);
        $this->assertSame('97220000', $ret['endereco']['cep']);
        $this->assertNull($service->mesclarEnderecoPlanilha(['numero' => '99'], $ret['endereco']));
        $this->assertSame('10', $service->mesclarEnderecoPlanilha(['numero' => '10'], $ret['endereco'])['numero']);
        $this->assertFalse(\App\Models\Nfse\Tomador::daEmpresa($this->empresa)->where('documento', '52998224725')->exists());
        $this->assertSame('sem_identidade', $service->processarDocumento($this->operadora->id, $this->empresa->id, $this->user->id, '00000000000', '', [])['status']);
        $this->assertSame('sem_nota', $service->processarDocumento($this->operadora->id, $this->empresa->id, $this->user->id, '11144477735', 'Pessoa Teste', [])['status']);
        $this->assertSame('sem_permissao', $service->processarDocumento($this->operadora->id + 999999, $this->empresa->id, $this->user->id, '52998224725', 'Pessoa Teste', [])['status']);
    }

    public function test_completa_endereco_pela_visualizacao_quando_nao_ha_xml(): void
    {
        $doc = $this->documentoComAcessoPortal();
        $doc->update(['entrada_saida' => 'S', 'cnpj_destinatario' => '52998224725']);
        $tomador = new \App\Models\Nfse\Tomador(['documento' => '52998224725', 'nome' => 'Pessoa Teste', 'ativo' => true]);
        $tomador->empresa_operadora_id = $this->operadora->id;
        $tomador->empresa_id = $this->empresa->id;
        $tomador->save();
        $this->mock(\App\Services\Nfse\PortalWebNfseRunner::class, function ($mock) use ($doc) {
            $mock->shouldReceive('lerVisualizacao')->once()->withArgs(fn ($entrada) => ($entrada['chave'] ?? '') === $doc->chave_acesso)
                ->andReturn([
                    'code' => 'ACCESS_CONFIRMED', 'identityConfirmed' => true, 'representationConfirmed' => false,
                    'emitenteDocumento' => '16679526000180', 'tomadorDocumento' => '52998224725',
                    'endereco' => 'Rua Teste , 10 /casa , Centro , CEP 97220000 , Santa Maria/RS',
                ]);
            $mock->shouldNotReceive('baixarXml');
        });

        $ret = app(\App\Services\Nfse\CompletarEnderecoTomadorNfse::class)->processar($this->operadora->id, $this->empresa->id, $this->user->id, $tomador->id);

        $this->assertSame('completo', $ret);
        $tomador->refresh();
        $this->assertSame('97220000', $tomador->cep);
        $this->assertSame('Rua Teste', $tomador->logradouro);
        $this->assertSame('10', $tomador->numero);
        $this->assertSame('casa', $tomador->complemento);
        $this->assertSame('Centro', $tomador->bairro);
        $this->assertSame('4316907', $tomador->codigo_municipio_ibge);
        $this->assertSame('RS', $tomador->uf);
    }

    public function test_endereco_xml_recusa_homonimo_e_ambiente_homologacao(): void
    {
        $chave = '43080031216679526000180000000000001726066074736113';
        $xml = '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.$chave.'"><emit><CNPJ>16679526000180</CNPJ></emit><DPS><infDPS><tpAmb>1</tpAmb><toma><CPF>52998224725</CPF><end><endNac><cMun>4308003</cMun><CEP>97220000</CEP></endNac><xLgr>Rua Teste</xLgr><nro>10</nro><xBairro>Centro</xBairro></end></toma></infDPS></DPS></infNFSe></NFSe>';
        $service = app(\App\Services\Nfse\CompletarEnderecoTomadorNfse::class);
        $this->assertNull($service->extrair($xml, $chave, '11144477735', '16679526000180'));
        $this->assertNull($service->extrair($xml, $chave, '52998224725', '95591764000105'));
        $this->assertNull($service->extrair(str_replace('<tpAmb>1', '<tpAmb>2', $xml), $chave, '52998224725', '16679526000180'));
    }

    private function criarIntegracaoComCertificado(): CertificadoDigital
    {
        $path = OperadoraStorage::put(
            'automacao-fiscal/certificados',
            'cert-nfse.pfx',
            'conteudo-fake-pfx',
            $this->operadora->id
        );

        $certificado = CertificadoDigital::create([
            'empresa_operadora_id' => $this->operadora->id,
            'empresa_id' => $this->empresa->id,
            'nome' => 'A1 Empresa NFS-e',
            'tipo' => 'A1',
            'arquivo_path' => $path,
            'senha_criptografada' => 'senha-teste',
            'ativo' => true,
            'valido_ate' => now()->addYear(),
        ]);

        EmpresaIntegracao::create([
            'empresa_operadora_id' => $this->operadora->id,
            'empresa_id' => $this->empresa->id,
            'portal_integracao_id' => $this->portal->id,
            'ativo' => true,
            'modo_autenticacao' => 'certificado_a1',
            'certificado_digital_id' => $certificado->id,
            'status_configuracao' => 'configurado',
        ]);

        return $certificado;
    }

    /**
     * @param  list<list<string>>  $linhas
     */
    private function gravarExtrato(array $linhas): string
    {
        $header = 'dt_Geracao;Competencia;CNPJ_Contraparte;Nome_Contraparte;Municipio_Emissor;Valor_Servico;Sit;Sit_Label;Tipo;Numero;Chave_NFS-e';
        $body = implode("\n", array_map(fn (array $cols) => implode(';', $cols), $linhas));
        $path = sys_get_temp_dir().'/extratonfse-'.uniqid('', true).'.txt';
        file_put_contents($path, $header."\n".$body."\n");

        return $path;
    }
}
