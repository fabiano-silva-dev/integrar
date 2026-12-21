<?php

namespace Tests\Feature;

use App\Livewire\GerenciadorEmpresas;
use App\Livewire\GerenciadorUsuarios;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\PlanoConta;
use App\Models\Terceiro;
use App\Models\User;
use App\Services\AcessoEmpresas;
use App\Services\OperadoraContext;
use App\Services\OperadoraStorage;
use App\Services\Nfse\PainelNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class TenantAcessoEmpresasTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $a;
    private Empresa $b;
    private Empresa $outra;
    private User $admin;
    private User $super;

    protected function setUp(): void
    {
        parent::setUp();

        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $outro = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->a = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'ativo' => true, 'nome' => 'Cliente permitido']);
        $this->b = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'ativo' => true, 'nome' => 'Cliente restrito']);
        $this->outra = Empresa::factory()->create(['empresa_operadora_id' => $outro->id, 'ativo' => true]);
        $this->admin = User::factory()->admin()->create(['empresa_operadora_id' => $op->id]);
        $this->super = User::factory()->superAdmin()->create();
    }

    private function configurar(string $modo, array $ids): void
    {
        $this->actingAs($this->super);
        OperadoraContext::set($this->a->empresa_operadora_id);
        app(AcessoEmpresas::class)->salvar($this->admin->id, $modo, $ids);
        $this->admin->refresh();
        $this->actingAs($this->admin);
    }

    public function test_acesso_padrao_preserva_existentes_e_restricao_atinge_administrador(): void
    {
        $this->actingAs($this->admin);
        $this->assertEqualsCanonicalizing([$this->a->id, $this->b->id], Empresa::query()->pluck('id')->all());

        $this->configurar('exceto', [$this->b->id]);
        $this->assertEquals([$this->a->id], Empresa::query()->pluck('id')->all());
        $this->assertEquals([$this->a->id], Empresa::withoutGlobalScope('operadora')->pluck('id')->all());
        $this->get(route('trocar-empresa', ['id' => $this->b->id]))->assertNotFound();
        $this->get(route('trocar-empresa', ['id' => $this->a->id]))->assertRedirect();
        $this->get(route('usuarios'))->assertForbidden();
    }

    public function test_somente_filtra_dados_contabeis_e_bloqueia_gravacao_direta(): void
    {
        $contas = [];
        foreach ([$this->a, $this->b, $this->outra] as $empresa) {
            $contas[] = PlanoConta::factory()->create(['empresa_operadora_id' => $empresa->empresa_operadora_id, 'empresa_id' => $empresa->id]);
        }
        $this->configurar('somente', [$this->a->id]);
        $this->assertEquals([$contas[0]->id], PlanoConta::query()->pluck('id')->all());
        $this->assertEquals([$contas[0]->id], PlanoConta::withoutGlobalScope('operadora')->pluck('id')->all());
        $this->expectException(HttpException::class);
        Terceiro::factory()->create(['empresa_operadora_id' => $this->a->empresa_operadora_id, 'empresa_id' => $this->b->id]);
    }

    public function test_lista_vazia_somente_nao_concede_acesso_e_limpa_empresa_da_sessao(): void
    {
        $this->configurar('somente', []);
        $this->assertCount(0, Empresa::all());
        $this->withSession(['empresa_selecionada_id' => $this->a->id])
            ->get(route('trocar-empresa', ['id' => $this->a->id]))->assertNotFound();
        $this->assertNull(session('empresa_selecionada_id'));
    }

    public function test_administrador_com_acesso_integral_sem_delegacao_nao_altera_politica(): void
    {
        $alvo = User::factory()->create(['empresa_operadora_id' => $this->a->empresa_operadora_id]);
        $this->actingAs($this->admin);
        $this->expectException(HttpException::class);
        app(AcessoEmpresas::class)->salvar($alvo->id, 'somente', [$this->a->id]);
    }

    public function test_delegado_nao_altera_propria_politica_nem_a_de_outro_delegado(): void
    {
        $this->actingAs($this->super);
        OperadoraContext::set($this->a->empresa_operadora_id);
        app(AcessoEmpresas::class)->salvar($this->admin->id, 'todas', [], true);
        $this->admin->refresh();
        $this->actingAs($this->admin);
        $this->assertTrue($this->admin->podeGerenciarAcessosEmpresas());
        $this->assertFalse(app(AcessoEmpresas::class)->podeEditar($this->admin));
        $this->expectException(HttpException::class);
        app(AcessoEmpresas::class)->salvar($this->admin->id, 'somente', [$this->a->id]);
    }

    public function test_nao_permite_empresa_de_outro_escritorio_na_configuracao(): void
    {
        $this->actingAs($this->super);
        OperadoraContext::set($this->a->empresa_operadora_id);
        $this->expectException(ValidationException::class);
        app(AcessoEmpresas::class)->salvar($this->admin->id, 'somente', [$this->outra->id]);
    }

    public function test_novo_administrador_pode_ser_criado_com_excecao_de_empresa_no_mesmo_formulario(): void
    {
        $this->actingAs($this->super);
        OperadoraContext::set($this->a->empresa_operadora_id);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('novoUsuario')
            ->set('name', 'Administrador restrito')
            ->set('email', 'admin.restrito@teste.com')
            ->set('password', 'secret12')
            ->call('selecionarNivel', 'admin')
            ->call('setAbaUsuario', 'empresas')
            ->set('modoAcesso', 'exceto')
            ->set('empresasAcessoIds', [(string) $this->b->id])
            ->call('salvarUsuario')
            ->assertHasNoErrors()
            ->assertSet('formAberto', false);

        $usuario = User::doEscritorio()->where('email', 'admin.restrito@teste.com')->firstOrFail();
        $this->assertSame('admin', $usuario->role);
        $this->assertSame('exceto', $usuario->modoAcessoEmpresas());
        $this->assertTrue(app(AcessoEmpresas::class)->acesso($usuario, $this->a->id));
        $this->assertFalse(app(AcessoEmpresas::class)->acesso($usuario, $this->b->id));
    }

    public function test_edicao_de_dados_sem_alterar_acessos_preserva_versao_e_vinculos(): void
    {
        $this->actingAs($this->super);
        OperadoraContext::set($this->a->empresa_operadora_id);
        app(AcessoEmpresas::class)->salvar($this->admin->id, 'exceto', [$this->b->id]);
        $versao = $this->admin->fresh()->versao_acesso_empresas;

        Livewire::test(GerenciadorUsuarios::class)
            ->call('editarUsuario', $this->admin->id)
            ->set('name', 'Nome atualizado')
            ->call('salvarUsuario')->assertHasNoErrors();

        $usuario = $this->admin->fresh();
        $this->assertSame('Nome atualizado', $usuario->name);
        $this->assertSame($versao, $usuario->versao_acesso_empresas);
        $this->assertFalse(app(AcessoEmpresas::class)->acesso($usuario, $this->b->id));
    }

    public function test_erro_de_acesso_de_outro_escritorio_reverte_criacao_do_usuario(): void
    {
        $this->actingAs($this->super);
        OperadoraContext::set($this->a->empresa_operadora_id);

        Livewire::test(GerenciadorUsuarios::class)
            ->call('novoUsuario')
            ->set('name', 'Usuário inválido')
            ->set('email', 'usuario.invalido@teste.com')
            ->set('password', 'secret12')
            ->call('setAbaUsuario', 'empresas')
            ->set('modoAcesso', 'somente')
            ->set('empresasAcessoIds', [(string) $this->outra->id])
            ->call('salvarUsuario')
            ->assertHasErrors(['empresasAcessoIds'])
            ->assertSet('formAberto', true)
            ->assertSet('abaUsuario', 'empresas');

        $this->assertDatabaseMissing('users', ['email' => 'usuario.invalido@teste.com']);
    }

    public function test_os_dois_cadastros_alteram_a_mesma_politica(): void
    {
        $this->actingAs($this->super);
        OperadoraContext::set($this->a->empresa_operadora_id);
        Livewire::test(GerenciadorUsuarios::class)
            ->call('editarUsuario', $this->admin->id)
            ->call('setAbaUsuario', 'empresas')
            ->assertViewHas('podeEditarAcesso', true)
            ->set('modoAcesso', 'somente')
            ->set('empresasAcessoIds', [(string) $this->a->id])
            ->call('salvarUsuario')->assertHasNoErrors()
            ->assertSet('formAberto', false);
        $this->assertSame('somente', $this->admin->fresh()->modoAcessoEmpresas());
        $this->assertDatabaseHas('usuario_empresa_acessos', ['user_id' => $this->admin->id, 'empresa_id' => $this->a->id]);

        Livewire::test(GerenciadorEmpresas::class)
            ->call('editar', $this->b->id)
            ->call('setAba', 'usuarios')
            ->call('atualizarAcessoUsuario', $this->admin->id, true)
            ->assertHasNoErrors();
        $this->assertTrue(app(AcessoEmpresas::class)->acesso($this->admin->fresh(), $this->b->id));
        Livewire::test(GerenciadorEmpresas::class)
            ->call('editar', $this->b->id)
            ->call('setAba', 'usuarios')
            ->call('atualizarAcessoUsuario', $this->admin->id, false)
            ->assertHasNoErrors();
        $this->assertFalse(app(AcessoEmpresas::class)->acesso($this->admin->fresh(), $this->b->id));
    }

    public function test_painel_nfse_nao_consolida_empresa_bloqueada(): void
    {
        $this->actingAs($this->admin);
        foreach ([$this->a, $this->b] as $empresa) {
            app(PreparacaoNfse::class)->salvarConfiguracao($empresa->id, [
                'habilitado_preparo' => true,
                'regime_tributario' => 'simples_nacional',
            ]);
        }
        $this->configurar('exceto', [$this->b->id]);

        $painel = app(PainelNfse::class);
        $this->assertEquals([$this->a->id], $painel->consulta('2026-12')->pluck('id')->all());
        $this->assertEquals(1, $painel->resumo($painel->consulta('2026-12'))->empresas);
    }

    public function test_download_generico_exige_vinculo_e_revalida_revogacao(): void
    {
        Storage::fake('local');
        $this->configurar('somente', [$this->a->id]);
        OperadoraStorage::put('exports', 'protegido.txt', 'conteudo');
        $this->get(route('download.arquivo', 'protegido.txt'))->assertForbidden();
        AcessoEmpresas::registrarArquivoExportado('protegido.txt', [$this->a->id]);
        $this->get(route('download.arquivo', 'protegido.txt'))->assertOk();
        $this->configurar('somente', []);
        $this->get(route('download.arquivo', 'protegido.txt'))->assertRedirect(route('login'));
        $this->actingAs($this->admin->fresh())->get(route('download.arquivo', 'protegido.txt'))->assertForbidden();
    }
}
