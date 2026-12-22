<?php

namespace Tests\Feature;

use App\Livewire\GerenciadorEmpresas;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class TenantPermissoesFichaEmpresaTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private User $operador;
    private User $gerente;

    protected function setUp(): void
    {
        parent::setUp();
        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'cnpj' => '11.222.333/0001-81',
            'razao_social' => 'Prestador sintético', 'nome' => 'Prestador sintético', 'ativo' => true]);
        $this->operador = User::factory()->create(['empresa_operadora_id' => $op->id, 'role' => 'operador', 'ativo' => true]);
        $this->gerente = User::factory()->gerente()->create(['empresa_operadora_id' => $op->id, 'ativo' => true]);
        \App\Models\Nfse\Configuracao::forceCreate(['empresa_id' => $this->empresa->id, 'empresa_operadora_id' => $op->id,
            'habilitado_preparo' => true, 'regime_tributario' => 'normal', 'serie_dps' => '1']);
    }

    public function test_operador_consulta_somente_cadastro_e_emissao(): void
    {
        $this->actingAs($this->operador);
        $ficha = Livewire::test(GerenciadorEmpresas::class)->call('editar', $this->empresa->id)
            ->assertViewHas('abas', fn ($abas) => array_keys($abas) === ['cadastro', 'nfse'])
            ->assertViewHas('podeGerenciar', false)
            ->assertSee('Somente consulta')
            ->assertDontSee('Atualizar')
            ->assertDontSee('Preencher com IA');

        $ficha->call('setAba', 'integracoes')->assertSet('aba', 'cadastro');
        // Alteração direta da propriedade pelo navegador não abre a aba restrita.
        $ficha->set('aba', 'historico')->assertSet('aba', 'cadastro');
        $ficha->call('setAba', 'nfse')->assertSet('aba', 'nfse')->assertDontSee('Configurar e validar acesso');
    }

    public function test_operador_nao_grava_nem_exclui_pela_ficha(): void
    {
        $this->actingAs($this->operador);
        $acoes = [
            ['salvar'], ['salvarNfse'], ['salvarIntegracoes'], ['executarAgora', 1], ['consultarCadastro'],
            ['preencherCadastroIa'], ['abrirConfiguracaoNfse', 'nfse.acessos'], ['abrirModalCadastro', 'dados'],
            ['confirmarExclusao', $this->empresa->id], ['excluir'],
        ];
        foreach ($acoes as $argumentos) {
            Livewire::test(GerenciadorEmpresas::class)->call('editar', $this->empresa->id)
                ->set('razao_social', 'Alterada pelo operador')->set('nfseHabilitado', false)
                ->call(...$argumentos)->assertForbidden();
        }

        $this->assertDatabaseHas('empresas', ['id' => $this->empresa->id, 'razao_social' => 'Prestador sintético']);
        $this->assertDatabaseHas('nfse_configuracoes', ['empresa_id' => $this->empresa->id, 'habilitado_preparo' => true]);
        $this->get(route('empresas.importar'))->assertForbidden();
    }

    public function test_listagem_do_operador_nao_oferece_cadastro_nem_exclusao(): void
    {
        $this->actingAs($this->operador);
        Livewire::test(GerenciadorEmpresas::class)
            ->assertSee('Prestador sintético')
            ->assertDontSee('Por certificado')
            ->assertDontSee('Excluir Prestador sintético')
            ->assertSee('Abrir Prestador sintético');
    }

    public function test_gestor_mantem_abas_de_automacao_fora_do_modulo_nfse(): void
    {
        $this->actingAs($this->gerente);
        Livewire::test(GerenciadorEmpresas::class)->call('editar', $this->empresa->id)
            ->assertViewHas('abas', fn ($abas) => array_keys($abas) === ['cadastro', 'nfse', 'integracoes', 'certificados', 'agendamentos', 'historico', 'documentos'])
            ->call('setAba', 'integracoes')->assertSet('aba', 'integracoes');

        $this->withSession(['empresa_selecionada_id' => $this->empresa->id])
            ->get(route('nfse.empresas', ['empresa' => $this->empresa->id]))
            ->assertOk()->assertSee('Dados cadastrais')->assertDontSee('Histórico de execuções')->assertDontSee('Agendamentos');
    }

    public function test_cnpj_nao_muda_depois_do_cadastro(): void
    {
        $this->actingAs($this->gerente);
        Livewire::test(GerenciadorEmpresas::class)->call('editar', $this->empresa->id)
            ->set('cnpj', '00.000.000/0001-91')->set('razao_social', 'Prestador sintético revisado')
            ->call('salvar')->assertHasNoErrors();

        $this->assertDatabaseHas('empresas', ['id' => $this->empresa->id, 'cnpj' => '11.222.333/0001-81', 'razao_social' => 'Prestador sintético revisado']);
    }
}
