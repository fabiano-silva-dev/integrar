<?php

namespace Tests\Feature;

use App\Livewire\GerenciadorUsuarios;
use App\Models\EmpresasOperadora;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class TenantGerenciadorUsuariosPermissoesTest extends TestCase
{
    use DatabaseTransactions;

    private EmpresasOperadora $operadora;

    private User $admin;

    private User $gerente;

    private User $operador;

    protected function setUp(): void
    {
        parent::setUp();

        $this->operadora = EmpresasOperadora::factory()->create();

        $this->admin = User::factory()->admin()->create([
            'empresa_operadora_id' => $this->operadora->id,
        ]);

        $this->gerente = User::factory()->gerente()->create([
            'empresa_operadora_id' => $this->operadora->id,
        ]);

        $this->operador = User::factory()->create([
            'empresa_operadora_id' => $this->operadora->id,
            'role' => 'operador',
        ]);
    }

    public function test_listagem_abre_formulario_em_modal_e_preserva_filtro_ao_fechar(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(GerenciadorUsuarios::class)
            ->assertSet('formAberto', false)
            ->assertDontSeeHtml('id="formulario-usuario-titulo"')
            ->set('busca', $this->operador->email)
            ->assertSee($this->operador->email)
            ->assertDontSee($this->gerente->email)
            ->call('editarUsuario', $this->operador->id)
            ->assertSet('formAberto', true)
            ->assertSet('abaUsuario', 'dados')
            ->assertSeeHtml('id="formulario-usuario-titulo"')
            ->call('setAbaUsuario', 'empresas')
            ->assertSet('abaUsuario', 'empresas')
            ->assertViewHas('podeEditarAcesso', false)
            ->assertSee('Somente o superadministrador ou um administrador autorizado')
            ->call('resetarCampos')
            ->assertSet('formAberto', false)
            ->assertSet('busca', $this->operador->email)
            ->call('novoUsuario')
            ->assertSet('formAberto', true)
            ->assertSet('abaUsuario', 'dados')
            ->assertSet('usuario_id', null)
            ->assertSet('name', '');
    }

    public function test_admin_sem_delegacao_nao_altera_acesso_pelo_formulario(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('editarUsuario', $this->operador->id)
            ->call('setAbaUsuario', 'empresas')
            ->set('modoAcesso', 'somente')
            ->call('salvarUsuario')
            ->assertForbidden();

        $this->assertSame('todas', $this->operador->fresh()->modoAcessoEmpresas());
    }

    public function test_gerente_nao_cadastra_gerente(): void
    {
        $this->actingAs($this->gerente);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('novoUsuario')
            ->set('name', 'Novo Gerente')
            ->set('email', 'novo.gerente@teste.com')
            ->set('password', 'secret12')
            ->set('role', 'gerente')
            ->call('salvarUsuario')
            ->assertHasErrors(['role']);

        $this->assertDatabaseMissing('users', ['email' => 'novo.gerente@teste.com']);
    }

    public function test_gerente_nao_cadastra_administrador(): void
    {
        $this->actingAs($this->gerente);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('novoUsuario')
            ->set('name', 'Novo Admin')
            ->set('email', 'novo.admin@teste.com')
            ->set('password', 'secret12')
            ->set('role', 'admin')
            ->call('salvarUsuario')
            ->assertHasErrors(['role']);

        $this->assertDatabaseMissing('users', ['email' => 'novo.admin@teste.com']);
    }

    public function test_gerente_cadastra_operador(): void
    {
        $this->actingAs($this->gerente);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('novoUsuario')
            ->set('name', 'Novo Operador')
            ->set('email', 'novo.operador@teste.com')
            ->set('password', 'secret12')
            ->set('role', 'operador')
            ->call('salvarUsuario')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('users', [
            'email' => 'novo.operador@teste.com',
            'role' => 'operador',
            'empresa_operadora_id' => $this->operadora->id,
        ]);
    }

    public function test_gerente_nao_promove_o_proprio_usuario_a_admin(): void
    {
        $this->actingAs($this->gerente);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('editarUsuario', $this->gerente->id)
            ->set('role', 'admin')
            ->call('salvarUsuario')
            ->assertHasErrors(['role']);

        $this->assertSame('gerente', $this->gerente->fresh()->role);
    }

    public function test_gerente_nao_promove_operador_a_gerente(): void
    {
        $this->actingAs($this->gerente);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('editarUsuario', $this->operador->id)
            ->set('role', 'gerente')
            ->call('salvarUsuario')
            ->assertHasErrors(['role']);

        $this->assertSame('operador', $this->operador->fresh()->role);
    }

    public function test_gerente_nao_edita_administrador(): void
    {
        $this->actingAs($this->gerente);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('editarUsuario', $this->admin->id)
            ->assertSet('modoEdicao', false)
            ->assertSet('usuario_id', null);

        $this->assertSame($this->admin->name, $this->admin->fresh()->name);
    }

    public function test_gerente_nao_exclui_administrador(): void
    {
        $this->actingAs($this->gerente);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('excluirUsuario', $this->admin->id);

        $this->assertNotNull($this->admin->fresh());
    }

    public function test_admin_cadastra_gerente(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('novoUsuario')
            ->set('name', 'Gerente do Admin')
            ->set('email', 'gerente.admin@teste.com')
            ->set('password', 'secret12')
            ->set('role', 'gerente')
            ->call('salvarUsuario')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('users', [
            'email' => 'gerente.admin@teste.com',
            'role' => 'gerente',
        ]);
    }

    public function test_admin_inativa_operador(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('toggleAtivo', $this->operador->id)
            ->assertHasNoErrors();

        $this->assertFalse($this->operador->fresh()->ativo);
    }

    public function test_admin_nao_inativa_o_proprio_usuario(): void
    {
        $this->actingAs($this->admin);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('toggleAtivo', $this->admin->id);

        $this->assertTrue($this->admin->fresh()->ativo);
    }

    public function test_gerente_nao_inativa_administrador(): void
    {
        $this->actingAs($this->gerente);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('toggleAtivo', $this->admin->id);

        $this->assertTrue($this->admin->fresh()->ativo);
    }

    public function test_gerente_inativa_operador(): void
    {
        $this->actingAs($this->gerente);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('toggleAtivo', $this->operador->id);

        $this->assertFalse($this->operador->fresh()->ativo);
    }
}
