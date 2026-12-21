<?php

namespace Tests\Unit;

use App\Services\Documentos\CredenciaisIaDocumentoService;
use App\Services\Nfse\SugestaoFiscalOnboardingNfse;
use App\Services\Nfse\ConsolidacaoFiscalOnboardingNfse;
use App\Services\Nfse\EvidenciaNfse;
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
        $indexado = (new EvidenciaNfse)->extrair($xml)['perfil_fiscal'];
        $this->assertSame($empresa, $indexado['empresa']);
        $this->assertSame($servico, $indexado['servico']);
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

    public function test_agrupa_todo_periodo_sem_enviar_identificadores_e_preserva_excecoes_raras(): void
    {
        $linhas = function () {
            for ($i = 0; $i < 250; $i++) {
                $campos = ['iss' => 'tributado', 'iss_retido' => 'nao', 'aliquota_iss' => '2.00'];
                yield [
                    'campos' => $campos, 'padrao' => $campos,
                    'servico' => ['codigo_nacional' => '170101', 'nbs' => null, 'codigo_municipal' => null],
                    'tomador' => 'cpf:cliente-'.($i % 5),
                    'mes' => $i < 200 ? '2026-12' : '2026-07',
                ];
            }
            // O grupo raro ficará fora dos grupos detalhados no prompt, mas altera a conclusão.
            for ($i = 0; $i < 10; $i++) {
                $campos = ['iss' => 'tributado', 'iss_retido' => $i === 9 ? 'tomador' : 'nao', 'aliquota_iss' => $i === 9 ? null : '2.00'];
                yield [
                    'campos' => $campos, 'padrao' => $campos,
                    'servico' => ['codigo_nacional' => '22010'.$i],
                    'tomador' => 'cnpj:cliente-empresa',
                    'mes' => '2026-08',
                ];
            }
        };
        $resumo = (new ConsolidacaoFiscalOnboardingNfse)->consolidar($linhas());
        $this->assertSame(260, $resumo['amostra']);
        $this->assertSame(6, $resumo['tomadores']['distintos']);
        $this->assertSame(11, $resumo['servicos']['total_grupos']);
        $this->assertCount(8, $resumo['servicos']['grupos']);
        $this->assertSame(3, $resumo['servicos']['notas_em_outros_grupos']);
        $this->assertSame(1, $resumo['frequencias']['iss_retido']['tomador']);
        $this->assertSame(1, $resumo['campos_ausentes']['aliquota_iss']);
        $this->assertSame(['iss' => 'tributado'], $resumo['candidatos']);
        $this->assertSame(50, $resumo['meses']['2026-07']);
        $this->assertSame(250, $resumo['servicos']['grupos'][0]['notas']);
        $this->assertSame(5, $resumo['servicos']['grupos'][0]['tomadores_distintos']);
        $this->assertStringNotContainsString('cliente-', json_encode($resumo));
    }

    public function test_mesmo_tomador_com_tratamentos_diferentes_nao_vira_regra_unica(): void
    {
        $linhas = [];
        for ($i = 0; $i < 12; $i++) {
            $v = ['iss_retido' => $i === 11 ? 'tomador' : 'nao', 'aliquota_iss' => number_format($i, 2, '.', '')];
            $linhas[] = ['campos' => $v, 'servico' => ['codigo_nacional' => '170101'], 'tomador' => 'cnpj:privado'];
        }
        $resumo = (new ConsolidacaoFiscalOnboardingNfse)->consolidar($linhas);
        $this->assertSame([], $resumo['candidatos']);
        $this->assertSame(1, $resumo['servicos']['grupos'][0]['tomadores_com_padrao_variavel']);
        $this->assertSame(8, $resumo['servicos']['grupos'][0]['notas_em_outros_padroes']);
        $this->assertSame(4, $resumo['notas_com_outros_valores']['aliquota_iss']);
    }
}
