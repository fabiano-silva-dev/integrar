<?php

namespace Tests\Unit;

use App\Services\Nfse\ImportacaoPlanilha;
use App\Services\Nfse\LeitorPlanilha;
use App\Services\Nfse\PreparacaoNfse;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class NfseLeitorPlanilhaTest extends TestCase
{
    public function test_csv_preserva_zeros_e_detecta_mudanca_de_cabecalho(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        try {
            file_put_contents($path, "\xEF\xBB\xBFRelatório\nDocumento;Valor;Serviço\n01234567890;1.234,56;S1\n");
            $leitor = new LeitorPlanilha;
            $a = $leitor->ler($path, 'csv', 2);
            $this->assertSame(['Documento', 'Valor', 'Serviço'], $a['colunas']);
            $this->assertSame('01234567890', $a['linhas'][3][0]);
            file_put_contents($path, "Relatório\nValor;Documento;Serviço\n1.234,56;01234567890;S1\n");
            $b = $leitor->ler($path, 'csv', 2);
            $this->assertNotSame($a['assinatura'], $b['assinatura']);
        } finally {
            unlink($path);
        }
    }

    public function test_excel_reconhece_formula_sem_executar(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        $book = new Spreadsheet;
        try {
            $book->getActiveSheet()->fromArray([['Documento', 'Valor'], ['52998224725', '=1+2']]);
            $writer = new Xlsx($book);
            $writer->setPreCalculateFormulas(false);
            $writer->save($path);
            $resultado = (new LeitorPlanilha)->ler($path, 'xlsx', 1);
            $this->assertTrue($resultado['formulas'][2][1]);
            $this->assertNotSame('3', $resultado['linhas'][2][1]);
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_excel_preserva_zeros_iniciais_da_mascara_na_aba_selecionada(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        $book = new Spreadsheet;
        try {
            $book->getActiveSheet()->fromArray([['CPF', 'Valor'], [123456797, 10]]);
            $aba = $book->createSheet()->setTitle('Pagamentos');
            $aba->fromArray([
                ['CPF / CNPJ', 'Valor pago'],
                [123456797, 123.45],
                [123456797, 40],
                [191, 50],
            ]);
            $aba->getStyle('A2')->getNumberFormat()->setFormatCode('00000000000');
            $aba->getStyle('B2')->getNumberFormat()->setFormatCode('"R$ "0.00');
            $aba->getStyle('A4')->getNumberFormat()->setFormatCode('00000000000000');
            (new Xlsx($book))->save($path);

            $leitor = new LeitorPlanilha;
            $r = $leitor->detectar($path, 'xlsx', 1);
            $this->assertSame([2 => ['00123456797', '123.45'], 3 => ['123456797', '40'], 4 => ['00000000000191', '50']], $r['linhas']);
            $this->assertSame($r['linhas'], $leitor->ler($path, 'xlsx', 1, aba: 1)['linhas']);
            $this->assertSame('123456797', $leitor->ler($path, 'xlsx', 1)['linhas'][2][0]);
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_excel_detecta_colunas_e_exclui_total_com_formula(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        $book = new Spreadsheet;
        try {
            $book->getActiveSheet()->setTitle('Clientes')->fromArray([
                ['Relatório mensal'],
                ['Nome completo', 'Endereço completo', 'CPF', 'Valor pago'],
                ['Cliente A', 'Endereço fictício A', '529.982.247-25', 934.16],
                ['Cliente B', 'Endereço fictício B', '111.444.777-35', 200],
                ['Total', null, null, '=SUM(D3:D4)'],
            ]);
            (new Xlsx($book))->save($path);
            $r = (new LeitorPlanilha)->detectar($path, 'xlsx');
            $this->assertSame(2, $r['cabecalho']);
            $this->assertSame('Clientes', $r['nome_aba']);
            $this->assertSame([5], $r['ignoradas']);
            $this->assertSame([3, 4], array_keys($r['linhas']));
            $this->assertSame('934.16', $r['linhas'][3][3]);
            $this->assertTrue($r['numericas'][3][3]);
            $this->assertSame(2, $r['sugestoes']['coluna_tomador']);
            $this->assertSame(3, $r['sugestoes']['coluna_valor']);
            $this->assertSame(0, $r['sugestoes']['coluna_nome']);
            $this->assertSame(1, $r['sugestoes']['coluna_endereco']);
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_csv_detecta_separador_e_cabecalho(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        try {
            file_put_contents($path, "Relatório\nNome,CPF,Valor pago\nCliente A,52998224725,200\nTotal,,200\n");
            $r = (new LeitorPlanilha)->detectar($path, 'csv');
            $this->assertSame(',', $r['delimitador']);
            $this->assertSame(2, $r['cabecalho']);
            $this->assertSame([4], $r['ignoradas']);
            $this->assertCount(1, $r['linhas']);
        } finally {
            unlink($path);
        }
    }

    public function test_valores_usam_decimais_exatos_e_nao_adivinham_formato(): void
    {
        $service = new ImportacaoPlanilha(new PreparacaoNfse, new LeitorPlanilha);
        $this->assertSame('1234.56', $service->normalizarValor('1.234,56', 'br'));
        $this->assertSame('1.20', $service->normalizarValor('1.2', 'decimal'));
        $this->assertSame('0.01', $service->normalizarValor('0,01', 'br'));
        $this->assertNull($service->normalizarValor('1234.56', 'br'));
        $this->assertNull($service->normalizarValor('1,234', 'br'));
        $this->assertNull($service->normalizarValor('-5', 'decimal'));
        $this->assertNull($service->normalizarValor('0,00', 'br'));
    }

    public function test_normaliza_texto_monetario_e_recusa_valores_ambiguos_ou_invalidos(): void
    {
        $this->assertSame('1234.56', ImportacaoPlanilha::normalizarValor("R\$\u{00a0}1.234,56", 'auto'));
        $this->assertSame('1234.56', ImportacaoPlanilha::normalizarValor('R$1.234,56', 'br'));
        $this->assertSame('1234.56', ImportacaoPlanilha::normalizarValor('1234.56', 'auto'));
        $this->assertSame('1234.50', ImportacaoPlanilha::normalizarValor('BRL 1234,5', 'auto'));
        $this->assertSame('200.00', ImportacaoPlanilha::normalizarValor('200', 'auto'));
        $this->assertSame('200.00', ImportacaoPlanilha::normalizarValor('00000000000200', 'decimal'));
        $this->assertSame('1234.00', ImportacaoPlanilha::normalizarValor('1.234', 'br'));
        foreach (['1.234', '12,345', 'R$ 0,00', 'R$ -10,00', 'USD 10.00', '1 2,00', '1.23.456,78', '12345678901234,00'] as $valor) {
            $this->assertNull(ImportacaoPlanilha::normalizarValor($valor, 'auto'), $valor);
        }
    }

    public function test_sugere_contratante_como_nome_quando_ha_um_pagador_separado(): void
    {
        $sugestoes = (new LeitorPlanilha)->sugerir(['Data', 'Cliente (contratante)', 'Pagador', 'CPF / CNPJ', 'Valor pago']);
        $this->assertSame(1, $sugestoes['coluna_nome']);
    }

    public function test_excel_lista_abas_reais_e_detecta_cabecalho_da_aba_escolhida(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        $book = new Spreadsheet;
        try {
            $book->getActiveSheet()->setTitle('Janeiro')->fromArray([['CPF', 'Valor'], ['52998224725', 100]]);
            $book->createSheet()->setTitle('Fevereiro')->fromArray([['Relatório'], ['Nome', 'CPF', 'Valor'], ['Cliente B', '11144477735', 200]]);
            (new Xlsx($book))->save($path);
            $leitor = new LeitorPlanilha;
            $this->assertSame(['Janeiro', 'Fevereiro'], $leitor->abas($path, 'xlsx'));
            $r = $leitor->detectar($path, 'xlsx', 1);
            $this->assertSame(1, $r['aba']);
            $this->assertSame(2, $r['cabecalho']);
            $this->assertSame('Fevereiro', $r['nome_aba']);
            $this->assertSame(['Janeiro', 'Fevereiro'], $r['abas']);
            $this->assertSame('200', $r['linhas'][3][2]);
            $automatica = $leitor->detectar($path, 'xlsx');
            $this->assertSame(0, $automatica['aba']);
            $this->assertSame('Janeiro', $automatica['nome_aba']);
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_formatacao_brasileira_preserva_centavos_sem_float(): void
    {
        $this->assertSame('2.000,00', ImportacaoPlanilha::formatarValorBr('2000'));
        $this->assertSame('934,16', ImportacaoPlanilha::formatarValorBr('934.16'));
        $this->assertSame('1.234,50', ImportacaoPlanilha::formatarValorBr('1234.5'));
        $this->assertSame('9.999.999.999.999,99', ImportacaoPlanilha::formatarValorBr('9999999999999.99'));
        $this->assertSame('inválido', ImportacaoPlanilha::formatarValorBr('inválido'));
    }

    public function test_excel_com_margem_vazia_total_com_texto_e_rodape(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        $book = new Spreadsheet;
        try {
            $book->getActiveSheet()->setTitle('Recebimentos')->fromArray([
                [null, 'Recebimentos para emissão'],
                [null, 'Período: 30/12/2026 a 31/12/2026'],
                [null, 'Data', 'Cliente (contratante)', 'Pagador', 'CPF / CNPJ', 'Valor pago', 'Endereço completo com CEP / situação'],
                [null, 46386, 'Cliente A', 'Pagador A', '529.982.247-25', 1500, 'Cliente já consta no emissor: só CPF, nome e valor.'],
                [null, 46386, 'Cliente B', 'Cliente B', '111.444.777-35', 250.5, 'Rua Exemplo, 10, Centro, Santa Maria - RS, 97010-000'],
                [null],
                [null, 'Total', null, null, null, '=SUM(F4:F5)', '1 nota com endereço'],
                [null, 'Fonte: relatório de recebimentos.'],
            ]);
            (new Xlsx($book))->save($path);
            $r = (new LeitorPlanilha)->detectar($path, 'xlsx');
            $this->assertSame(3, $r['cabecalho']);
            $this->assertSame(['Data', 'Cliente (contratante)', 'Pagador', 'CPF / CNPJ', 'Valor pago', 'Endereço completo com CEP / situação'], $r['colunas']);
            $this->assertSame([4, 5], array_keys($r['linhas']));
            $this->assertSame([7, 8], $r['ignoradas']);
            $this->assertSame('250.5', $r['linhas'][5][4]);
            $this->assertTrue($r['numericas'][5][4], 'A marca de número acompanha a coluna sem a margem.');
            $this->assertSame([1, 3, 4, 5], [$r['sugestoes']['coluna_nome'], $r['sugestoes']['coluna_tomador'], $r['sugestoes']['coluna_valor'], $r['sugestoes']['coluna_endereco']]);
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_coluna_com_dados_e_sem_titulo_continua_recusada(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        try {
            file_put_contents($path, "Nome;;CPF;Valor\nCliente A;dado;52998224725;10,00\n");
            $this->expectException(\Illuminate\Validation\ValidationException::class);
            (new LeitorPlanilha)->ler($path, 'csv', 1);
        } finally {
            unlink($path);
        }
    }

    public function test_linha_total_com_documento_de_cliente_nao_some_da_conferencia(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        try {
            file_put_contents($path, "Nome;CPF;Valor\nCliente A;52998224725;10,00\nTotal;11144477735;20,00\n");
            $this->assertSame([2, 3], array_keys((new LeitorPlanilha)->ler($path, 'csv', 1)['linhas']));
        } finally {
            unlink($path);
        }
    }
}
