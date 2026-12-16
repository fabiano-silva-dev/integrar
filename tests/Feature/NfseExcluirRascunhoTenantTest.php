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
