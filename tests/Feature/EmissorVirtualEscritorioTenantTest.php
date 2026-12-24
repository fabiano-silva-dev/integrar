<?php

namespace Tests\Feature;

use App\Livewire\Nfse\EmissorVirtualEscritorio;
use App\Services\EmissorVirtual\ConversaEmissorVirtual;
use App\Models\Empresa;
use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Remetente;
use App\Models\EmpresasOperadora;
use App\Models\User;
use App\Services\EmissorVirtual\ConfiguracaoEmissorVirtual;
use App\Services\EmissorVirtual\EscritorioEmissorVirtual;
use App\Services\EmissorVirtual\LiberacaoEmissorVirtual;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/** Tela do escritório: o número de atendimento e a visão de todas as empresas clientes que pedem notas por ele. */
class EmissorVirtualEscritorioTenantTest extends TestCase
{
    use DatabaseTransactions;

    private EmpresasOperadora $operadora;
    private User $admin;
    private Empresa $clinica;
    private Empresa $oficina;
    private ConfiguracaoEmissorVirtual $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operadora = EmpresasOperadora::factory()->create(['ativo' => true, 'nome_fantasia' => 'Dal Ongaro Contabilidade']);
        LiberacaoEmissorVirtual::definir($this->operadora->id, 'rascunho', 300, null);
        $this->admin = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'admin', 'ativo' => true]);
        $this->actingAs($this->admin);
        $preparo = app(PreparacaoNfse::class);
        $this->config = app(ConfiguracaoEmissorVirtual::class);
        foreach (['clinica' => 'Clínica Alfa', 'oficina' => 'Oficina Beta'] as $prop => $nome) {
            $this->{$prop} = Empresa::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'ativo' => true, 'razao_social' => $nome]);
            $preparo->salvarConfiguracao($this->{$prop}->id, ['habilitado_preparo' => true]);
            $preparo->salvarServico($this->{$prop}->id, null, ['codigo' => 'S1', 'nome' => 'Serviço', 'descricao' => 'Serviço', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);
        }
    }

    private function salvarConfig(Empresa $empresa): void
    {
        $servico = \App\Models\Nfse\Servico::daEmpresa($empresa)->firstOrFail();
        $this->config->salvar($empresa->id, ['servicos_permitidos' => [$servico->id], 'servico_padrao_id' => $servico->id,
            'complemento_descricao' => 'nao', 'responsavel_id' => $this->admin->id], null);
    }

    public function test_tela_do_escritorio_fica_em_configuracoes_e_exige_modulo_e_acesso_integral(): void
    {
        $this->get(route('configuracoes.emissor-virtual'))->assertOk()->assertSee('Número de atendimento')
            ->assertSee('Somente rascunhos na Central')->assertSee('0 de 300')->assertSee('Dal Ongaro Contabilidade');
        $this->assertContains(route('configuracoes.emissor-virtual'), $this->urlsDoMenu());

        $restrito = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'gerente', 'ativo' => true, 'modo_acesso_empresas' => 'exceto']);
        $restrito->empresasAcesso()->sync([$this->clinica->id]);
        $this->actingAs($restrito)->get(route('configuracoes.emissor-virtual'))->assertForbidden();
        $operador = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'operador', 'ativo' => true]);
        $this->actingAs($operador)->get(route('configuracoes.emissor-virtual'))->assertForbidden();

        $this->actingAs($this->admin);
        LiberacaoEmissorVirtual::definir($this->operadora->id, 'desligado', null, null);
        $this->get(route('configuracoes.emissor-virtual'))->assertNotFound();
        $this->assertNotContains(route('configuracoes.emissor-virtual'), $this->urlsDoMenu());
    }

    /** @return list<string> */
    private function urlsDoMenu(): array
    {
        $menu = new class { use \App\Http\Controllers\Traits\MenuTrait; };

        return collect($menu->getMenuOptions())->flatMap(fn ($grupo) => collect($grupo['items'] ?? [])->pluck('url'))->all();
    }

    public function test_qr_code_sai_do_acompanhamento_e_fica_no_escritorio(): void
    {
        Canal::query()->create(['empresa_operadora_id' => $this->operadora->id, 'nome_instancia' => 'ev-t-'.$this->operadora->id, 'estado' => 'conectado', 'numero' => '5555996320761']);
        $this->get(route('nfse.emissor-virtual'))->assertOk()->assertSee('conectado · (55) 99632-0761')
            ->assertDontSee('Conectar número')->assertDontSee('Desconectar')->assertSee(route('configuracoes.emissor-virtual'), false);
        $this->get(route('configuracoes.emissor-virtual'))->assertSee('Conectado · (55) 99632-0761')->assertSee('Desconectar');
    }

    public function test_lista_empresas_e_agrupa_o_mesmo_celular_em_varias_empresas(): void
    {
        $this->salvarConfig($this->clinica);
        $this->config->adicionarRemetente($this->clinica->id, '(55) 99904-6063', 'Fabiano', $this->admin->id);
        $this->config->adicionarRemetente($this->oficina->id, '55 9904-6063', 'Fabiano', $this->admin->id);
        $this->config->adicionarRemetente($this->oficina->id, '(55) 99111-2222', 'Recepção', $this->admin->id);

        $tela = Livewire::test(EmissorVirtualEscritorio::class)
            ->assertSee('Clínica Alfa')->assertSee('Oficina Beta')->assertSee('Pronto para simular')->assertSee('Revogar em todas');
        $numeros = app(EscritorioEmissorVirtual::class)->numerosAutorizados();
        $this->assertCount(2, $numeros);
        $fabiano = $numeros->firstWhere('nomes', ['Fabiano']);
        $this->assertEqualsCanonicalizing(['Clínica Alfa', 'Oficina Beta'], array_column($fabiano['empresas'], 'nome'));
        $tela->set('buscaNumero', '1112222')->assertSee('Recepção')->assertDontSee('Revogar em todas');

        $tela->set('buscaNumero', '')->call('revogarEmTodas', $fabiano['empresas'][0]['remetente_id'])->assertSee('Número revogado em 2 empresas.');
        $this->assertSame(0, Remetente::query()->where('nome', 'Fabiano')->where('ativo', true)->count());
        $this->assertSame(1, Remetente::query()->where('ativo', true)->count());
    }

    public function test_configurar_empresa_abre_a_configuracao_ja_selecionada(): void
    {
        Livewire::test(EmissorVirtualEscritorio::class)->assertSee('Oficina Beta')
            ->set('novaEmpresa', (string) $this->oficina->id)->call('adicionarEmpresa')
            ->assertRedirect(route('nfse.emissor-virtual.configuracao', ['empresa' => $this->oficina->id]));
        $this->get(route('nfse.emissor-virtual.configuracao', ['empresa' => $this->oficina->id]))->assertOk()->assertSee('Oficina Beta');
        $this->assertSame($this->oficina->id, session('empresa_selecionada_id'));

        $outro = Empresa::factory()->create(['empresa_operadora_id' => EmpresasOperadora::factory()->create(['ativo' => true])->id, 'ativo' => true]);
        $this->get(route('nfse.emissor-virtual.configuracao', ['empresa' => $outro->id]))->assertNotFound();
    }

    public function test_nome_do_escritorio_assina_a_saudacao_e_recusa_documento(): void
    {
        $this->salvarConfig($this->clinica);
        session(['empresa_selecionada_id' => $this->clinica->id]);
        Livewire::test(\App\Livewire\Nfse\EmissorVirtualConfiguracao::class)->assertDontSee('Nome nas mensagens')
            ->set('mensagemSimulada', 'oi')->call('simular')->assertSee('Aqui é o Emissor Virtual de Dal Ongaro Contabilidade');

        Livewire::test(EmissorVirtualEscritorio::class)->set('nomeAtendimento', 'Escritório 12.345.678/0001-90')->call('salvarNome')
            ->assertHasErrors('nomeAtendimento')
            ->set('nomeAtendimento', 'Dal Ongaro Notas')->call('salvarNome')->assertHasNoErrors()->assertSee('Nome do atendimento salvo.');
        $this->assertSame('Dal Ongaro Notas', EscritorioEmissorVirtual::nomeAtendimento($this->operadora->id));
        // Simulação recomeçada: na mesma conversa, a apresentação não se repete.
        app(ConversaEmissorVirtual::class)->encerrarSimulacoes($this->clinica, (int) $this->admin->id);
        Livewire::test(\App\Livewire\Nfse\EmissorVirtualConfiguracao::class)
            ->set('mensagemSimulada', 'olá')->call('simular')->assertSee('Aqui é o Emissor Virtual de Dal Ongaro Notas');
    }

    public function test_apresentacao_editavel_e_cumprimento_uma_vez_por_conversa(): void
    {
        $this->salvarConfig($this->clinica);
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarTomador($this->clinica->id, null, ['documento' => '52998224725', 'nome' => 'Maria Oliveira', 'ativo' => true,
            'cep' => '97010000', 'logradouro' => 'Rua Exemplo', 'numero' => '123', 'bairro' => 'Centro', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS']);
        $this->admin->forceFill(['name' => 'Ana Souza'])->save();

        $tela = Livewire::test(EmissorVirtualEscritorio::class)
            ->assertSet('mensagemSaudacao', EscritorioEmissorVirtual::APRESENTACAO_PADRAO)
            ->assertSee('Aqui é o Emissor Virtual de Dal Ongaro Contabilidade.')
            ->assertSee(EscritorioEmissorVirtual::CONVITE)->assertDontSee('Posso ajudar com:')->assertDontSee('Abertura quando a mensagem');
        $tela->set('mensagemSaudacao', str_repeat('a', 601))->call('salvarMensagens')->assertHasErrors('mensagemSaudacao');
        $tela->set('mensagemSaudacao', 'Olá, {nome}! Você está no {escritorio}.')
            ->assertSee('Olá, Ana! Você está no Dal Ongaro Contabilidade.')
            ->call('salvarMensagens')->assertHasNoErrors()->assertSee('Mensagens do atendimento salvas.');

        // "Bom dia": apresentação e convite automático, sem lista de funções.
        session(['empresa_selecionada_id' => $this->clinica->id]);
        $sim = Livewire::test(\App\Livewire\Nfse\EmissorVirtualConfiguracao::class)->set('mensagemSimulada', 'bom dia')->call('simular');
        $this->assertSame("Olá, Ana Souza! Você está no Dal Ongaro Contabilidade.\n".EscritorioEmissorVirtual::CONVITE, $sim->get('simulacao')[1]['texto']);
        // Pedido logo depois do "oi": não cumprimenta de novo.
        $sim->set('mensagemSimulada', 'CPF 529.982.247-25, 350')->call('simular');
        $this->assertStringStartsWith('*Confira a nota:*', collect($sim->get('simulacao'))->where('de', 'emissor')->last()['texto']);

        // Pedido como primeira mensagem da conversa: a apresentação vem antes, uma vez só.
        app(ConversaEmissorVirtual::class)->encerrarSimulacoes($this->clinica, (int) $this->admin->id);
        $r = app(ConversaEmissorVirtual::class)->simular($this->clinica, (int) $this->admin->id, 'CPF 529.982.247-25, 350')['respostas'];
        $this->assertStringStartsWith("Olá, Ana Souza! Você está no Dal Ongaro Contabilidade.\n\n*Confira a nota:*", $r[0]);
        $r = app(ConversaEmissorVirtual::class)->simular($this->clinica, (int) $this->admin->id, 'valor 360')['respostas'];
        $this->assertStringNotContainsString('Você está no', $r[0]);

        // Voltar ao padrão não guarda texto próprio; sem nome conhecido, "Olá, {nome}!" vira "Olá!".
        Livewire::test(EmissorVirtualEscritorio::class)->call('restaurarSaudacao')->call('salvarMensagens');
        $this->assertNull(\App\Models\EmissorVirtual\Escritorio::query()->where('empresa_operadora_id', $this->operadora->id)->value('mensagem_saudacao'));
        \App\Models\EmissorVirtual\Escritorio::query()->where('empresa_operadora_id', $this->operadora->id)->update(['mensagem_saudacao' => 'Olá, {nome}! Pode mandar.']);
        $this->assertSame('Olá! Pode mandar.', EscritorioEmissorVirtual::apresentacao($this->operadora->id));
    }

    public function test_mensagens_de_atendimento_humano_e_nao_entendida_com_telefone(): void
    {
        $this->salvarConfig($this->clinica);
        $tela = Livewire::test(EmissorVirtualEscritorio::class)
            ->assertSet('mensagemHumano', EscritorioEmissorVirtual::HUMANO_PADRAO)->assertSet('mensagemNaoEntendi', EscritorioEmissorVirtual::NAO_ENTENDI_PADRAO)
            ->assertSet('telefoneContato', '')
            // Sem telefone, a prévia não mostra a frase que o cita.
            ->assertSee('Pronto, avisei a equipe de Dal Ongaro Contabilidade. Uma pessoa vai continuar a conversa por aqui.')
            ->assertDontSee('Se for urgente, ligue para');
        $tela->set('telefoneContato', 'abc')->call('salvarMensagens')->assertHasErrors('telefoneContato');
        $tela->set('telefoneContato', '(55) 3222-1234')->assertSee('Se for urgente, ligue para (55) 3222-1234.')
            ->set('mensagemNaoEntendi', 'Hum, não entendi. Chame a {escritorio} no {telefone}.')
            ->call('salvarMensagens')->assertHasNoErrors();
        $this->assertSame('Hum, não entendi. Chame a Dal Ongaro Contabilidade no (55) 3222-1234.', EscritorioEmissorVirtual::texto($this->operadora->id, 'nao_entendi'));
        $this->assertSame('Pronto, avisei a equipe de Dal Ongaro Contabilidade. Uma pessoa vai continuar a conversa por aqui. Se for urgente, ligue para (55) 3222-1234.',
            EscritorioEmissorVirtual::texto($this->operadora->id, 'humano'));
        $registro = \App\Models\EmissorVirtual\Escritorio::query()->where('empresa_operadora_id', $this->operadora->id)->firstOrFail();
        $this->assertSame([null, '(55) 3222-1234'], [$registro->mensagem_humano, $registro->telefone_contato], 'Texto igual ao padrão não é guardado.');

        session(['empresa_selecionada_id' => $this->clinica->id]);
        $sim = Livewire::test(\App\Livewire\Nfse\EmissorVirtualConfiguracao::class)->set('mensagemSimulada', 'qual a previsão do tempo?')->call('simular');
        $this->assertStringStartsWith("Hum, não entendi. Chame a Dal Ongaro Contabilidade no (55) 3222-1234.\n\n".EscritorioEmissorVirtual::DICA_AJUDA, collect($sim->get('simulacao'))->where('de', 'emissor')->last()['texto']);
        $sim->set('mensagemSimulada', 'quero falar com alguém')->call('simular');
        $this->assertStringStartsWith('Pronto, avisei a equipe de Dal Ongaro Contabilidade.', collect($sim->get('simulacao'))->where('de', 'emissor')->last()['texto']);
    }

    public function test_mensagem_de_encerramento_editavel(): void
    {
        $this->salvarConfig($this->clinica);
        $tela = Livewire::test(EmissorVirtualEscritorio::class)
            ->assertSet('mensagemEncerramento', EscritorioEmissorVirtual::ENCERRAMENTO_PADRAO)
            ->assertSee('Encerramento do atendimento')
            ->set('mensagemEncerramento', str_repeat('a', EscritorioEmissorVirtual::TAMANHO_MENSAGEM + 1))->call('salvarMensagens')->assertHasErrors('mensagemEncerramento')
            ->set('mensagemEncerramento', 'Valeu, {nome}! A {escritorio} agradece.')->assertSee('Valeu, Ana! A Dal Ongaro Contabilidade agradece.')
            ->call('salvarMensagens')->assertHasNoErrors();
        $this->assertSame('Valeu! A Dal Ongaro Contabilidade agradece.', EscritorioEmissorVirtual::texto($this->operadora->id, 'encerramento'));

        session(['empresa_selecionada_id' => $this->clinica->id]);
        $sim = Livewire::test(\App\Livewire\Nfse\EmissorVirtualConfiguracao::class)->set('mensagemSimulada', 'obrigado, seria isso')->call('simular');
        $this->assertStringStartsWith('Valeu, ', collect($sim->get('simulacao'))->where('de', 'emissor')->last()['texto']);

        $tela->call('restaurarEncerramento')->assertSet('mensagemEncerramento', EscritorioEmissorVirtual::ENCERRAMENTO_PADRAO)->call('salvarMensagens');
        $this->assertNull(\App\Models\EmissorVirtual\Escritorio::query()->where('empresa_operadora_id', $this->operadora->id)->value('mensagem_encerramento'));
    }
}
