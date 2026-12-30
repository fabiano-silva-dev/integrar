<?php

namespace Tests\Feature;

use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Services\Nfse\CadastrosAcervoNfse;
use App\Services\Nfse\EnriquecimentoAcervoNfse;
use App\Services\Nfse\XmlAcervoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** XML já guardado que ficou sem conferência é conferido de novo sem acessar portal ou API. */
class NfseReconferenciaXmlAcervoTenantTest extends TestCase
{
    use DatabaseTransactions;

    private int $numero = 1;
    private string $lote;

    private function nota(Empresa $empresa, string $status, string $validacao = XmlAcervoNfse::INCONCLUSIVO): DocumentoFiscal
    {
        $this->lote ??= (string) random_int(100000000, 999999999);
        $nota = (new DocumentoFiscal)->forceFill([
            'empresa_operadora_id' => $empresa->empresa_operadora_id, 'empresa_id' => $empresa->id, 'tipo_documento' => 'nfse', 'entrada_saida' => 'S',
            'origem' => 'nfse_nacional_extrato_txt', 'chave_acesso' => '8'.str_pad($this->lote.$this->numero, 49, '0', STR_PAD_LEFT), 'numero' => (string) $this->numero++,
            'competencia' => '2026-06', 'data_emissao' => '2026-06-10', 'valor_total' => '100.00', 'situacao' => 'P100_GERADA',
            'nfse_enriquecimento_status' => $status, 'nfse_enriquecimento_erro' => 'XML_NAO_CONFERIDO', 'nfse_xml_validacao' => $validacao,
            'xml_storage_path' => 'fixture/'.$this->numero.'.xml',
        ]);
        $nota->save();

        return $nota;
    }

    public function test_confirma_so_o_que_passa_na_conferencia_e_vincula_os_cadastros(): void
    {
        $a = EmpresasOperadora::factory()->create(['ativo' => true]);
        $empresa = Empresa::factory()->create(['empresa_operadora_id' => $a->id, 'ativo' => true]);
        $outra = Empresa::factory()->create(['empresa_operadora_id' => EmpresasOperadora::factory()->create(['ativo' => true])->id, 'ativo' => true]);
        $valida = $this->nota($empresa, 'detalhes_portal');
        $falha = $this->nota($empresa, 'falha');
        $continuaInvalida = $this->nota($empresa, 'detalhes_portal');
        $naFila = $this->nota($empresa, 'na_fila');
        $deOutra = $this->nota($outra, 'detalhes_portal');

        $this->partialMock(XmlAcervoNfse::class, function ($mock) use ($continuaInvalida, $naFila, $deOutra) {
            $mock->shouldReceive('ler')->andReturnUsing(function ($e, $nota) use ($naFila, $deOutra) {
                $this->assertNotContains($nota->id, [$naFila->id, $deOutra->id], 'Só notas da empresa e fora da fila são lidas.');

                return '<xml/>';
            });
            $mock->shouldReceive('verificar')->andReturnUsing(fn ($e, $nota) => $nota->id === $continuaInvalida->id ? XmlAcervoNfse::INCONCLUSIVO : XmlAcervoNfse::CONFIRMADO);
        });
        $processadas = [];
        $this->partialMock(CadastrosAcervoNfse::class, function ($mock) use (&$processadas) {
            $mock->shouldReceive('processar')->andReturnUsing(function ($e, $id) use (&$processadas) {
                $processadas[] = $id;
            });
        });

        $this->assertSame(['analisadas' => 3, 'confirmadas' => 2], app(EnriquecimentoAcervoNfse::class)->reconferirXmlGuardado($empresa));
        $this->assertSame([$valida->id, $falha->id], $processadas);
        foreach ([$valida, $falha] as $nota) {
            $this->assertSame(['xml_confirmado', 'confirmado', null], [$nota->fresh()->nfse_enriquecimento_status, $nota->fresh()->nfse_xml_validacao, $nota->fresh()->nfse_enriquecimento_erro]);
        }
        $this->assertSame(['detalhes_portal', 'inconclusivo'], [$continuaInvalida->fresh()->nfse_enriquecimento_status, $continuaInvalida->fresh()->nfse_xml_validacao]);
        $this->assertSame('na_fila', $naFila->fresh()->nfse_enriquecimento_status);
        $this->assertSame('detalhes_portal', $deOutra->fresh()->nfse_enriquecimento_status);
    }
}
