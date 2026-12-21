<?php

namespace Tests\Unit;

use App\Services\Documentos\CredenciaisIaDocumentoService;
use App\Services\Nfse\SugestaoFiscalOnboardingNfse;
use PHPUnit\Framework\TestCase;

class NfseOnboardingSugestaoFiscalTest extends TestCase
{
    public function test_extrai_so_campos_fiscais_e_nao_presume_retencao_ausente(): void
    {
        $analisador = new SugestaoFiscalOnboardingNfse($this->createMock(CredenciaisIaDocumentoService::class));
        $xml = <<<'XML'
        <NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe><DPS><infDPS>
          <prest><CNPJ>11222333000181</CNPJ><regTrib><opSimpNac>3</opSimpNac><regApTribSN>1</regApTribSN><regEspTrib>0</regEspTrib></regTrib></prest>
          <toma><CPF>52998224725</CPF><xNome>Nome privado</xNome></toma>
          <serv><locPrest><cLocPrestacao>4316907</cLocPrestacao></locPrest><cServ><xDescServ>Descrição privada</xDescServ></cServ></serv>
          <valores><trib><tribMun><tribISSQN>1</tribISSQN><tpRetISSQN>2</tpRetISSQN><pAliq>2.00</pAliq></tribMun>
          <tribFed><piscofins><CST>01</CST><tpRetPisCofins>5</tpRetPisCofins></piscofins><vRetIRRF>10.00</vRetIRRF></tribFed></trib></valores>
        </infDPS></DPS></infNFSe></NFSe>
        XML;
        $empresa = $analisador->extrair($xml, true);
        $servico = $analisador->extrair($xml, false);
        $this->assertSame('simples_nacional', $empresa['regime']);
        $this->assertSame('1', $empresa['regApTribSN']);
        $this->assertSame('nao', $empresa['regime_especial']);
        $this->assertSame('tomador', $servico['iss_retido']);
        $this->assertSame('2.00', $servico['aliquota_iss']);
        $this->assertSame('sim', $servico['retencoes.irrf']);
        $this->assertSame('sim', $servico['retencoes.pis']);
        $this->assertSame('nao', $servico['retencoes.cofins']);
        $this->assertNull($servico['retencoes.inss']);
        $this->assertNull($servico['ibscbs']);
        $json = json_encode([$empresa, $servico]);
        foreach (['11222333000181', '52998224725', 'Nome privado', 'privada'] as $privado) {
            $this->assertStringNotContainsString($privado, $json);
        }
    }

    public function test_nao_sugere_divergencias_ou_aceita_inventar_valores_da_ia(): void
    {
        $analisador = new SugestaoFiscalOnboardingNfse($this->createMock(CredenciaisIaDocumentoService::class));
        $resumo = $analisador->consolidar([
            ['regime'=>'normal','iss'=>'tributado','aliquota_iss'=>'2.00'],
            ['regime'=>'normal','iss'=>'imune','aliquota_iss'=>null],
        ]);
        $this->assertSame(['regime'=>'normal'], $resumo['candidatos']);
        $this->assertSame([], $analisador->validarProposta($resumo['candidatos'], ['regime'=>'mei','iss'=>'tributado']));
        $this->assertSame(['regime'=>'normal'], $analisador->validarProposta($resumo['candidatos'], ['regime'=>'normal','iss'=>'tributado']));
    }
}
