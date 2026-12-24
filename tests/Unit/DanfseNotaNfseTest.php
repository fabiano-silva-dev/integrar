<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\Nfse\Nota;
use App\Services\AutomacaoFiscal\NfseDanfseGenerator;
use App\Services\Nfse\DanfseNotaNfse;
use App\Services\Nfse\DocumentosAutorizadosNfse;
use Mockery;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class DanfseNotaNfseTest extends TestCase
{
    private function dados(): array
    {
        $empresa = new Empresa;
        $empresa->id = 10;
        $empresa->empresa_operadora_id = 20;
        $nota = new Nota;
        $nota->id = 30;
        $nota->empresa_id = 10;
        $nota->empresa_operadora_id = 20;
        $nota->status = 'emitida';
        $nota->portal = ['chave' => str_repeat('1', 45).'D0KS3'];
        return [$empresa, $nota];
    }

    public function test_download_recupera_xml_diretamente_sem_consultar_visualizacao(): void
    {
        [$empresa, $nota] = $this->dados();
        $docs = Mockery::mock(DocumentosAutorizadosNfse::class);
        $docs->shouldNotReceive('possui');
        $docs->shouldReceive('xml')->once()->with($empresa, $nota, 40)->andReturn('<NFSe/>');
        $gerador = Mockery::mock(NfseDanfseGenerator::class);
        $gerador->shouldReceive('gerarPdf')->once()->with('<NFSe/>', null)->andReturn('%PDF-1.4');
        $this->assertSame('%PDF-1.4', (new DanfseNotaNfse($docs, $gerador))->gerar($empresa, $nota, 40));
    }

    public function test_nota_cancelada_no_sistema_sai_com_marca_dagua_de_cancelada(): void
    {
        [$empresa, $nota] = $this->dados();
        $nota->portal = $nota->portal + ['cancelamento' => ['estado' => 'cancelada']];
        $docs = Mockery::mock(DocumentosAutorizadosNfse::class);
        $docs->shouldReceive('xml')->once()->andReturn('<NFSe/>');
        $gerador = Mockery::mock(NfseDanfseGenerator::class);
        $gerador->shouldReceive('gerarPdf')->once()->with('<NFSe/>', 'CANCELADA')->andReturn('%PDF-1.4');
        $this->assertSame('%PDF-1.4', (new DanfseNotaNfse($docs, $gerador))->gerar($empresa, $nota, 40));
    }

    public function test_cancelamento_pendente_nao_marca_como_cancelada(): void
    {
        [$empresa, $nota] = $this->dados();
        $nota->portal = $nota->portal + ['cancelamento' => ['estado' => 'incerto']];
        $docs = Mockery::mock(DocumentosAutorizadosNfse::class);
        $docs->shouldReceive('xml')->once()->andReturn('<NFSe/>');
        $gerador = Mockery::mock(NfseDanfseGenerator::class);
        $gerador->shouldReceive('gerarPdf')->once()->with('<NFSe/>', null)->andReturn('%PDF-1.4');
        (new DanfseNotaNfse($docs, $gerador))->gerar($empresa, $nota, 40);
    }

    public function test_xml_indisponivel_nao_gera_pdf_alternativo(): void
    {
        [$empresa, $nota] = $this->dados();
        $docs = Mockery::mock(DocumentosAutorizadosNfse::class);
        $docs->shouldReceive('xml')->once()->andThrow(new RuntimeException('XML indisponível'));
        $gerador = Mockery::mock(NfseDanfseGenerator::class);
        $gerador->shouldNotReceive('gerarPdf');
        try {
            (new DanfseNotaNfse($docs, $gerador))->gerar($empresa, $nota, 40);
            $this->fail('O PDF não deve ser gerado.');
        } catch (HttpException $e) {
            $this->assertSame(422, $e->getStatusCode());
            $this->assertStringContainsString('importe o XML original', $e->getMessage());
        }
    }

    public function test_nota_de_outro_escritorio_nao_consulta_xml(): void
    {
        [$empresa, $nota] = $this->dados();
        $nota->empresa_operadora_id = 99;
        $docs = Mockery::mock(DocumentosAutorizadosNfse::class);
        $docs->shouldNotReceive('xml');
        $gerador = Mockery::mock(NfseDanfseGenerator::class);
        $gerador->shouldNotReceive('gerarPdf');
        $this->expectException(HttpException::class);
        (new DanfseNotaNfse($docs, $gerador))->gerar($empresa, $nota, 40);
    }
}
