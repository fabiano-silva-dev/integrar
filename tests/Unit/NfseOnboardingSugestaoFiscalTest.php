<?php

namespace Tests\Unit;

use App\Services\Documentos\CredenciaisIaDocumentoService;
use App\Services\Nfse\SugestaoFiscalOnboardingNfse;
use App\Services\Nfse\ConsolidacaoFiscalOnboardingNfse;
use App\Services\Nfse\EvidenciaNfse;
use PHPUnit\Framework\TestCase;

class NfseOnboardingSugestaoFiscalTest extends TestCase
{
    public function test_competencia_e_regime_delimitam_sugestao_do_servico(): void
    {
        $empresa = ['regime' => 'simples_nacional', 'regApTribSN' => '1', 'regime_especial' => 'nao'];
        $evidencia = ['competencia' => '2026-10-01', 'empresa' => $empresa];
        $this->assertTrue(SugestaoFiscalOnboardingNfse::contextoCompativel($evidencia, $empresa, '2026-12'));
        foreach (['2025-12-01', '2027-01-01', '2026-02-30', null] as $data) {
            $this->assertFalse(SugestaoFiscalOnboardingNfse::contextoCompativel(
                array_replace($evidencia, ['competencia' => $data]), $empresa, '2026-12'));
        }
        $this->assertFalse(SugestaoFiscalOnboardingNfse::contextoCompativel(
            $evidencia, array_replace($empresa, ['regApTribSN' => '2']), '2026-12'));
        $this->assertFalse(SugestaoFiscalOnboardingNfse::contextoCompativel(
            $evidencia, array_replace($empresa, ['regime' => 'normal']), '2026-12'));
    }

    public function test_retencoes_pis_cofins_omissas_exigem_totais_coerentes(): void
    {
        $campos = $this->camposServico($this->xmlFiscal());
        $this->assertSame('nao', $campos['retencoes.pis']);
        $this->assertSame('nao', $campos['retencoes.cofins']);
        $campos = $this->camposServico($this->xmlFiscal(valoresNfse: '<vLiq>149.99</vLiq>'));
        $this->assertNull($campos['retencoes.pis']);
        $this->assertNull($campos['retencoes.cofins']);
        $campos = $this->camposServico($this->xmlFiscal(federais: '<piscofins><tpRetPisCofins>3</tpRetPisCofins></piscofins>'));
        $this->assertNull($campos['retencoes.pis']);
        $this->assertNull($campos['retencoes.cofins']);
    }

    public function test_extrai_ibscbs_no_leiaute_direto_do_portal_e_no_agrupado(): void
    {
        $par = '<CST>000</CST><cClassTrib>000001</cClassTrib>';
        foreach ([$par, '<gIBSCBS>'.$par.'</gIBSCBS>'] as $trib) {
            $xml = str_replace('</infDPS>', '<IBSCBS><indFinal>0</indFinal><cIndOp>100301</cIndOp>'
                .'<valores><trib>'.$trib.'</trib></valores></IBSCBS></infDPS>', $this->xmlFiscal());
            $campos = $this->camposServico($xml);
            $this->assertSame('exigido', $campos['ibscbs']);
            $this->assertSame('000', $campos['cst']);
            $this->assertSame('000001', $campos['cclass_trib']);
            $this->assertSame('100301', $campos['ind_op']);
        }
    }

    public function test_ibscbs_nao_combina_caminhos_nem_aceita_pares_invalidos(): void
    {
        foreach ([
            '',
            '<CST>000</CST>',
            '<CST>000</CST><gIBSCBS><cClassTrib>000001</cClassTrib></gIBSCBS>',
            '<CST/><gIBSCBS><CST>000</CST><cClassTrib>000001</cClassTrib></gIBSCBS>',
            '<CST>000</CST><cClassTrib>200001</cClassTrib>',
            '<CST>00</CST><cClassTrib>000001</cClassTrib>',
            '<CST>000</CST><CST>000</CST><cClassTrib>000001</cClassTrib>',
            '<CST>000</CST><cClassTrib>000001</cClassTrib>'
                .'<gIBSCBS><CST>200</CST><cClassTrib>200001</cClassTrib></gIBSCBS>',
        ] as $trib) {
            $xml = str_replace('</infDPS>', '<IBSCBS><cIndOp>100301</cIndOp>'
                .'<valores><trib>'.$trib.'</trib></valores></IBSCBS></infDPS>', $this->xmlFiscal());
            $campos = $this->camposServico($xml);
            $this->assertNull($campos['ibscbs'], $trib);
            $this->assertNull($campos['cst'], $trib);
            $this->assertNull($campos['cclass_trib'], $trib);
            $this->assertSame('100301', $campos['ind_op']);
        }
    }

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
        $this->assertSame('nao', $servico['retencoes.csll']);
        $this->assertNull($servico['deducoes_beneficios']);
        $this->assertNull($servico['ibscbs']);
        $json = json_encode([$empresa, $servico]);
        foreach (['11222333000181', '52998224725', 'Nome privado', 'privada'] as $privado) {
            $this->assertStringNotContainsString($privado, $json);
        }
    }

    private function xmlFiscal(
        string $federais = '',
        string $valoresNfse = '<vTotalRet>0.00</vTotalRet><vLiq>150.00</vLiq>',
        string $ajustes = '',
        string $municipais = '',
        string $descontos = '',
        string $retencaoIss = '1',
    ): string {
        return <<<XML
        <NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe><valores>{$valoresNfse}</valores><DPS><infDPS>
            <prest><regTrib><opSimpNac>3</opSimpNac><regApTribSN>1</regApTribSN><regEspTrib>0</regEspTrib></regTrib></prest>
            <valores><vServPrest><vServ>150.00</vServ></vServPrest>{$descontos}{$ajustes}
                <trib><tribMun><tribISSQN>1</tribISSQN><tpRetISSQN>{$retencaoIss}</tpRetISSQN>{$municipais}</tribMun>
                <tribFed>{$federais}</tribFed></trib>
            </valores>
        </infDPS></DPS></infNFSe></NFSe>
        XML;
    }

    private function camposServico(string $xml): array
    {
        $indexado = (new EvidenciaNfse)->extrair($xml)['perfil_fiscal'];
        $this->assertSame(EvidenciaNfse::VERSAO_PERFIL_FISCAL, $indexado['versao']);
        $analisador = new SugestaoFiscalOnboardingNfse($this->createMock(CredenciaisIaDocumentoService::class));
        $this->assertSame($indexado['servico'], $analisador->extrair($xml, false));

        return $indexado['servico'];
    }

    public function test_preenche_campos_comprovados_pelo_total_e_pelo_liquido_mesmo_sem_tags_de_retencao(): void
    {
        $xmls = [
            $this->xmlFiscal(federais: '<piscofins><tpRetPisCofins>0</tpRetPisCofins></piscofins>'),
            $this->xmlFiscal(valoresNfse: '<vLiq>145.00</vLiq><vBC>147.00</vBC>',
                descontos: '<vDescCondIncond><vDescIncond>3.00</vDescIncond><vDescCond>2.00</vDescCond></vDescCondIncond>'),
            $this->xmlFiscal(federais: '<vRetIRRF>0.00</vRetIRRF><vRetCP>0.00</vRetCP><vRetCSLL>0.00</vRetCSLL>'),
        ];
        $amostra = [];
        $esperados = ['deducoes_beneficios', 'retencoes.irrf', 'retencoes.inss', 'retencoes.csll'];
        foreach ($xmls as $xml) {
            $campos = $this->camposServico($xml);
            foreach ($esperados as $campo) {
                $this->assertSame('nao', $campos[$campo], $campo);
            }
            $amostra[] = $campos;
        }
        $candidatos = (new ConsolidacaoFiscalOnboardingNfse)->consolidar(array_map(fn ($campos) => ['campos' => $campos], $amostra))['candidatos'];
        foreach ($esperados as $campo) {
            $this->assertSame('nao', $candidatos[$campo], $campo);
        }
    }

    public function test_nao_inventa_retencoes_ausentes_quando_os_totais_nao_comprovam_a_ausencia(): void
    {
        foreach ([
            $this->xmlFiscal(valoresNfse: '<vLiq>149.99</vLiq>'),
            $this->xmlFiscal(valoresNfse: '<vTotalRet>0.00</vTotalRet><vLiq>149.99</vLiq>'),
            $this->xmlFiscal(valoresNfse: '<vTotalRet>1.00</vTotalRet><vLiq>150.00</vLiq>'),
            $this->xmlFiscal(valoresNfse: '<vTotalRet/><vLiq>150.00</vLiq>'),
            $this->xmlFiscal(valoresNfse: '<vLiq>150.00</vLiq>', descontos: '<vDescCondIncond><vDescCond>abc</vDescCond></vDescCondIncond>'),
            $this->xmlFiscal(federais: '<vRetIRRF>0.00</vRetIRRF><vRetIRRF>0.00</vRetIRRF>'),
            $this->xmlFiscal(federais: '<vRetIRRF>10.00</vRetIRRF>'),
            $this->xmlFiscal(federais: '<piscofins><tpRetPisCofins>3</tpRetPisCofins></piscofins>'),
            $this->xmlFiscal(retencaoIss: '2'),
        ] as $xml) {
            $campos = $this->camposServico($xml);
            $this->assertNull($campos['retencoes.irrf']);
            $this->assertNull($campos['retencoes.inss']);
            $this->assertNull($campos['retencoes.csll']);
        }

        $retidos = $this->camposServico($this->xmlFiscal(
            federais: '<vRetIRRF>7.00</vRetIRRF><vRetCP>3.00</vRetCP>',
            valoresNfse: '<vTotalRet>10.00</vTotalRet><vLiq>140.00</vLiq>',
        ));
        $this->assertSame('sim', $retidos['retencoes.irrf']);
        $this->assertSame('sim', $retidos['retencoes.inss']);
        $this->assertNull($retidos['retencoes.csll']);
        $naoRetidos = $this->camposServico($this->xmlFiscal());
        $resumo = (new ConsolidacaoFiscalOnboardingNfse)->consolidar([['campos' => $retidos], ['campos' => $naoRetidos]]);
        foreach (['retencoes.irrf','retencoes.inss','retencoes.csll'] as $campo) {
            $this->assertArrayNotHasKey($campo, $resumo['candidatos']);
        }
    }

    public function test_csll_usa_indicador_das_contribuicoes_sociais_sem_confundir_o_valor_agregado(): void
    {
        foreach (['1'=>'sim', '2'=>'sim', '3'=>'sim', '4'=>'nao', '5'=>'nao', '6'=>'nao', '7'=>'sim', '8'=>'sim', '9'=>'sim', '0'=>null] as $tipo => $esperado) {
            $campos = $this->camposServico($this->xmlFiscal(
                federais: "<piscofins><tpRetPisCofins>{$tipo}</tpRetPisCofins></piscofins><vRetCSLL>5.00</vRetCSLL>",
                valoresNfse: '<vTotalRet>5.00</vTotalRet><vLiq>145.00</vLiq>',
            ));
            $this->assertSame($esperado, $campos['retencoes.csll'], (string) $tipo);
        }

        $semIndicador = $this->camposServico($this->xmlFiscal(
            federais: '<vRetCSLL>5.00</vRetCSLL>',
            valoresNfse: '<vTotalRet>5.00</vTotalRet><vLiq>145.00</vLiq>',
        ));
        $this->assertNull($semIndicador['retencoes.csll']);

        $semValor = $this->camposServico($this->xmlFiscal(
            federais: '<piscofins><tpRetPisCofins>8</tpRetPisCofins></piscofins>',
            valoresNfse: '<vLiq>145.00</vLiq>',
        ));
        $this->assertSame('sim', $semValor['retencoes.csll']);
    }

    public function test_deducoes_e_beneficios_utilizam_os_leiautes_do_iss_sem_confundir_descontos(): void
    {
        foreach ([
            $this->xmlFiscal(ajustes: '<vDedRed><vDR>10.00</vDR></vDedRed>'),
            $this->xmlFiscal(ajustes: '<vAjusteBC><pAjusteBCISSQN>10.00</pAjusteBCISSQN></vAjusteBC>'),
            $this->xmlFiscal(municipais: '<BM><nBM>43080030400001</nBM></BM>'),
            $this->xmlFiscal(valoresNfse: '<tpBM>4</tpBM><vLiq>150.00</vLiq>'),
            $this->xmlFiscal(valoresNfse: '<vCalcDR>15.00</vCalcDR><vLiq>150.00</vLiq>'),
            $this->xmlFiscal(valoresNfse: '<vCalcAjusteBCISSQN>15.00</vCalcAjusteBCISSQN><vLiq>150.00</vLiq>'),
        ] as $xml) {
            $this->assertSame('sim', $this->camposServico($xml)['deducoes_beneficios']);
        }

        foreach ([
            $this->xmlFiscal(ajustes: '<vAjusteBC/>'),
            $this->xmlFiscal(ajustes: '<vDedRed><pDR>101.00</pDR></vDedRed>'),
            $this->xmlFiscal(valoresNfse: '<vBC>140.00</vBC><vLiq>150.00</vLiq>'),
            $this->xmlFiscal(municipais: '<BM><nBM>inválido</nBM></BM>'),
            $this->xmlFiscal(valoresNfse: '<vTotalRet>0.00</vTotalRet>'),
        ] as $xml) {
            $this->assertNull($this->camposServico($xml)['deducoes_beneficios']);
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
