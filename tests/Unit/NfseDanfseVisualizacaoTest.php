<?php

namespace Tests\Unit;

use App\Services\Nfse\DanfseVisualizacao;
use RuntimeException;
use Tests\TestCase;

class NfseDanfseVisualizacaoTest extends TestCase
{
    public function test_gera_pdf_com_campos_do_portal_sem_xml(): void
    {
        $secoes = [
            ['titulo' => 'Identificação da NFS-e', 'campos' => [
                ['rotulo' => 'Nº da NFS-e', 'valor' => '36'],
                ['rotulo' => 'Data da emissão', 'valor' => '30/11/2026 17:14:39'],
            ]],
            ['titulo' => 'Serviço prestado', 'campos' => [
                ['rotulo' => 'Discriminação do serviço', 'valor' => 'Serviço de teste'],
                ['rotulo' => 'Valor do serviço', 'valor' => 'R$ 800,00'],
            ]],
            ['titulo' => 'Tributação IBS/CBS', 'campos' => [
                ['rotulo' => 'Valor IBS', 'valor' => 'R$ 0,56'],
                ['rotulo' => 'Valor CBS', 'valor' => 'R$ 5,04'],
            ]],
        ];
        $this->assertStringStartsWith('%PDF', (new DanfseVisualizacao)->gerar(str_repeat('1', 50), $secoes));
    }

    public function test_gera_pdf_do_layout_atual_com_chave_alfanumerica(): void
    {
        $secoes = [
            ['titulo' => 'Informações da NFS-e', 'campos' => [
                ['rotulo' => 'Número', 'valor' => '57'],
                ['rotulo' => 'Data de geração', 'valor' => '16/12/2026 às 16:05:34-03:00'],
            ]],
            ['titulo' => 'Serviço Prestado', 'campos' => [['rotulo' => 'Descrição do serviço', 'valor' => 'Serviço de teste']]],
            ['titulo' => 'ISSQN', 'campos' => [['rotulo' => 'Valor do Serviço', 'valor' => 'R$ 1.072,80']]],
        ];
        $this->assertStringStartsWith('%PDF', (new DanfseVisualizacao)->gerar(str_repeat('1', 45).'D0KS3', $secoes));
    }

    public function test_rejeita_visualizacao_incompleta(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Campos não localizados na visualização: número da NFS-e, data de emissão, descrição do serviço, valor do serviço.');
        (new DanfseVisualizacao)->gerar(str_repeat('1', 50), [
            ['titulo' => 'Emitente', 'campos' => [['rotulo' => 'CNPJ', 'valor' => '11222333000181']]],
        ]);
    }
}
