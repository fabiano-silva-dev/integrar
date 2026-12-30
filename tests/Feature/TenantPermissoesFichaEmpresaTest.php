<?php

namespace Tests\Feature;

use App\Livewire\GerenciadorEmpresas;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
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

    public function test_operador_edita_cadastro_e_emissao_sem_abas_de_automacao(): void
    {
        $this->actingAs($this->operador);
        $ficha = Livewire::test(GerenciadorEmpresas::class)->call('editar', $this->empresa->id)
            ->assertViewHas('abas', fn ($abas) => array_keys($abas) === ['cadastro', 'nfse'])
            ->assertViewHas('podeGerenciar', false)
            ->assertViewHas('podeCadastrar', true)
            ->assertDontSee('Somente consulta')
            ->assertSee('Atualizar')
            ->assertDontSee('Código do sistema contábil');

        $ficha->call('setAba', 'integracoes')->assertSet('aba', 'cadastro');
        // Alteração direta da propriedade pelo navegador não abre a aba restrita.
        $ficha->set('aba', 'historico')->assertSet('aba', 'cadastro');
        $ficha->call('setAba', 'nfse')->assertSet('aba', 'nfse')->assertDontSee('Preparar perfil e serviços');
    }

    public function test_operador_grava_dados_cadastrais_sem_alterar_campos_do_gestor(): void
    {
        $this->empresa->forceFill(['codigo_sistema' => 'C10', 'codigo_conta_banco' => 'B20'])->save();
        $this->actingAs($this->operador);
        Livewire::test(GerenciadorEmpresas::class)->call('editar', $this->empresa->id)
            ->set('razao_social', 'Alterada pelo operador')
            ->set('codigo_sistema', 'X99')->set('codigo_conta_banco', 'X98')->set('ativo', false)
            ->call('salvar')->assertHasNoErrors();

        $this->assertDatabaseHas('empresas', ['id' => $this->empresa->id, 'razao_social' => 'Alterada pelo operador',
            'codigo_sistema' => 'C10', 'codigo_conta_banco' => 'B20', 'ativo' => true]);
    }

    public function test_operador_ativa_e_desativa_emissao_sem_mudar_serie(): void
    {
        \App\Models\Nfse\Configuracao::daEmpresa($this->empresa)->update(['serie_dps' => '7']);
        $this->actingAs($this->operador);
        Livewire::test(GerenciadorEmpresas::class)->call('editar', $this->empresa->id)
            ->set('nfseHabilitado', false)->set('nfseRegime', 'simples_nacional')
            ->call('salvarNfse')->assertHasNoErrors();

        $this->assertDatabaseHas('nfse_configuracoes', ['empresa_id' => $this->empresa->id,
            'habilitado_preparo' => false, 'regime_tributario' => 'simples_nacional', 'serie_dps' => '7']);
    }

    public function test_operador_nao_mexe_em_integracoes_automacao_nem_exclui(): void
    {
        $this->actingAs($this->operador);
        $acoes = [
            ['salvarIntegracoes'], ['executarAgora', 1], ['abrirConfiguracaoNfse', 'nfse.preparacao'],
            ['confirmarExclusao', $this->empresa->id], ['excluir'],
        ];
        foreach ($acoes as $argumentos) {
            Livewire::test(GerenciadorEmpresas::class)->call('editar', $this->empresa->id)
                ->call(...$argumentos)->assertForbidden();
        }

        $this->assertDatabaseHas('empresas', ['id' => $this->empresa->id]);
    }

    public function test_listagem_do_operador_oferece_cadastro_sem_exclusao(): void
    {
        $this->actingAs($this->operador);
        Livewire::test(GerenciadorEmpresas::class)
            ->assertSee('Prestador sintético')
            ->assertSee('Por certificado')
            ->assertSee('Nova empresa')
            ->assertSee('Importar')
            ->assertDontSee('Excluir Prestador sintético')
            ->assertSee('Editar Prestador sintético');
        $this->get(route('empresas.importar'))->assertOk();
    }

    public function test_operador_cadastra_empresa_pelo_cnpj(): void
    {
        Http::fake(['brasilapi.com.br/*' => Http::response(['cnpj' => '45321098000117', 'razao_social' => 'Nova pelo operador'])]);
        $this->actingAs($this->operador);
        Livewire::test(GerenciadorEmpresas::class)
            ->call('abrirModalCadastro', 'dados')
            ->set('cnpj', '45.321.098/0001-17')->call('consultarCadastro')->assertSee('Nova pelo operador')
            ->set('codigo_sistema', 'X99')
            ->call('salvar')->assertHasNoErrors();

        $this->assertDatabaseHas('empresas', ['empresa_operadora_id' => $this->empresa->empresa_operadora_id,
            'cnpj' => '45.321.098/0001-17', 'razao_social' => 'Nova pelo operador', 'codigo_sistema' => null, 'ativo' => true]);
    }

    public function test_operador_restrito_cadastra_e_passa_a_ver_so_a_nova_empresa(): void
    {
        Http::fake(['brasilapi.com.br/*' => Http::response(['cnpj' => '45321098000117', 'razao_social' => 'Nova restrita'])]);
        $this->operador->forceFill(['modo_acesso_empresas' => 'somente'])->save();
        $this->actingAs($this->operador);

        $tela = Livewire::test(GerenciadorEmpresas::class)
            ->assertDontSee('Prestador sintético')
            ->assertSee('Nova empresa')
            ->assertDontSee('Importar')
            ->call('abrirModalCadastro', 'dados')
            ->set('cnpj', '45.321.098/0001-17')->call('consultarCadastro')
            ->call('salvar')->assertHasNoErrors();

        $nova = Empresa::query()->where('cnpj', '45.321.098/0001-17')->firstOrFail();
        $this->assertDatabaseHas('usuario_empresa_acessos', ['user_id' => $this->operador->id, 'empresa_id' => $nova->id]);
        $tela->assertSet('empresa_id', $nova->id)->assertSee('Nova restrita')->assertDontSee('Prestador sintético');

        // CNPJ de empresa não liberada: recusa sem revelar nem alterar o cadastro existente.
        Livewire::test(GerenciadorEmpresas::class)
            ->call('abrirModalCadastro', 'dados')
            ->set('cnpj', '11.222.333/0001-81')->set('razao_social', 'Duplicada')
            ->call('salvar')->assertHasErrors('cnpj');
        $this->assertSame(1, Empresa::withoutGlobalScopes()->where('cnpj', '11.222.333/0001-81')->count());
        $this->get(route('empresas.importar'))->assertForbidden();
    }

    public function test_operador_restrito_cadastra_por_certificado_sem_tocar_em_empresa_nao_liberada(): void
    {
        Http::fake();
        Storage::fake('local');
        $this->operador->forceFill(['modo_acesso_empresas' => 'somente'])->save();
        $this->actingAs($this->operador);

        Livewire::test(GerenciadorEmpresas::class)->call('abrirModalCadastro', 'certificado')
            ->set('certificadoArquivo', $this->pfx('33445566000186'))->set('certificadoSenha', 'SenhaSintetica')
            ->call('cadastrarPorCertificado')->assertHasNoErrors();
        $nova = Empresa::query()->where('cnpj', '33.445.566/0001-86')->firstOrFail();
        $this->assertDatabaseHas('usuario_empresa_acessos', ['user_id' => $this->operador->id, 'empresa_id' => $nova->id]);
        $this->assertDatabaseHas('certificados_digitais', ['empresa_id' => $nova->id, 'ativo' => true]);

        Livewire::test(GerenciadorEmpresas::class)->call('abrirModalCadastro', 'certificado')
            ->set('certificadoArquivo', $this->pfx('11222333000181'))->set('certificadoSenha', 'SenhaSintetica')
            ->call('cadastrarPorCertificado')->assertHasErrors('certificadoSenha');
        $this->assertDatabaseMissing('certificados_digitais', ['empresa_id' => $this->empresa->id]);
        $this->assertDatabaseHas('empresas', ['id' => $this->empresa->id, 'razao_social' => 'Prestador sintético']);
    }

    private function pfx(string $documento): \Illuminate\Http\UploadedFile
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'Sintetico:'.$documento], $key);
        $cert = openssl_csr_sign($csr, null, $key, 2);
        openssl_pkcs12_export($cert, $pfx, $key, 'SenhaSintetica');

        return \Illuminate\Http\UploadedFile::fake()->createWithContent('teste.pfx', $pfx);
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
