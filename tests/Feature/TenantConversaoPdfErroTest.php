<?php

namespace Tests\Feature;

use App\Livewire\ListaConversoesExtrato;
use App\Models\ConversaoExtrato;
use App\Models\EmpresasOperadora;
use App\Models\User;
use App\Services\ConversaoPdfOfxService;
use App\Services\OperadoraStorage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class TenantConversaoPdfErroTest extends TestCase
{
    use DatabaseTransactions;

    private EmpresasOperadora $operadora;

    private User $admin;

    private User $operador;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');

        $this->operadora = EmpresasOperadora::factory()->create();
        $this->admin = User::factory()->admin()->create([
            'empresa_operadora_id' => $this->operadora->id,
        ]);
        $this->operador = User::factory()->create([
            'empresa_operadora_id' => $this->operadora->id,
            'role' => 'operador',
        ]);
    }

    public function test_preserva_pdf_em_diretorio_de_erro(): void
    {
        $this->actingAs($this->admin);

        $conversao = ConversaoExtrato::create([
            'user_id' => $this->admin->id,
            'empresa_operadora_id' => $this->operadora->id,
            'familia_layout' => 'banco_brasil',
            'layout' => 'banco_brasil',
            'nome_arquivo_origem' => 'EXTRATO BB MES 03.pdf',
            'status' => 'processando',
        ]);

        $tempDir = OperadoraStorage::ensureDirectory('temp');
        $tempRelativo = $tempDir . '/upload.pdf';
        Storage::put($tempRelativo, '%PDF-1.4 fake');

        $servico = app(ConversaoPdfOfxService::class);
        $nomeArquivo = $servico->preservarPdfErro($conversao, $tempRelativo);

        $this->assertSame($conversao->id . '_EXTRATO_BB_MES_03.pdf', $nomeArquivo);
        $this->assertFalse(Storage::exists($tempRelativo));
        $this->assertTrue(Storage::exists(
            OperadoraStorage::diskPath('conversoes-erro', $this->operadora->id) . '/' . $nomeArquivo
        ));
    }

    public function test_registrar_erro_grava_nome_do_pdf(): void
    {
        $this->actingAs($this->admin);

        $conversao = ConversaoExtrato::create([
            'user_id' => $this->admin->id,
            'empresa_operadora_id' => $this->operadora->id,
            'familia_layout' => 'banco_brasil',
            'layout' => 'banco_brasil',
            'nome_arquivo_origem' => 'extrato.pdf',
            'status' => 'processando',
        ]);

        app(ConversaoPdfOfxService::class)->registrarErro(
            $conversao,
            'Nenhum lançamento válido encontrado no PDF',
            '141_extrato.pdf'
        );

        $conversao->refresh();

        $this->assertSame('erro', $conversao->status);
        $this->assertSame('141_extrato.pdf', $conversao->nome_arquivo_pdf);
    }

    public function test_admin_pode_baixar_pdf_de_erro(): void
    {
        $this->actingAs($this->admin);

        $nomePdf = '10_extrato.pdf';
        $dir = OperadoraStorage::ensureDirectory('conversoes-erro', $this->operadora->id);
        Storage::put($dir . '/' . $nomePdf, '%PDF-1.4 fake');

        $conversao = ConversaoExtrato::create([
            'user_id' => $this->admin->id,
            'empresa_operadora_id' => $this->operadora->id,
            'familia_layout' => 'banco_brasil',
            'layout' => 'banco_brasil',
            'nome_arquivo_origem' => 'extrato.pdf',
            'nome_arquivo_pdf' => $nomePdf,
            'status' => 'erro',
            'erro_mensagem' => 'Falha',
        ]);

        Livewire::test(ListaConversoesExtrato::class)
            ->call('downloadPdfErro', $conversao->id)
            ->assertFileDownloaded('extrato.pdf');
    }

    public function test_operador_nao_pode_baixar_pdf_de_erro(): void
    {
        $this->actingAs($this->operador);

        $nomePdf = '11_extrato.pdf';
        $dir = OperadoraStorage::ensureDirectory('conversoes-erro', $this->operadora->id);
        Storage::put($dir . '/' . $nomePdf, '%PDF-1.4 fake');

        $conversao = ConversaoExtrato::create([
            'user_id' => $this->operador->id,
            'empresa_operadora_id' => $this->operadora->id,
            'familia_layout' => 'banco_brasil',
            'layout' => 'banco_brasil',
            'nome_arquivo_origem' => 'extrato.pdf',
            'nome_arquivo_pdf' => $nomePdf,
            'status' => 'erro',
            'erro_mensagem' => 'Falha',
        ]);

        Livewire::test(ListaConversoesExtrato::class)
            ->call('downloadPdfErro', $conversao->id)
            ->assertNoFileDownloaded();

        $this->assertTrue(Storage::exists($dir . '/' . $nomePdf));
        $this->assertSame($nomePdf, $conversao->fresh()->nome_arquivo_pdf);
    }

    public function test_admin_pode_limpar_pdf_de_erro(): void
    {
        $this->actingAs($this->admin);

        $nomePdf = '12_extrato.pdf';
        $dir = OperadoraStorage::ensureDirectory('conversoes-erro', $this->operadora->id);
        $caminho = $dir . '/' . $nomePdf;
        Storage::put($caminho, '%PDF-1.4 fake');

        $conversao = ConversaoExtrato::create([
            'user_id' => $this->admin->id,
            'empresa_operadora_id' => $this->operadora->id,
            'familia_layout' => 'banco_brasil',
            'layout' => 'banco_brasil',
            'nome_arquivo_origem' => 'extrato.pdf',
            'nome_arquivo_pdf' => $nomePdf,
            'status' => 'erro',
            'erro_mensagem' => 'Falha',
        ]);

        Livewire::test(ListaConversoesExtrato::class)
            ->call('limparPdfErro', $conversao->id);

        $this->assertFalse(Storage::exists($caminho));
        $this->assertNull($conversao->fresh()->nome_arquivo_pdf);
    }
}
