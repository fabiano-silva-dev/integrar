<?php

namespace Tests\Unit;

use App\Services\AutomacaoFiscal\NfseDanfseGenerator;
use DanfseNacional\DanfseGenerator;
use RuntimeException;
use Tests\TestCase;

class NfseDanfseGeneratorTest extends TestCase
{
    private const CHAVE = '43080031216679526000180000000000001726066074736113';

    public function test_gera_danfse_nacional_a_partir_do_xml(): void
    {
        $xml = file_get_contents(base_path('tests/fixtures/nfse-nacional-minima.xml'));
        $this->assertIsString($xml);

        $gerador = new NfseDanfseGenerator();
        $pdf = $gerador->gerarPdf($xml);

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(2000, strlen($pdf));
        $this->assertFalse(str_contains($pdf, 'PDF gerado localmente'));
        $this->assertTrue($this->pdfContem($pdf, 'DANFSe'));

        $html = (new DanfseGenerator())->generateHtml(
            (new DanfseGenerator())->parseXml($gerador->extrairXmlNfse($xml))
        );
        $this->assertStringContainsString('DANFSe', $html);
        $this->assertStringContainsString(self::CHAVE, $html);
        $this->assertStringContainsString('Prestador Teste', $html);
        $this->assertStringContainsString('Tomador Teste', $html);
        $this->assertStringContainsString('Documento Auxiliar da NFS-e', $html);
    }

    public function test_preserva_cst_classificacao_e_destinatario_do_layout_atual(): void
    {
        $xml = file_get_contents(base_path('tests/fixtures/nfse-nacional-minima.xml'));
        $xml = str_replace('</infDPS>', '<indDest>0</indDest><IBSCBS><indFinal>0</indFinal><cIndOp>100301</cIndOp><valores><trib><CST>000</CST><cClassTrib>000001</cClassTrib></trib></valores></IBSCBS></infDPS>', $xml);
        $gerador = new \App\Services\AutomacaoFiscal\DanfseNacionalLocal;
        $dto = $gerador->parseXml($xml);
        $dados = (new \DanfseNacional\Template\DanfseTemplate)->buildData($dto);
        $this->assertSame('000', $dados['ibs_cbs']['cst']);
        $this->assertSame('000001', $dados['ibs_cbs']['c_class_trib']);
        $this->assertSame('mesmo_tomador', $dados['destinatario_situacao']);
        $this->assertSame($xml, (new NfseDanfseGenerator)->extrairXmlNfse($xml));
    }

    public function test_marca_dagua_de_cancelada_vem_da_situacao_no_sistema(): void
    {
        $xml = file_get_contents(base_path('tests/fixtures/nfse-nacional-minima.xml'));
        $this->assertStringContainsString('<cStat>100</cStat>', $xml);
        $local = new \App\Services\AutomacaoFiscal\DanfseNacionalLocal;
        $dto = $local->parseXml($xml);

        $this->assertStringNotContainsString('class="watermark-danfse"', $local->generateHtml($dto));

        $html = $local->comMarcaDagua(\App\Services\AutomacaoFiscal\DanfseNacionalLocal::CANCELADA)->generateHtml($dto);
        $this->assertSame(1, substr_count($html, 'class="watermark-danfse"'));
        $this->assertStringContainsString('<div class="watermark-danfse">CANCELADA</div>', $html);

        $pdf = (new NfseDanfseGenerator)->gerarPdf($xml, \App\Services\AutomacaoFiscal\DanfseNacionalLocal::CANCELADA);
        $this->assertTrue($this->pdfContem($pdf, 'CANCELADA'));
    }

    public function test_marca_dagua_nao_duplica_quando_o_xml_ja_esta_cancelado(): void
    {
        $xml = str_replace('<cStat>100</cStat>', '<cStat>101</cStat>',
            file_get_contents(base_path('tests/fixtures/nfse-nacional-minima.xml')));
        $local = (new \App\Services\AutomacaoFiscal\DanfseNacionalLocal)
            ->comMarcaDagua(\App\Services\AutomacaoFiscal\DanfseNacionalLocal::CANCELADA);
        $this->assertSame(1, substr_count($local->generateHtml($local->parseXml($xml)), 'class="watermark-danfse"'));
    }

    public function test_extrai_nfse_de_envelope(): void
    {
        $inner = file_get_contents(base_path('tests/fixtures/nfse-nacional-minima.xml'));
        $this->assertIsString($inner);

        $envelope = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<nfseProc xmlns="http://www.sped.fazenda.gov.br/nfse">'
            .preg_replace('/^<\?xml[^>]*>\s*/', '', $inner)
            .'</nfseProc>';

        $gerador = new NfseDanfseGenerator();
        $extraido = $gerador->extrairXmlNfse($envelope);
        $this->assertStringContainsString('<NFSe', $extraido);
        $this->assertStringNotContainsString('<nfseProc', $extraido);

        $pdf = $gerador->gerarPdf($envelope);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(2000, strlen($pdf));
    }

    public function test_xml_invalido_lanca_excecao(): void
    {
        $this->expectException(RuntimeException::class);
        (new NfseDanfseGenerator())->gerarPdf('nao e xml');
    }

    public function test_xml_sem_nfse_lanca_excecao(): void
    {
        $this->expectException(RuntimeException::class);
        (new NfseDanfseGenerator())->gerarPdf('<raiz><foo>1</foo></raiz>');
    }

    private function pdfContem(string $pdf, string $needle): bool
    {
        if (str_contains($pdf, $needle)) {
            return true;
        }

        if (preg_match_all('/stream\r?\n(.*?)endstream/s', $pdf, $matches) === false) {
            return false;
        }

        foreach ($matches[1] as $stream) {
            $decoded = @gzuncompress($stream);
            if (! is_string($decoded)) {
                $decoded = @gzinflate($stream);
            }
            if (is_string($decoded) && str_contains($decoded, $needle)) {
                return true;
            }
        }

        return false;
    }
}
