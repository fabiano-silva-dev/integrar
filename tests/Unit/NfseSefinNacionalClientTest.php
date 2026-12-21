<?php

namespace Tests\Unit;

use App\Services\AutomacaoFiscal\CertificadoDigitalService;
use App\Models\CertificadoDigital;
use App\Services\AutomacaoFiscal\Sefaz\NfseAdnAcervo;
use Illuminate\Support\Facades\Storage;
use App\Services\AutomacaoFiscal\Sefaz\NfseSefinNacionalClient;
use App\Services\AutomacaoFiscal\Sefaz\NfseConsultaXmlException;
use RuntimeException;
use Tests\TestCase;

class NfseSefinNacionalClientTest extends TestCase
{
    private NfseSefinNacionalClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['cache.default' => 'array']);
        $this->client = new NfseSefinNacionalClient(
            $this->createMock(CertificadoDigitalService::class),
        );
    }

    public function test_montar_url_e_validar_chave_50(): void
    {
        $chave = '43080031216679526000180000000000001726066074736113';
        $url = $this->client->montarUrl($chave);

        $this->assertStringEndsWith('/nfse/'.$chave, $url);
        $this->assertStringContainsString('sefin.nfse.gov.br', $url);
        $this->assertSame($chave, $this->client->normalizarChave($chave));
    }

    public function test_preserva_chave_alfanumerica_da_nfse(): void
    {
        $chave = str_repeat('1', 45).'D0KS3';
        $this->assertSame($chave, $this->client->normalizarChave($chave));
        $this->assertStringEndsWith('/nfse/'.$chave, $this->client->montarUrl($chave));
    }

    public function test_chave_invalida(): void
    {
        $this->expectException(RuntimeException::class);
        $this->client->normalizarChave('35260112345678000155550010000000011234567890');
    }

    public function test_decodifica_xml_gzip_base64(): void
    {
        $xml = '<NFSe><infNFSe>ok</infNFSe></NFSe>';
        $b64 = base64_encode(gzencode($xml));

        $this->assertSame($xml, $this->client->decodificarXmlGzipBase64($b64));
    }

    public function test_interpretar_200_com_xml(): void
    {
        $chave = '43080031216679526000180000000000001726066074736113';
        $xml = '<NFSe><cChaveAcesso>'.$chave.'</cChaveAcesso></NFSe>';
        $body = json_encode([
            'chaveAcesso' => $chave,
            'nfseXmlGZipB64' => base64_encode(gzencode($xml)),
        ], JSON_THROW_ON_ERROR);

        $ret = $this->client->interpretarRespostaHttp(200, $body, $chave);

        $this->assertStringContainsString('<NFSe>', $ret);
        $this->assertStringContainsString($chave, $ret);
    }

    public function test_e2406_nao_e_reportado_como_certificado_invalido(): void
    {
        $this->expectException(\App\Services\AutomacaoFiscal\Sefaz\NfseChaveNaoSuportadaException::class);
        $this->expectExceptionMessage('Importe o XML original autorizado');
        $this->client->interpretarRespostaHttp(400, json_encode(['erro' => ['codigo' => 'E2406']]));
    }

    private function certificadoAdn(int $operadora = 1, int $id = 10): CertificadoDigital
    {
        $cert = new CertificadoDigital;
        $cert->forceFill(['id' => $id, 'empresa_operadora_id' => $operadora, 'fingerprint' => 'fixture']);

        return $cert;
    }

    private function xmlAdn(string $chave, string $cnpj = '11222333000181'): string
    {
        return '<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS'.$chave.'"><emit><CNPJ>'.$cnpj.'</CNPJ></emit></infNFSe></NFSe>';
    }

    private function loteAdn(array $documentos): array
    {
        return ['http' => 200, 'body' => json_encode(['StatusProcessamento' => 'DOCUMENTOS_LOCALIZADOS', 'LoteDFe' => $documentos], JSON_THROW_ON_ERROR)];
    }

    private function documentoAdn(int $nsu, string $chave, ?string $xml = null): array
    {
        return ['NSU' => $nsu, 'ChaveAcesso' => $chave, 'TipoDocumento' => 'NFSE',
            'ArquivoXml' => base64_encode(gzencode($xml ?? $this->xmlAdn($chave)))];
    }

    public function test_distribuicao_adn_pagina_por_nsu_e_preserva_chave_alfanumerica(): void
    {
        $cert = $this->certificadoAdn();
        $client = $this->getMockBuilder(NfseSefinNacionalClient::class)
            ->setConstructorArgs([$this->createMock(CertificadoDigitalService::class)])->onlyMethods(['getJson'])->getMock();
        $key = str_repeat('1', 45).'D0KS3';
        $xml = $this->xmlAdn($key);
        $urls = [];
        $client->expects($this->exactly(2))->method('getJson')->willReturnCallback(function ($url) use (&$urls, $key, $xml) {
            $urls[] = $url;
            return ['http' => 200, 'body' => json_encode(['StatusProcessamento' => 'DOCUMENTOS_LOCALIZADOS', 'LoteDFe' => [
                ['NSU' => count($urls), 'ChaveAcesso' => count($urls) === 1 ? str_repeat('2', 50) : $key,
                    'TipoDocumento' => 'NFSE', 'ArquivoXml' => base64_encode(gzencode(count($urls) === 1 ? $this->xmlAdn(str_repeat('2', 50)) : $xml))],
            ]])];
        });
        $this->assertSame($xml, $client->baixarXmlNoAdn($key, '11222333000181', $cert));
        $this->assertStringContainsString('/DFe/0?cnpjConsulta=11222333000181&lote=true', $urls[0]);
        $this->assertStringContainsString('/DFe/1?', $urls[1]);
    }

    public function test_distribuicao_adn_recusa_falta_de_procuracao(): void
    {
        $client = $this->getMockBuilder(NfseSefinNacionalClient::class)
            ->setConstructorArgs([$this->createMock(CertificadoDigitalService::class)])->onlyMethods(['getJson'])->getMock();
        $client->expects($this->once())->method('getJson')->willReturn(['http' => 403, 'body' => '{}']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('procuração');
        $client->baixarXmlNoAdn(str_repeat('1', 45).'D0KS3', '11222333000181', $this->certificadoAdn());
    }

    public function test_distribuicao_adn_nao_localizada_nao_e_tratada_como_nota_nao_emitida(): void
    {
        $client = $this->clienteComTentativas();
        $client->expects($this->once())->method('getJson')->willReturn(['http' => 404, 'body' => json_encode(['StatusProcessamento' => 'NENHUM_DOCUMENTO_LOCALIZADO'])]);
        $client->expects($this->never())->method('aguardarNovaTentativa');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A nota está emitida');
        $client->baixarXmlNoAdn(str_repeat('1', 45).'D0KS3', '11222333000181', $this->certificadoAdn());
    }

    public function test_interpretar_403(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 403');
        $this->client->interpretarRespostaHttp(403, json_encode(['erros' => [['descricao' => 'negado']]]));
    }

    public function test_interpretar_404(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 404');
        $this->client->interpretarRespostaHttp(404, '{}');
    }

    private function clienteComTentativas(): NfseSefinNacionalClient
    {
        return $this->getMockBuilder(NfseSefinNacionalClient::class)
            ->setConstructorArgs([$this->createMock(CertificadoDigitalService::class)])
            ->onlyMethods(['getJson', 'aguardarNovaTentativa'])->getMock();
    }

    public function test_recupera_xml_apos_http_transitorio_e_timeout(): void
    {
        $client = $this->clienteComTentativas();
        $key = str_repeat('1', 50);
        $xml = '<NFSe>'.$key.'</NFSe>';
        $tentativa = 0;
        $client->expects($this->exactly(3))->method('getJson')->willReturnCallback(function () use (&$tentativa, $xml) {
            $tentativa++;
            if ($tentativa === 1) return ['http' => 503, 'body' => ''];
            if ($tentativa === 2) throw new NfseConsultaXmlException('CURL_TRANSITORIO', 'Timeout', true, curl: CURLE_OPERATION_TIMEDOUT);

            return ['http' => 200, 'body' => json_encode(['nfseXmlGZipB64' => base64_encode(gzencode($xml))])];
        });
        $esperas = [];
        $client->expects($this->exactly(2))->method('aguardarNovaTentativa')
            ->willReturnCallback(function ($segundos) use (&$esperas) { $esperas[] = $segundos; });
        $this->assertSame($xml, $client->baixarXmlPorChave($key, new \App\Models\CertificadoDigital));
        $this->assertSame([2, 4], $esperas);
    }

    public function test_nao_repete_http_403(): void
    {
        $client = $this->clienteComTentativas();
        $client->expects($this->once())->method('getJson')->willReturn(['http' => 403, 'body' => '{}']);
        $client->expects($this->never())->method('aguardarNovaTentativa');
        $this->expectException(NfseConsultaXmlException::class);
        $this->expectExceptionMessage('HTTP 403');
        $client->baixarXmlPorChave(str_repeat('1', 50), new \App\Models\CertificadoDigital);
    }

    public function test_nao_repete_xml_corrompido(): void
    {
        $client = $this->clienteComTentativas();
        $client->expects($this->once())->method('getJson')->willReturn(['http' => 200, 'body' => '{"nfseXmlGZipB64":"***"}']);
        $client->expects($this->never())->method('aguardarNovaTentativa');
        $this->expectException(NfseConsultaXmlException::class);
        $this->expectExceptionMessage('codificação inválida');
        $client->baixarXmlPorChave(str_repeat('1', 50), new \App\Models\CertificadoDigital);
    }

    public function test_sefin_nao_excede_tres_tentativas(): void
    {
        $client = $this->clienteComTentativas();
        $client->expects($this->exactly(3))->method('getJson')->willReturn(['http' => 504, 'body' => '']);
        $client->expects($this->exactly(2))->method('aguardarNovaTentativa');
        $this->expectException(NfseConsultaXmlException::class);
        $this->expectExceptionMessage('HTTP 504');
        $client->baixarXmlPorChave(str_repeat('1', 50), new \App\Models\CertificadoDigital);
    }

    public function test_adn_recupera_xml_que_ainda_nao_estava_distribuido(): void
    {
        $client = $this->clienteComTentativas();
        $key = str_repeat('1', 45).'D0KS3';
        $xml = $this->xmlAdn($key);
        $client->expects($this->exactly(2))->method('getJson')->willReturnOnConsecutiveCalls(
            ['http' => 404, 'body' => '{"StatusProcessamento":"NENHUM_DOCUMENTO_LOCALIZADO"}'],
            ['http' => 200, 'body' => json_encode(['StatusProcessamento' => 'DOCUMENTOS_LOCALIZADOS', 'LoteDFe' => [
                ['NSU' => 1, 'ChaveAcesso' => $key, 'TipoDocumento' => 'NFSE', 'ArquivoXml' => base64_encode(gzencode($xml))],
            ]])]
        );
        $client->expects($this->never())->method('aguardarNovaTentativa');
        try {
            $client->baixarXmlNoAdn($key, '11222333000181', $this->certificadoAdn());
            $this->fail('O XML ainda não estava distribuído.');
        } catch (NfseConsultaXmlException $e) {
            $this->assertSame('XML_AINDA_NAO_DISTRIBUIDO', $e->codigoTecnico);
        }
        $this->travel(31)->minutes();
        $this->assertSame($xml, $client->baixarXmlNoAdn($key, '11222333000181', $this->certificadoAdn()));
        $this->travelBack();
    }

    public function test_preparacao_adn_carrega_lote_e_evitaria_novas_consultas_por_chave(): void
    {
        $a = str_repeat('1', 50);
        $b = str_repeat('2', 50);
        $cert = $this->certificadoAdn();
        $cliente = $this->clienteComTentativas();
        $cliente->expects($this->exactly(2))->method('getJson')->willReturnOnConsecutiveCalls(
            $this->loteAdn([$this->documentoAdn(10, $a), $this->documentoAdn(11, $b)]),
            ['http' => 404, 'body' => '{"StatusProcessamento":"NENHUM_DOCUMENTO_LOCALIZADO"}']
        );
        $cliente->sincronizarAdn('11222333000181', $cert);
        $cliente->sincronizarAdn('11222333000181', $cert);
        $this->assertSame($this->xmlAdn($a), $cliente->baixarXmlNoAdn($a, '11222333000181', $cert));
        $this->assertSame($this->xmlAdn($b), $cliente->baixarXmlNoAdn($b, '11222333000181', $cert));
        $this->assertSame(11, (new NfseAdnAcervo($cert, '11222333000181'))->nsu());
    }

    public function test_adn_preserva_lote_completo_e_reutiliza_cursor_em_nova_consulta(): void
    {
        $a = str_repeat('1', 50);
        $b = str_repeat('2', 50);
        $c = str_repeat('3', 50);
        $cert = $this->certificadoAdn();
        $cliente = $this->clienteComTentativas();
        $urls = [];
        $cliente->expects($this->exactly(2))->method('getJson')->willReturnCallback(function ($url) use (&$urls, $a, $b, $c) {
            $urls[] = $url;
            return count($urls) === 1
                ? $this->loteAdn([$this->documentoAdn(10, $a), $this->documentoAdn(11, $b)])
                : $this->loteAdn([$this->documentoAdn(12, $c)]);
        });
        $this->assertSame($this->xmlAdn($a), $cliente->baixarXmlNoAdn($a, '11222333000181', $cert));
        $this->assertSame($this->xmlAdn($b), $cliente->baixarXmlNoAdn($b, '11222333000181', $cert));
        $this->assertSame($this->xmlAdn($c), $cliente->baixarXmlNoAdn($c, '11222333000181', $cert));
        $this->assertStringContainsString('/DFe/0?', $urls[0]);
        $this->assertStringContainsString('/DFe/11?', $urls[1]);
        $this->assertSame(12, (new NfseAdnAcervo($cert, '11222333000181'))->nsu());
    }

    public function test_adn_nao_avanca_cursor_se_houver_xml_invalido_no_lote(): void
    {
        $a = str_repeat('1', 50);
        $b = str_repeat('2', 50);
        $cert = $this->certificadoAdn();
        $cliente = $this->clienteComTentativas();
        $cliente->expects($this->once())->method('getJson')->willReturn($this->loteAdn([
            $this->documentoAdn(3, $a), $this->documentoAdn(4, $b, $this->xmlAdn($b, '99999999000199')),
        ]));
        try {
            $cliente->baixarXmlNoAdn($a, '11222333000181', $cert);
            $this->fail('O lote de outro contribuinte foi aceito.');
        } catch (NfseConsultaXmlException $e) {
            $this->assertSame('ADN_CONTRIBUINTE_DIVERGENTE', $e->codigoTecnico);
        }
        $acervo = new NfseAdnAcervo($cert, '11222333000181');
        $this->assertSame(0, $acervo->nsu());
        $this->assertNull($acervo->xml($b));
    }

    public function test_acervo_adn_isola_escritorio_contribuinte_e_credencial(): void
    {
        $chave = str_repeat('1', 50);
        $acervo = new NfseAdnAcervo($this->certificadoAdn(), '11222333000181');
        $acervo->guardar($chave, $this->xmlAdn($chave));
        $acervo->avancar(50);

        foreach ([
            new NfseAdnAcervo($this->certificadoAdn(2), '11222333000181'),
            new NfseAdnAcervo($this->certificadoAdn(), '99999999000199'),
            new NfseAdnAcervo($this->certificadoAdn(1, 11), '11222333000181'),
        ] as $outro) {
            $this->assertSame(0, $outro->nsu());
            $this->assertNull($outro->xml($chave));
        }
    }

}
