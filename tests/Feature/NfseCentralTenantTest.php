<?php

namespace Tests\Feature;

use App\Livewire\GerenciadorEmpresas;
use App\Livewire\Nfse\Acessos;
use App\Livewire\Nfse\GestaoPerfis;
use App\Livewire\Nfse\PerfisTributarios;
use App\Models\CertificadoDigital;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\AcessoEmissao;
use App\Models\Nfse\Atividade;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\PerfilTributario;
use App\Models\User;
use App\Services\Nfse\AcessoEmissaoNfse;
use App\Services\Nfse\Dps\TransporteSefinRestrita;
use App\Services\Nfse\EmissaoApiNfse;
use App\Services\Nfse\GestaoPerfisNfse;
use App\Services\Nfse\InicioNfse;
use App\Services\Nfse\PerfisTributariosNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class NfseCentralTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;

    private Empresa $destino;

    private Empresa $externa;

    private User $admin;

    private User $operador;

    protected function setUp(): void
    {
        parent::setUp();
        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'cnpj' => '11.222.333/0001-81', 'ativo' => true]);
        $this->destino = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'ativo' => true]);
        $this->externa = Empresa::factory()->create(['empresa_operadora_id' => EmpresasOperadora::factory()->create(['ativo' => true])->id, 'ativo' => true]);
        $this->admin = User::factory()->admin()->create(['empresa_operadora_id' => $op->id]);
        $this->operador = User::factory()->create(['empresa_operadora_id' => $op->id, 'role' => 'operador']);
        $this->actingAs($this->admin)->withSession(['empresa_selecionada_id' => $this->empresa->id]);
        foreach ([$this->empresa, $this->destino] as $empresa) {
            \App\Models\Nfse\Configuracao::forceCreate(['empresa_id' => $empresa->id, 'empresa_operadora_id' => $empresa->empresa_operadora_id, 'habilitado_preparo' => true, 'serie_dps' => '1']);
        }
    }

    private function perfil(Empresa $empresa, string $vigencia = '2026-11', string $fundamento = 'Origem sintética'): PerfilTributario
    {
        return app(PerfisTributariosNfse::class)->cadastrar($empresa->id, null, $vigencia, ['regime' => 'normal', 'regime_especial' => 'nao', 'fundamento' => $fundamento], separarEscopos: true, somenteEmpresa: true);
    }

    public function test_gerente_configura_empresa_e_perfil_individual(): void
    {
        $gerente = User::factory()->gerente()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id]);
        $this->actingAs($gerente);
        $cfg = app(PreparacaoNfse::class)->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true, 'regime_tributario' => 'normal', 'serie_dps' => '1']);
        $this->assertTrue($cfg->habilitado_preparo);
        $this->assertSame($gerente->id, $this->perfil($this->empresa)->usuario_id);
        $this->get('/nfse/acessos')->assertOk();
        $this->get('/nfse/perfis-tributarios')->assertOk();
        $this->get('/nfse/preparacao')->assertOk();
    }

    public function test_operador_emite_mas_nao_configura_a_empresa(): void
    {
        $this->actingAs($this->operador);
        try {
            app(PreparacaoNfse::class)->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => false, 'regime_tributario' => 'normal', 'serie_dps' => '1']);
            $this->fail('Operador não deveria alterar a configuração de emissão.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertDatabaseHas('nfse_configuracoes', ['empresa_id' => $this->empresa->id, 'habilitado_preparo' => true]);
        foreach (['/nfse/preparacao', '/nfse/gerenciamento-perfis',
            '/nfse/homologacao', '/nfse/simulacoes', '/nfse/fila-homologacao', '/configuracoes/nfse'] as $rota) {
            $this->get($rota)->assertForbidden();
        }
        // Configurações fiscais, perfis tributários e certificados e acessos continuam com o operador.
        $fiscais = route('nfse.empresas', ['empresa' => $this->empresa->id, 'aba' => 'nfse']);
        $this->get('/nfse/acessos')->assertOk();
        $this->get('/nfse/perfis-tributarios')->assertOk();
        $this->get($fiscais)->assertOk()->assertSee('Configurações de emissão');
        $this->get('/nfse/inicio')->assertOk()->assertDontSee('Preparar perfil e serviços')
            // A ficha de emissão continua no menu. O atalho abre a configuração tributária.
            ->assertSee('hover:text-white">Configurações fiscais</a>', false)
            ->assertSee('hover:border-indigo-200 transition">Configurar tributação</a>', false)
            ->assertSee('href="'.route('nfse.acessos').'"', false)->assertSee('href="'.route('nfse.perfis-tributarios').'"', false)
            ->assertDontSee('href="'.route('nfse.preparacao').'"', false);
        $this->get(route('nfse.central', ['aba' => 'notas']))->assertOk();
    }

    public function test_operador_nao_chama_duplicacao_diretamente(): void
    {
        $p = $this->perfil($this->empresa);
        $this->actingAs($this->operador);
        Livewire::test(PerfisTributarios::class)->call('copiar', $p->id)->assertForbidden();
        $this->assertSame(1, PerfilTributario::daEmpresa($this->empresa)->count());
    }

    public function test_operador_nao_monta_componente_administrativo(): void
    {
        $this->actingAs($this->operador);
        Livewire::test(GestaoPerfis::class)->assertForbidden();
    }

    public function test_gerente_mantem_acesso_administrativo_existente_sem_gestao_coletiva(): void
    {
        $this->actingAs(User::factory()->gerente()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id]));
        $this->get('/nfse/homologacao')->assertOk();
        $this->get('/nfse/perfis-tributarios')->assertOk();
        $this->get('/nfse/gerenciamento-perfis')->assertForbidden();
    }

    public function test_super_admin_exige_escritorio_para_gestao(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        $this->get('/nfse/gerenciamento-perfis')->assertForbidden();
        $this->withSession(['operadora_context_id' => $this->empresa->empresa_operadora_id]);
        $this->get('/nfse/gerenciamento-perfis')->assertOk();
        $this->get('/nfse/homologacao')->assertOk();
        $this->get('/configuracoes/nfse')->assertOk();
    }

    public function test_sem_selecao_apresenta_seletor_em_todas_as_entradas_operacionais(): void
    {
        session()->forget('empresa_selecionada_id');
        foreach (['/nfse', '/nfse/acessos', '/nfse/perfis-tributarios'] as $url) {
            $this->get($url)->assertRedirect(route('nfse.inicio'));
        }
        $this->get('/nfse/inicio')->assertOk()->assertSee('Selecione a empresa emissora')->assertSee('Cadastrar empresa emissora');
        $this->get('/nfse/empresas?novo=1')->assertOk();
    }

    public function test_acesso_de_aba_antiga_nao_salva_na_empresa_anterior_nem_na_nova(): void
    {
        $tela = Livewire::test(Acessos::class)->set('modo', 'senha_propria')->set('canal', 'portal');
        session(['empresa_selecionada_id' => $this->destino->id]);
        $tela->call('salvar', '11222333000181', 'Ficticia123')->assertForbidden();
        $this->assertDatabaseMissing('nfse_acessos_emissao', ['empresa_id' => $this->empresa->id]);
        $this->assertDatabaseMissing('nfse_acessos_emissao', ['empresa_id' => $this->destino->id]);
    }

    public function test_perfil_de_aba_antiga_nao_abre_formulario(): void
    {
        $tela = Livewire::test(PerfisTributarios::class);
        session(['empresa_selecionada_id' => $this->destino->id]);
        $tela->call('novoPerfil')->assertForbidden();
    }

    public function test_empresa_de_outro_escritorio_nao_pode_ser_configurada(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(PreparacaoNfse::class)->salvarConfiguracao($this->externa->id, ['habilitado_preparo' => true, 'regime_tributario' => 'normal']);
    }

    public function test_copia_e_mesclagem_criam_nova_versao_com_previa_e_historico(): void
    {
        $origem = $this->perfil($this->empresa);
        $base = $this->perfil($this->destino, fundamento: 'Base sintética');
        $antes = $base->refresh()->getRawOriginal();
        $gestao = app(GestaoPerfisNfse::class);
        $previa = $gestao->previa($this->empresa->id, $origem->id, $this->destino->id, null, '2026-12', 'mesclar', $base->id);
        $this->assertSame('Base sintética', $previa['antes']['fundamento']);
        $this->assertSame('Origem sintética', $previa['depois']['fundamento']);
        $novo = $gestao->executar($previa, $gestao->hash($previa));
        $this->assertSame($this->destino->id, $novo->empresa_id);
        $this->assertSame('Origem sintética', $novo->dados['fundamento']);
        $this->assertSame($antes, $base->refresh()->getRawOriginal());
        $this->assertSame(2, PerfilTributario::daEmpresa($this->destino)->count());
        $this->assertDatabaseHas('nfse_atividades', ['acao' => 'mesclar_perfil', 'registro_id' => $novo->id, 'empresa_id' => $this->destino->id]);
        $copy = $gestao->previa($this->empresa->id, $origem->id, $this->destino->id, null, '2027-01', 'copiar', null);
        $this->assertSame($this->destino->id, $gestao->executar($copy, $gestao->hash($copy))->empresa_id);
        $dup = $gestao->previa($this->empresa->id, $origem->id, $this->empresa->id, null, '2027-01', 'duplicar', null);
        $this->assertSame($this->empresa->id, $gestao->executar($dup, $gestao->hash($dup))->empresa_id);
    }

    public function test_gestao_bloqueia_cruzamento_de_escritorios(): void
    {
        $origem = $this->perfil($this->empresa);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(GestaoPerfisNfse::class)->previa($this->empresa->id, $origem->id, $this->externa->id, null, '2026-12', 'copiar', null);
    }

    public function test_previa_alterada_nao_pode_ser_confirmada(): void
    {
        $origem = $this->perfil($this->empresa);
        $gestao = app(GestaoPerfisNfse::class);
        $previa = $gestao->previa($this->empresa->id, $origem->id, $this->destino->id, null, '2026-12', 'copiar', null);
        $hash = $gestao->hash($previa);
        $origem->update(['dados' => [...$origem->dados, 'fundamento' => 'Alterado após prévia']]);
        try {
            $gestao->executar($previa, $hash);
            $this->fail('A prévia obsoleta foi aceita.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame(0, PerfilTributario::daEmpresa($this->destino)->count());
    }

    public function test_historico_de_credenciais_nao_contem_segredos(): void
    {
        app(AcessoEmissaoNfse::class)->salvar($this->empresa->id, ['modo' => 'senha_propria', 'canal' => 'portal', 'login' => '11222333000181', 'senha' => 'SegredoSintetico2026']);
        $json = Atividade::daEmpresa($this->empresa)->where('acao', 'salvar_acesso')->firstOrFail()->toJson();
        $this->assertStringNotContainsString('SegredoSintetico2026', $json);
        $this->assertStringNotContainsString('11222333000181', $json);
        $this->assertStringNotContainsString('criptografad', $json);
    }

    public function test_indicadores_reais_sao_isolados_por_empresa_e_competencia(): void
    {
        $dados = app(InicioNfse::class)->dados($this->empresa->id, '2026-11');
        $this->assertSame(0, $dados['indicadores']['Rascunhos']);
        $preparo = app(PreparacaoNfse::class);
        foreach ([$this->empresa, $this->destino] as $e) {
            $preparo->salvarConfiguracao($e->id, ['habilitado_preparo' => true]);
            $t = $preparo->salvarTomador($e->id, null, ['documento' => '52998224725', 'nome' => 'Tomador sintético', 'ativo' => true]);
            $s = $preparo->salvarServico($e->id, null, ['codigo' => '1', 'nome' => 'Serviço sintético', 'descricao' => 'Serviço sintético', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
            $preparo->salvarRascunho($e->id, (string) \Illuminate\Support\Str::uuid(), ['tomador_id' => $t->id, 'servico_id' => $s->id, 'competencia' => '2026-11-01', 'descricao' => 'Rascunho sintético', 'valor' => '10.00']);
        }
        $this->assertSame(1, app(InicioNfse::class)->dados($this->empresa->id, '2026-11')['indicadores']['Rascunhos']);
        $this->assertSame(0, app(InicioNfse::class)->dados($this->empresa->id, '2026-12')['indicadores']['Rascunhos']);
        $this->assertCount(4, $dados['etapas']);
        $this->get('/nfse/inicio?mes=2026-11')->assertOk()->assertSee('Preparação da empresa emissora')->assertSee('Emitidas no portal');
    }

    public function test_pendencias_dos_servicos_podem_ficar_para_depois_e_voltam_quando_mudam(): void
    {
        $this->empresa->update(['codigo_municipio_ibge' => '4316907']);
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true, 'regime_tributario' => 'normal']);
        $this->perfil($this->empresa);
        $servicos = fn () => app(InicioNfse::class)->dados($this->empresa->id, '2026-11')['etapas'][3];

        // Sem serviço ativo não há como emitir: a etapa não pode ficar para depois.
        $this->assertFalse($servicos()[4]['dispensavel']);
        $this->get('/nfse/inicio?mes=2026-11')->assertOk()->assertDontSee('Revisar depois');

        $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'ADIA1', 'nome' => 'Serviço sem tributação', 'descricao' => 'Serviço', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $etapa = $servicos();
        $this->assertFalse($etapa[1]);
        $this->assertTrue($etapa[4]['dispensavel']);
        $this->get('/nfse/inicio?mes=2026-11')->assertOk()->assertSee('Revisar depois')->assertSee('os tributos destes serviços são informados em cada nota');

        $this->from('/nfse/inicio?mes=2026-11')->post('/nfse/inicio/servicos/revisar-depois', ['mes' => '2026-11', 'assinatura' => str_repeat('0', 64)])
            ->assertRedirect('/nfse/inicio?mes=2026-11')->assertSessionHasErrors('servicos');
        $this->assertFalse($servicos()[1]);

        $this->actingAs($this->operador);
        $this->post('/nfse/inicio/servicos/revisar-depois', ['mes' => '2026-11', 'assinatura' => $etapa[4]['assinatura']])
            ->assertRedirect(route('nfse.inicio', ['mes' => '2026-11']))->assertSessionHas('nfse_inicio_mensagem');
        $this->assertTrue($servicos()[1]);
        $this->assertTrue($servicos()[4]['dispensada']);
        $this->assertSame($etapa[3], $servicos()[3], 'As pendências continuam disponíveis para revisão.');
        $this->get('/nfse/inicio?mes=2026-11')->assertOk()->assertSee('data-preparacao-etapa="4" data-concluida="true"', false)->assertDontSee('Revisar depois');

        // Um novo serviço sem tributação muda a lista: a etapa volta a ficar pendente.
        $novo = $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'ADIA2', 'nome' => 'Outro serviço', 'descricao' => 'Serviço', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $this->assertFalse($servicos()[1]);
        $novo->update(['ativo' => false]);
        $this->assertTrue($servicos()[1]);

        $this->actingAs($this->admin);
        Livewire::test(\App\Livewire\Nfse\OnboardingFiscal::class)->assertSee('Deixadas para depois')
            ->call('retomarPendenciasServicos')->assertSee('As pendências dos serviços voltam a aparecer no Início.')
            ->assertSee('No Início, a etapa Serviços pode ficar para depois.');
        $this->assertFalse($servicos()[1]);
        $this->assertSame(['dispensar_pendencias_servicos', 'retomar_pendencias_servicos'], Atividade::daEmpresa($this->empresa)
            ->whereIn('acao', ['dispensar_pendencias_servicos', 'retomar_pendencias_servicos'])->orderBy('id')->pluck('acao')->all());
    }

    public function test_checklist_reavalia_perfis_e_todos_os_servicos_ativos(): void
    {
        $this->empresa->update(['codigo_municipio_ibge' => '4316907']);
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true, 'regime_tributario' => 'normal']);
        $this->perfil($this->empresa);
        $servico = $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'CHECK1', 'nome' => 'Serviço teste', 'descricao' => 'Serviço', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $etapas = fn ($mes = '2026-11') => app(InicioNfse::class)->dados($this->empresa->id, $mes)['etapas'];
        $this->assertSame(['Cadastro da empresa', 'Certificados e acessos', 'Configuração tributária da empresa', 'Serviços'], array_column($etapas(), 0));
        $this->assertTrue($etapas()[0][1]);
        $this->assertFalse($etapas()[1][1]);
        $this->assertTrue($etapas()[2][1]);
        $this->assertFalse($etapas()[3][1]);
        $this->assertFalse($etapas('2026-10')[2][1]);
        app(PerfisTributariosNfse::class)->cadastrar($this->empresa->id, $servico->id, '2026-11', [
            'municipio_prestacao' => '4316907', 'iss' => 'tributado', 'iss_retido' => 'nao',
            'deducoes_beneficios' => 'nao', 'ibscbs' => 'dispensado',
            'retencoes' => array_fill_keys(PerfisTributariosNfse::RETENCOES, 'nao'),
            'percentuais_tributos' => ['pTotTribFed' => '1.00', 'pTotTribEst' => '0.00', 'pTotTribMun' => '2.00'],
        ], separarEscopos: true);
        $this->assertTrue($etapas()[3][1]);
        $outro = $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'CHECK2', 'nome' => 'Serviço sem perfil', 'descricao' => 'Serviço', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $this->assertFalse($etapas()[3][1]);
        $this->assertStringContainsString('CHECK2', implode(' ', $etapas()[3][3]));
        $outro->update(['ativo' => false]);
        $this->assertTrue($etapas()[3][1]);
        $preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true, 'regime_tributario' => 'simples_nacional']);
        $this->assertFalse($etapas()[2][1]);
        $this->assertFalse($etapas()[3][1]);
        $this->get('/nfse/inicio?mes=2026-11')->assertOk()->assertSee('data-preparacao-etapa="3" data-concluida="false"', false);
    }

    public function test_operador_configura_tributacao_em_uma_etapa_com_o_regime_do_cadastro(): void
    {
        $this->empresa->update(['enquadramento_cadastral' => 'Simples Nacional', 'codigo_municipio_ibge' => '4316907']);
        Configuracao::daEmpresa($this->empresa)->update(['serie_dps' => '007']);
        $this->actingAs($this->operador);
        $mes = now()->format('Y-m');
        $dados = fn () => app(InicioNfse::class)->dados($this->empresa->id, $mes)['etapas'][2];
        $parametros = ['configurar' => 1, 'empresa' => $this->empresa->id, 'mes' => $mes];

        $this->assertFalse($dados()[1]);
        $this->assertSame(route('nfse.perfis-tributarios', $parametros), $dados()[2]);
        $this->get($dados()[2])->assertOk()->assertSee('Regime de apuração no Simples Nacional');

        Livewire::withQueryParams($parametros)->test(PerfisTributarios::class)
            ->assertSet('formularioAberto', true)->assertSet('form.regime', 'simples_nacional')
            ->assertSet('form.regApTribSN', null)->assertSet('form.municipio_prestacao', '4316907')
            ->set('form.regApTribSN', '1')->set('form.regime_especial', 'nao')->call('salvar')->assertHasNoErrors();
        $cfg = Configuracao::daEmpresa($this->empresa)->firstOrFail();
        $this->assertSame('simples_nacional', $cfg->regime_tributario);
        $this->assertTrue($cfg->habilitado_preparo);
        $this->assertSame('007', $cfg->serie_dps);
        $this->assertTrue($dados()[1]);

        $futuro = now()->addMonthNoOverflow()->format('Y-m');
        Livewire::withQueryParams(array_replace($parametros, ['mes' => $futuro]))->test(PerfisTributarios::class)
            ->assertSet('vigencia', $futuro)->assertSet('form.regApTribSN', '1')
            ->set('form.regime', 'normal')->call('salvar')->assertHasNoErrors();
        $this->assertSame('simples_nacional', $cfg->refresh()->regime_tributario);
    }

    public function test_inicio_oculta_preparacao_quando_todas_as_etapas_estao_concluidas(): void
    {
        $etapas = fn (bool $ultima) => [
            ['Cadastro da empresa', true, '#', []], ['Certificados e acessos', true, '#', []],
            ['Configuração tributária da empresa', true, '#', []],
            ['Serviços', $ultima, '#', $ultima ? [] : ['Serviço sem perfil']],
        ];
        $this->partialMock(InicioNfse::class, fn ($mock) => $mock->shouldReceive('dados')
            ->andReturn(['indicadores' => ['Rascunhos' => 0], 'etapas' => $etapas(true)], ['indicadores' => ['Rascunhos' => 0], 'etapas' => $etapas(false)]));

        $this->get('/nfse/inicio?mes=2026-11')->assertOk()->assertSee('Rascunhos')
            ->assertDontSee('Preparação da empresa emissora')->assertDontSee('data-preparacao-etapa', false);
        $this->get('/nfse/inicio?mes=2026-11')->assertOk()->assertSee('Preparação da empresa emissora')
            ->assertSee('3 de 4 etapas concluídas')->assertSee('Serviço sem perfil');
    }

    public function test_checklist_recusa_empresa_de_outro_escritorio(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(InicioNfse::class)->dados($this->externa->id, '2026-11');
    }

    public function test_gerente_cadastra_sem_selecao_e_encaminha_para_habilitacao(): void
    {
        Http::fake(['brasilapi.com.br/*' => Http::response(['cnpj' => '00000000000191', 'razao_social' => 'Prestador sintético novo'])]);
        $this->actingAs(User::factory()->gerente()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id]));
        session()->forget('empresa_selecionada_id');
        Livewire::test(CadastroEmissoraParaTeste::class)->set('cnpj', '00.000.000/0001-91')->call('consultarCadastro')
            ->call('salvar')->assertHasNoErrors();
        $empresa = Empresa::query()->where('cnpj', '00.000.000/0001-91')->firstOrFail();
        $this->assertNull(session('empresa_selecionada_id'));
        $this->assertFalse(Empresa::query()->emissorasNfse()->whereKey($empresa->id)->exists());
        $this->assertSame($this->empresa->empresa_operadora_id, $empresa->empresa_operadora_id);
    }

    public function test_operador_confirma_procuracao_api_depois_de_salvar_os_dados_consultados(): void
    {
        $this->actingAs($this->operador);
        session()->forget('empresa_selecionada_id');
        Http::fake(['brasilapi.com.br/*' => Http::response([
            'cnpj' => '00000000000191', 'razao_social' => 'Prestador consultado', 'uf' => 'SC', 'municipio' => 'FLORIANÓPOLIS',
            'codigo_municipio_ibge' => '4.205.407', 'logradouro' => 'Rua das Flores', 'numero' => '20',
        ])]);
        $atributos = ['nome' => 'A1 do escritório', 'tipo' => 'A1', 'ativo' => true, 'arquivo_path' => 'sintetico.pfx',
            'senha_criptografada' => 'teste', 'fingerprint' => str_repeat('a', 64),
            'valido_de' => now()->subDay(), 'valido_ate' => now()->addDay()];
        $certificado = CertificadoDigital::create($atributos + ['empresa_operadora_id' => $this->empresa->empresa_operadora_id]);
        CertificadoDigital::create(['nome' => 'A1 de outro escritório', 'fingerprint' => str_repeat('b', 64),
            'empresa_operadora_id' => $this->externa->empresa_operadora_id] + $atributos);
        CertificadoDigital::create(['nome' => 'A1 vencido', 'fingerprint' => str_repeat('c', 64),
            'valido_ate' => now()->subMinute(), 'empresa_operadora_id' => $this->empresa->empresa_operadora_id] + $atributos);

        $transporte = $this->createMock(TransporteSefinRestrita::class);
        $transporte->expects($this->never())->method('enviar');
        $consultas = 0;
        $transporte->expects($this->atLeastOnce())->method('consultarDps')->willReturnCallback(function ($id, $a1) use ($certificado, &$consultas) {
            $this->assertStringStartsWith('DPS4205407', $id);
            $this->assertSame($certificado->id, $a1->id);

            return ['http' => ++$consultas === 1 ? 503 : 404, 'body' => ''];
        });
        $this->app->instance(TransporteSefinRestrita::class, $transporte);

        $tela = Livewire::test(CadastroEmissoraParaTeste::class)->set('busca', 'Prestador consultado')
            ->set('cnpj', '00.000.000/0001-91')->set('razao_social', 'Dados manuais')->call('salvar')->assertHasErrors('cnpj')
            ->call('consultarCadastro')->assertHasNoErrors()->assertSee('4205407')->assertDontSee('wire:model="codigo_municipio_ibge"', false)
            ->set('codigo_municipio_ibge', '4.316.907')->set('razao_social', 'Nome adulterado')
            ->call('salvar')->assertHasNoErrors()->assertSee('Empresa salva')->assertSee('A1 do escritório');

        $empresa = Empresa::query()->where('cnpj', '00.000.000/0001-91')->firstOrFail();
        $this->assertSame('Prestador consultado', $empresa->razao_social);
        $this->assertSame('4205407', $empresa->codigo_municipio_ibge);
        $this->assertSame('Rua das Flores', $empresa->logradouro);
        $this->assertFalse(AcessoEmissao::daEmpresa($empresa)->exists());
        $this->assertFalse(Empresa::query()->emissorasNfse()->whereKey($empresa->id)->exists());

        $tela->call('confirmarAtivacaoAcessoNfse')->assertHasNoErrors()->assertSet('acessoNfseCadastroSalvo', true)
            ->assertSet('liberacaoAcessoNfse', null);
        $this->assertSame(0, $consultas);
        $tela->call('liberarAcessoNfseDoCadastro')->assertHasNoErrors()->assertSet('liberacaoAcessoNfse.situacao', 'sem_resposta')
            ->assertSee('Numeração não confirmada pela SEFIN');
        $acessoId = AcessoEmissao::daEmpresa($empresa)->firstOrFail()->id;
        $this->assertNull(app(EmissaoApiNfse::class)->numeracao($empresa));

        $tela->call('liberarAcessoNfseDoCadastro')->assertHasNoErrors()->assertSet('liberacaoAcessoNfse.situacao', 'liberada')
            ->assertSee('Acesso à emissão pela API liberado')->call('fecharAtivacaoAcessoNfse')
            ->assertSet('ativacaoAcessoNfse', null)->assertSet('busca', 'Prestador consultado')->assertSee('Prestador consultado');
        $acesso = AcessoEmissao::daEmpresa($empresa)->firstOrFail();
        $this->assertSame($acessoId, $acesso->id);
        $this->assertSame('certificado_representante', $acesso->modo);
        $this->assertSame('api', $acesso->canal);
        $this->assertSame($certificado->id, $acesso->certificado_digital_id);
        $this->assertSame(0, app(EmissaoApiNfse::class)->numeracao($empresa)->ultimo_numero);
    }

    public function test_consulta_falha_e_troca_de_cnpj_exigem_novos_dados_antes_de_salvar(): void
    {
        Http::fake([
            'brasilapi.com.br/api/cnpj/v1/00000000000191' => Http::response(['cnpj' => '00000000000191', 'razao_social' => 'Primeiro CNPJ']),
            'brasilapi.com.br/*' => Http::response([], 503),
        ]);
        Livewire::test(GerenciadorEmpresas::class)->call('novaEmpresa')->set('cnpj', '00.000.000/0001-91')
            ->call('consultarCadastro')->assertHasNoErrors()->assertSee('Primeiro CNPJ')->assertSee('Trocar CNPJ')
            ->call('trocarCnpjDoCadastro')->assertSet('cnpj', '')->assertSet('cnpjConsultado', '')->assertSet('dadosConsultados', [])
            ->assertDontSee('Primeiro CNPJ')->assertSee('Buscar dados')
            ->set('cnpj', '04.252.011/0001-10')->assertDontSee('Primeiro CNPJ')
            ->call('consultarCadastro')->assertHasErrors('cnpj')->call('salvar')->assertHasErrors('cnpj');
        $this->assertDatabaseMissing('empresas', ['cnpj' => '04.252.011/0001-10']);
    }

    public function test_central_lista_apenas_empresas_ativas_e_habilitadas(): void
    {
        $semConfiguracao = Empresa::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'nome' => 'Somente bancária', 'razao_social' => 'Somente bancária', 'ativo' => true]);
        $desabilitada = Empresa::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'nome' => 'Emissão desabilitada', 'razao_social' => 'Emissão desabilitada', 'ativo' => true]);
        app(PreparacaoNfse::class)->salvarConfiguracao($desabilitada->id, ['habilitado_preparo' => false]);
        $this->destino->update(['ativo' => false, 'nome' => 'Emissora inativa', 'razao_social' => 'Emissora inativa']);
        $this->empresa->update(['nome' => 'Emissora habilitada', 'razao_social' => 'Emissora habilitada']);
        session(['empresa_selecionada_id' => $semConfiguracao->id]);

        foreach (['nfse.inicio', 'nfse.empresas', 'nfse.painel', 'nfse.gestao-perfis', 'nfse.fila-processamento'] as $rota) {
            $this->get(route($rota))->assertOk()->assertSee('Emissora habilitada')
                ->assertDontSee('Somente bancária')->assertDontSee('Emissão desabilitada')->assertDontSee('Emissora inativa');
        }
        $this->get(route('nfse.central'))->assertRedirect(route('nfse.inicio'));
        $this->get(route('nfse.selecionar-empresa', ['empresa' => $desabilitada->id]))->assertNotFound();
        $this->get(route('nfse.empresas', ['empresa' => $desabilitada->id]))->assertNotFound();
        $this->get(route('empresas'))->assertOk()->assertSee('Somente bancária')->assertSee('Emissão desabilitada');
        $this->get(route('nfse.selecionar-empresa', ['empresa' => $this->empresa->id]))->assertRedirect(route('nfse.inicio'));
        $this->assertEquals($this->empresa->id, session('empresa_selecionada_id'));
    }

    public function test_cadastro_emissora_reaproveita_documento_e_abre_ativacao(): void
    {
        foreach (['11222333000262' => '11.222.333/0002-62', '52998224725' => '529.982.247-25'] as $documento => $digitado) {
            $empresa = Empresa::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'cnpj' => (string) $documento, 'ativo' => true]);
            session()->forget('empresa_selecionada_id');
            Livewire::test(CadastroEmissoraParaTeste::class)->set('cnpj', $digitado)->assertNoRedirect()->call('consultarCadastro')
                ->assertRedirect(route('empresas', ['empresa' => $empresa->id, 'aba' => 'nfse', 'ativar_nfse' => 1]));
            $this->assertNull(session('empresa_selecionada_id'));
            $this->assertSame(1, Empresa::query()->where('cnpj', (string) $documento)->count());

            Livewire::withQueryParams(['empresa' => $empresa->id, 'aba' => 'nfse', 'ativar_nfse' => 1])
                ->test(GerenciadorEmpresas::class)->assertSet('aba', 'nfse')->assertSet('nfseHabilitado', false)
                ->set('nfseHabilitado', true)->call('salvarNfse')
                ->assertRedirect(route('nfse.inicio'));
            $this->assertTrue(Empresa::query()->emissorasNfse()->whereKey($empresa->id)->exists());
            $this->assertEquals($empresa->id, session('empresa_selecionada_id'));
        }
    }

    public function test_desabilitacao_bloqueia_abas_antigas_e_preserva_cadastro(): void
    {
        $tela = Livewire::test(Acessos::class);
        app(PreparacaoNfse::class)->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => false]);
        $tela->call('salvar')->assertNotFound();
        $this->get(route('nfse.central'))->assertRedirect(route('nfse.inicio'));
        $this->assertDatabaseHas('empresas', ['id' => $this->empresa->id]);
        $this->assertDatabaseHas('nfse_configuracoes', ['empresa_id' => $this->empresa->id, 'habilitado_preparo' => false]);
    }

    private function pfx(string $documento): \Illuminate\Http\UploadedFile
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $csr = openssl_csr_new(['commonName' => 'Sintetico:'.$documento], $key);
        $cert = openssl_csr_sign($csr, null, $key, 2);
        openssl_pkcs12_export($cert, $pfx, $key, 'SenhaSintetica');

        return \Illuminate\Http\UploadedFile::fake()->createWithContent('teste.pfx', $pfx);
    }

    public function test_operador_cadastra_a1_proprio_sem_expor_senha(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->actingAs($this->operador);
        Livewire::test(Acessos::class)->set('arquivoCertificado', $this->pfx('11222333000181'))
            ->call('enviarCertificado', 'SenhaSintetica')->assertHasNoErrors()->assertSet('arquivoCertificado', null);
        $cert = \App\Models\CertificadoDigital::query()->where('empresa_id', $this->empresa->id)->firstOrFail();
        $this->assertSame((int) $this->empresa->empresa_operadora_id, (int) $cert->empresa_operadora_id);
        $this->assertNotSame('SenhaSintetica', $cert->getRawOriginal('senha_criptografada'));
        $this->assertStringNotContainsString('SenhaSintetica', Atividade::daEmpresa($this->empresa)->get()->toJson());
        \Illuminate\Support\Facades\Storage::assertExists($cert->arquivo_path);
    }

    public function test_certificado_de_outro_titular_e_formato_invalido_nao_sao_armazenados(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $this->actingAs($this->operador);
        Livewire::test(Acessos::class)->set('arquivoCertificado', $this->pfx('00000000000191'))
            ->call('enviarCertificado', 'SenhaSintetica')->assertHasErrors(['arquivoCertificado']);
        Livewire::test(Acessos::class)->set('arquivoCertificado', \Illuminate\Http\UploadedFile::fake()->createWithContent('arquivo.txt', 'invalido'))
            ->call('enviarCertificado', 'SenhaSintetica')->assertHasErrors(['arquivoCertificado']);
        $this->assertSame(0, \App\Models\CertificadoDigital::query()->where('empresa_id', $this->empresa->id)->count());
        $this->assertSame([], \Illuminate\Support\Facades\Storage::allFiles());
    }

    public function test_operador_nao_substitui_certificado_compartilhado_do_escritorio(): void
    {
        $this->actingAs($this->operador);
        Livewire::test(Acessos::class)->set('modo', 'certificado_representante')->call('enviarCertificado', 'SenhaSintetica')->assertForbidden();
    }

    public function test_exclusao_de_empresa_com_historico_nfse_preserva_os_dados(): void
    {
        app(PreparacaoNfse::class)->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true]);
        Livewire::test(GerenciadorEmpresas::class)->call('confirmarExclusao', $this->empresa->id)->call('excluir')
            ->assertSet('confirmando_exclusao', false)->assertSee('Não é possível excluir uma empresa com histórico de NFS-e.');
        $this->assertDatabaseHas('empresas', ['id' => $this->empresa->id]);
        $this->assertDatabaseHas('nfse_configuracoes', ['empresa_id' => $this->empresa->id]);
        $this->assertSame(1, Atividade::daEmpresa($this->empresa)->count());
    }

    public function test_cnpj_legado_sem_formatacao_nao_e_duplicado(): void
    {
        $this->empresa->update(['cnpj' => '11222333000181']);
        Livewire::test(GerenciadorEmpresas::class)->set('razao_social', 'Duplicada')->set('cnpj', '11.222.333/0001-81')->call('salvar')->assertHasErrors(['cnpj']);
        $this->assertSame(2, Empresa::query()->count());
    }

    public function test_cnpj_duplicado_no_escritorio_nao_cria_nova_empresa(): void
    {
        Livewire::test(GerenciadorEmpresas::class)->set('razao_social', 'Duplicada')->set('cnpj', '11222333000181')->call('salvar')->assertHasErrors(['cnpj' => 'Este CNPJ já está cadastrado neste escritório. Selecione a empresa existente.']);
        $this->assertSame(1, Empresa::query()->where('cnpj', $this->empresa->cnpj)->count());
    }

    public function test_edita_perfil_do_mes_e_complementa_regras_padrao_sem_duplicar(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-30 12:00:00'));
        $perfil = $this->perfil($this->empresa);
        $svc = app(PerfisTributariosNfse::class);
        $servico = app(PreparacaoNfse::class)->salvarServico($this->empresa->id, null, ['codigo' => 'ED1', 'nome' => 'Serviço teste', 'descricao' => 'Serviço', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $refs = $svc->referenciasParaNota($this->empresa, $servico->id, '2026-11-30');
        Livewire::test(PerfisTributarios::class)->call('editarPerfil', $perfil->id)
            ->assertSet('vigencia', '2026-11')->assertSet('form.fundamento', 'Origem sintética')
            ->set('padraoServicos', true)->set('form.municipio_prestacao', '4316907')
            ->set('form.iss', 'tributado')->set('form.iss_retido', 'nao')->set('form.deducoes_beneficios', 'nao')
            ->set('form.ibscbs', 'dispensado')->set('form.retencoes', array_fill_keys(PerfisTributariosNfse::RETENCOES, 'nao'))
            ->set('form.percentuais_tributos', ['pTotTribFed' => '1.00', 'pTotTribEst' => '0.00', 'pTotTribMun' => '2.00'])
            ->call('confirmarRevisao')->call('salvar')->assertHasNoErrors()->assertSee('Perfil do mês atualizado com sucesso');
        $this->assertSame(1, PerfilTributario::daEmpresa($this->empresa)->count());
        $this->assertSame('dispensado', $perfil->fresh()->dados['ibscbs']);
        $this->assertSame('0', $svc->dadosParaNota($this->empresa, $servico->id, '2026-11-30')['ibscbs']);
        $this->assertNotEquals($refs, $svc->referenciasParaNota($this->empresa, $servico->id, '2026-11-30'));
        $this->assertDatabaseHas('nfse_atividades', ['acao' => 'editar_perfil', 'registro_id' => $perfil->id, 'empresa_id' => $this->empresa->id]);
    }

    public function test_tributacao_embutida_abre_apenas_servico_selecionado(): void
    {
        $preparo = app(PreparacaoNfse::class);
        $servico = $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'TRIB1', 'nome' => 'Serviço teste', 'descricao' => 'Serviço', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $this->actingAs($this->operador);
        Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)
            ->call('mudarAba', 'servicos')->call('abrirTributacaoServico', $servico->id)
            ->assertSet('abaServico', 'tributacao')->assertSet('editandoId', $servico->id);
        Livewire::test(PerfisTributarios::class, ['servicoFixoId' => $servico->id, 'empresaEsperadaId' => $this->empresa->id])
            ->call('novoPerfil')->assertSet('servicoId', (string) $servico->id)
            ->assertSee('Tributação do ISSQN')->assertSee('Código de Situação Tributária')->assertSee('Código indicador da operação')
            ->set('servicoId', '')->call('salvar')->assertForbidden();
    }

    public function test_tributacao_embutida_recusa_servico_de_outra_empresa(): void
    {
        $servico = app(PreparacaoNfse::class)->salvarServico($this->destino->id, null, ['codigo' => 'TRIB2', 'nome' => 'Serviço externo', 'descricao' => 'Serviço', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        Livewire::test(PerfisTributarios::class, ['servicoFixoId' => $servico->id, 'empresaEsperadaId' => $this->empresa->id])->assertNotFound();
    }

    public function test_nbs_da_tributacao_fica_pendente_ate_salvar_perfil(): void
    {
        $servico = app(PreparacaoNfse::class)->salvarServico($this->empresa->id, null, ['codigo' => 'NBS1', 'nome' => 'Serviço jurídico', 'descricao' => 'Serviço', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $this->actingAs($this->operador);
        Livewire::test(PerfisTributarios::class, ['servicoFixoId' => $servico->id, 'empresaEsperadaId' => $this->empresa->id])
            ->call('novoPerfil')->call('alterarNbs')->set('buscaNbs', '113019000')
            ->call('escolherNbs', '113019000')->call('salvarNbs')->assertHasNoErrors()->assertSet('nbsPendente', '113019000');
        $this->assertNull($servico->refresh()->nbs);
    }

    public function test_cst_200_exibe_rotulo_geral_e_filtra_classificacao(): void
    {
        $catalogo = app(\App\Services\Nfse\CatalogoTributarioNfse::class);
        $csv = implode(';', $catalogo::CABECALHO)."\n"
            ."000;Tributação integral;000001;Integral;2026-01-01;;1;1;0.00;0.00\n"
            ."200;Alíquota zero;200001;Zero;2026-01-01;;1;1;100.00;100.00\n"
            ."200;Alíquota reduzida em 30%;200052;Profissões intelectuais;2026-01-01;;1;1;30.00;30.00\n";
        $catalogo->importar($csv, 'svrs', 'Teste CST separado', now()->toDateString(), hash('sha256', $csv));
        Livewire::test(PerfisTributarios::class)->call('novoPerfil')->set('padraoServicos', true)->set('vigencia', '2026-11')
            ->assertSee('200 — Alíquota reduzida')->call('escolherTipo', '200')
            ->assertSet('form.cclass_trib', null)->set('buscaClassificacao', '200052')
            ->call('escolherClassificacao', '200052')->assertSet('form.cst', '200')
            ->assertSee('30,00%')->call('limparClassificacao')->assertSet('form.cst', '200')
            ->call('escolherClassificacao', '000001')->assertStatus(422);
    }

    public function test_tributacao_servico_grava_e_reabre_configuracao_com_nbs_na_mesma_transacao(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-11-30 12:00:00'));
        $this->perfil($this->empresa);
        $servico = app(PreparacaoNfse::class)->salvarServico($this->empresa->id, null, ['codigo'=>'TRIB3','nome'=>'Serviço teste','descricao'=>'Serviço','codigo_tributacao_nacional'=>'170101','ativo'=>true]);
        $params = ['servicoFixoId'=>$servico->id, 'empresaEsperadaId'=>$this->empresa->id];
        $componente = Livewire::test(PerfisTributarios::class, $params)
            ->assertSet('formularioAberto', true)->assertSee('Tributação do serviço ainda não cadastrada')
            ->call('alterarNbs')->call('escolherNbs', '113019000')->call('salvarNbs')
            ->call('salvar')->assertHasErrors(['iss','ibscbs'])
            ->assertSee('Não foi possível salvar a tributação');
        $this->assertNull($servico->fresh()->nbs);
        $this->assertSame(0, PerfilTributario::daEmpresa($this->empresa)->where('servico_id', $servico->id)->count());
        $componente->set('form.municipio_prestacao','4316907')->set('form.iss','tributado')
            ->set('form.iss_retido','nao')->set('form.deducoes_beneficios','nao')
            ->set('form.retencoes',array_fill_keys(PerfisTributariosNfse::RETENCOES,'nao'))
            ->set('form.ibscbs','dispensado')
            ->call('salvar')->assertHasNoErrors()->assertSee('Tributação salva com sucesso');
        $p = PerfilTributario::daEmpresa($this->empresa)->where('servico_id',$servico->id)->sole();
        $this->assertSame('113019000',$servico->fresh()->nbs);
        // Percentuais aproximados não são gravados no perfil: vêm do IBPT na geração de cada nota.
        $this->assertArrayNotHasKey('percentuais_tributos', $p->dados);
        Livewire::test(PerfisTributarios::class,$params)->assertSet('perfilEditandoId',$p->id)
            ->assertSet('form.iss','tributado')->assertSet('form.ibscbs','dispensado')
            ->assertDontSee('Calcular pela tabela IBPT')
            ->call('salvar')->assertHasNoErrors();
        $this->assertSame(1, PerfilTributario::daEmpresa($this->empresa)->where('servico_id',$servico->id)->count());
        $this->assertArrayNotHasKey('percentual_federal', app(PerfisTributariosNfse::class)->dadosParaNota($this->empresa,$servico->id,'2026-11-30'), 'Sem IBPT disponível não presume percentuais.');
        $this->empresa->update(['uf' => null, 'codigo_municipio_ibge' => '4316907']); // UF derivada do município
        config(['services.ibpt' => ['url' => 'https://ibpt.teste', 'token' => 'tk', 'cnpj' => '14557191000100']]);
        \Illuminate\Support\Facades\Cache::flush();
        \Illuminate\Support\Facades\Http::fake(['ibpt.teste/*' => \Illuminate\Support\Facades\Http::response(['Nacional' => 13.45, 'Estadual' => 0, 'Municipal' => 4.61,
            'VigenciaInicio' => now()->startOfMonth()->format('d/m/Y'), 'VigenciaFim' => now()->endOfMonth()->format('d/m/Y'), 'Versao' => '26.2.D'])]);
        $nota = app(PerfisTributariosNfse::class)->dadosParaNota($this->empresa,$servico->id,'2026-11-30');
        $this->assertSame(['13.45', '0.00', '4.61'], [$nota['percentual_federal'], $nota['percentual_estadual'], $nota['percentual_municipal']]);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => $r['codigo'] === '113019000' && $r['uf'] === 'RS');
    }
}


class CadastroEmissoraParaTeste extends GerenciadorEmpresas
{
    public function mount(): void
    {
        parent::mount();
        $this->contextoNfse = true;
        $this->novaEmpresa();
    }
}
