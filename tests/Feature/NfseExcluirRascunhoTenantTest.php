<?php

namespace Tests\Feature;

use App\Livewire\Nfse\CentralEmissao;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Atividade;
use App\Models\Nfse\Nota;
use App\Models\User;
use App\Services\Nfse\ListagemNotasNfse;
use App\Services\Nfse\PainelNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class NfseExcluirRascunhoTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private Nota $nota;
    private array $dados;

    protected function setUp(): void
    {
        parent::setUp();
        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $op->id, 'role' => 'admin', 'ativo' => true]));
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true, 'regime_tributario' => 'normal']);
        $t = $preparo->salvarTomador($this->empresa->id, null, ['documento' => '52998224725', 'nome' => 'Tomador', 'ativo' => true]);
        $s = $preparo->salvarServico($this->empresa->id, null, ['codigo' => '1', 'nome' => 'Serviço', 'descricao' => 'Serviço', 'codigo_tributacao_nacional' => '171901', 'ativo' => true]);
        $this->dados = ['tomador_id' => $t->id, 'servico_id' => $s->id, 'competencia' => '2026-12-16', 'descricao' => 'Rascunho para excluir', 'valor' => '10.00'];
        $this->nota = $preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), $this->dados);
    }

    public function test_exclui_preservando_auditoria_e_retira_de_listagem_e_totais(): void
    {
        app(PreparacaoNfse::class)->excluirRascunho($this->empresa->id, $this->nota->id, $this->nota->versao);
        $this->assertSoftDeleted('nfse_notas', ['id' => $this->nota->id]);
        $this->assertNull(Nota::find($this->nota->id));
        $this->assertTrue(Atividade::where('acao', 'excluir_rascunho')->where('registro_id', $this->nota->id)->exists());
        $lista = app(ListagemNotasNfse::class)->consultar($this->empresa, '2026-12', '', '', '', 'id', 'desc', 20);
        $this->assertSame(0, $lista['resumo']['total']);
        $linha = app(PainelNfse::class)->consulta('2026-12')->where('id', $this->empresa->id)->first();
        $this->assertEquals(0, $linha->rascunhos);
    }

    public function test_tela_confirma_exclusao_local_e_volta_a_listagem(): void
    {
        $this->nota->portal = ['estado' => 'salva', 'idr' => 'rascunho-no-portal'];
        $this->nota->save();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        Livewire::test(CentralEmissao::class)->call('mudarAba', 'notas')->call('abrirNota', $this->nota->id)
            ->assertSee('Excluir rascunho')->assertSee('O rascunho salvo no Portal Nacional continuará lá.')
            ->call('excluirRascunhoNota')->assertHasNoErrors()->assertSet('notaId', null)->assertSet('formularioAberto', false);
        $excluida = Nota::withTrashed()->findOrFail($this->nota->id);
        $this->assertSame('rascunho-no-portal', $excluida->portal['idr']);
        $this->assertTrue($excluida->trashed());
    }

    public function test_listagem_oferece_emitir_e_excluir_no_rascunho_avulso(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = Livewire::test(CentralEmissao::class)->call('mudarAba', 'notas')->set('competencia', '2026-12')
            ->assertSeeHtml('wire:click="emitirRascunhoListagem('.$this->nota->id.', '.$this->nota->versao.')"')
            ->assertSeeHtml('wire:click="excluirRascunhoListagem('.$this->nota->id.', '.$this->nota->versao.')"')
            ->assertDontSee('Possível duplicidade');
        $tela->call('excluirRascunhoListagem', $this->nota->id, $this->nota->versao)->assertHasNoErrors()
            ->assertDontSeeHtml('emitirRascunhoListagem('.$this->nota->id);
        $this->assertSoftDeleted('nfse_notas', ['id' => $this->nota->id]);
    }

    public function test_emitir_na_listagem_monta_lote_da_nota_e_inicia_a_emissao(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $iniciado = null;
        $this->partialMock(\App\Services\Nfse\EmissaoLoteNfse::class, function ($mock) use (&$iniciado) {
            $mock->shouldReceive('iniciar')->once()->andReturnUsing(function ($empresaId, $loteId) use (&$iniciado) {
                $iniciado = [$empresaId, $loteId];
            });
        });
        Livewire::test(CentralEmissao::class)->call('mudarAba', 'notas')
            ->call('emitirRascunhoListagem', $this->nota->id, $this->nota->versao)->assertHasNoErrors();
        $nota = $this->nota->fresh();
        $this->assertSame('em_lote', $nota->status);
        $this->assertSame([$this->empresa->id, $nota->lote_id], $iniciado);
        $lote = \App\Models\Nfse\Lote::findOrFail($nota->lote_id);
        $this->assertSame(1, (int) $lote->quantidade);
        $this->assertNull($lote->justificativa_alertas);
    }

    public function test_emitir_com_possivel_duplicidade_avisa_na_confirmacao_e_registra_o_aviso(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        app(PreparacaoNfse::class)->salvarRascunho($this->empresa->id, (string) Str::uuid(), $this->dados);
        $this->partialMock(\App\Services\Nfse\EmissaoLoteNfse::class, fn ($mock) => $mock->shouldReceive('iniciar')->once());
        Livewire::test(CentralEmissao::class)->call('mudarAba', 'notas')->set('competencia', '2026-12')
            ->assertSee('Atenção: Possível duplicidade na competência.')
            ->call('emitirRascunhoListagem', $this->nota->id, $this->nota->versao)->assertHasNoErrors();
        $lote = \App\Models\Nfse\Lote::findOrFail($this->nota->fresh()->lote_id);
        $this->assertStringContainsString('Possível duplicidade', $lote->justificativa_alertas);
    }

    public function test_emitir_na_listagem_recusa_versao_antiga_e_nota_ja_emitida(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $this->partialMock(\App\Services\Nfse\EmissaoLoteNfse::class, fn ($mock) => $mock->shouldNotReceive('iniciar'));
        Livewire::test(CentralEmissao::class)->call('mudarAba', 'notas')
            ->call('emitirRascunhoListagem', $this->nota->id, $this->nota->versao + 1)->assertHasErrors();
        $this->assertSame('rascunho', $this->nota->fresh()->status);
        $this->nota->forceFill(['status' => 'emitida'])->saveQuietly();
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::test(CentralEmissao::class)->call('mudarAba', 'notas')->call('emitirRascunhoListagem', $this->nota->id, $this->nota->versao);
    }

    public function test_bloqueia_emitidas_processamento_incerteza_e_qualquer_comando_de_emissao(): void
    {
        $cenarios = [
            ['status' => 'emitida'], ['status' => 'em_lote'],
            ...array_map(fn ($estado) => ['portal' => ['estado' => $estado]], ['salvando', 'emitindo', 'emitida', 'incerta']),
            ['portal' => ['estado' => 'erro', 'tentativa_emissao' => true]],
            ['portal' => ['comando_emissao_registrado' => true]], ['portal' => ['chave' => str_repeat('1', 50)]],
        ];
        foreach ($cenarios as $cenario) {
            $this->nota->forceFill(['status' => 'rascunho', 'portal' => null, ...$cenario])->save();
            try {
                app(PreparacaoNfse::class)->excluirRascunho($this->empresa->id, $this->nota->id, $this->nota->versao);
                $this->fail('Exclusão deveria ter sido bloqueada: '.json_encode($cenario));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('nota', $e->errors());
            }
            $this->assertNotNull(Nota::find($this->nota->id));
        }
    }

    public function test_bloqueia_versao_antiga(): void
    {
        $this->expectException(ValidationException::class);
        app(PreparacaoNfse::class)->excluirRascunho($this->empresa->id, $this->nota->id, $this->nota->versao + 1);
    }

    public function test_nao_exclui_nota_de_outra_empresa_do_mesmo_escritorio(): void
    {
        $outra = Empresa::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'ativo' => true]);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(PreparacaoNfse::class)->excluirRascunho($outra->id, $this->nota->id, $this->nota->versao);
    }

    public function test_outro_escritorio_nao_pode_excluir(): void
    {
        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $op->id, 'role' => 'admin', 'ativo' => true]));
        $this->expectException(ValidationException::class);
        app(PreparacaoNfse::class)->excluirRascunho($this->empresa->id, $this->nota->id, $this->nota->versao);
    }

    public function test_formulario_antigo_nao_recria_rascunho_excluido(): void
    {
        app(PreparacaoNfse::class)->excluirRascunho($this->empresa->id, $this->nota->id, $this->nota->versao);
        $this->expectException(ValidationException::class);
        app(PreparacaoNfse::class)->salvarRascunho($this->empresa->id, $this->nota->intencao, $this->dados);
    }

    public function test_usuario_sem_acesso_nao_pode_excluir(): void
    {
        auth()->user()->ativo = false;
        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        app(PreparacaoNfse::class)->excluirRascunho($this->empresa->id, $this->nota->id, $this->nota->versao);
    }
}
