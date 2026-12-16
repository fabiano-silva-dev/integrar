<?php

namespace Tests\Unit;

use App\Services\AutomacaoFiscal\CertificadoDigitalService;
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

    public function test_distribuicao_adn_pagina_por_nsu_e_preserva_chave_alfanumerica(): void
    {
        $cert = new \App\Models\CertificadoDigital;
        $client = $this->getMockBuilder(NfseSefinNacionalClient::class)
            ->setConstructorArgs([$this->createMock(CertificadoDigitalService::class)])->onlyMethods(['getJson'])->getMock();
        $key = str_repeat('1', 45).'D0KS3';
        $xml = '<NFSe>XML original</NFSe>';
        $urls = [];
        $client->expects($this->exactly(2))->method('getJson')->willReturnCallback(function ($url) use (&$urls, $key, $xml) {
            $urls[] = $url;
            return ['http' => 200, 'body' => json_encode(['StatusProcessamento' => 'DOCUMENTOS_LOCALIZADOS', 'LoteDFe' => [
                ['NSU' => count($urls), 'ChaveAcesso' => count($urls) === 1 ? str_repeat('2', 50) : $key,
                    'TipoDocumento' => 'NFSE', 'ArquivoXml' => base64_encode(gzencode($xml))],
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
        $client->baixarXmlNoAdn(str_repeat('1', 45).'D0KS3', '11222333000181', new \App\Models\CertificadoDigital);
    }

    public function test_distribuicao_adn_nao_localizada_nao_e_tratada_como_nota_nao_emitida(): void
    {
        $client = $this->clienteComTentativas();
        $client->expects($this->exactly(3))->method('getJson')->willReturn(['http' => 404, 'body' => json_encode(['StatusProcessamento' => 'NENHUM_DOCUMENTO_LOCALIZADO'])]);
        $client->expects($this->exactly(2))->method('aguardarNovaTentativa');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('A nota está emitida');
        $client->baixarXmlNoAdn(str_repeat('1', 45).'D0KS3', '11222333000181', new \App\Models\CertificadoDigital);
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
        $xml = '<NFSe>Original</NFSe>';
        $client->expects($this->exactly(2))->method('getJson')->willReturnOnConsecutiveCalls(
            ['http' => 404, 'body' => '{"StatusProcessamento":"NENHUM_DOCUMENTO_LOCALIZADO"}'],
            ['http' => 200, 'body' => json_encode(['StatusProcessamento' => 'DOCUMENTOS_LOCALIZADOS', 'LoteDFe' => [
                ['NSU' => 1, 'ChaveAcesso' => $key, 'TipoDocumento' => 'NFSE', 'ArquivoXml' => base64_encode(gzencode($xml))],
            ]])]
        );
        $client->expects($this->once())->method('aguardarNovaTentativa')->with(2);
        $this->assertSame($xml, $client->baixarXmlNoAdn($key, '11222333000181', new \App\Models\CertificadoDigital));
    }
}
