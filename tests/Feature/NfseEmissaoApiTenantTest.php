<?php

namespace Tests\Feature;

use App\Models\CertificadoDigital;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\DpsLocal;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Tomador;
use App\Models\User;
use App\Services\AutomacaoFiscal\CertificadoDigitalService;
use App\Livewire\Nfse\Conferencia;
use App\Services\Nfse\AcessoEmissaoNfse;
use App\Services\Nfse\CepRejeitadoNfse;
use App\Services\Nfse\ConferenciaNfse;
use App\Services\Nfse\Dps\GeradorDps;
use App\Services\Nfse\Dps\TransporteSefinRestrita;
use App\Services\Nfse\EmissaoApiNfse;
use App\Services\Nfse\EmissaoLoteNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class NfseEmissaoApiTenantTest extends TestCase
{
    use DatabaseTransactions;

    private const DOCUMENTO = '11222333000181';
    private const PROCURADOR = '52998224725';
    private const CHAVE = '43080031211222333000181000000000001726066074736113';

    private Empresa $empresa;
    private Nota $nota;
    private CertificadoDigital $certificado;
    private string $publico = '';

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'cnpj' => self::DOCUMENTO, 'codigo_municipio_ibge' => '4308003', 'ativo' => true]);
        $this->actingAs(User::factory()->admin()->create(['empresa_operadora_id' => $op->id, 'ativo' => true]));
        session(['empresa_selecionada_id' => $this->empresa->id]);

        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'Procurador teste'], $key, ['digest_alg' => 'sha256']), null, $key, 1, ['digest_alg' => 'sha256']);
        openssl_pkey_export($key, $privado);
        openssl_x509_export($cert, $this->publico);
        // Certificado do escritório (procurador): sem empresa vinculada e titular diferente do prestador.
        $this->certificado = CertificadoDigital::create(['empresa_operadora_id' => $op->id, 'empresa_id' => null, 'nome' => 'A1 escritório', 'tipo' => 'A1',
            'arquivo_path' => 'teste-inexistente.pfx', 'senha_criptografada' => 'teste', 'documento_titular' => self::PROCURADOR,
            'fingerprint' => openssl_x509_fingerprint($cert, 'sha256'), 'ativo' => true, 'valido_de' => now()->subDay(), 'valido_ate' => now()->addYear()]);
        $pem = $this->createMock(CertificadoDigitalService::class);
        $pem->method('extrairPem')->willReturn(['cert' => $this->publico, 'key' => $privado]);
        $this->app->instance(CertificadoDigitalService::class, $pem);

        $p = app(PreparacaoNfse::class);
        $p->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true, 'regime_tributario' => 'simples_nacional', 'serie_dps' => '1']);
        app(AcessoEmissaoNfse::class)->salvar($this->empresa->id, ['modo' => 'certificado_representante', 'canal' => 'api', 'certificado_digital_id' => $this->certificado->id]);
        $this->nota = $this->criarNotaEmLote();
    }

    private function criarNotaEmLote(array $tributacao = [], string $tomador = self::PROCURADOR, bool $emLote = true): Nota
    {
        $p = app(PreparacaoNfse::class);
        $t = $p->salvarTomador($this->empresa->id, null, ['documento' => $tomador, 'nome' => 'Tomador teste', 'cep' => '96810000',
            'logradouro' => 'Rua A', 'numero' => '10', 'bairro' => 'Centro', 'codigo_municipio_ibge' => '4308003', 'uf' => 'RS', 'ativo' => true]);
        $s = $p->salvarServico($this->empresa->id, null, ['codigo' => 'S'.Str::random(4), 'nome' => 'Serviço', 'descricao' => 'Serviço',
            'codigo_tributacao_nacional' => '170101', 'codigo_tributacao_municipal' => '001', 'nbs' => '113022100', 'ativo' => true]);
        $nota = $p->salvarRascunho($this->empresa->id, (string) Str::uuid(), ['tomador_id' => $t->id, 'servico_id' => $s->id,
            'competencia' => '2026-12-01', 'descricao' => 'Serviço', 'valor' => '100.01', 'tributacao' => $tributacao + [
                'municipio_prestacao' => '4308003', 'regApTribSN' => '1', 'ibscbs' => '1', 'ind_op' => '100301', 'cst' => '000',
                'cclass_trib' => '000001', 'iss_retido' => '0', 'regime_especial' => '0',
                'percentual_federal' => '13.45', 'percentual_estadual' => '0', 'percentual_municipal' => '4.04']])->refresh();
        if ($emLote) {
            app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-12', [$nota->id => $nota->versao], '');
        }

        return $nota->refresh();
    }

    private function emitir(Nota $nota): void
    {
        $nota->refresh();
        app(EmissaoLoteNfse::class)->iniciar($this->empresa->id, $nota->lote_id, $nota->id, $nota->versao);
        $lote = Lote::daEmpresa($this->empresa)->findOrFail($nota->lote_id);
        app(EmissaoLoteNfse::class)->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $nota->id, $lote->emissao['token']);
    }

    /** NFS-e no formato da SEFIN: DPS enviada dentro de infNFSe e assinatura XMLDSig exc-c14n com certificado do ambiente. */
    private function nfseAssinadaSefin(string $dpsXml, string $cn = 'APP1.PRODUCAO.NFSE.GOV.BR'): string
    {
        $dps = new \DOMDocument;
        $dps->loadXML($dpsXml, LIBXML_NONET);
        $doc = new \DOMDocument;
        $doc->loadXML('<NFSe versao="1.01" xmlns="'.GeradorDps::NS.'"><infNFSe Id="NFS'.self::CHAVE.'"><nNFSe>34</nNFSe><cStat>100</cStat>'
            .'<emit><CNPJ>'.self::DOCUMENTO.'</CNPJ></emit>'.$dps->saveXML($dps->documentElement).'</infNFSe></NFSe>', LIBXML_NONET);
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => $cn, 'organizationName' => 'ICP-Brasil'], $key, ['digest_alg' => 'sha256']), null, $key, 1, ['digest_alg' => 'sha256']);
        openssl_x509_export($cert, $pem);
        $ds = 'http://www.w3.org/2000/09/xmldsig#';
        $exc = 'http://www.w3.org/2001/10/xml-exc-c14n#WithComments';
        $inf = $doc->documentElement->firstChild;
        $digest = base64_encode(hash('sha256', $inf->C14N(true, true), true));
        $assinatura = $doc->createElementNS($ds, 'Signature');
        $doc->documentElement->appendChild($assinatura);
        $fragmento = $doc->createDocumentFragment();
        $fragmento->appendXML('<SignedInfo xmlns="'.$ds.'"><CanonicalizationMethod Algorithm="'.$exc.'"/>'
            .'<SignatureMethod Algorithm="http://www.w3.org/2001/04/xmldsig-more#rsa-sha256"/><Reference URI="#NFS'.self::CHAVE.'"><Transforms>'
            .'<Transform Algorithm="http://www.w3.org/2000/09/xmldsig#enveloped-signature"/><Transform Algorithm="'.$exc.'"/></Transforms>'
            .'<DigestMethod Algorithm="http://www.w3.org/2001/04/xmlenc#sha256"/><DigestValue>'.$digest.'</DigestValue></Reference></SignedInfo>');
        $assinatura->appendChild($fragmento);
        openssl_sign($assinatura->firstChild->C14N(true, true), $valor, $key, OPENSSL_ALGO_SHA256);
        $assinatura->appendChild($doc->createElementNS($ds, 'SignatureValue', base64_encode($valor)));
        $assinatura->appendChild($doc->createElementNS($ds, 'KeyInfo'))->appendChild($doc->createElementNS($ds, 'X509Data'))
            ->appendChild($doc->createElementNS($ds, 'X509Certificate', preg_replace('/-----[A-Z ]+-----|\s+/', '', $pem)));

        return $doc->saveXML();
    }

    private function retornoAutorizado(string $dpsXml, int $http = 201): array
    {
        $dom = new \DOMDocument;
        $dom->loadXML($dpsXml, LIBXML_NONET);
        $nfse = '<NFSe xmlns="'.GeradorDps::NS.'"><infNFSe Id="NFS'.self::CHAVE.'"><nNFSe>17</nNFSe><cStat>100</cStat><emit><CNPJ>'.self::DOCUMENTO.'</CNPJ></emit>'
            .$dom->saveXML($dom->documentElement).'</infNFSe></NFSe>';

        // Formato real da SEFIN em produção: idDps traz o Id da NFS-e, não o da DPS.
        return ['http' => $http, 'body' => json_encode(['tipoAmbiente' => 1, 'idDps' => 'NFS'.self::CHAVE,
            'chaveAcesso' => self::CHAVE, 'nfseXmlGZipB64' => base64_encode(gzencode($nfse))])];
    }

    public function test_emite_em_producao_com_certificado_do_procurador_e_grupo_ibscbs(): void
    {
        app(EmissaoApiNfse::class)->inicializarNumeracao($this->empresa->id, '41');
        $enviado = null;
        $mock = $this->createMock(TransporteSefinRestrita::class);
        $mock->expects($this->once())->method('enviar')->willReturnCallback(function (string $xml, CertificadoDigital $c, int $ambiente) use (&$enviado) {
            $this->assertSame(1, $ambiente);
            $this->assertSame($this->certificado->id, $c->id);
            $enviado = $xml;

            return $this->retornoAutorizado($xml);
        });
        $this->app->instance(TransporteSefinRestrita::class, $mock);

        $this->emitir($this->nota);

        $nota = $this->nota->refresh();
        $this->assertSame('emitida', $nota->status);
        $this->assertSame(self::CHAVE, $nota->portal['chave']);
        $this->assertSame('17', $nota->portal['numero_nfse']);
        $this->assertSame('api', $nota->portal['canal']);
        $dps = DpsLocal::daEmpresa($this->empresa)->where('ambiente', 1)->sole();
        $this->assertSame('autorizada', $dps->status);
        $this->assertSame(42, $dps->numero);
        $this->assertSame(42, app(EmissaoApiNfse::class)->numeracao($this->empresa)->ultimo_numero);
        $this->assertSame('emitida', Lote::find($nota->lote_id)->emissao['itens'][$nota->id]['status']);
        // XML real validado pelo XSD oficial: produção, prestador no XML e assinatura do procurador.
        $doc = new \DOMDocument;
        $doc->loadXML($enviado);
        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('n', GeradorDps::NS);
        $xp->registerNamespace('s', 'http://www.w3.org/2000/09/xmldsig#');
        $this->assertSame('1', $xp->evaluate('string(//n:infDPS/n:tpAmb)'));
        // Leiaute 1.01 da API de produção (resources/nfse/xsd/producao), igual às notas autorizadas até 27/11/2026.
        $this->assertSame('1.01', $doc->documentElement->getAttribute('versao'));
        // dhEmi recuado para tolerar o relógio da SEFIN atrasado (E0008).
        $this->assertLessThanOrEqual(now()->subSeconds(59)->getTimestamp(), strtotime($xp->evaluate('string(//n:dhEmi)')));
        $this->assertSame(0.0, $xp->evaluate('count(/n:DPS/n:infDPS/n:finNFSe | /n:DPS/n:infDPS/n:indDest)'));
        $this->assertSame('0', $xp->evaluate('string(//n:IBSCBS/n:finNFSe)'));
        $this->assertSame('0', $xp->evaluate('string(//n:IBSCBS/n:indDest)'));
        $this->assertSame(self::DOCUMENTO, $xp->evaluate('string(//n:prest/n:CNPJ)'));
        $this->assertSame('100301', $xp->evaluate('string(//n:IBSCBS/n:cIndOp)'));
        $this->assertSame('000001', $xp->evaluate('string(//n:IBSCBS/n:valores/n:trib/n:gIBSCBS/n:cClassTrib)'));
        $this->assertSame('13.45', $xp->evaluate('string(//n:pTotTribFed)'));
        // Serviço com NBS: no leiaute de produção, cNBS vem depois de xDescServ.
        $this->assertSame('113022100', $xp->evaluate('string(//n:cServ/n:cNBS)'));
        $this->assertSame('xDescServ', $xp->query('//n:cServ/n:cNBS')->item(0)->previousSibling->localName);
        $this->assertSame(preg_replace('/-----[A-Z ]+-----|\s+/', '', $this->publico), $xp->evaluate('string(//s:X509Certificate)'));
    }

    public function test_momento_de_emissao_recua_sem_sair_do_dia_da_competencia(): void
    {
        $this->travelTo(new \DateTimeImmutable('2026-12-23 10:00:30', new \DateTimeZone(config('app.timezone'))));
        $this->assertSame('2026-12-23 09:59:30', EmissaoApiNfse::momentoEmissao('2026-12-23')->format('Y-m-d H:i:s'));
        $this->travelTo(new \DateTimeImmutable('2026-12-23 00:00:30', new \DateTimeZone(config('app.timezone'))));
        $this->assertSame('2026-12-23 00:00:00', EmissaoApiNfse::momentoEmissao('2026-12-23')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-22 23:59:30', EmissaoApiNfse::momentoEmissao('2026-12-01')->format('Y-m-d H:i:s'));
    }

    public function test_falha_de_comunicacao_bloqueia_reenvio_e_consulta_confirma_emissao(): void
    {
        app(EmissaoApiNfse::class)->inicializarNumeracao($this->empresa->id, '0');
        $enviado = null;
        $mock = $this->createMock(TransporteSefinRestrita::class);
        $mock->expects($this->once())->method('enviar')->willReturnCallback(function (string $xml) use (&$enviado) {
            $enviado = $xml;
            throw new RuntimeException('timeout simulado');
        });
        $mock->expects($this->once())->method('consultarDps')->willReturnCallback(fn ($id, $c, $ambiente) => ['http' => 200,
            'body' => json_encode(['idDps' => $id, 'chaveAcesso' => self::CHAVE])]);
        $mock->expects($this->once())->method('consultarNfse')->willReturnCallback(function () use (&$enviado) {
            return $this->retornoAutorizado($enviado, 200);
        });
        $this->app->instance(TransporteSefinRestrita::class, $mock);

        $this->emitir($this->nota);
        $nota = $this->nota->refresh();
        $this->assertSame('em_lote', $nota->status);
        $this->assertSame('incerta', $nota->portal['estado']);
        $this->assertSame('incerta', Lote::find($nota->lote_id)->emissao['itens'][$nota->id]['status']);
        $this->assertFalse(EmissaoLoteNfse::podeEmitirNota(Lote::find($nota->lote_id), $nota));

        $nota = app(EmissaoApiNfse::class)->reconciliar($this->empresa->id, $nota->id);
        $this->assertSame('emitida', $nota->status);
        $this->assertSame(self::CHAVE, $nota->portal['chave']);
        $lote = Lote::find($nota->lote_id);
        $this->assertSame('emitida', $lote->emissao['itens'][$nota->id]['status']);
        $this->assertSame('concluido', $lote->status);
    }

    public function test_rejeicao_permite_nova_tentativa_com_outro_numero(): void
    {
        app(EmissaoApiNfse::class)->inicializarNumeracao($this->empresa->id, '0');
        $numeros = [];
        $mock = $this->createMock(TransporteSefinRestrita::class);
        $mock->expects($this->exactly(2))->method('enviar')->willReturnCallback(function (string $xml) use (&$numeros) {
            preg_match('~<nDPS>(\d+)</nDPS>~', $xml, $m);
            $numeros[] = $m[1];

            return count($numeros) === 1
                ? ['http' => 400, 'body' => json_encode(['erros' => [['codigo' => 'E0718', 'descricao' => 'Contribuinte sem <b>procuração</b> para o serviço.', 'complemento' => 'Detalhe técnico.']]])]
                : $this->retornoAutorizado($xml);
        });
        $this->app->instance(TransporteSefinRestrita::class, $mock);

        $this->emitir($this->nota);
        $nota = $this->nota->refresh();
        $this->assertSame('erro', $nota->portal['estado']);
        $this->assertStringContainsString('E0718: Contribuinte sem procuração para o serviço. (Detalhe técnico.)', $nota->portal['mensagem']);
        $this->assertSame('erro', Lote::find($nota->lote_id)->emissao['itens'][$nota->id]['status']);

        $this->emitir($nota);
        $this->assertSame(['1', '2'], $numeros);
        $this->assertSame('emitida', $this->nota->refresh()->status);
        $this->assertSame('autorizada', DpsLocal::daEmpresa($this->empresa)->where('ambiente', 1)->sole()->status);
    }

    public function test_autorizacao_nao_conferida_fica_incerta_e_xml_oficial_registra_a_nota(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        app(EmissaoApiNfse::class)->inicializarNumeracao($this->empresa->id, '6');
        $enviado = null;
        $mock = $this->createMock(TransporteSefinRestrita::class);
        $mock->expects($this->once())->method('enviar')->willReturnCallback(function (string $xml) use (&$enviado) {
            $enviado = $xml;
            // Resposta 201 que não passa na conferência local.
            return ['http' => 201, 'body' => json_encode(['tipoAmbiente' => 1, 'idDps' => 'DPS-DIVERGENTE', 'chaveAcesso' => self::CHAVE])];
        });
        $this->app->instance(TransporteSefinRestrita::class, $mock);

        $this->emitir($this->nota);
        $nota = $this->nota->refresh();
        $this->assertSame('incerta', $nota->portal['estado']);
        $this->assertStringContainsString('autorizou a nota (HTTP 201)', $nota->portal['mensagem']);
        $this->assertStringContainsString('Chave informada: '.self::CHAVE, $nota->portal['mensagem']);
        $this->assertCount(1, \Illuminate\Support\Facades\Storage::disk('local')->allFiles());
        $this->assertFalse(EmissaoLoteNfse::podeEmitirNota(Lote::find($nota->lote_id), $nota));

        $api = app(EmissaoApiNfse::class);
        $oficial = $this->nfseAssinadaSefin($enviado);
        // Adulterado depois de assinado, assinado por certificado de outro ambiente ou com DPS de outra transmissão: recusado.
        foreach ([str_replace('<nNFSe>34</nNFSe>', '<nNFSe>35</nNFSe>', $oficial), $this->nfseAssinadaSefin($enviado, 'APP1.HOMOLOGACAO.NFSE.GOV.BR'),
            $this->nfseAssinadaSefin(str_replace('<nDPS>7</nDPS>', '<nDPS>8</nDPS>', $enviado))] as $invalido) {
            try {
                $api->registrarXmlAutorizado($this->empresa->id, $nota->id, $invalido);
                $this->fail('XML inválido registrado.');
            } catch (ValidationException) {
            }
        }
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'role' => 'operador', 'ativo' => true]));
        try {
            $api->registrarXmlAutorizado($this->empresa->id, $nota->id, $oficial);
            $this->fail('Operador registrou o XML.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertSame('em_lote', $nota->refresh()->status);

        $this->actingAs(User::factory()->admin()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'ativo' => true]));
        $nota = $api->registrarXmlAutorizado($this->empresa->id, $nota->id, $oficial);
        $this->assertSame('emitida', $nota->status);
        $this->assertSame(self::CHAVE, $nota->portal['chave']);
        $this->assertSame('34', $nota->portal['numero_nfse']);
        $this->assertSame('autorizada', DpsLocal::daEmpresa($this->empresa)->where('ambiente', 1)->sole()->status);
        $this->assertSame('emitida', Lote::find($nota->lote_id)->emissao['itens'][$nota->id]['status']);
    }

    /** Evento oficial devolvido pela SEFIN contendo o pedido transmitido. */
    private function retornoEvento(string $pedido, int $http = 201): array
    {
        $dom = new \DOMDocument;
        $dom->loadXML($pedido, LIBXML_NONET);
        $evento = '<evento versao="1.01" xmlns="'.GeradorDps::NS.'"><infEvento Id="EVT'.self::CHAVE.'101101001"><verAplic>SefinNacional_1.6.0</verAplic>'
            .'<ambGer>2</ambGer><nSeqEvento>1</nSeqEvento><dhProc>2026-12-23T16:00:00-03:00</dhProc><nDFSe>99</nDFSe>'
            .$dom->saveXML($dom->documentElement).'</infEvento></evento>';

        return ['http' => $http, 'body' => json_encode(['tipoAmbiente' => 1, 'versaoAplicativo' => 'SefinNacional_1.6.0',
            'dataHoraProcessamento' => '2026-12-23T16:00:00-03:00', 'eventoXmlGZipB64' => base64_encode(gzencode($evento))])];
    }

    private function emitirAutorizada(TransporteSefinRestrita $mock): Nota
    {
        $mock->method('enviar')->willReturnCallback(fn (string $xml) => $this->retornoAutorizado($xml));
        $this->app->instance(TransporteSefinRestrita::class, $mock);
        app(EmissaoApiNfse::class)->inicializarNumeracao($this->empresa->id, '6');
        $this->emitir($this->nota);
        $this->assertSame('emitida', $this->nota->refresh()->status);

        return $this->nota;
    }

    public function test_cancela_nfse_emitida_pela_api_com_evento_oficial(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $mock = $this->createMock(TransporteSefinRestrita::class);
        $pedido = null;
        $mock->expects($this->once())->method('registrarEvento')->willReturnCallback(function (string $chave, string $xml, CertificadoDigital $c, int $ambiente) use (&$pedido) {
            $this->assertSame([self::CHAVE, 1, $this->certificado->id], [$chave, $ambiente, $c->id]);
            $pedido = $xml;

            return $this->retornoEvento($xml);
        });
        $nota = $this->emitirAutorizada($mock);
        $servico = app(\App\Services\Nfse\CancelamentoApiNfse::class);
        $this->assertTrue(\App\Services\Nfse\CancelamentoApiNfse::podeCancelar($nota));

        foreach ([['3', 'Nota emitida em duplicidade por teste'], ['1', 'curta'], ['1', 'Nota emitida com “aspas” curvas']] as [$motivo, $texto]) {
            try {
                $servico->cancelar($this->empresa->id, $nota->id, $motivo, $texto);
                $this->fail('Pedido inválido aceito.');
            } catch (ValidationException) {
            }
        }
        $operador = User::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'role' => 'operador', 'ativo' => true]);
        $admin = auth()->user();
        $this->actingAs($operador);
        try {
            $servico->cancelar($this->empresa->id, $nota->id, '1', 'Nota de teste de integração');
            $this->fail('Operador cancelou a NFS-e.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)->call('mudarAba', 'notas')
            ->assertDontSee('Cancelar NFS-e')->call('abrirCancelamentoNfse', $nota->id)->assertForbidden();
        $this->actingAs($admin);

        // Pela Central: botão na listagem, modal com motivo e justificativa, envio e confirmação.
        \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)->call('mudarAba', 'notas')->set('dataInicialNota', '2026-12-01')
            ->assertSee('Cancelar NFS-e')->call('abrirCancelamentoNfse', $nota->id)
            ->assertSee('não pode ser desfeito')->assertSet('cancelamentoNotaId', $nota->id)
            ->set('cancelamentoMotivo', '9')->set('cancelamentoJustificativa', '  Nota de teste   de integração ')
            ->call('cancelarNfseApi')->assertHasNoErrors()->assertSet('cancelamentoNotaId', null)
            ->assertSee('NFS-e cancelada')->assertDontSee('Cancelar NFS-e');
        $nota->refresh();
        $this->assertSame('cancelada', $nota->portal['cancelamento']['estado']);
        $this->assertSame('NFS-e cancelada', $nota->situacaoOperacional());
        $this->assertSame('emitida', $nota->status);
        $this->assertSame('EVT'.self::CHAVE.'101101001', $nota->portal['cancelamento']['evento_id']);
        $this->assertFalse(\App\Services\Nfse\CancelamentoApiNfse::podeCancelar($nota));

        // Pedido oficial: autor é o prestador, assinado pelo procurador e válido no XSD de produção.
        $doc = new \DOMDocument;
        $doc->loadXML($pedido);
        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('n', GeradorDps::NS);
        $xp->registerNamespace('s', 'http://www.w3.org/2000/09/xmldsig#');
        $this->assertSame('PRE'.self::CHAVE.'101101', $xp->evaluate('string(/n:pedRegEvento/n:infPedReg/@Id)'));
        $this->assertSame(self::DOCUMENTO, $xp->evaluate('string(/n:pedRegEvento/n:infPedReg/n:CNPJAutor)'));
        $this->assertSame(['1', '9', 'Nota de teste de integração', 'Cancelamento de NFS-e'], [
            $xp->evaluate('string(//n:tpAmb)'), $xp->evaluate('string(//n:e101101/n:cMotivo)'),
            $xp->evaluate('string(//n:e101101/n:xMotivo)'), $xp->evaluate('string(//n:e101101/n:xDesc)')]);
        $this->assertStringContainsString(preg_replace('/-----[A-Z ]+-----|\s+/', '', $this->publico), $pedido);
        $this->assertSame('#PRE'.self::CHAVE.'101101', $xp->evaluate('string(/n:pedRegEvento/s:Signature/s:SignedInfo/s:Reference/@URI)'));
        $this->assertTrue($doc->schemaValidate(resource_path('nfse/xsd/producao/pedRegEvento_v1.01.xsd')));
        $this->assertCount(1, array_filter(\Illuminate\Support\Facades\Storage::disk('local')->allFiles(), fn ($f) => str_ends_with($f, self::CHAVE.'-evento-101101.xml')));

        try {
            $servico->cancelar($this->empresa->id, $nota->id, '1', 'Nota de teste de integração');
            $this->fail('NFS-e cancelada duas vezes.');
        } catch (ValidationException) {
        }
    }

    public function test_cancelamento_recusado_permite_novo_pedido_e_falha_de_rede_exige_consulta(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $mock = $this->createMock(TransporteSefinRestrita::class);
        $pedidos = [];
        $mock->expects($this->exactly(2))->method('registrarEvento')->willReturnCallback(function (string $chave, string $xml) use (&$pedidos) {
            $pedidos[] = $xml;
            if (count($pedidos) === 1) {
                return ['http' => 400, 'body' => json_encode(['erros' => [['codigo' => 'E1830', 'descricao' => 'Prazo de cancelamento expirado.']]])];
            }
            throw new RuntimeException('Tempo esgotado');
        });
        $consultas = 0;
        $mock->method('consultarEvento')->willReturnCallback(function (string $chave, string $tipo, int $seq) use (&$pedidos, &$consultas) {
            $this->assertSame([self::CHAVE, '101101', 1], [$chave, $tipo, $seq]);
            // Primeiro devolve um evento cujo pedido tem outro resumo de assinatura, depois o do pedido transmitido.
            return $this->retornoEvento($consultas++ === 0
                ? preg_replace('~<DigestValue>[^<]+</DigestValue>~', '<DigestValue>AAAA</DigestValue>', $pedidos[1]) : $pedidos[1], 200);
        });
        $nota = $this->emitirAutorizada($mock);
        $servico = app(\App\Services\Nfse\CancelamentoApiNfse::class);

        $nota = $servico->cancelar($this->empresa->id, $nota->id, '1', 'Nota de teste de integração');
        $this->assertSame('rejeitado', $nota->portal['cancelamento']['estado']);
        $this->assertStringContainsString('E1830: Prazo de cancelamento expirado.', $nota->portal['cancelamento']['mensagem']);
        $this->assertSame('Nota emitida', $nota->situacaoOperacional());

        $nota = $servico->cancelar($this->empresa->id, $nota->id, '1', 'Nota de teste de integração');
        $this->assertSame('incerto', $nota->portal['cancelamento']['estado']);
        $this->assertSame('Cancelamento pendente de confirmação', $nota->situacaoOperacional());
        $this->assertCount(1, $nota->portal['cancelamento']['tentativas']);
        $this->assertTrue(\App\Services\Nfse\CancelamentoApiNfse::podeConsultar($nota));
        try {
            $servico->cancelar($this->empresa->id, $nota->id, '1', 'Nota de teste de integração');
            $this->fail('Novo pedido com cancelamento incerto.');
        } catch (ValidationException) {
        }

        $nota = $servico->consultar($this->empresa->id, $nota->id);
        $this->assertSame('incerto', $nota->portal['cancelamento']['estado']);
        $nota = $servico->consultar($this->empresa->id, $nota->id);
        $this->assertSame('cancelada', $nota->portal['cancelamento']['estado']);
        $this->assertFalse(\App\Services\Nfse\CancelamentoApiNfse::podeConsultar($nota));
    }

    public function test_bloqueios_impedem_transmissao(): void
    {
        $mock = $this->createMock(TransporteSefinRestrita::class);
        $mock->expects($this->never())->method('enviar');
        $this->app->instance(TransporteSefinRestrita::class, $mock);
        $api = app(EmissaoApiNfse::class);

        $this->assertContains(EmissaoApiNfse::PENDENCIA_LIBERACAO, $api->pendencias($this->empresa));
        $api->inicializarNumeracao($this->empresa->id, '0');
        $this->assertSame([], $api->pendencias($this->empresa));
        try {
            $api->inicializarNumeracao($this->empresa->id, '5');
            $this->fail('Numeração reiniciada.');
        } catch (ValidationException) {
        }

        // Sem variáveis de ambiente: a empresa ativada pela tela já pode emitir; o interruptor só suspende.
        config(['automacao_fiscal.nfse_api_producao_enabled' => false]);
        $this->assertContains('Emissão pela API nacional suspensa neste servidor pelo administrador do sistema.', $api->pendencias($this->empresa));
        $this->expectException(ValidationException::class);
        app(EmissaoLoteNfse::class)->iniciar($this->empresa->id, $this->nota->lote_id, $this->nota->id, $this->nota->versao);
    }

    public static function seriesDpsAoSalvarAcesso(): array
    {
        return [
            'série nula' => [null, '1'],
            'série vazia' => ['', '1'],
            'série configurada' => ['00007', '00007'],
        ];
    }

    #[DataProvider('seriesDpsAoSalvarAcesso')]
    public function test_salvar_o_acesso_libera_a_emissao_com_a_numeracao_da_sefin_mesmo_para_operador(?string $serieAnterior, string $serieEsperada): void
    {
        $configuracao = Configuracao::daEmpresa($this->empresa)->firstOrFail();
        $configuracao->update(['serie_dps' => $serieAnterior]);
        // DPS 20, 38 e 39 foram rejeitadas e não ficaram registradas na SEFIN.
        $usados = array_diff([...range(1, 37), 40], [20]);
        $consultados = [];
        $mock = $this->createMock(TransporteSefinRestrita::class);
        $mock->expects($this->never())->method('enviar');
        $mock->method('consultarDps')->willReturnCallback(function (string $id, $c, int $ambiente) use ($usados, $serieEsperada, &$consultados) {
            $this->assertSame(1, $ambiente);
            $this->assertSame(GeradorDps::id('4308003', self::DOCUMENTO, ltrim($serieEsperada, '0'), (string) (int) substr($id, -15)), $id);
            $consultados[] = $numero = (int) substr($id, -15);

            return in_array($numero, $usados, true) ? ['http' => 200, 'body' => json_encode(['idDps' => $id, 'chaveAcesso' => self::CHAVE])]
                : ['http' => 404, 'body' => ''];
        });
        $this->app->instance(TransporteSefinRestrita::class, $mock);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'role' => 'operador', 'ativo' => true]));

        $tela = Livewire::test(\App\Livewire\Nfse\Acessos::class)->assertSee('Ainda não liberada')
            ->call('salvar')->assertHasNoErrors()->assertReturned('liberar');
        $this->assertSame($serieEsperada, $configuracao->fresh()->serie_dps);

        $tela->call('liberarApi')->assertHasNoErrors()->assertSet('liberacao.situacao', 'liberada')
            ->assertSee('Emissão pela API liberada')->assertSee('A próxima nota usará o número 41.')
            ->call('fecharLiberacao')->assertSee('Liberada para emitir')
            ->call('salvar')->assertReturned(true);
        $this->assertLessThan(30, count($consultados));
        $this->assertSame(40, app(EmissaoApiNfse::class)->numeracao($this->empresa)->ultimo_numero);
        $this->assertSame([], app(EmissaoApiNfse::class)->pendencias($this->empresa));
    }

    public function test_salvar_acesso_ao_emissor_web_mantem_serie_vazia(): void
    {
        $configuracao = Configuracao::daEmpresa($this->empresa)->firstOrFail();
        $configuracao->update(['serie_dps' => null]);

        Livewire::test(\App\Livewire\Nfse\Acessos::class)->set('canal', 'portal')
            ->call('salvar')->assertHasNoErrors()->assertReturned(true);

        $this->assertNull($configuracao->fresh()->serie_dps);
    }

    public function test_sem_resposta_da_sefin_somente_administrador_pode_inicializar_a_numeracao(): void
    {
        $mock = $this->createMock(TransporteSefinRestrita::class);
        $mock->method('consultarDps')->willReturn(['http' => 403, 'body' => '']);
        $this->app->instance(TransporteSefinRestrita::class, $mock);
        $admin = auth()->user();
        $operador = User::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'role' => 'operador', 'ativo' => true]);
        $configuracao = Configuracao::daEmpresa($this->empresa)->firstOrFail();
        $configuracao->update(['serie_dps' => null]);

        $this->actingAs($operador);
        Livewire::test(\App\Livewire\Nfse\Acessos::class)->call('salvar')->assertReturned('liberar')
            ->call('liberarApi')
            ->assertSet('liberacao.situacao', 'sem_resposta')->assertSee('Numeração não confirmada pela SEFIN')
            ->assertSee('A numeração da DPS ainda não foi inicializada.')
            ->assertDontSee('Liberar com este número')->set('ultimoNumeroApi', '0')->call('informarNumeracaoApi')->assertForbidden();
        $this->assertSame('1', $configuracao->fresh()->serie_dps);
        $this->assertNull(app(EmissaoApiNfse::class)->numeracao($this->empresa));

        $this->actingAs($admin);
        \Livewire\Livewire::test(\App\Livewire\Nfse\Acessos::class)->call('liberarApi')
            ->assertSee('Liberar com este número')->set('ultimoNumeroApi', '07')->call('informarNumeracaoApi')->assertHasErrors()
            ->set('ultimoNumeroApi', '0')->call('informarNumeracaoApi')->assertHasNoErrors()
            ->assertSet('liberacao.situacao', 'liberada')->assertSee('A próxima nota usará o número 1.');
        $this->assertSame(0, app(EmissaoApiNfse::class)->numeracao($this->empresa)->ultimo_numero);
    }

    public function test_liberacao_sem_serie_mostra_a_pendencia_sem_consultar_a_sefin(): void
    {
        $mock = $this->createMock(TransporteSefinRestrita::class);
        $mock->expects($this->never())->method('consultarDps');
        $this->app->instance(TransporteSefinRestrita::class, $mock);
        \App\Models\Nfse\Configuracao::daEmpresa($this->empresa)->update(['serie_dps' => null]);

        $r = app(EmissaoApiNfse::class)->liberar($this->empresa->id);
        $this->assertSame('pendente', $r['situacao']);
        $this->assertSame(['Informe a série da DPS nas configurações da empresa.'], $r['mensagens']);
        $this->assertNull(app(EmissaoApiNfse::class)->numeracao($this->empresa));
    }

    public function test_retencao_nao_suportada_nao_transmite_e_outro_escritorio_nao_consulta(): void
    {
        app(EmissaoApiNfse::class)->inicializarNumeracao($this->empresa->id, '0');
        $mock = $this->createMock(TransporteSefinRestrita::class);
        $mock->expects($this->never())->method('enviar');
        $mock->expects($this->never())->method('consultarDps');
        $this->app->instance(TransporteSefinRestrita::class, $mock);
        $nota = $this->criarNotaEmLote(['iss_retido' => '2'], '11144477735');

        $this->emitir($nota);
        $item = Lote::find($nota->refresh()->lote_id)->emissao['itens'][$nota->id];
        $this->assertSame('erro', $item['status']);
        $this->assertStringContainsString('ISS retido', $item['mensagem']);
        $this->assertSame(0, DpsLocal::daEmpresa($this->empresa)->where('ambiente', 1)->count());

        $outro = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->actingAs(User::factory()->admin()->create(['empresa_operadora_id' => $outro->id, 'ativo' => true]));
        try {
            app(EmissaoApiNfse::class)->reconciliar($this->empresa->id, $nota->id);
            $this->fail('Outro escritório consultou a nota.');
        } catch (ValidationException|\Symfony\Component\HttpKernel\Exception\HttpException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
            $this->assertSame('erro', Lote::withoutGlobalScopes()->find($nota->lote_id)->emissao['itens'][$nota->id]['status']);
        }
    }

    public function test_nota_avulsa_pela_api_emite_direto_do_modal_e_rascunho_fecha_o_modal(): void
    {
        $rascunho = $this->criarNotaEmLote([], '11144477735', false);

        \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)->call('mudarAba', 'notas')
            ->call('abrirNota', $rascunho->id)
            ->assertSeeHtml('wire:click="salvarNota"')->assertDontSee('Conferir dados para emissão')
            ->call('salvarRascunhoNota')->assertHasNoErrors()
            ->assertSet('formularioAberto', false)->assertSee('Rascunho #'.$rascunho->id.' salvo')
            ->call('abrirNota', $rascunho->id)
            ->call('salvarNota')->assertHasNoErrors()
            ->assertSet('formularioAberto', false)->assertSet('emissaoRascunhoId', $rascunho->id)
            ->assertSee('Emitir NFS-e');
    }

    /** CEP 97160-970 (sufixo de agência extinta): a SEFIN recusa e o CEP geral do distrito Santa Flora (Santa Maria/RS) é sugerido. */
    private function rejeitarCep(array &$enviados): Nota
    {
        Http::fake([
            'viacep.com.br/ws/97160970/json/' => Http::response(['erro' => 'true']),
            'viacep.com.br/ws/97160000/json/' => Http::response(['cep' => '97160-000', 'logradouro' => '', 'bairro' => 'Santa Flora',
                'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907']),
            'viacep.com.br/ws/RS/*' => Http::response([]),
            '*' => Http::response('', 404),
        ]);
        app(EmissaoApiNfse::class)->inicializarNumeracao($this->empresa->id, '0');
        $mock = $this->createMock(TransporteSefinRestrita::class);
        $mock->method('enviar')->willReturnCallback(function (string $xml) use (&$enviados) {
            preg_match('~<CEP>(\d+)</CEP>~', $xml, $m);
            $enviados[] = $m[1] ?? '';

            return count($enviados) === 1
                ? ['http' => 400, 'body' => json_encode(['erros' => [['codigo' => 'E0240', 'descricao' => 'O CEP informado para o endereço nacional do tomador do serviço não existe ou não pertence ao município do endereço do tomador.']]])]
                : $this->retornoAutorizado($xml);
        });
        $this->app->instance(TransporteSefinRestrita::class, $mock);
        Tomador::daEmpresa($this->empresa)->findOrFail($this->nota->tomador_id)->update(['cep' => '97160970', 'logradouro' => 'Est. Banhados',
            'bairro' => 'Santa Flora', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS']);
        $this->emitir($this->nota);

        return $this->nota->refresh();
    }

    public function test_rejeicao_de_cep_mostra_diagnostico_e_corrige_o_tomador_ao_reenviar(): void
    {
        $enviados = [];
        $nota = $this->rejeitarCep($enviados);
        $item = Lote::find($nota->lote_id)->emissao['itens'][$nota->id];
        $this->assertSame('erro', $item['status']);
        $this->assertEquals(['enviado' => '97160970', 'ibge' => '4316907', 'situacao' => 'inexistente', 'ibge_cep' => null,
            'sugestao' => '97160000', 'local_sugestao' => 'Santa Flora · Santa Maria/RS'], $item['cep']);
        $this->assertSame('O CEP 97160-970 não existe nos Correios. CEP sugerido: 97160-000 (Santa Flora · Santa Maria/RS).', CepRejeitadoNfse::texto($item['cep']));

        $tela = Livewire::test(Conferencia::class, ['empresaId' => $this->empresa->id])->set('mes', '2026-12')
            ->call('visualizarLote', $nota->lote_id)->assertSee('CEP sugerido: 97160-000')->assertSee('Corrigir CEP e reenviar')
            ->call('corrigirCepEReenviar', $nota->lote_id, $nota->id, $nota->versao)->assertHasNoErrors()
            ->assertSet('loteAndamentoId', $nota->lote_id);
        $this->assertSame('97160000', Tomador::daEmpresa($this->empresa)->findOrFail($nota->tomador_id)->cep);
        $lote = Lote::find($nota->lote_id);
        $this->assertSame('emitindo', $lote->status);
        app(EmissaoLoteNfse::class)->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $nota->id, $lote->emissao['token']);
        $this->assertSame(['97160970', '97160000'], $enviados);
        $this->assertSame('emitida', $nota->refresh()->status);
        $tela->call('fecharAndamentoLote');
    }

    public function test_correcao_de_cep_nao_sobrescreve_cadastro_alterado_depois_da_rejeicao(): void
    {
        $enviados = [];
        $nota = $this->rejeitarCep($enviados);
        Tomador::daEmpresa($this->empresa)->findOrFail($nota->tomador_id)->update(['cep' => '97105000']);
        try {
            app(CepRejeitadoNfse::class)->corrigirEReenviar($this->empresa->id, $nota->lote_id, $nota->id, $nota->versao);
            $this->fail('A correção deveria ser recusada.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('mudou depois da rejeição', $e->getMessage());
        }
        $this->assertSame('97105000', Tomador::daEmpresa($this->empresa)->findOrFail($nota->tomador_id)->cep);
        $this->assertSame('com_pendencias', Lote::find($nota->lote_id)->status);
        $this->assertSame(['97160970'], $enviados);
    }

    public function test_cep_consultado_sem_resposta_nao_sugere_nem_bloqueia_o_registro_da_rejeicao(): void
    {
        $nota = $this->nota;
        $nota->snapshot = ['tomador' => ['cep' => '97160970', 'codigo_municipio_ibge' => '4316907']] + $nota->snapshot;
        Http::fake(['*' => Http::response('', 500)]);
        $this->assertNull(app(CepRejeitadoNfse::class)->diagnosticar($nota, 'A SEFIN rejeitou a DPS. E0718: outro motivo.'));
        $diagnostico = app(CepRejeitadoNfse::class)->diagnosticar($nota, 'A SEFIN rejeitou a DPS. E0240: CEP inválido.');
        $this->assertSame('indisponivel', $diagnostico['situacao']);
        $this->assertNull($diagnostico['sugestao']);
    }
}
