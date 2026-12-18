<?php

namespace Tests\Unit;

use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Services\Nfse\XmlAcervoNfse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class XmlAcervoNfseTest extends TestCase
{
    public static function casos(): array
    {
        return [
            'outra operadora' => [2, 7, '', '', 'divergente'],
            'outra empresa' => [1, 8, '', '', 'divergente'],
            'ambiente duplicado' => [1, 7, '</tpAmb>', '</tpAmb><tpAmb>2</tpAmb>', 'divergente'],
            'identidade dupla' => [1, 7, '</toma>', '<CPF>11111111111</CPF></toma>', 'divergente'],
            'tomador ausente' => [1, 7, '<CPF>12345678901</CPF>', '', 'inconclusivo'],
            'data impossível' => [1, 7, '2026-02-20', '2026-02-30', 'inconclusivo'],
            'valor exponencial' => [1, 7, '10.00', '1e1', 'inconclusivo'],
            'tomador divergente' => [1, 7, '12345678901', '11111111111', 'divergente'],
        ];
    }

    #[DataProvider('casos')]
    public function test_bloqueia_antes_da_assinatura(int $op, int $id, string $de, string $para, string $esperado): void
    {
        $empresa = (new Empresa)->forceFill(['id' => 7, 'empresa_operadora_id' => 1, 'cnpj' => '12345678000199']);
        $chave = str_repeat('1', 50);
        $nota = (new DocumentoFiscal)->forceFill([
            'empresa_operadora_id' => $op, 'empresa_id' => $id, 'tipo_documento' => 'nfse',
            'entrada_saida' => 'S', 'chave_acesso' => $chave, 'cnpj_destinatario' => '12345678901',
            'competencia' => '2026-02', 'valor_total' => '10.00',
        ]);
        $xml = <<<XML
        <NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe Id="NFS{$chave}">
        <emit><CNPJ>12345678000199</CNPJ></emit><cStat>100</cStat>
        <DPS><infDPS><tpAmb>1</tpAmb><dCompet>2026-02-20</dCompet>
        <prest><CNPJ>12345678000199</CNPJ></prest><toma><CPF>12345678901</CPF></toma>
        <valores><vServPrest><vServ>10.00</vServ></vServPrest></valores>
        </infDPS></DPS></infNFSe></NFSe>
        XML;
        $this->assertSame($esperado, (new XmlAcervoNfse)->verificar($empresa, $nota, str_replace($de, $para, $xml)));
    }
}
