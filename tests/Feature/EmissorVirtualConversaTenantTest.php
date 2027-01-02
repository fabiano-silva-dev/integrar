<?php

namespace Tests\Feature;

use App\Models\ConfiguracaoPlataforma;
use App\Models\Empresa;
use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\ConsumoIa;
use App\Models\EmissorVirtual\Mensagem;
use App\Models\EmissorVirtual\PedidoCancelamento;
use App\Models\EmissorVirtual\Solicitacao;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Models\User;
use App\Services\EmissorVirtual\ConfiguracaoEmissorVirtual;
use App\Services\EmissorVirtual\ConversaEmissorVirtual;
use App\Livewire\Nfse\EmissorVirtual as PainelEmissorVirtual;
use App\Mail\NotaEmitidaEmissorVirtual;
use App\Services\EmissorVirtual\EscritorioEmissorVirtual;
use App\Services\EmissorVirtual\LimpezaEmissorVirtual;
use App\Services\Nfse\DanfseNotaNfse;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use App\Services\EmissorVirtual\EmissaoEmissorVirtual;
use App\Jobs\EmissorVirtual\EmitirSolicitacaoEmissorVirtualJob;
use App\Models\EmissorVirtual\Remetente;
use App\Models\Nfse\Nota;
use App\Services\Nfse\NotaPortalNfse;
use Illuminate\Support\Facades\Queue;
use App\Services\EmissorVirtual\TransporteWhatsapp;
use App\Services\Nfse\CancelamentoApiNfse;
use App\Services\Nfse\ConsultaCepNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use App\Services\Plataforma\CredenciaisPlataforma;
use Tests\TestCase;

class EmissorVirtualConversaTenantTest extends TestCase
{
    use DatabaseTransactions;

    private const NUMERO = '5555991112222';

    private EmpresasOperadora $operadora;
    private Empresa $empresa;
    private User $admin;
    private Servico $servico;
    private Tomador $maria;
    private Canal $canal;
    private object $whatsapp;
    private int $sequencia = 0;

    protected function setUp(): void
    {
        parent::setUp();
        ConfiguracaoPlataforma::query()->create(['chave' => CredenciaisPlataforma::WEBHOOK, 'valor' => 'segredo-teste']);
        $this->whatsapp = new class implements TransporteWhatsapp {
            public array $enviadas = [];
            public ?array $midia = null;
            public bool $falharTexto = false;
            public function conectar($canal): ?string { return null; }
            public function configurarWebhook($canal): void {}
            public function estado($canal): array { return ['estado' => 'open', 'numero' => null]; }
            public function desconectar($canal): void {}
            public function enviarTexto($canal, string $numero, string $texto): ?string { if ($this->falharTexto) { throw new \RuntimeException('falha'); } $this->enviadas[] = [$numero, $texto]; return 'out-'.count($this->enviadas); }
            public function enviarDocumento($canal, string $numero, string $base64, string $nomeArquivo, string $legenda): ?string { $this->enviadas[] = [$numero, 'PDF:'.$nomeArquivo]; return 'doc-'.count($this->enviadas); }
            public function baixarMidia($canal, array $dados): ?array { return $this->midia; }
        };
        $this->app->instance(TransporteWhatsapp::class, $this->whatsapp);

        $this->operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'rascunho', null, null);
        $this->admin = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'admin', 'ativo' => true]);
        $this->actingAs($this->admin);
        $this->empresa = $this->empresaEmissora('Clínica Exemplo');
        [$this->servico, $this->maria] = $this->cadastros($this->empresa);
        $this->ativar($this->empresa, $this->servico);
        $this->canal = Canal::query()->create(['empresa_operadora_id' => $this->operadora->id, 'nome_instancia' => 'ev-conversa-'.$this->operadora->id, 'estado' => 'conectado', 'numero' => '5555999990000']);
    }

    private function empresaEmissora(string $nome): Empresa
    {
        $empresa = Empresa::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'ativo' => true, 'razao_social' => $nome]);
        app(PreparacaoNfse::class)->salvarConfiguracao($empresa->id, ['habilitado_preparo' => true]);

        return $empresa;
    }

    /** @return array{0: Servico, 1: Tomador} */
    private function cadastros(Empresa $empresa): array
    {
        $preparo = app(PreparacaoNfse::class);
        $servico = $preparo->salvarServico($empresa->id, null, ['codigo' => 'C1', 'nome' => 'Consulta', 'descricao' => 'Consulta médica', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);
        $tomador = $preparo->salvarTomador($empresa->id, null, ['documento' => '52998224725', 'nome' => 'Maria Oliveira', 'ativo' => true,
            'cep' => '97010000', 'logradouro' => 'Rua Exemplo', 'numero' => '123', 'bairro' => 'Centro', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS']);

        return [$servico, $tomador];
    }

    private function ativar(Empresa $empresa, Servico $servico, array $extra = []): void
    {
        $config = app(ConfiguracaoEmissorVirtual::class);
        $config->salvar($empresa->id, array_merge(['servicos_permitidos' => [$servico->id], 'servico_padrao_id' => $servico->id,
            'complemento_descricao' => 'opcional', 'responsavel_id' => $this->admin->id], $extra), null);
        Configuracao::daEmpresa($empresa)->update(['ativo' => true]);
        $config->adicionarRemetente($empresa->id, self::NUMERO, 'Recepção', $this->admin->id);
    }

    private function payload(array $mensagem, string $jid = self::NUMERO.'@s.whatsapp.net', bool $fromMe = false, ?string $id = null): array
    {
        return ['event' => 'messages.upsert', 'instance' => $this->canal->nome_instancia, 'data' => [
            'key' => ['remoteJid' => $jid, 'fromMe' => $fromMe, 'id' => $id ?? 'MSG'.(++$this->sequencia)],
            'message' => $mensagem,
        ]];
    }

    private function enviar(string $texto, string $numero = self::NUMERO, ?string $id = null)
    {
        return $this->postJson(route('webhooks.emissor-virtual'), $this->payload(['conversation' => $texto], $numero.'@s.whatsapp.net', false, $id), ['x-emissor-virtual-token' => app(CredenciaisPlataforma::class)->tokenWebhook($this->canal->nome_instancia)]);
    }

    private function ultimaResposta(): string
    {
        return (string) (end($this->whatsapp->enviadas)[1] ?? '');
    }

    private function solicitacao(): Solicitacao
    {
        return Solicitacao::query()->where('empresa_operadora_id', $this->operadora->id)->latest('id')->firstOrFail();
    }

    public function test_documento_e_valor_geram_resumo_e_confirmacao_expressa(): void
    {
        $this->enviar('CPF 529.982.247-25, 350')->assertOk()->assertJson(['aceitas' => 1]);
        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertSame('350.00', $s->resumo['valor']);
        $this->assertSame($this->maria->id, $s->resumo['tomador_id']);
        $this->assertStringContainsString('•••.982.247-••', $this->ultimaResposta());
        $this->assertStringContainsString('R$ 350,00', $this->ultimaResposta());
        $this->enviar('Sim');
        $s->refresh();
        $this->assertSame('rascunho_criado', $s->estado);
        $this->assertSame($s->resumo_hash, $s->confirmada_hash);
        $this->assertNotNull($s->intencao);
        $this->assertStringContainsString('encaminhado ao escritório', $this->ultimaResposta());
    }

    public function test_numero_desconhecido_grupo_e_propria_mensagem_nao_sao_registrados(): void
    {
        $this->enviar('CPF 529.982.247-25, 350', '5511988887777')->assertJson(['aceitas' => 0]);
        $cabecalho = ['x-emissor-virtual-token' => app(CredenciaisPlataforma::class)->tokenWebhook($this->canal->nome_instancia)];
        $this->postJson(route('webhooks.emissor-virtual'), $this->payload(['conversation' => 'oi'], '1203630@g.us'), $cabecalho)->assertJson(['aceitas' => 0]);
        $this->postJson(route('webhooks.emissor-virtual'), $this->payload(['conversation' => 'oi'], self::NUMERO.'@s.whatsapp.net', true), $cabecalho)->assertJson(['aceitas' => 0]);
        $this->assertSame(0, Mensagem::query()->count());
        $this->assertSame([], $this->whatsapp->enviadas);
        $this->postJson(route('webhooks.emissor-virtual'), $this->payload(['conversation' => 'oi']))->assertUnauthorized();
        $this->postJson(route('webhooks.emissor-virtual'), $this->payload(['conversation' => 'oi']), ['x-emissor-virtual-token' => 'errado'])->assertUnauthorized();
    }

    public function test_mensagem_repetida_e_processada_uma_vez(): void
    {
        $this->enviar('CPF 529.982.247-25, 350', self::NUMERO, 'DUP1')->assertJson(['aceitas' => 1]);
        $this->enviar('CPF 529.982.247-25, 350', self::NUMERO, 'DUP1')->assertJson(['aceitas' => 0]);
        $this->assertSame(1, Mensagem::query()->where('direcao', 'entrada')->count());
        $this->assertSame(1, Solicitacao::query()->count());
    }

    public function test_mensagens_fragmentadas_correcao_e_expiracao_do_resumo(): void
    {
        $this->enviar('Emite uma nota para a Maria');
        $this->assertStringContainsString('valor', $this->ultimaResposta());
        $this->enviar('R$ 350');
        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $hashAnterior = $s->resumo_hash;
        $this->enviar('Na verdade é 380,00');
        $s->refresh();
        $this->assertSame('380.00', $s->resumo['valor']);
        $this->assertNotSame($hashAnterior, $s->resumo_hash);
        $this->travel(11)->minutes();
        $this->enviar('sim');
        $s->refresh();
        $this->assertSame('aguardando_confirmacao', $s->estado, 'Resumo vencido não pode ser confirmado.');
        $this->enviar('sim');
        $this->assertSame('rascunho_criado', $s->refresh()->estado);
    }

    public function test_cancelamento_e_valores_ambiguos(): void
    {
        $this->enviar('CPF 529.982.247-25 R$ 350,00 ou R$ 400,00');
        $this->assertStringContainsString('mais de um valor', $this->ultimaResposta());
        $this->enviar('400');
        $this->assertSame('400.00', $this->solicitacao()->resumo['valor']);
        $this->enviar('cancelar');
        $this->assertSame('cancelada', $this->solicitacao()->estado);
        // "Sim" sem pedido no meio da conversa: só o convite, sem apresentação nem lista de funções.
        $this->enviar('sim');
        $this->assertSame(EscritorioEmissorVirtual::CONVITE, $this->ultimaResposta());
    }

    public function test_numero_de_duas_empresas_escolhe_explicitamente(): void
    {
        $outra = $this->empresaEmissora('Consultório Dois');
        [$servico] = $this->cadastros($outra);
        $this->ativar($outra, $servico);
        $this->enviar('CPF 529.982.247-25, 200');
        $s = $this->solicitacao();
        $this->assertSame('selecionando_empresa', $s->estado);
        $this->assertNull($s->empresa_id);
        $this->assertStringContainsString('Para qual empresa', $this->ultimaResposta());
        $this->enviar('3');
        $this->assertSame('selecionando_empresa', $s->refresh()->estado);
        $indice = array_search($outra->id, $s->dados['empresas'], true) + 1;
        $this->enviar((string) $indice);
        $s->refresh();
        $this->assertSame($outra->id, $s->empresa_id);
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertSame('200.00', $s->resumo['valor']);
    }

    private function escolher(Empresa $empresa): void
    {
        $this->enviar((string) (array_search($empresa->id, $this->solicitacao()->dados['empresas'], true) + 1));
    }

    public function test_empresa_escolhida_vale_na_conversa_e_conversa_nova_pergunta_de_novo(): void
    {
        $outra = $this->empresaEmissora('Consultório Dois');
        [$servico] = $this->cadastros($outra);
        $this->ativar($outra, $servico);
        $this->enviar('CPF 529.982.247-25, 200');
        $this->escolher($outra);
        $this->enviar('sim');
        $this->assertSame([$outra->id, 'rascunho_criado'], [(int) $this->solicitacao()->empresa_id, $this->solicitacao()->estado]);

        // Mesma conversa: usa a empresa escolhida e diz qual é.
        $this->enviar('CPF 529.982.247-25, 210');
        $this->assertSame([$outra->id, 'aguardando_confirmacao'], [(int) $this->solicitacao()->empresa_id, $this->solicitacao()->estado]);
        $this->assertStringStartsWith('Vou usar *Consultório Dois*, a empresa desta conversa.', $this->ultimaResposta());
        $this->assertStringContainsString('Prestador: Consultório Dois', $this->ultimaResposta());
        $this->enviar('cancelar');

        // O pedido cita a outra empresa do número: pergunta.
        $this->enviar('nota pela Clínica Exemplo, CPF 529.982.247-25, 220');
        $this->assertSame('selecionando_empresa', $this->solicitacao()->estado);
        $this->escolher($this->empresa);
        $this->assertSame($this->empresa->id, (int) $this->solicitacao()->empresa_id);
        $this->enviar('cancelar');

        // Trocar sem pedido aberto desfaz a escolha.
        $this->enviar('trocar de empresa');
        $this->enviar('CPF 529.982.247-25, 230');
        $this->assertSame('selecionando_empresa', $this->solicitacao()->estado);
        $this->escolher($this->empresa);
        $this->enviar('cancelar');

        // Despedida encerra a conversa.
        $this->enviar('obrigado, seria isso');
        $this->enviar('CPF 529.982.247-25, 240');
        $this->assertSame('selecionando_empresa', $this->solicitacao()->estado);
        $this->escolher($outra);
        $this->enviar('cancelar');

        // Duas horas sem mensagem também.
        $this->travel(121)->minutes();
        $this->enviar('CPF 529.982.247-25, 250');
        $this->assertSame('selecionando_empresa', $this->solicitacao()->estado);
        $this->assertStringContainsString('Para qual empresa', $this->ultimaResposta());
    }

    public function test_numero_autorizado_em_outra_empresa_no_meio_da_conversa_pergunta(): void
    {
        $this->enviar('CPF 529.982.247-25, 200');
        $this->enviar('cancelar');
        $outra = $this->empresaEmissora('Consultório Dois');
        [$servico] = $this->cadastros($outra);
        $this->ativar($outra, $servico);
        $this->enviar('CPF 529.982.247-25, 200');
        $this->assertSame('selecionando_empresa', $this->solicitacao()->estado, 'Ninguém escolheu a empresa ainda.');
    }

    public function test_audio_com_duas_empresas_e_ouvido_e_pergunta_a_empresa(): void
    {
        $outra = $this->empresaEmissora('Consultório Dois');
        [$servico] = $this->cadastros($outra);
        $this->ativar($outra, $servico);
        Configuracao::daEmpresa($outra)->update(['aceita_audio' => true]);
        app(CredenciaisPlataforma::class)->definir(CredenciaisPlataforma::IA_GROQ, 'chave-teste-groq', null);
        Http::fake(['api.groq.com/openai/v1/audio/transcriptions' => Http::response(['text' => 'CPF 529.982.247-25, 200'])]);
        $audio = "OggS\0\2".str_repeat("\0", 8)."\1\2\3\4".str_repeat("\0", 8)."\1\x13OpusHead\1\1\0\0\x80\xbb\0\0\0\0\0".str_repeat("\0", 40);
        $this->whatsapp->midia = ['base64' => base64_encode($audio), 'mime' => 'audio/ogg'];
        $this->postJson(route('webhooks.emissor-virtual'), $this->payload(['audioMessage' => ['mimetype' => 'audio/ogg; codecs=opus', 'seconds' => 5, 'fileLength' => strlen($audio)]]),
            ['x-emissor-virtual-token' => app(CredenciaisPlataforma::class)->tokenWebhook($this->canal->nome_instancia)])->assertJson(['aceitas' => 1]);
        $this->assertStringContainsString('Para qual empresa', $this->ultimaResposta());
        $this->escolher($outra);
        $this->assertSame([$outra->id, '200.00'], [(int) $this->solicitacao()->empresa_id, $this->solicitacao()->resumo['valor']]);
    }

    public function test_teto_e_tomador_nao_cadastrado_viram_pendencia(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['teto_valor' => '300.00']);
        $this->enviar('CPF 529.982.247-25, 350');
        $this->assertSame('pendente', $this->solicitacao()->estado);
        $this->assertSame('acima_do_teto', $this->solicitacao()->erro);
        $this->enviar('CNPJ 11.222.333/0001-81, 100');
        $this->assertSame('tomador_nao_cadastrado', $this->solicitacao()->erro);
    }

    public function test_tomador_novo_coleta_nome_cep_e_numero_quando_permitido(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->mock(ConsultaCepNfse::class, fn ($m) => $m->shouldReceive('consultar')->andReturn(['logradouro' => 'Rua do Acampamento', 'bairro' => 'Centro', 'ibge' => '4316907', 'uf' => 'RS']));
        $this->enviar('CNPJ 11.222.333/0001-81, 100');
        $this->assertStringContainsString('nome', $this->ultimaResposta());
        $this->enviar('Empresa Cliente Ltda');
        $this->assertStringContainsString('CEP', $this->ultimaResposta());
        $this->enviar('97010-000');
        $this->assertStringContainsString('número do endereço', $this->ultimaResposta());
        $this->enviar('45');
        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertEquals(100, (float) $s->resumo['valor'], 'O número da casa não vira valor da nota.');
        $this->assertSame('Empresa Cliente Ltda', $s->resumo['novo_tomador']['nome']);
        $this->assertSame('45', $s->resumo['novo_tomador']['endereco']['numero']);
        $this->assertSame(0, Tomador::query()->where('documento', '11222333000181')->count(), 'O cadastro só é gravado após a confirmação.');
    }

    public function test_revogacao_durante_conversa_bloqueia_confirmacao(): void
    {
        $this->enviar('CPF 529.982.247-25, 350');
        Configuracao::daEmpresa($this->empresa)->update(['ativo' => false]);
        $this->enviar('sim')->assertJson(['aceitas' => 0]);
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->assertNull($this->solicitacao()->confirmada_em);
    }

    public function test_alteracao_da_configuracao_invalida_resumo_pendente(): void
    {
        $this->enviar('CPF 529.982.247-25, 350');
        app(ConfiguracaoEmissorVirtual::class)->salvar($this->empresa->id, ['servicos_permitidos' => [$this->servico->id], 'servico_padrao_id' => $this->servico->id,
            'complemento_descricao' => 'nao', 'responsavel_id' => $this->admin->id], 1);
        $this->enviar('sim');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->assertStringContainsString('Confira a nota', $this->ultimaResposta());
    }

    public function test_midia_desabilitada_pede_texto_sem_baixar_arquivo(): void
    {
        $this->postJson(route('webhooks.emissor-virtual'), $this->payload(['audioMessage' => ['mimetype' => 'audio/ogg; codecs=opus', 'seconds' => 5]]),
            ['x-emissor-virtual-token' => app(CredenciaisPlataforma::class)->tokenWebhook($this->canal->nome_instancia)])->assertJson(['aceitas' => 1]);
        $this->assertStringContainsString('apenas mensagens de texto', $this->ultimaResposta());
        $this->assertNull(Mensagem::query()->where('tipo', 'audio')->value('texto'));
    }

    public function test_ia_complementa_valor_por_extenso_e_respeita_limite_diario(): void
    {
        app(CredenciaisPlataforma::class)->definir(CredenciaisPlataforma::IA_CLAUDE, 'chave-teste-claude', null);
        config(['emissor_virtual.ia.limite_diario_empresa' => 1]);
        Http::fake(['api.anthropic.com/*' => Http::response(['content' => [['type' => 'text', 'text' => json_encode([
            'intencao' => 'emitir', 'documento' => null, 'nome_tomador' => 'Maria', 'valor' => '350', 'servico' => 'Consulta',
            'complemento' => null, 'email' => null, 'endereco' => [], 'ambiguidades' => [],
        ])]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 100, 'output_tokens' => 20]])]);
        $this->enviar('Emite pra Maria trezentos e cinquenta reais referente à consulta');
        $s = $this->solicitacao();
        $this->assertSame('350.00', $s->resumo['valor']);
        $this->assertSame('ia', $s->dados['origens']['valor']);
        $this->assertSame(1, ConsumoIa::query()->where('status', 'sucesso')->count());
        $this->enviar('cancelar');
        $this->enviar('Emite pra Maria quatrocentos reais');
        $this->assertSame(1, ConsumoIa::query()->count(), 'O limite diário impede nova chamada.');
        $this->assertStringContainsString('Não consegui interpretar', $this->ultimaResposta());
    }

    public function test_simulacao_nao_envia_whatsapp_nem_confirma(): void
    {
        $conversa = app(ConversaEmissorVirtual::class);
        $r = $conversa->simular($this->empresa, $this->admin->id, 'CPF 529.982.247-25, 350');
        $this->assertStringContainsString('Confira a nota', $r['respostas'][0]);
        $r = $conversa->simular($this->empresa, $this->admin->id, 'sim');
        $this->assertStringContainsString('Simulação', $r['respostas'][0]);
        $this->assertSame([], $this->whatsapp->enviadas);
        $this->assertSame(0, Solicitacao::query()->where('estado', 'confirmada')->count());
    }

    public function test_simulacao_mostra_diagnostico_sem_efeitos_fiscais_e_isola_empresas(): void
    {
        $conversa = app(ConversaEmissorVirtual::class);
        $outra = $this->empresaEmissora('Outra clínica');
        [$servico] = $this->cadastros($outra);
        $this->ativar($outra, $servico);

        $r = $conversa->simular($this->empresa, $this->admin->id, 'CPF 529.982.247-25');
        $id = $r['solicitacao']->id;
        $this->assertSame('coletando', $r['diagnostico']['estado']);
        $this->assertSame('o valor', $r['diagnostico']['pendencia']);
        $this->assertSame('desligada', $r['diagnostico']['ia_decisao']);
        $this->assertStringNotContainsString('52998224725', json_encode($r['diagnostico']));

        $r = $conversa->simular($outra, $this->admin->id, 'oi');
        $this->assertNull($r['solicitacao']);
        $this->assertSame('saudacao', $r['diagnostico']['intencao']);
        $r = $conversa->simular($outra, $this->admin->id, 'CPF 529.982.247-25, 600');
        $this->assertNotSame($id, $r['solicitacao']->id);
        $this->assertSame($outra->id, $r['solicitacao']->empresa_id);
        $conversa->encerrarSimulacoes($outra, $this->admin->id);

        $r = $conversa->simular($this->empresa, $this->admin->id, '350');
        $this->assertSame($id, $r['solicitacao']->id);
        $this->assertSame('aguardando_confirmacao', $r['diagnostico']['estado']);
        $this->assertSame('350.00', $r['solicitacao']->resumo['valor']);
        $r = $conversa->simular($this->empresa, $this->admin->id, 'sim');
        $this->assertSame('simulacao_confirmada', $r['diagnostico']['estado']);
        $this->assertNull($r['diagnostico']['pendencia']);
        $this->assertSame([], $this->whatsapp->enviadas);
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count());
        $this->assertSame(0, \App\Models\EmissorVirtual\Evento::query()->where('tipo', 'intencao_reconhecida')->count());

        session(['empresa_selecionada_id' => $this->empresa->id]);
        Livewire::test(\App\Livewire\Nfse\EmissorVirtualConfiguracao::class)
            ->set('mensagemSimulada', 'oi')->call('simular')->assertHasNoErrors()
            ->assertSee('Diagnóstico da mensagem')->assertSee('Intenção reconhecida: Cumprimento')
            ->call('novaSimulacao')->assertSet('simulacao', []);
    }

    public function test_diagnostico_da_mensagem_real_nao_persiste_dados_do_tomador(): void
    {
        $this->enviar('CPF 529.982.247-25, 350')->assertOk();
        $evento = \App\Models\EmissorVirtual\Evento::query()->where('tipo', 'intencao_reconhecida')->sole();
        $this->assertSame($this->empresa->id, $evento->empresa_id);
        $this->assertSame($this->operadora->id, $evento->empresa_operadora_id);
        $this->assertSame('aguardando_confirmacao', $evento->dados['estado']);
        $this->assertArrayNotHasKey('texto', $evento->dados);
        $this->assertStringNotContainsString('52998224725', json_encode($evento->dados));
        $this->assertStringNotContainsString('529.982.247-25', json_encode($evento->dados));
        $evento->forceFill(['created_at' => now()->subDays(91)])->save();
        $this->assertSame(1, app(LimpezaEmissorVirtual::class)->executar()['diagnosticos']);
        $this->assertNull($evento->fresh());
        $this->assertGreaterThan(0, \App\Models\EmissorVirtual\Evento::query()->where('tipo', 'resumo_apresentado')->count());
    }

    public function test_confirmacao_sem_emissao_real_cria_um_unico_rascunho_na_central(): void
    {
        $this->enviar('CPF 529.982.247-25, 350 referente consulta de retorno');
        $this->enviar('sim');
        $s = $this->solicitacao();
        $this->assertSame('rascunho_criado', $s->estado);
        $nota = Nota::query()->findOrFail($s->nota_id);
        $this->assertSame('rascunho', $nota->status);
        $this->assertSame($s->intencao, $nota->intencao);
        $this->assertSame($this->admin->id, (int) $nota->usuario_id);
        $this->assertSame('350.00', (string) $nota->valor);
        $this->assertSame('Consulta médica - consulta de retorno', $nota->descricao);
        $s->forceFill(['estado' => 'confirmada'])->save();
        app(EmissaoEmissorVirtual::class)->executar($s->id);
        $this->assertSame(1, Nota::query()->where('intencao', $s->intencao)->count(), 'A mesma intenção nunca gera duas notas.');
        $this->assertSame($this->admin->id, auth()->id(), 'O usuário da sessão é restaurado após a emissão.');
    }

    public function test_tomador_novo_e_cadastrado_somente_apos_confirmacao(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->mock(ConsultaCepNfse::class, fn ($m) => $m->shouldReceive('consultar')->andReturn(['logradouro' => 'Rua do Acampamento', 'bairro' => 'Centro', 'ibge' => '4316907', 'uf' => 'RS']));
        $this->enviar('CNPJ 11.222.333/0001-81, 100');
        $this->enviar('Empresa Cliente Ltda');
        $this->enviar('97010000');
        $this->enviar('45');
        $this->enviar('sim');
        $tomador = Tomador::query()->where('empresa_id', $this->empresa->id)->where('documento', '11222333000181')->firstOrFail();
        $this->assertSame('45', $tomador->numero);
        $this->assertSame('4316907', $tomador->codigo_municipio_ibge);
        $this->assertSame($tomador->id, (int) Nota::query()->findOrFail($this->solicitacao()->nota_id)->tomador_id);
    }

    public function test_revogacao_entre_confirmacao_e_emissao_vira_pendencia(): void
    {
        Queue::fake([EmitirSolicitacaoEmissorVirtualJob::class]);
        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('sim');
        $s = $this->solicitacao();
        $this->assertSame('confirmada', $s->estado);
        Queue::assertPushed(EmitirSolicitacaoEmissorVirtualJob::class, fn ($job) => $job->solicitacaoId === $s->id);
        Remetente::query()->where('empresa_id', $this->empresa->id)->update(['ativo' => false, 'revogado_em' => now()]);
        app(EmissaoEmissorVirtual::class)->executar($s->id);
        $s->refresh();
        $this->assertSame('pendente', $s->estado);
        $this->assertNull($s->nota_id);
        $this->assertStringContainsString('escritório vai verificar', $this->ultimaResposta());
    }

    public function test_emissao_real_conclui_ou_marca_incerta_sem_repetir(): void
    {
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'emissao_real', null, null);
        $this->mock(DanfseNotaNfse::class, fn ($m) => $m->shouldReceive('gerar')->andReturn('%PDF-1.4 teste'));
        Queue::fake([EmitirSolicitacaoEmissorVirtualJob::class]);
        $portal = \Mockery::mock(NotaPortalNfse::class);
        $this->app->instance(NotaPortalNfse::class, $portal);
        $portal->shouldReceive('executar')->andReturnUsing(function ($empresaId, $notaId, $acao) {
            $nota = Nota::query()->findOrFail($notaId);
            $nota->portal = $acao === 'salvar' ? ['estado' => 'salva'] : ['estado' => 'emitida', 'chave' => str_repeat('A', 50)];
            $nota->status = $acao === 'emitir' ? 'emitida' : 'rascunho';
            $nota->save();

            return $nota;
        });
        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('sim');
        $s = $this->solicitacao();
        app(EmissaoEmissorVirtual::class)->executar($s->id);
        $this->assertSame('emitida', $s->refresh()->estado);
        $textos = array_column($this->whatsapp->enviadas, 1);
        $this->assertStringContainsString('Nota emitida', $textos[count($textos) - 2]);
        $this->assertStringStartsWith('PDF:', end($textos));

        $this->enviar('cancelar');
        $this->enviar('CPF 529.982.247-25, 120');
        $this->enviar('sim');
        $outra = $this->solicitacao();
        $portal2 = \Mockery::mock(NotaPortalNfse::class);
        $this->app->instance(NotaPortalNfse::class, $portal2);
        $portal2->shouldReceive('executar')->andReturnUsing(function ($empresaId, $notaId) {
            Nota::query()->whereKey($notaId)->update(['portal' => json_encode(['estado' => 'emitindo', 'tentativa_emissao' => true])]);
            throw new \RuntimeException('tempo esgotado');
        });
        app(EmissaoEmissorVirtual::class)->executar($outra->id);
        $this->assertSame('incerta', $outra->refresh()->estado);
        $this->assertStringContainsString('conferir no portal', $this->ultimaResposta());
        app(EmissaoEmissorVirtual::class)->executar($outra->id);
        $this->assertSame('incerta', $outra->refresh()->estado);
    }


    private function comEmissaoReal(): void
    {
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'emissao_real', null, null);
        $portal = \Mockery::mock(NotaPortalNfse::class);
        $portal->shouldReceive('executar')->andReturnUsing(function ($empresaId, $notaId, $acao) {
            $nota = Nota::query()->findOrFail($notaId);
            $nota->portal = $acao === 'salvar' ? ['estado' => 'salva'] : ['estado' => 'emitida', 'chave' => str_repeat('B', 50)];
            $nota->status = $acao === 'emitir' ? 'emitida' : 'rascunho';
            $nota->save();

            return $nota;
        });
        $this->app->instance(NotaPortalNfse::class, $portal);
        $danfse = \Mockery::mock(DanfseNotaNfse::class);
        $danfse->shouldReceive('gerar')->andReturn('%PDF-1.4 teste');
        $this->app->instance(DanfseNotaNfse::class, $danfse);
    }

    public function test_nota_emitida_e_entregue_por_whatsapp_e_email(): void
    {
        Mail::fake();
        $this->comEmissaoReal();
        Configuracao::query()->update(['enviar_pdf_whatsapp' => true, 'enviar_email_tomador' => true]);
        \App\Models\Nfse\Tomador::query()->whereKey($this->maria->id)->update(['email' => 'maria@example.com']);
        $this->enviar('CPF 529.982.247-25, 350');
        $this->assertStringContainsString('Enviar para: maria@example.com', $this->ultimaResposta());
        $this->enviar('sim');
        $s = $this->solicitacao();
        $this->assertSame('emitida', $s->estado);
        $this->assertSame('enviado', $s->entrega['whatsapp']);
        $this->assertSame('enviado', $s->entrega['email']);
        $this->assertStringStartsWith('PDF:NFS-e', $this->ultimaResposta());
        Mail::assertSent(NotaEmitidaEmissorVirtual::class, fn ($m) => $m->hasTo('maria@example.com'));
        $this->assertSame(1, Mensagem::query()->where('tipo', 'pdf')->where('status', 'enviada')->count());

        $this->enviar('reenvia a última nota');
        $this->assertStringStartsWith('PDF:NFS-e', $this->ultimaResposta());
        $this->assertSame(1, Nota::query()->count(), 'Reenviar nunca emite outra nota.');
        $this->assertSame(1, $s->refresh()->entrega['reenvios']);
        Mail::assertSentCount(1);

        // Número revogado: o PDF não volta a ser enviado, nem pelo painel.
        $remetente = Remetente::query()->where('empresa_id', $this->empresa->id)->firstOrFail();
        app(ConfiguracaoEmissorVirtual::class)->revogarRemetente($this->empresa->id, $remetente->id);
        $pdfs = Mensagem::query()->where('tipo', 'pdf')->count();
        app(\App\Services\EmissorVirtual\EntregaEmissorVirtual::class)->entregar($s->id, true);
        $this->assertSame('bloqueado', $s->refresh()->entrega['whatsapp']);
        $this->assertSame($pdfs, Mensagem::query()->where('tipo', 'pdf')->count());
        Livewire::test(PainelEmissorVirtual::class)->set('filtroEstado', '')->call('abrirDetalhe', $s->id)->call('reenviar')
            ->assertSee('não está mais autorizado');
    }

    public function test_sim_so_vale_depois_do_resumo_entregue_e_na_ordem_de_chegada(): void
    {
        // Resumo que não chegou ao celular não pode ser confirmado.
        $this->whatsapp->falharTexto = true;
        $this->enviar('CPF 529.982.247-25, 350');
        $this->whatsapp->falharTexto = false;
        $this->enviar('sim');
        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertStringContainsString('não vale mais', $this->whatsapp->enviadas[count($this->whatsapp->enviadas) - 2][1]);
        $this->enviar('ok');
        $this->assertSame('aguardando_confirmacao', $s->refresh()->estado, 'Concordância casual não confirma.');
        $this->assertStringContainsString('responda *SIM*', $this->ultimaResposta());
        $this->enviar('sim');
        $this->assertSame('rascunho_criado', $s->refresh()->estado);

        // Correção e SIM chegam juntos e o SIM é processado primeiro: a correção vem antes e o SIM não confirma o resumo novo.
        Queue::fake([\App\Jobs\EmissorVirtual\ProcessarMensagemEmissorVirtualJob::class]);
        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('sim');
        $mensagens = Mensagem::query()->where('direcao', 'entrada')->where('status', 'recebida')->orderBy('id')->get();
        $this->assertCount(2, $mensagens);
        app(ConversaEmissorVirtual::class)->processar($mensagens[1]->id);
        $nova = $this->solicitacao();
        $this->assertNotSame($s->id, $nova->id);
        $this->assertSame('aguardando_confirmacao', $nova->estado, 'O SIM anterior ao resumo não confirma.');
        $this->assertSame(0, Mensagem::query()->where('direcao', 'entrada')->where('status', 'recebida')->count());
        app(ConversaEmissorVirtual::class)->processar($mensagens[0]->id);
        $this->assertSame('aguardando_confirmacao', $nova->refresh()->estado);
    }

    public function test_numero_estrangeiro_nao_se_passa_por_numero_brasileiro(): void
    {
        app(ConfiguracaoEmissorVirtual::class)->adicionarRemetente($this->empresa->id, '(51) 98765-4321', 'Porto Alegre', $this->admin->id);
        $this->assertSame('5551987654321', \App\Services\EmissorVirtual\NumeroWhatsapp::normalizar('(51) 98765-4321'));
        // +51 987 654 321 (Peru): o JID chega com 11 dígitos e não recebe o 55.
        $this->enviar('CPF 529.982.247-25, 350', '51987654321');
        $this->assertSame(0, Mensagem::query()->where('direcao', 'entrada')->count());
        $this->assertNull(\App\Services\EmissorVirtual\NumeroWhatsapp::deJid('51987654321'));
        $this->assertSame('5551987654321', \App\Services\EmissorVirtual\NumeroWhatsapp::deJid('5551987654321'));
    }

    public function test_tomador_alterado_entre_confirmacao_e_emissao_vira_pendencia(): void
    {
        Queue::fake([EmitirSolicitacaoEmissorVirtualJob::class]);
        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('sim');
        $s = $this->solicitacao();
        $this->assertSame('confirmada', $s->estado);
        Tomador::query()->whereKey($this->maria->id)->update(['documento' => '11144477735']);
        app(EmissaoEmissorVirtual::class)->executar($s->id);
        $this->assertSame('pendente', $s->refresh()->estado);
        $this->assertSame(0, Nota::query()->count());
    }

    public function test_painel_lista_detalha_reenvia_e_marca_tratada(): void
    {
        Configuracao::query()->update(['teto_valor' => '100.00']);
        $this->enviar('CPF 529.982.247-25, 350');
        $s = $this->solicitacao();
        $this->assertSame('pendente', $s->estado);
        Livewire::test(PainelEmissorVirtual::class)
            ->assertSee('Maria Oliveira')->assertSee('Pendente no escritório')
            ->call('abrirDetalhe', $s->id)->assertSee('Acima do teto')->assertSee('•••.982.247-••')
            ->call('marcarTratada')->assertSee('Solicitação marcada como tratada.')
            ->call('fecharDetalhe')->assertDontSee('Maria Oliveira')
            ->set('filtroEstado', '')->assertSee('Maria Oliveira')
            ->call('abrirDetalhe', $s->id)->call('reenviar')->assertSee('Só é possível reenviar notas emitidas.');
        $this->assertNotEmpty($s->refresh()->dados['tratada']);

        $restrito = User::factory()->create(['empresa_operadora_id' => $s->empresa_operadora_id, 'role' => 'operador', 'ativo' => true,
            'modo_acesso_empresas' => 'somente']);
        $this->actingAs($restrito);
        Livewire::test(PainelEmissorVirtual::class)->set('filtroEstado', '')->assertDontSee('Maria Oliveira');
    }

    public function test_indicadores_usam_a_coorte_do_periodo_e_respeitam_o_acesso(): void
    {
        $this->enviar('CPF 529.982.247-25, 350');
        $this->travel(2)->minutes();
        $this->enviar('sim');
        $this->enviar('Emite uma nota para a Maria Oliveira');
        $this->enviar('cancelar');
        $outra = $this->empresaEmissora('Agência Exemplo');
        ConsumoIa::query()->create(['empresa_operadora_id' => $this->operadora->id, 'empresa_id' => $this->empresa->id, 'modalidade' => 'texto',
            'provedor' => 'claude', 'status' => 'sucesso', 'unidades_entrada' => 100, 'unidades_saida' => 20]);
        ConsumoIa::query()->create(['empresa_operadora_id' => $this->operadora->id, 'empresa_id' => $outra->id, 'modalidade' => 'audio',
            'provedor' => 'groq', 'status' => 'falha']);

        $eventos = app(\App\Services\EmissorVirtual\EventosEmissorVirtual::class);
        $eventos->registrar($this->operadora->id, $this->empresa->id, 'intencao_reconhecida', ['modo_ia' => 'sombra', 'comparacao_ia' => 'divergem']);
        $eventos->registrar($this->operadora->id, $outra->id, 'intencao_reconhecida', ['modo_ia' => 'sombra', 'comparacao_ia' => 'concordam']);
        $eventos->registrar($this->operadora->id, $outra->id, 'intencao_reconhecida', ['modo_ia' => 'ligada', 'comparacao_ia' => 'divergem']);
        $terceiraOperadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        $eventos->registrar($terceiraOperadora->id, null, 'intencao_reconhecida', ['modo_ia' => 'sombra', 'comparacao_ia' => 'divergem']);

        $i = app(\App\Services\EmissorVirtual\IndicadoresEmissorVirtual::class)->calcular(
            Solicitacao::query()->where('simulacao', false)->whereNotNull('empresa_id'), now()->subDays(30));
        $this->assertSame(2, $i['recebidas']);
        $this->assertSame(1, $i['concluidas']);
        $this->assertSame(1, $i['rascunhos']);
        $this->assertSame(1, $i['canceladas']);
        $this->assertEqualsWithDelta(0.5, $i['conversao'], 0.0001);
        $this->assertSame(1, $i['com_resumo']);
        $this->assertEqualsWithDelta(1.0, $i['sem_perguntas'], 0.0001);
        $this->assertSame(1, $i['tempos']['confirmacao_ate_nota']['n']);
        $this->assertSame(0, $i['tempos']['nota_ate_entrega']['n'], 'Rascunho não tem entrega: sem par válido.');
        $this->assertSame(2, $i['ia']['chamadas']);
        $this->assertEquals(['comparadas' => 2, 'concordam' => 1, 'divergem' => 1, 'concordancia' => 0.5], $i['sombra']);
        $this->assertEquals(['claude' => 1, 'groq' => 1], $i['ia']['por_provedor']);

        Livewire::test(PainelEmissorVirtual::class)->assertDontSee('data-ev-indicadores', false)
            ->call('alternarIndicadores')->assertSee('Pedidos recebidos')->assertSee('50,0%')
            ->set('filtroSolicitante', '0000')->assertSeeHtml('data-indicador="recebidas">0<');

        $restrito = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'operador', 'ativo' => true,
            'modo_acesso_empresas' => 'somente']);
        \Illuminate\Support\Facades\DB::table('usuario_empresa_acessos')->insert(['user_id' => $restrito->id, 'empresa_id' => $outra->id]);
        $this->actingAs($restrito);
        Livewire::test(PainelEmissorVirtual::class)->set('mostrarIndicadores', true)
            ->assertSeeHtml('data-indicador="recebidas">0<')->assertSee('1 leituras · 0 com sucesso · 1 sem sucesso')
            ->assertSee('1 comparação · 0 divergências · 100,0% de concordância');
    }

    public function test_limpeza_aplica_retencao_e_expira_conversas_abandonadas(): void
    {
        $this->enviar('Emite uma nota para a Maria');
        $s = $this->solicitacao();
        app(ConversaEmissorVirtual::class)->simular($s->empresa()->first(), auth()->id(), 'CPF 529.982.247-25, 350');
        $this->travel(3)->hours();
        $r = app(LimpezaEmissorVirtual::class)->executar();
        $this->assertSame('expirada', $s->refresh()->estado);
        $this->assertSame(1, $r['expiradas'] >= 1 ? 1 : 0);
        $this->travel(2)->days();
        $this->assertSame(1, app(LimpezaEmissorVirtual::class)->executar()['simulacoes']);
        $this->travel(91)->days();
        app(LimpezaEmissorVirtual::class)->executar();
        $this->assertSame(0, Mensagem::query()->whereNotNull('texto')->count());
        $this->assertNull($s->refresh()->dados);
    }

    /** Empresa que emite pela API nacional: o acesso salvo tem canal "api", como na tela Acesso para emissão. */
    private function comCanalApi(): void
    {
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'emissao_real', null, null);
        $acesso = new \App\Models\Nfse\AcessoEmissao(['modo' => 'certificado_representante', 'canal' => 'api',
            'documento_prestador' => preg_replace('/\D/', '', (string) $this->empresa->cnpj) ?: '12345678000195', 'usuario_id' => $this->admin->id]);
        $acesso->empresa_id = $this->empresa->id;
        $acesso->empresa_operadora_id = $this->operadora->id;
        $acesso->save();
    }

    public function test_referencia_explicita_prevalece_e_correcao_invalida_resumo_sem_mudar_valor(): void
    {
        $this->travelTo(now()->setDate(2027, 1, 29));
        $this->servico->update(['descricao' => 'Mensalidade de {mes}/{ano}']);
        $this->enviar('Nota de dezembro para CPF 529.982.247-25, R$ 500');
        $antes = $this->solicitacao();
        $this->assertSame('Mensalidade de 12/2026', $antes->resumo['descricao']);
        $this->assertSame('2027-01-29', $antes->resumo['competencia']);

        $this->enviar('Corrige para janeiro de 2027');
        $atual = $this->solicitacao();
        $this->assertSame('Mensalidade de 01/2027', $atual->resumo['descricao']);
        $this->assertSame('500.00', $atual->resumo['valor']);
        $this->assertGreaterThan($antes->versao, $atual->versao);
        $this->assertNotSame($antes->resumo_hash, $atual->resumo_hash);

        $this->enviar('É de dezembro/2025');
        $this->assertSame('referencia', $this->solicitacao()->dados['aguardando']);
        $this->assertNull($this->solicitacao()->resumo_hash);
        $this->enviar('3');
        $this->assertSame('referencia', $this->solicitacao()->dados['aguardando']);
        $this->enviar('12/2026');
        $this->assertSame('Mensalidade de 12/2026', $this->solicitacao()->resumo['descricao']);
        $this->assertSame('500.00', $this->solicitacao()->resumo['valor']);
    }

    public function test_mes_ambiguo_exige_escolha_e_ano_nao_vira_preco(): void
    {
        $this->travelTo(now()->setDate(2027, 4, 28));
        $this->servico->update(['descricao' => 'Comissão de {mes}/{ano}']);
        $this->enviar('Nota de março de 2027 para CPF 529.982.247-25');
        $this->assertSame('valor', $this->solicitacao()->dados['aguardando']);
        $this->enviar('R$ 400');
        $this->assertSame('Comissão de 03/2027', $this->solicitacao()->resumo['descricao']);
        $this->enviar('É de março ou abril');
        $this->assertSame('referencia', $this->solicitacao()->dados['aguardando']);
        $this->enviar('2');
        $this->assertSame('Comissão de 04/2027', $this->solicitacao()->resumo['descricao']);
    }

    public function test_descricao_antiga_so_com_pontuacao_bloqueia_resumo(): void
    {
        $this->servico->update(['descricao' => '.']);
        $this->enviar('CPF 529.982.247-25, R$ 400');
        $this->assertSame('pendente', $this->solicitacao()->estado);
        $this->assertSame('descricao_invalida', $this->solicitacao()->erro);
        $this->assertNull($this->solicitacao()->resumo_hash);
    }

    public function test_mes_de_referencia_da_descricao_segue_o_dia_do_pedido_sem_mudar_a_competencia(): void
    {
        $r = \App\Services\EmissorVirtual\ReferenciaDescricao::class;
        $this->assertSame('2026-12', $r::sugerida(\Carbon\Carbon::parse('2026-12-31')));
        $this->assertSame('2026-12', $r::sugerida(\Carbon\Carbon::parse('2026-12-20')));
        $this->assertNull($r::sugerida(\Carbon\Carbon::parse('2026-12-19')));
        $this->assertNull($r::sugerida(\Carbon\Carbon::parse('2026-12-16')));
        $this->assertSame('2026-11', $r::sugerida(\Carbon\Carbon::parse('2026-12-15')));
        $this->assertSame('2026-12', $r::sugerida(\Carbon\Carbon::parse('2027-01-01')));

        $this->servico->forceFill(['descricao' => 'HONORÁRIOS CONTÁBEIS REFERENTE AO MÊS DE {mes}/{ano}'])->save();
        $base = 'HONORÁRIOS CONTÁBEIS REFERENTE AO MÊS DE ';
        try {
            \Carbon\Carbon::setTestNow('2026-12-20 10:00');
            $this->enviar('CPF 529.982.247-25, 350');
            $this->assertSame($base.'12/2026', $this->solicitacao()->resumo['descricao']);
            $this->assertSame('2026-12-20', $this->solicitacao()->resumo['competencia']);
            $this->enviar('cancelar');

            \Carbon\Carbon::setTestNow('2027-01-10 10:00');
            $this->enviar('CPF 529.982.247-25, 350');
            $this->assertSame($base.'12/2026', $this->solicitacao()->resumo['descricao']);
            $this->assertSame('2027-01-10', $this->solicitacao()->resumo['competencia'], 'A competência continua sendo a data do pedido.');
            $this->enviar('cancelar');

            \Carbon\Carbon::setTestNow('2027-01-17 10:00');
            $this->enviar('CPF 529.982.247-25, 350');
            $this->assertSame('coletando', $this->solicitacao()->estado);
            $this->assertStringContainsString("A nota é referente a qual mês?\n1 - dezembro/2026\n2 - janeiro/2027", $this->ultimaResposta());
            $this->enviar('2');
            $s = $this->solicitacao();
            $this->assertSame('aguardando_confirmacao', $s->estado);
            $this->assertSame($base.'01/2027', $s->resumo['descricao']);
            $this->assertEquals(350, (float) $s->resumo['valor'], 'A opção "2" não vira valor da nota.');
            $this->enviar('cancelar');

            $this->enviar('CPF 529.982.247-25, 350');
            $this->enviar('é de dezembro');
            $this->assertSame($base.'12/2026', $this->solicitacao()->resumo['descricao']);
            $this->enviar('cancelar');

            // Sem {mes}/{ano} na descrição não há o que perguntar, mesmo entre os dias 16 e 19.
            $this->servico->forceFill(['descricao' => 'Consulta médica'])->save();
            $this->enviar('CPF 529.982.247-25, 350');
            $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
            $this->assertSame('Consulta médica', $this->solicitacao()->resumo['descricao']);
        } finally {
            \Carbon\Carbon::setTestNow();
        }
    }

    public function test_empresa_com_api_nacional_emite_pelo_lote_e_avisa_ao_concluir(): void
    {
        $this->comCanalApi();
        Queue::fake([EmitirSolicitacaoEmissorVirtualJob::class, \App\Jobs\EmissorVirtual\AcompanharEmissaoApiEmissorVirtualJob::class,
            \App\Jobs\EmissorVirtual\EntregarNotaEmissorVirtualJob::class]);
        $portal = \Mockery::mock(NotaPortalNfse::class);
        $portal->shouldNotReceive('executar');
        $this->app->instance(NotaPortalNfse::class, $portal);
        $iniciados = [];
        $this->mock(\App\Services\Nfse\EmissaoLoteNfse::class, function ($m) use (&$iniciados) {
            $m->shouldReceive('iniciar')->andReturnUsing(function ($empresaId, $loteId) use (&$iniciados) {
                $this->assertSame($empresaId, (int) session('empresa_selecionada_id'));
                $this->assertSame($this->admin->id, auth()->id());
                $iniciados[] = $loteId;
                $lote = \App\Models\Nfse\Lote::query()->findOrFail($loteId);
                $notaId = (int) \App\Models\Nfse\Nota::query()->where('lote_id', $loteId)->value('id');
                $lote->update(['status' => 'emitindo', 'emissao' => ['token' => 't', 'itens' => [$notaId => ['status' => 'pendente', 'versao' => 1]]]]);
            });
        });

        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('sim');
        $s = $this->solicitacao();
        app(EmissaoEmissorVirtual::class)->executar($s->id);
        $s->refresh();
        $this->assertSame('emitindo', $s->estado);
        $this->assertCount(1, $iniciados);
        $this->assertSame($iniciados[0], $s->dados['lote_id']);
        Queue::assertPushed(\App\Jobs\EmissorVirtual\AcompanharEmissaoApiEmissorVirtualJob::class, fn ($job) => $job->solicitacaoId === $s->id);
        $emissao = app(EmissaoEmissorVirtual::class);
        $this->assertFalse($emissao->acompanharApi($s->id), 'Lote ainda transmitindo: segue acompanhando.');

        Nota::query()->whereKey($s->nota_id)->update(['status' => 'emitida']);
        $this->assertTrue($emissao->acompanharApi($s->id));
        $this->assertSame('emitida', $s->refresh()->estado);
        $this->assertStringContainsString('Nota emitida', $this->ultimaResposta());
        Queue::assertPushed(\App\Jobs\EmissorVirtual\EntregarNotaEmissorVirtualJob::class, fn ($job) => $job->solicitacaoId === $s->id);
        app(EmissaoEmissorVirtual::class)->executar($s->id);
        $this->assertCount(1, $iniciados, 'Uma solicitação nunca gera segunda transmissão.');
    }

    public function test_api_nacional_com_erro_ou_incerteza_nao_repete_e_nota_igual_e_decisao_do_solicitante(): void
    {
        $this->comCanalApi();
        Queue::fake([EmitirSolicitacaoEmissorVirtualJob::class, \App\Jobs\EmissorVirtual\AcompanharEmissaoApiEmissorVirtualJob::class]);
        $resultado = ['status' => 'erro', 'mensagem' => 'E0310 - Rejeição da SEFIN.'];
        $this->mock(\App\Services\Nfse\EmissaoLoteNfse::class, function ($m) use (&$resultado) {
            $m->shouldReceive('iniciar')->andReturnUsing(function ($empresaId, $loteId) use (&$resultado) {
                $notaId = (int) \App\Models\Nfse\Nota::query()->where('lote_id', $loteId)->value('id');
                \App\Models\Nfse\Lote::query()->whereKey($loteId)->update(['status' => 'com_pendencias', 'emissao' => json_encode(['itens' => [$notaId => $resultado]])]);
            });
        });
        $emissao = app(EmissaoEmissorVirtual::class);

        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('sim');
        $s = $this->solicitacao();
        $emissao->executar($s->id);
        $this->assertTrue($emissao->acompanharApi($s->id));
        $s->refresh();
        $this->assertSame('rejeitada', $s->estado);
        $this->assertSame('E0310 - Rejeição da SEFIN.', $s->erro);

        $resultado = ['status' => 'incerta', 'mensagem' => 'Resultado não confirmado pela SEFIN.'];
        $this->enviar('CPF 529.982.247-25, 120');
        $this->enviar('sim');
        $outra = $this->solicitacao();
        $emissao->executar($outra->id);
        Nota::query()->whereKey($outra->refresh()->nota_id)->update(['portal' => json_encode(['estado' => 'incerta', 'canal' => 'api', 'tentativa_emissao' => true])]);
        $emissao->acompanharApi($outra->id);
        $this->assertSame('incerta', $outra->refresh()->estado);

        // Mesma nota (tomador, serviço, valor e descrição) já existente na competência: avisa e quem pediu decide.
        $this->enviar('CPF 529.982.247-25, 120');
        $this->assertStringContainsString('ela pode já ter sido emitida', $this->ultimaResposta());
        $this->assertStringContainsString('*SIM* para emitir mesmo assim', $this->ultimaResposta());
        $this->enviar('sim');
        $terceira = $this->solicitacao();
        $emissao->executar($terceira->id);
        $lote = \App\Models\Nfse\Lote::query()->findOrFail($terceira->refresh()->dados['lote_id']);
        $this->assertStringContainsString('confirmada pelo solicitante', $lote->justificativa_alertas);
        $this->assertStringContainsString('#'.$outra->nota_id, $lote->justificativa_alertas);
    }

    public function test_nota_igual_que_surge_depois_do_resumo_volta_para_o_solicitante_decidir(): void
    {
        $this->comCanalApi();
        Queue::fake([EmitirSolicitacaoEmissorVirtualJob::class]);
        $this->mock(\App\Services\Nfse\EmissaoLoteNfse::class, fn ($m) => $m->shouldNotReceive('iniciar'));
        $this->enviar('CPF 529.982.247-25, 120');
        $this->assertStringNotContainsString('*Atenção:*', $this->ultimaResposta());
        $resumo = $this->solicitacao()->resumo;
        $criar = function (string $numero, array $portal = []) use ($resumo) {
            $nota = new Nota(['tomador_id' => $resumo['tomador_id'], 'servico_id' => $resumo['servico_id'], 'usuario_id' => $this->admin->id,
                'intencao' => (string) \Illuminate\Support\Str::uuid(), 'competencia' => $resumo['competencia'], 'descricao' => $resumo['descricao'],
                'valor' => $resumo['valor'], 'status' => 'emitida', 'snapshot' => []]);
            $nota->forceFill(['empresa_id' => $this->empresa->id, 'empresa_operadora_id' => $this->operadora->id, 'portal' => ['numero_nfse' => $numero] + $portal])->save();
        };

        $criar('36', ['cancelamento' => ['estado' => 'cancelada']]);
        $criar('37');
        $this->enviar('sim');
        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado, 'O SIM não vale para uma nota igual que não estava no resumo.');
        $this->assertStringContainsString('já existe a nota nº 37', $this->ultimaResposta());
        $this->assertStringNotContainsString('e mais', $this->ultimaResposta(), 'Nota cancelada não conta.');

        $this->enviar('sim');
        $this->assertSame('confirmada', $this->solicitacao()->estado);
        $criar('38');
        app(EmissaoEmissorVirtual::class)->executar($s->id);
        $s->refresh();
        $this->assertSame('rejeitada', $s->estado);
        $this->assertSame('nota_igual_posterior', $s->erro);
        $this->assertStringContainsString('envie o pedido de novo', $this->ultimaResposta());
    }

    public function test_prontidao_confere_o_acesso_da_api_e_nao_o_emissor_web(): void
    {
        $this->comCanalApi();
        $acesso = collect(app(ConfiguracaoEmissorVirtual::class)->prontidao($this->empresa))->firstWhere('chave', 'acesso');
        $this->assertSame('Empresa e acesso para emissão', $acesso['rotulo']);
        $this->assertStringNotContainsString('Emissor Web', (string) $acesso['detalhe']);
    }

    private function notaEmitida(Empresa $empresa, Tomador $tomador, string $valor, string $numero, array $portal = [], ?string $quando = null): Nota
    {
        $chave = '4316907'.'1'.'2'.'12345678000195'.str_pad($numero, 13, '0', STR_PAD_LEFT).'2612'.'123456789'.'0';
        $nota = new Nota;
        $nota->forceFill([
            'empresa_operadora_id' => $this->operadora->id, 'empresa_id' => $empresa->id, 'tomador_id' => $tomador->id,
            'servico_id' => Servico::withoutGlobalScopes()->where('empresa_id', $empresa->id)->value('id'), 'usuario_id' => $this->admin->id,
            'intencao' => (string) \Illuminate\Support\Str::uuid(), 'competencia' => now()->toDateString(), 'descricao' => 'Consulta médica',
            'valor' => $valor, 'status' => 'emitida', 'snapshot' => ['tomador' => ['nome' => $tomador->nome]],
            'portal' => $portal + ['estado' => 'emitida', 'chave' => $chave],
        ])->save();
        if ($quando) {
            \Illuminate\Support\Facades\DB::table('nfse_notas')->where('id', $nota->id)->update(['updated_at' => $quando]);
        }

        return $nota;
    }

    public function test_lista_as_notas_de_hoje_e_envia_pdf_pelo_numero_ou_pelo_cliente(): void
    {
        $danfse = \Mockery::mock(DanfseNotaNfse::class);
        $danfse->shouldReceive('gerar')->andReturn('%PDF-1.4 teste');
        $this->app->instance(DanfseNotaNfse::class, $danfse);

        $this->enviar('notas de hoje');
        $this->assertSame('Nenhuma nota emitida hoje até agora.', $this->ultimaResposta());

        $joao = app(PreparacaoNfse::class)->salvarTomador($this->empresa->id, null, ['documento' => '11144477735', 'nome' => 'João Pereira', 'ativo' => true]);
        $this->notaEmitida($this->empresa, $this->maria, '350.00', '15');
        $this->notaEmitida($this->empresa, $joao, '120.00', '16', ['numero_nfse' => '16']);
        $this->notaEmitida($this->empresa, $this->maria, '90.00', '9', [], now()->subDay()->toDateTimeString());
        $outra = $this->empresaEmissora('Outra Empresa');
        [, $tomadorOutra] = $this->cadastros($outra);
        $this->notaEmitida($outra, $tomadorOutra, '999.00', '77');

        $this->enviar('quais as notas emitidas hoje?');
        $lista = $this->ultimaResposta();
        $this->assertStringContainsString('2 notas, total R$ 470,00', $lista);
        $this->assertStringContainsString('• nº 15 - Maria Oliveira - R$ 350,00', $lista);
        $this->assertStringContainsString('• nº 16 - João Pereira - R$ 120,00', $lista);
        $this->assertStringNotContainsString('90,00', $lista, 'Nota de ontem fica fora.');
        $this->assertStringNotContainsString('999', $lista, 'Notas de outra empresa nunca aparecem.');

        $this->enviar('pdf da nota 15');
        $this->assertSame('PDF:NFS-e 15.pdf', $this->ultimaResposta());
        $this->assertStringContainsString('Vou enviar o PDF da nota nº 15 (Maria Oliveira, R$ 350,00).', $this->whatsapp->enviadas[count($this->whatsapp->enviadas) - 2][1]);
        $this->assertSame(1, Mensagem::query()->where('tipo', 'pdf')->where('empresa_id', $this->empresa->id)->count());

        $this->enviar('pdf 77');
        $this->assertStringContainsString('Não encontrei nota emitida com o número 77', $this->ultimaResposta());

        $this->enviar('pdf da maria');
        $this->assertStringContainsString('Encontrei estas notas recentes:', $this->ultimaResposta());
        $this->assertStringContainsString('nº 9 -', $this->ultimaResposta());
        $this->enviar('segunda via do cliente joao');
        $this->assertSame('PDF:NFS-e 16.pdf', $this->ultimaResposta());
        $this->enviar('pdf CPF 111.444.777-35');
        $this->assertSame('PDF:NFS-e 16.pdf', $this->ultimaResposta());
        $this->enviar('pdf do Carlos');
        $this->assertStringContainsString('Não encontrei nota emitida para esse cliente', $this->ultimaResposta());
        $this->assertSame(0, Solicitacao::query()->count(), 'Consultas não abrem pedido de nota.');

        // Pedido em andamento continua de onde parou.
        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('notas de hoje');
        $this->assertStringContainsString('2 notas', $this->ultimaResposta());
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->assertSame(4, Nota::query()->count(), 'Consultas nunca emitem.');
    }

    public function test_pedidos_de_pdf_nao_se_confundem_com_pedido_de_nota(): void
    {
        $i = app(\App\Services\EmissorVirtual\InterpretadorMensagem::class);
        $this->assertSame('reenviar', $i->intencao('manda a nota de novo'));
        $this->assertSame('reenviar', $i->intencao('reenvia a última nota'));
        $this->assertSame('reenviar', $i->intencao('pdf'));
        $this->assertNull($i->intencao('manda nota 350 pra Maria'));
        $this->assertSame('pdf', $i->intencao('pdf da nota nº 123'));
        $this->assertSame(['numero' => '123', 'documento' => null, 'nome' => null, 'ultima' => false], $i->pedidoPdf('PDF da nota nº 123'));
        $this->assertSame(['numero' => '45', 'documento' => null, 'nome' => null, 'ultima' => false], $i->pedidoPdf('me manda a nota número 45'));
        $this->assertSame(['numero' => null, 'documento' => null, 'nome' => 'maria oliveira', 'ultima' => false], $i->pedidoPdf('PDF da Maria Oliveira'));
        $this->assertSame(['numero' => null, 'documento' => null, 'nome' => 'maria', 'ultima' => true], $i->pedidoPdf('Me manda a última nota da Maria'));
        $this->assertSame('consulta_notas', $i->intencao('Quais notas foram emitidas hoje?'));
        $this->assertSame('consulta_notas', $i->intencao('resumo do dia'));
    }

    private function liberarCancelamentoParaRecepcao(): Remetente
    {
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'emissao_real', null, $this->admin->id);
        $remetente = Remetente::daEmpresa($this->empresa)->firstOrFail();
        app(ConfiguracaoEmissorVirtual::class)->definirCancelamentoRemetente($this->empresa->id, $remetente->id, true);

        return $remetente->refresh();
    }

    public function test_funcionario_liberado_cancela_uma_vez_apos_confirmar_o_resumo(): void
    {
        $remetente = $this->liberarCancelamentoParaRecepcao();
        $nota = $this->notaEmitida($this->empresa, $this->maria, '350.00', '15', ['canal' => 'api']);
        $api = \Mockery::mock(CancelamentoApiNfse::class);
        $api->shouldReceive('cancelar')->once()->with($this->empresa->id, $nota->id, '1', 'Cancelamento solicitado pelo prestador: valor da consulta incorreto')
            ->andReturnUsing(function () use ($nota) {
                $this->assertSame($this->admin->id, auth()->id());
                $nota->portal = [...$nota->portal, 'cancelamento' => ['estado' => 'cancelada']];
                $nota->save();

                return $nota;
            });
        $this->app->instance(CancelamentoApiNfse::class, $api);

        $this->enviar('Cancelar nota 15')->assertOk();
        $this->enviar('valor da consulta incorreto')->assertOk();
        $pedido = PedidoCancelamento::daEmpresa($this->empresa)->firstOrFail();
        $comando = "CONFIRMAR CANCELAMENTO {$pedido->codigo_confirmacao} 1";
        $this->assertSame('aguardando_confirmacao', $pedido->estado);
        $this->assertStringContainsString($comando, $this->ultimaResposta());
        $this->assertStringContainsString('nota nº 15 (Maria Oliveira, R$ 350,00)', $this->ultimaResposta());

        $this->enviar('SIM')->assertOk();
        $this->enviar('CONFIRMAR CANCELAMENTO EXEMPLO9 1')->assertOk();
        $simulado = app(ConversaEmissorVirtual::class)->simular($this->empresa, $this->admin->id, $comando);
        $this->assertStringContainsString('Simulação', implode(' ', $simulado['respostas']));
        $this->assertSame('aguardando_confirmacao', $pedido->refresh()->estado);
        $this->assertNull(CancelamentoApiNfse::estado($nota->refresh()));

        $this->enviar($comando)->assertOk();
        $this->assertSame('cancelada', $pedido->refresh()->estado);
        $this->assertSame($remetente->id, (int) $pedido->remetente_id);
        $this->assertStringContainsString('foi cancelada na SEFIN', $this->ultimaResposta());
        $this->enviar($comando)->assertOk();
        $this->assertStringContainsString('inválida ou vencida', $this->ultimaResposta());
    }

    public function test_confirmacao_de_cancelamento_fica_vinculada_ao_numero_e_perde_validade_ao_revogar(): void
    {
        $remetente = $this->liberarCancelamentoParaRecepcao();
        $configuracao = app(ConfiguracaoEmissorVirtual::class);
        $configuracao->adicionarRemetente($this->empresa->id, '5555988877666', 'Outra pessoa', $this->admin->id);
        $this->notaEmitida($this->empresa, $this->maria, '350.00', '15', ['canal' => 'api']);

        $api = \Mockery::mock(CancelamentoApiNfse::class);
        $api->shouldNotReceive('cancelar');
        $this->app->instance(CancelamentoApiNfse::class, $api);
        $this->enviar('Cancelar nota 15 porque o valor está errado')->assertOk();
        $pedido = PedidoCancelamento::daEmpresa($this->empresa)->firstOrFail();
        $comando = "CONFIRMAR CANCELAMENTO {$pedido->codigo_confirmacao} 1";
        $this->enviar($comando, '5555988877666')->assertOk();
        $this->assertSame('aguardando_confirmacao', $pedido->refresh()->estado);
        $configuracao->definirCancelamentoRemetente($this->empresa->id, $remetente->id, false);
        $this->enviar($comando)->assertOk();
        $this->assertSame('aguardando_escritorio', $pedido->refresh()->estado);
        $this->assertStringContainsString('inválida ou vencida', $this->ultimaResposta());
    }

    public function test_cancelamento_com_codigo_vencido_ou_nota_do_portal_nao_transmite(): void
    {
        $this->liberarCancelamentoParaRecepcao();
        $notaApi = $this->notaEmitida($this->empresa, $this->maria, '350.00', '15', ['canal' => 'api']);
        $notaPortal = $this->notaEmitida($this->empresa, $this->maria, '250.00', '16', ['canal' => 'portal']);
        $api = \Mockery::mock(CancelamentoApiNfse::class);
        $api->shouldNotReceive('cancelar');
        $this->app->instance(CancelamentoApiNfse::class, $api);

        $this->enviar('Cancelar nota 15 porque o valor está errado')->assertOk();
        $pedido = PedidoCancelamento::daEmpresa($this->empresa)->where('nota_id', $notaApi->id)->firstOrFail();
        $pedido->update(['expira_em' => now()->subMinute()]);
        $this->enviar("CONFIRMAR CANCELAMENTO {$pedido->codigo_confirmacao} 1")->assertOk();
        $this->assertStringContainsString('inválida ou vencida', $this->ultimaResposta());

        $this->enviar('Cancelar nota 16 porque o valor está errado')->assertOk();
        $this->assertSame('aguardando_escritorio', PedidoCancelamento::daEmpresa($this->empresa)->where('nota_id', $notaPortal->id)->value('estado'));
    }

    public function test_resultado_incerto_fica_no_painel_para_consulta_sem_novo_envio(): void
    {
        $this->liberarCancelamentoParaRecepcao();
        $nota = $this->notaEmitida($this->empresa, $this->maria, '350.00', '15', ['canal' => 'api']);
        $api = \Mockery::mock(CancelamentoApiNfse::class);
        $api->shouldReceive('cancelar')->once()->andReturnUsing(function () use ($nota) {
            $nota->portal = [...$nota->portal, 'cancelamento' => ['estado' => 'incerto']];
            $nota->save();

            return $nota;
        });
        $api->shouldReceive('consultar')->once()->with($this->empresa->id, $nota->id)->andReturnUsing(function () use ($nota) {
            $nota->portal = [...$nota->portal, 'cancelamento' => ['estado' => 'cancelada']];
            $nota->save();

            return $nota;
        });
        $this->app->instance(CancelamentoApiNfse::class, $api);

        $this->enviar('Cancelar nota 15 porque o valor está errado')->assertOk();
        $pedido = PedidoCancelamento::daEmpresa($this->empresa)->firstOrFail();
        $this->enviar("CONFIRMAR CANCELAMENTO {$pedido->codigo_confirmacao} 1")->assertOk();
        $this->assertSame('em_confirmacao', $pedido->refresh()->estado);
        $this->assertStringContainsString('SEFIN ainda não confirmou', $this->ultimaResposta());
        $this->enviar('Cancelar nota 15 porque o valor está errado')->assertOk();
        Livewire::test(PainelEmissorVirtual::class)->call('abrirCancelamento', $pedido->id)
            ->call('consultarCancelamento')->assertHasNoErrors();
        $this->assertSame('cancelada', $pedido->refresh()->estado);
    }

    public function test_cancelar_ultima_nota_sugere_a_mais_recente_das_empresas_autorizadas(): void
    {
        $danfse = \Mockery::mock(DanfseNotaNfse::class);
        $danfse->shouldReceive('gerar')->once()->andReturn('%PDF-1.4 teste');
        $this->app->instance(DanfseNotaNfse::class, $danfse);
        $this->notaEmitida($this->empresa, $this->maria, '350.00', '15', [], now()->subHour()->toDateTimeString());
        $this->notaEmitida($this->empresa, $this->maria, '120.00', '16');
        $empresaSemVinculo = $this->empresaEmissora('Outra empresa');
        [, $tomador] = $this->cadastros($empresaSemVinculo);
        $this->notaEmitida($empresaSemVinculo, $tomador, '900.00', '17');

        $this->enviar('PDF da nota 15')->assertOk();
        $this->enviar('Cancela a última nota')->assertOk();
        $this->assertStringContainsString('envie *cancelar nota 16*', $this->ultimaResposta());
        $this->assertStringNotContainsString('nota nº 17', $this->ultimaResposta());
        $this->assertSame(0, PedidoCancelamento::daEmpresa($this->empresa)->count());

        $this->enviar('Cancela aquela nota')->assertOk();
        $this->assertStringContainsString('envie *cancelar nota 15*', $this->ultimaResposta());
    }

    public function test_pedido_incompleto_nao_vira_motivo_de_cancelamento_anterior(): void
    {
        $this->liberarCancelamentoParaRecepcao();
        $this->notaEmitida($this->empresa, $this->maria, '350.00', '15', ['canal' => 'api']);
        $api = \Mockery::mock(CancelamentoApiNfse::class);
        $api->shouldNotReceive('cancelar');
        $this->app->instance(CancelamentoApiNfse::class, $api);

        $this->enviar('Cancela a nota 15')->assertOk();
        $pedido = PedidoCancelamento::daEmpresa($this->empresa)->sole();
        $this->enviar('Cancela a nota de')->assertOk();
        $this->assertStringContainsString('o número', $this->ultimaResposta());
        $this->assertStringNotContainsString('CONFIRMAR CANCELAMENTO', $this->ultimaResposta());
        $this->assertSame(['aguardando_motivo', null, null], [
            $pedido->refresh()->estado, $pedido->motivo, $pedido->codigo_confirmacao,
        ]);
        $this->assertSame(1, PedidoCancelamento::daEmpresa($this->empresa)->count());

        $this->enviar('O valor saiu incorreto')->assertOk();
        $this->assertSame(['aguardando_confirmacao', 'O valor saiu incorreto'], [$pedido->refresh()->estado, $pedido->motivo]);
        $this->assertStringContainsString('CONFIRMAR CANCELAMENTO', $this->ultimaResposta());
    }

    public function test_ia_distingue_consulta_e_cancelamento_incompleto_do_motivo_pendente(): void
    {
        $this->liberarCancelamentoParaRecepcao();
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definirIaCaminho($this->operadora->id, 'ligada', $this->admin->id);
        app(CredenciaisPlataforma::class)->definir(CredenciaisPlataforma::IA_CLAUDE, 'chave-teste', null);
        $nota = $this->notaEmitida($this->empresa, $this->maria, '350.00', '15', ['canal' => 'api']);
        $this->notaEmitida($this->empresa, $this->maria, '120.00', '16', ['canal' => 'api']);
        $respostas = [
            'lsta as nta d hj' => ['caminho' => 'consultar_notas', 'dados' => ['periodo' => ['inicio' => now()->toDateString()]]],
            'Cansela a nta de...' => ['caminho' => 'cancelar_nota', 'confianca' => 'baixa'],
            'Cansela a ultma nta q saiu' => ['caminho' => 'cancelar_nota', 'ultima_nota' => true],
            'o vlr saiu inkorreto' => ['caminho' => 'motivo_cancelamento'],
        ];
        Http::fake(['api.anthropic.com/*' => function (\Illuminate\Http\Client\Request $request) use ($respostas) {
            $prompt = $request['messages'][0]['content'];
            $this->assertStringContainsString('Há um cancelamento de NFS-e aguardando o motivo.', $prompt);
            preg_match('~<mensagem>([^<]+)</mensagem>$~sD', $prompt, $mensagem);

            return Http::response([
                'content' => [['type' => 'text', 'text' => json_encode($respostas[$mensagem[1]] + ['confianca' => 'alta'])]],
                'stop_reason' => 'end_turn',
            ]);
        }]);
        $api = \Mockery::mock(CancelamentoApiNfse::class);
        $api->shouldNotReceive('cancelar');
        $this->app->instance(CancelamentoApiNfse::class, $api);

        $this->enviar('Cancela a nota 15')->assertOk();
        $pedido = PedidoCancelamento::daEmpresa($this->empresa)->sole();
        $this->enviar('lsta as nta d hj')->assertOk();
        $this->assertStringContainsString('2 notas', $this->ultimaResposta());
        $this->enviar('Cansela a nta de...')->assertOk();
        $this->assertStringContainsString('o número', $this->ultimaResposta());
        $this->enviar('Cansela a ultma nta q saiu')->assertOk();
        $this->assertStringContainsString('envie *cancelar nota 16*', $this->ultimaResposta());
        $this->assertSame(['aguardando_motivo', null, null], [
            $pedido->refresh()->estado, $pedido->motivo, $pedido->codigo_confirmacao,
        ]);
        $this->assertSame(1, PedidoCancelamento::daEmpresa($this->empresa)->count());

        $this->enviar('o vlr saiu inkorreto')->assertOk();
        $this->assertSame(['aguardando_confirmacao', 'o vlr saiu inkorreto'], [$pedido->refresh()->estado, $pedido->motivo]);
        $this->assertNull(CancelamentoApiNfse::estado($nota->refresh()));
        Http::assertSentCount(4);
    }

    public function test_cancelamento_pedido_pelo_whatsapp_e_decidido_pelo_escritorio(): void
    {
        $joao = app(PreparacaoNfse::class)->salvarTomador($this->empresa->id, null, ['documento' => '11144477735', 'nome' => 'João Pereira', 'ativo' => true]);
        $this->notaEmitida($this->empresa, $this->maria, '350.00', '15', ['canal' => 'api']);
        $this->notaEmitida($this->empresa, $joao, '120.00', '16', ['canal' => 'api']);
        $this->notaEmitida($this->empresa, $this->maria, '80.00', '17');
        $pedidos = fn () => \App\Models\EmissorVirtual\PedidoCancelamento::withoutGlobalScopes()->orderBy('id')->get();

        $this->enviar('cancelar a nota 15');
        $this->assertStringContainsString('Para pedir o cancelamento da nota nº 15 (Maria Oliveira, R$ 350,00), me diga o motivo', $this->ultimaResposta());
        $this->assertSame('aguardando_motivo', $pedidos()->last()->estado);
        $this->enviar('valor errado');
        $this->assertStringContainsString('Pedido de cancelamento da nota nº 15 (Maria Oliveira, R$ 350,00) enviado ao escritório', $this->ultimaResposta());
        $this->assertSame(['aguardando_escritorio', 'valor errado'], [$pedidos()->last()->estado, $pedidos()->last()->motivo]);
        $this->enviar('cancelar nota 15 porque duplicou');
        $this->assertStringContainsString('Já existe um pedido de cancelamento da nota nº 15', $this->ultimaResposta());
        $this->enviar('cancela a nota nº 16 pois o cliente desistiu');
        $this->assertStringContainsString('enviado ao escritório', $this->ultimaResposta());
        $this->assertSame('o cliente desistiu', $pedidos()->last()->motivo);
        $this->enviar('cancelar nota 99');
        $this->assertStringContainsString('Não encontrei nota emitida com o número 99', $this->ultimaResposta());

        // Pedido de nota em andamento segue intacto; "não" na pergunta do motivo é desistência.
        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('cancelar a nota 17');
        $this->enviar('não');
        $this->assertStringContainsString('não vou pedir o cancelamento. A nota nº 17', $this->ultimaResposta());
        $this->assertSame('desistiu', $pedidos()->last()->estado);
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);

        // Escritório: a primeira tentativa a SEFIN rejeita; o pedido continua aberto. Depois cancela.
        $tentativas = 0;
        $api = \Mockery::mock(\App\Services\Nfse\CancelamentoApiNfse::class);
        $api->shouldReceive('cancelar')->twice()->andReturnUsing(function ($empresaId, $notaId, $motivo, $justificativa) use (&$tentativas) {
            $this->assertSame([$this->empresa->id, '2'], [$empresaId, $motivo]);
            $nota = Nota::query()->findOrFail($notaId);
            $nota->portal = [...$nota->portal, 'cancelamento' => ++$tentativas === 1
                ? ['estado' => 'rejeitado', 'mensagem' => 'E1234 Prazo de cancelamento encerrado.'] : ['estado' => 'cancelada', 'mensagem' => 'Cancelada.']];
            $nota->save();

            return $nota;
        });
        $this->app->instance(\App\Services\Nfse\CancelamentoApiNfse::class, $api);
        $enviadasAntes = count($this->whatsapp->enviadas);
        $pedido15 = $pedidos()->first();
        $tela = Livewire::test(PainelEmissorVirtual::class)->assertSee('Pedidos de cancelamento (2)')
            ->call('abrirCancelamento', $pedido15->id)->assertSet('cancelamentoJustificativa', 'Cancelamento solicitado pelo prestador: valor errado')
            ->set('cancelamentoMotivo', '2')->call('aprovarCancelamento')->assertHasErrors('cancelamento')->assertSee('Prazo de cancelamento encerrado');
        $this->assertSame('aguardando_escritorio', $pedido15->refresh()->estado);
        $this->assertCount($enviadasAntes, $this->whatsapp->enviadas, 'Rejeição da SEFIN não avisa o solicitante.');
        $tela->call('aprovarCancelamento')->assertHasNoErrors()->assertSee('NFS-e cancelada na SEFIN');
        $this->assertSame('cancelada', $pedido15->refresh()->estado);
        $this->assertSame($this->admin->id, (int) $pedido15->decidido_por);
        $this->assertSame('A nota nº 15 (Maria Oliveira, R$ 350,00) foi cancelada pelo escritório.', $this->ultimaResposta());
        $tela->call('aprovarCancelamento')->assertHasErrors('cancelamento');

        $pedido16 = $pedidos()->get(1);
        $tela->call('abrirCancelamento', $pedido16->id)->set('cancelamentoResposta', 'A nota já foi paga; fale com o escritório.')->call('recusarCancelamento');
        $this->assertSame('recusado', $pedido16->refresh()->estado);
        $this->assertSame("O escritório não aprovou o cancelamento da nota nº 16 (João Pereira, R$ 120,00). A nota continua válida.\nA nota já foi paga; fale com o escritório.", $this->ultimaResposta());
        Livewire::test(PainelEmissorVirtual::class)->assertDontSee('Pedidos de cancelamento (');

        $this->enviar('notas de hoje com as canceladas');
        $this->assertStringContainsString('• nº 15 - Maria Oliveira - R$ 350,00 (cancelada)', $this->ultimaResposta());
        $this->enviar('cancelar nota 15');
        $this->assertStringContainsString('A nota nº 15 (Maria Oliveira, R$ 350,00) já está cancelada.', $this->ultimaResposta());
        $this->assertSame(3, Nota::query()->count(), 'Pedido de cancelamento nunca cria nota.');
    }

    public function test_escolha_da_opcao_nunca_vira_valor_e_aceita_ordinal_nome_e_correcao(): void
    {
        app(PreparacaoNfse::class)->salvarTomador($this->empresa->id, null, ['documento' => '39053344705', 'nome' => 'Maria da Silva', 'ativo' => true,
            'cep' => '97010000', 'logradouro' => 'Rua Exemplo', 'numero' => '123', 'bairro' => 'Centro', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS']);
        $lista = function (): array {
            $this->enviar('cancelar');
            $this->enviar('Faz uma nota de 350 reais para a Maria');
            $this->assertStringContainsString('Encontrei mais de um cliente', $this->ultimaResposta());
            $opcoes = $this->solicitacao()->dados['opcoes'];

            return [array_search($this->maria->id, $opcoes, true) + 1, count($opcoes)];
        };
        $resumo = fn () => [$this->solicitacao()->estado, (int) $this->solicitacao()->resumo['tomador_id'], $this->solicitacao()->resumo['valor']];
        $ordinais = [1 => 'primeira', 2 => 'segunda'];

        // A4: o número da opção escolhe o cliente e o valor continua R$ 350,00.
        [$posicao] = $lista();
        $this->enviar((string) $posicao);
        $this->assertSame(['aguardando_confirmacao', $this->maria->id, '350.00'], $resumo());

        // A5: ordinal e correção na mesma mensagem.
        [$posicao] = $lista();
        $this->enviar('A '.$ordinais[$posicao].'. Na verdade, o valor é 380.');
        $this->assertSame(['aguardando_confirmacao', $this->maria->id, '380.00'], $resumo());

        // Pelo nome que só uma das opções tem, e "opção N, valor X".
        $lista();
        $this->enviar('a Oliveira');
        $this->assertSame(['aguardando_confirmacao', $this->maria->id, '350.00'], $resumo());
        [$posicao] = $lista();
        $this->enviar('opção '.$posicao.', valor 400');
        $this->assertSame(['aguardando_confirmacao', $this->maria->id, '400.00'], $resumo());

        // Opção inexistente não vira valor; a lista volta.
        [, $total] = $lista();
        $this->enviar((string) ($total + 3));
        $this->assertSame('coletando', $this->solicitacao()->estado);
        $this->assertSame('350.00', $this->solicitacao()->dados['valor']);
        $this->assertStringContainsString('Encontrei mais de um cliente', $this->ultimaResposta());
        // "Maria" sozinha continua ambígua; "Sim" não confirma nada.
        $this->enviar('Maria');
        $this->enviar('Sim, pode emitir');
        $this->assertSame('coletando', $this->solicitacao()->estado);
    }

    public function test_empresa_escolhida_pelo_nome_ou_ordinal_com_dados_na_mesma_mensagem(): void
    {
        $outra = $this->empresaEmissora('Consultório Dois');
        [$servico] = $this->cadastros($outra);
        $this->ativar($outra, $servico);
        $this->enviar('CPF 529.982.247-25');
        $this->enviar('pelo Consultório Dois');
        $s = $this->solicitacao();
        $this->assertSame($outra->id, (int) $s->empresa_id);
        $this->assertSame('coletando', $s->estado);
        $this->enviar('cancelar');

        $this->enviar('trocar de empresa');
        $this->enviar('CPF 529.982.247-25');
        $indice = array_search($outra->id, $this->solicitacao()->dados['empresas'], true) + 1;
        $this->enviar($indice.', valor 220');
        $s = $this->solicitacao();
        $this->assertSame([$outra->id, 'aguardando_confirmacao', '220.00'], [(int) $s->empresa_id, $s->estado, $s->resumo['valor']]);
    }

    public function test_leitura_da_escolha_entre_opcoes(): void
    {
        $i = app(\App\Services\EmissorVirtual\InterpretadorMensagem::class);
        $r = ['Maria da Silva', 'Maria Oliveira'];
        $this->assertSame(['indice' => 2, 'resto' => ''], $i->escolhaOpcao('2', $r));
        $this->assertSame(['indice' => 2, 'resto' => ''], $i->escolhaOpcao('opção 2', $r));
        $this->assertSame(['indice' => 2, 'resto' => ''], $i->escolhaOpcao('a última', $r));
        $this->assertSame(['indice' => 1, 'resto' => 'referente a dezembro'], $i->escolhaOpcao('primeira opção referente a dezembro', $r));
        $this->assertSame(2, $i->escolhaOpcao('Maria Oliveira', $r)['indice']);
        foreach (['Maria', '350', '2,50', '2 reais', '3', 'segunda-feira', 'R$ 2'] as $nao) {
            $this->assertNull($i->escolhaOpcao($nao, $r), $nao);
        }
    }

    public function test_saudacao_curta_com_convite_e_ajuda_so_quando_pedem(): void
    {
        $nome = EscritorioEmissorVirtual::nomeAtendimento($this->operadora->id);
        $this->travelTo(now()->setTime(9, 0));
        $this->enviar('oi');
        $this->assertSame("Bom dia! Aqui é o Emissor Virtual de {$nome}.\n".EscritorioEmissorVirtual::CONVITE, $this->ultimaResposta());

        // Na mesma conversa, não se apresenta de novo.
        $this->enviar('oi, tudo bem?');
        $this->assertSame('Bom dia! '.EscritorioEmissorVirtual::CONVITE, $this->ultimaResposta());

        // A lista de funções só vai quando pedem ajuda; a mensagem não entendida leva só a dica e como emitir.
        $this->enviar('como funciona?');
        $this->assertStringStartsWith('Posso ajudar com:', $this->ultimaResposta());
        $this->enviar('qual a previsão do tempo?');
        $this->assertStringContainsString(EscritorioEmissorVirtual::DICA_AJUDA, $this->ultimaResposta());
        $this->assertStringNotContainsString('Posso ajudar com:', $this->ultimaResposta());

        // Pedido depois do cumprimento: vai direto ao resumo.
        $this->enviar('CPF 529.982.247-25, 350');
        $this->assertStringStartsWith('*Confira a nota:*', $this->ultimaResposta());
        $this->assertSame(0, Solicitacao::query()->where('estado', 'coletando')->count());

        // Cumprimento: o que a pessoa usou ou, sem isso, o do horário.
        $hoje = now();
        $this->assertSame(['Bom dia', 'Boa tarde', 'Boa noite', 'Boa noite', 'Bom dia'], array_map(
            fn ($h) => EscritorioEmissorVirtual::cumprimento('', $hoje->copy()->setTime($h, 30)), [5, 12, 18, 3, 11]));
        $this->assertSame('Boa noite', EscritorioEmissorVirtual::cumprimento('Boa noite, pessoal', $hoje->copy()->setTime(9, 0)));
        $this->assertSame('Boa tarde, Ana!', EscritorioEmissorVirtual::preencher('{cumprimento}, {nome}!', 'X', 'Ana', '', 'Boa tarde'));
    }

    public function test_primeira_mensagem_com_pedido_ou_consulta_e_atendida_direto(): void
    {
        $nome = EscritorioEmissorVirtual::nomeAtendimento($this->operadora->id);
        $this->travelTo(now()->setTime(14, 0));

        // Dados já na primeira mensagem: cumprimenta e mostra o resumo, sem pedir os dados de novo.
        $this->enviar('CPF 529.982.247-25, 350');
        $this->assertStringStartsWith("Boa tarde! Aqui é o Emissor Virtual de {$nome}.\n\n*Confira a nota:*", $this->ultimaResposta());
        $this->assertStringNotContainsString(EscritorioEmissorVirtual::CONVITE, $this->ultimaResposta());
        $this->enviar('cancelar');

        // Consulta e PDF na primeira mensagem: respondem direto, sem apresentação.
        foreach (['notas de hoje', 'PDF da Maria'] as $mensagem) {
            $this->travel(3)->hours();
            $this->enviar($mensagem);
            $this->assertStringNotContainsString('Aqui é o Emissor Virtual', $this->ultimaResposta(), $mensagem);
            $this->assertStringNotContainsString(EscritorioEmissorVirtual::CONVITE, $this->ultimaResposta(), $mensagem);
        }

        // Pedido sem dados: a apresentação acompanha a pergunta do que falta.
        $this->travel(3)->hours();
        $this->enviar('preciso de uma nota');
        $this->assertSame("Boa noite! Aqui é o Emissor Virtual de {$nome}.\n\nPara quem é a nota? Envie o CPF/CNPJ ou o nome do cliente.", $this->ultimaResposta());

        // Texto próprio do escritório sem {cumprimento} continua igual e vai sozinho, sem convite acrescentado.
        \App\Models\EmissorVirtual\Escritorio::query()->updateOrCreate(['empresa_operadora_id' => $this->operadora->id], ['mensagem_saudacao' => 'Olá! Aqui é a equipe de notas.']);
        $this->enviar('cancelar');
        $this->travel(3)->hours();
        $this->enviar('oi');
        $this->assertSame('Olá! Aqui é a equipe de notas.', $this->ultimaResposta());
        $this->enviar('cancelar');
        $this->travel(3)->hours();
        $this->enviar('CPF 529.982.247-25, 350');
        $this->assertStringStartsWith("Olá! Aqui é a equipe de notas.\n\n*Confira a nota:*", $this->ultimaResposta(), 'Texto do escritório vai como escrito.');
    }

    public function test_conversa_sem_pedido_de_nota_nao_abre_solicitacao(): void
    {
        $casos = [
            'Bom dia, tudo bem?' => 'Bom dia! Aqui é o Emissor Virtual de',
            'Obrigado pela nota' => 'Por nada!',
            'valeu' => 'Por nada!',
            'Como funciona?' => 'Posso ajudar com:',
            'O que você consegue fazer?' => 'Posso ajudar com:',
            'ajuda' => 'Posso ajudar com:',
            'Qual a previsão do tempo amanhã?' => 'Não entendi a mensagem.',
            'Quais notas emiti ontem?' => 'Nenhuma nota emitida ontem',
            'Quanto faturei este mês?' => 'Nenhuma nota emitida em ',
            'Quero cancelar aquela nota' => 'Para cancelar uma nota já emitida, envie *cancelar nota*',
            'A nota saiu?' => 'Não encontrei pedido de nota deste número',
            'Sim' => EscritorioEmissorVirtual::CONVITE,
        ];
        foreach ($casos as $mensagem => $esperado) {
            $this->enviar($mensagem);
            $this->assertStringContainsString($esperado, $this->ultimaResposta(), $mensagem);
        }
        $this->assertSame(0, Solicitacao::query()->count(), 'Nenhuma conversa acima é pedido de nota.');

        // Pedidos de nota continuam abrindo: termo de emissão, dado fiscal, cliente cadastrado ou serviço citado.
        foreach (['Preciso emitir uma nota', 'CPF 529.982.247-25', '350', 'Maria Oliveira', 'consulta'] as $pedido) {
            $this->enviar('cancelar');
            $antes = Solicitacao::query()->count();
            $this->enviar($pedido);
            $this->assertSame($antes + 1, Solicitacao::query()->count(), $pedido);
        }
    }

    public function test_conversa_durante_o_pedido_responde_e_lembra_o_que_falta(): void
    {
        $this->enviar('nota para Maria Oliveira');
        $s = $this->solicitacao();
        $this->assertSame('valor', $s->dados['aguardando']);

        $this->enviar('obrigado');
        // A despedida com pedido aberto não encerra o atendimento (etapa 6a).
        $this->assertSame('Ainda não encerrei o atendimento. Seu pedido de nota continua aberto: falta o valor. Para desistir, responda *CANCELAR*.', $this->ultimaResposta());
        $this->enviar('a nota saiu?');
        $this->assertStringContainsString('falta o valor', $this->ultimaResposta());
        $this->enviar('cancela a nota');
        $this->assertStringContainsString('Você quer desistir do pedido em andamento? Responda *CANCELAR*.', $this->ultimaResposta());
        $this->assertSame(['coletando', 'valor'], [$s->refresh()->estado, $s->dados['aguardando']], 'Nada muda no pedido.');
        $this->assertArrayNotHasKey('complemento', $s->dados);

        $this->enviar('350');
        $this->enviar('como funciona?');
        $this->assertStringContainsString('O resumo da nota de Maria Oliveira, R$ 350,00 continua aguardando: responda *SIM*', $this->ultimaResposta());
        $this->enviar('sim');
        $this->assertSame('rascunho_criado', $s->refresh()->estado);

        // Depois de confirmar, "a nota saiu?" fala do último pedido, sem abrir outro.
        $this->enviar('e aí, a nota saiu?');
        $this->assertSame('A nota de Maria Oliveira, R$ 350,00, foi encaminhada ao escritório para emissão.', $this->ultimaResposta());
        $this->assertSame(1, Solicitacao::query()->count());
    }

    public function test_leitura_das_intencoes_de_conversa(): void
    {
        $i = app(\App\Services\EmissorVirtual\InterpretadorMensagem::class);
        $esperado = [
            'oi' => 'saudacao', 'Boa tarde pessoal!' => 'saudacao', 'olá, tudo bem com você?' => 'saudacao',
            'ok, obrigada!' => 'despedida', 'muito obrigado pela ajuda' => 'despedida', 'obrigado, emite outra de 200' => null,
            'obrigado, seria isso' => 'despedida', 'era só isso' => 'despedida', 'tchau, boa tarde' => 'despedida', 'por hoje é só' => 'despedida',
            'boa tarde' => 'saudacao', 'boa noite!' => 'saudacao', 'ok' => 'confirmacao_informal', 'isso' => 'confirmacao_informal', 'era isso, 350 pra Maria' => null,
            'me ajuda' => 'ajuda', 'como eu emito uma nota?' => 'ajuda',
            'preciso falar com o contador' => 'humano', 'quero um atendente' => 'humano',
            'já foi emitida?' => 'situacao', 'cadê a nota?' => 'situacao', 'status do pedido' => 'situacao',
            'cancela essa nota' => 'cancelar_ambiguo', 'cancelar nota 15' => 'cancelar_nota', 'cancelar' => 'cancelar',
            'bom dia, nota de 350 para a Maria' => null, 'notas da semana' => 'consulta_notas', 'notas do período' => 'consulta_periodo',
            'emite a nota do mês da Maria' => null, 'preciso emitir a nota de dezembro' => null,
            'vamos continuar' => 'continuar', 'onde paramos?' => 'continuar', 'continua 350' => null,
            'trocar de empresa' => 'trocar_empresa', 'não é dessa empresa' => 'trocar_empresa', 'manda aquela nota' => 'reenviar',
        ];
        foreach ($esperado as $texto => $intencao) {
            $this->assertSame($intencao, $i->intencao($texto), $texto);
        }
        $this->assertTrue($i->pareceEmissao('bom dia, nota de 350 para a Maria'));
        $this->assertFalse($i->pareceEmissao('qual a previsão do tempo?'));
    }

    public function test_contexto_resolve_aquela_nota_e_retoma_o_pedido(): void
    {
        $danfse = \Mockery::mock(DanfseNotaNfse::class);
        $danfse->shouldReceive('gerar')->andReturn('%PDF-1.4 teste');
        $this->app->instance(DanfseNotaNfse::class, $danfse);
        $joao = app(PreparacaoNfse::class)->salvarTomador($this->empresa->id, null, ['documento' => '11144477735', 'nome' => 'João Pereira', 'ativo' => true]);
        $this->notaEmitida($this->empresa, $this->maria, '350.00', '15');
        $nota16 = $this->notaEmitida($this->empresa, $joao, '120.00', '16', ['numero_nfse' => '16']);

        $this->enviar('pdf da nota 16');
        $this->assertSame($nota16->id, (int) \App\Models\EmissorVirtual\Conversa::query()->value('ultima_nota_id'));
        $this->enviar('manda o pdf dela de novo');
        $this->assertSame('PDF:NFS-e 16.pdf', $this->ultimaResposta(), '"Dela" é a nota citada por último.');
        $this->enviar('quero cancelar aquela nota');
        $this->assertSame('Se for a nota nº 16 (João Pereira, R$ 120,00), envie *cancelar nota 16*. Depois eu informo como concluir o pedido.', $this->ultimaResposta());
        $this->assertSame(0, \App\Models\EmissorVirtual\PedidoCancelamento::query()->count(), 'Nada é cancelado sem dizer qual nota.');

        // Passadas 2 horas, a nota citada não vale mais.
        $this->travel(3)->hours();
        $this->enviar('cancelar essa nota');
        $this->assertStringStartsWith('Para cancelar uma nota já emitida, envie *cancelar nota* e o número', $this->ultimaResposta());

        // Consulta no meio do pedido responde e lembra o que falta; "vamos continuar" retoma.
        $this->enviar('nota para Maria Oliveira');
        $this->enviar('pdf da nota 15');
        $this->assertStringEndsWith('Seu pedido de nota continua aberto: falta o valor. Para desistir, responda *CANCELAR*.', $this->whatsapp->enviadas[count($this->whatsapp->enviadas) - 2][1]);
        $this->enviar('notas de hoje');
        $this->assertStringContainsString('falta o valor', $this->ultimaResposta());
        $this->enviar('vamos continuar');
        $this->assertStringStartsWith("Vamos continuar.\n\nQual é o valor da nota?", $this->ultimaResposta());
        $this->enviar('350');
        $this->enviar('onde paramos?');
        $this->assertStringStartsWith('Vamos continuar.', $this->ultimaResposta());
        $this->assertStringContainsString('Responda *SIM*', $this->ultimaResposta());
        $this->enviar('sim');
        $this->assertSame('rascunho_criado', $this->solicitacao()->estado);
        $conversa = \App\Models\EmissorVirtual\Conversa::query()->firstOrFail();
        $this->assertSame([null, $this->solicitacao()->id], [$conversa->ultima_nota_id, (int) $conversa->ultima_solicitacao_id], 'Depois do SIM, o assunto é o novo pedido.');
        $this->enviar('vamos continuar');
        $this->assertSame('Não há pedido de nota em andamento. Para emitir, envie o CPF/CNPJ ou o nome do cliente e o valor.', $this->ultimaResposta());
        $this->assertSame(1, Solicitacao::query()->count());

        $this->travel(91)->days();
        app(LimpezaEmissorVirtual::class)->executar();
        $this->assertSame(0, \App\Models\EmissorVirtual\Conversa::query()->count(), 'Retenção de 90 dias.');
    }

    /** Perfil tributário da empresa e do serviço vigente desde janeiro, com os parâmetros que decidem o endereço. */
    private function perfilTributario(Empresa $empresa, int $servicoId, array $servico): void
    {
        foreach ([[null, ['regime' => 'normal', 'regime_especial' => 'nao']],
            [$servicoId, ['regime' => 'normal', 'regime_especial' => 'nao', 'iss' => 'tributado', 'municipio_prestacao' => '4316907'] + $servico]] as [$id, $dados]) {
            $perfil = new \App\Models\Nfse\PerfilTributario(['escopo' => $id === null ? 'empresa' : 'servico:'.$id, 'servico_id' => $id,
                'vigencia' => '2026-01-01', 'dados' => $dados, 'usuario_id' => $this->admin->id]);
            $perfil->empresa_id = $empresa->id;
            $perfil->empresa_operadora_id = $empresa->empresa_operadora_id;
            $perfil->save();
        }
    }

    private function catalogoIndOp(): void
    {
        $csv = (string) file_get_contents(resource_path('nfse/catalogos/indop-anexo-c-v1.01-20260122.csv'));
        app(\App\Services\Nfse\CatalogoIndicadoresNfse::class)->importar($csv, 'Anexo C v1.01', '2026-01-22', '2026-01-22', hash('sha256', $csv));
    }

    public function test_endereco_dispensavel_nao_pede_cep_e_cadastra_cliente_sem_endereco(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->perfilTributario($this->empresa, $this->servico->id, ['iss_retido' => 'nao', 'ibscbs' => 'dispensado']);

        // Cliente cadastrado sem endereço: segue direto ao resumo, sem completar o cadastro.
        $this->maria->update(['cep' => null, 'numero' => null]);
        $this->enviar('CPF 529.982.247-25, 350');
        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertNull($s->resumo['novo_tomador']);
        $this->assertEquals(['exigencia' => 'dispensavel', 'motivos' => []], $s->dados['endereco_exigencia']);
        $this->enviar('cancelar');

        // Cliente novo: nome e resumo, sem CEP; o cadastro é gravado sem endereço depois do SIM.
        $this->enviar('CNPJ 11.222.333/0001-81, 100');
        $this->enviar('Empresa Cliente Ltda');
        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertStringNotContainsString('CEP', $this->ultimaResposta());
        $this->assertSame([], $s->resumo['novo_tomador']['endereco']);
        $this->enviar('sim');
        $this->assertSame('rascunho_criado', $s->refresh()->estado);
        $novo = Tomador::query()->where('documento', '11222333000181')->sole();
        $this->assertSame([null, true], [$novo->cep, $novo->enderecoIncompleto()]);
        $this->assertSame(0, \App\Models\EmissorVirtual\Evento::query()->where('tipo', 'endereco_exigencia_indeterminada')->count());
    }

    public function test_nome_ja_dito_no_pedido_nao_e_pedido_de_novo_e_pode_ser_corrigido_no_resumo(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->perfilTributario($this->empresa, $this->servico->id, ['iss_retido' => 'nao', 'ibscbs' => 'dispensado']);
        $this->enviar('E emite uma nota para o Luiz Augusto Ferro de 10 reais.');
        $this->assertStringContainsString('Não encontrei "Luiz Augusto Ferro" no cadastro. Qual é o CPF ou CNPJ', $this->ultimaResposta());
        $this->enviar('11144477735');
        $s = $this->solicitacao();
        $this->assertSame(['aguardando_confirmacao', 'Luiz Augusto Ferro', '10.00'], [$s->estado, $s->resumo['tomador'] ?? null, $s->resumo['valor'] ?? null]);
        $hash = $s->resumo_hash;
        $this->enviar('o nome é Luís Augusto Ferro');
        $s->refresh();
        $this->assertSame(['aguardando_confirmacao', 'Luís Augusto Ferro'], [$s->estado, $s->resumo['tomador']]);
        $this->assertNotSame($hash, $s->resumo_hash);
        $this->enviar('cancelar');

        // O serviço citado junto não entra no nome.
        $this->enviar('nota para Pedro Paulo Lima consulta 20 reais');
        $this->enviar('11144477735');
        $this->assertSame('Pedro Paulo Lima', $this->solicitacao()->resumo['tomador'] ?? null);
    }

    public function test_frase_nao_vira_nome_do_cliente(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->perfilTributario($this->empresa, $this->servico->id, ['iss_retido' => 'nao', 'ibscbs' => 'dispensado']);
        $this->enviar('CPF 111.444.777-35, 10 reais');
        $this->assertStringContainsString('Cliente novo. Qual é o nome completo', $this->ultimaResposta());
        $this->enviar('Eu já passei o nome do cliente completo.');
        $this->assertStringContainsString('não consegui identificar essa informação', $this->ultimaResposta());
        $this->assertStringContainsString('Qual é o nome completo', $this->ultimaResposta());
        $this->assertArrayNotHasKey('nome', $this->solicitacao()->dados);
        $this->enviar('o nome é Luiz Augusto Ferro');
        $this->assertSame('Luiz Augusto Ferro', $this->solicitacao()->resumo['tomador'] ?? null);

        $i = app(\App\Services\EmissorVirtual\InterpretadorMensagem::class);
        foreach (['Padaria Já Vai Ltda' => 'Padaria Já Vai Ltda', 'é a Maria Souza' => 'Maria Souza', 'Razão social: 3M do Brasil' => '3M do Brasil', 'Mais Saúde Clínica' => 'Mais Saúde Clínica',
            'Nomeia Consultoria' => 'Nomeia Consultoria', 'João' => 'João'] as $texto => $nome) {
            $this->assertSame($nome, $i->nomeRespondido($texto), $texto);
        }
        foreach (['já falei', 'o mesmo que te passei', 'não sei', 'qual nome?', 'o nome que mandei antes', '123'] as $texto) {
            $this->assertNull($i->nomeRespondido($texto), $texto);
        }
        foreach (['valor 350', 'na verdade é 380', 'o nome está errado', 'Luiz Ferro'] as $texto) {
            $this->assertNull($i->correcaoNome($texto), $texto);
        }
        $this->assertSame('Ana Souza', $i->correcaoNome('corrige o nome para Ana Souza'));
    }

    public function test_sem_tabela_do_ibpt_avisa_antes_de_pedir_o_sim(): void
    {
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'emissao_real', null, null);
        config(['services.ibpt.token' => null]);
        $fiscal = ['iss_retido' => 'nao', 'ibscbs' => 'dispensado'];
        $this->perfilTributario($this->empresa, $this->servico->id, $fiscal);
        $this->enviar('CPF 529.982.247-25, 350');
        $this->assertStringContainsString('falta a tabela atual do IBPT', $this->ultimaResposta());
        $this->assertSame('pendente', $this->solicitacao()->estado);

        $perfil = \App\Models\Nfse\PerfilTributario::query()->where('servico_id', $this->servico->id)->sole();
        $perfil->update(['dados' => $perfil->dados + ['percentuais_tributos' => ['pTotTribFed' => '13.45', 'pTotTribEst' => '0.00', 'pTotTribMun' => '3.84']]]);
        $this->enviar('CPF 529.982.247-25, 350');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
    }

    public function test_endereco_obrigatorio_pede_so_o_que_falta_ou_vai_para_o_escritorio(): void
    {
        $this->catalogoIndOp();
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        // IBS/CBS com local no domicílio do adquirente (100301): o endereço do tomador é obrigatório (E0239).
        $this->perfilTributario($this->empresa, $this->servico->id, ['iss_retido' => 'nao', 'ibscbs' => 'exigido', 'cst' => '200', 'cclass_trib' => '200052', 'ind_op' => '100301']);
        $this->maria->update(['numero' => null]);
        $this->enviar('CPF 529.982.247-25, 350');
        $s = $this->solicitacao();
        $this->assertStringContainsString('número do endereço', $this->ultimaResposta());
        $this->assertStringNotContainsString('CEP', $this->ultimaResposta(), 'Pede só o que falta.');
        $this->assertEquals(['exigencia' => 'obrigatorio', 'motivos' => ['ibscbs_local_adquirente']], $s->refresh()->dados['endereco_exigencia']);
        $this->enviar('45');
        $s->refresh();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertSame(['45', $this->maria->id], [$s->resumo['novo_tomador']['endereco']['numero'], $s->resumo['novo_tomador']['atualizar_id']]);
        $this->enviar('cancelar');

        // Sem permissão para completar cadastros, a falta vai para o escritório e nada é emitido.
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => false]);
        $this->enviar('CPF 529.982.247-25, 350');
        $this->assertSame(['pendente', 'endereco_tomador_incompleto'], [$this->solicitacao()->estado, $this->solicitacao()->erro]);
    }

    public function test_troca_de_servico_reavalia_o_endereco_e_sem_perfil_pede_endereco(): void
    {
        $this->mock(ConsultaCepNfse::class, fn ($m) => $m->shouldReceive('consultar')->andReturn(['logradouro' => 'Rua do Acampamento', 'bairro' => 'Centro', 'ibge' => '4316907', 'uf' => 'RS']));
        $assessoria = app(PreparacaoNfse::class)->salvarServico($this->empresa->id, null, ['codigo' => 'A1', 'nome' => 'Assessoria', 'descricao' => 'Assessoria', 'codigo_tributacao_nacional' => '171901', 'ativo' => true]);
        app(ConfiguracaoEmissorVirtual::class)->salvar($this->empresa->id, ['servicos_permitidos' => [$this->servico->id, $assessoria->id], 'servico_padrao_id' => $this->servico->id,
            'complemento_descricao' => 'opcional', 'responsavel_id' => $this->admin->id, 'permite_cadastro_tomador' => true], null);
        Configuracao::daEmpresa($this->empresa)->update(['ativo' => true]);
        $this->perfilTributario($this->empresa, $this->servico->id, ['iss_retido' => 'nao', 'ibscbs' => 'dispensado']);
        $this->maria->update(['cep' => null, 'numero' => null]);

        $this->enviar('CPF 529.982.247-25, 350');
        $s = $this->solicitacao();
        $this->assertSame(['aguardando_confirmacao', 'Consulta'], [$s->estado, $s->resumo['servico']]);

        // Assessoria sem perfil tributário: não presume a dispensa, pede o endereço e avisa o escritório uma vez.
        $this->enviar('assessoria');
        $s->refresh();
        $this->assertSame(['coletando', 'indeterminado'], [$s->estado, $s->dados['endereco_exigencia']['exigencia']]);
        $this->assertStringContainsString('CEP', $this->ultimaResposta());
        $this->enviar('CEP 97010-000');
        $this->assertStringContainsString('número do endereço', $this->ultimaResposta());
        $evento = \App\Models\EmissorVirtual\Evento::query()->where('tipo', 'endereco_exigencia_indeterminada')->sole();
        $this->assertEquals(['servico_id' => $assessoria->id, 'motivos' => ['sem_perfil']], $evento->dados);

        // De volta à consulta: o endereço deixa de ser exigido e o resumo sai sem ele.
        $this->enviar('consulta');
        $s->refresh();
        $this->assertSame(['aguardando_confirmacao', 'Consulta', null], [$s->estado, $s->resumo['servico'], $s->resumo['novo_tomador']]);
    }

    public function test_troca_de_empresa_reavalia_o_endereco(): void
    {
        $outra = $this->empresaEmissora('Consultório Dois');
        [$servico, $mariaDois] = $this->cadastros($outra);
        $this->ativar($outra, $servico, ['permite_cadastro_tomador' => true]);
        $this->perfilTributario($this->empresa, $this->servico->id, ['iss_retido' => 'nao', 'ibscbs' => 'dispensado']);
        $this->perfilTributario($outra, $servico->id, ['iss_retido' => 'tomador', 'ibscbs' => 'dispensado']);
        $this->maria->update(['numero' => null]);
        $mariaDois->update(['numero' => null]);

        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar((string) (array_search($this->empresa->id, $this->solicitacao()->dados['empresas'], true) + 1));
        $s = $this->solicitacao();
        $this->assertSame([$this->empresa->id, 'aguardando_confirmacao'], [(int) $s->empresa_id, $s->estado]);

        // Na outra empresa o ISS é retido pelo tomador: o endereço passa a ser obrigatório (E0237/E0241).
        $this->enviar('é pela outra empresa');
        $this->enviar((string) (array_search($outra->id, $s->refresh()->dados['empresas'], true) + 1));
        $s->refresh();
        $this->assertSame([$outra->id, 'coletando'], [(int) $s->empresa_id, $s->estado]);
        $this->assertSame(['iss_retido'], $s->dados['endereco_exigencia']['motivos']);
        $this->assertStringContainsString('número do endereço', $this->ultimaResposta());
    }

    public function test_troca_de_empresa_mantem_os_dados_e_exige_novo_resumo(): void
    {
        $this->assertStringContainsString('Este número emite notas só pela',
            implode("\n", app(ConversaEmissorVirtual::class)->simular($this->empresa, (int) $this->admin->id, 'trocar de empresa')['respostas']));

        $outra = $this->empresaEmissora('Consultório Dois');
        [$servico] = $this->cadastros($outra);
        $this->ativar($outra, $servico);
        $this->enviar('trocar de empresa');
        $this->assertStringStartsWith('Não há pedido de nota em andamento.', $this->ultimaResposta());

        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar((string) (array_search($this->empresa->id, $this->solicitacao()->dados['empresas'], true) + 1));
        $s = $this->solicitacao();
        $this->assertSame([$this->empresa->id, 'aguardando_confirmacao'], [(int) $s->empresa_id, $s->estado]);

        $this->enviar('é pela outra empresa');
        $s->refresh();
        $this->assertSame(['selecionando_empresa', null, null], [$s->estado, $s->empresa_id, $s->resumo_hash]);
        $this->assertStringStartsWith("Tudo bem, vamos trocar a empresa. Os dados que você já enviou continuam no pedido.\n\nPara qual empresa é a nota?", $this->ultimaResposta());
        $this->enviar('sim');
        $this->assertSame('selecionando_empresa', $s->refresh()->estado, 'O SIM do resumo anterior não vale.');

        $this->enviar((string) (array_search($outra->id, $s->dados['empresas'], true) + 1));
        $s->refresh();
        $this->assertSame([$outra->id, 'aguardando_confirmacao', '350.00'], [(int) $s->empresa_id, $s->estado, $s->resumo['valor']]);
        $this->assertSame(1, \App\Models\EmissorVirtual\Evento::query()->where('tipo', 'empresa_trocada')->count());
    }

    public function test_consultas_por_periodo_total_e_ultima_nota(): void
    {
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-24 15:00'));
        $danfse = \Mockery::mock(DanfseNotaNfse::class);
        $danfse->shouldReceive('gerar')->andReturn('%PDF-1.4 teste');
        $this->app->instance(DanfseNotaNfse::class, $danfse);
        $joao = app(PreparacaoNfse::class)->salvarTomador($this->empresa->id, null, ['documento' => '11144477735', 'nome' => 'João Pereira', 'ativo' => true]);
        $this->notaEmitida($this->empresa, $this->maria, '350.00', '15', [], '2026-12-24 09:00:00');
        $this->notaEmitida($this->empresa, $joao, '120.00', '16', ['numero_nfse' => '16'], '2026-12-23 10:00:00');
        $this->notaEmitida($this->empresa, $joao, '200.00', '8', ['cancelamento' => ['estado' => 'cancelada']], '2026-12-05 10:00:00');
        $this->notaEmitida($this->empresa, $this->maria, '90.00', '9', [], '2026-11-10 10:00:00');
        $this->notaEmitida($this->empresa, $this->maria, '70.00', '5', [], '2025-10-10 10:00:00');
        $outra = $this->empresaEmissora('Outra Empresa');
        [, $tomadorOutra] = $this->cadastros($outra);
        $this->notaEmitida($outra, $tomadorOutra, '999.00', '77', [], '2026-12-23 11:00:00');

        $this->enviar('notas de ontem');
        $this->assertSame("Notas emitidas ontem (23/12): 1 nota, total R$ 120,00\n• nº 16 - João Pereira - R$ 120,00\n\nPara receber o PDF, envie *PDF* e o número. Exemplo: PDF 16.", $this->ultimaResposta());
        $this->enviar('Quanto faturei este mês?');
        $this->assertSame('Notas emitidas em dezembro/2026: 2 notas, total R$ 470,00', $this->ultimaResposta());
        $this->enviar('notas de dezembro');
        $this->assertStringNotContainsString('nº 8 ', $this->ultimaResposta(), 'Cancelada só aparece quando é citada.');
        $this->enviar('notas de dezembro com as canceladas');
        $lista = explode("\n", $this->ultimaResposta());
        $this->assertSame(['• nº 15 - 24/12 - Maria Oliveira - R$ 350,00', '• nº 16 - 23/12 - João Pereira - R$ 120,00', '• nº 8 - 05/12 - João Pereira - R$ 200,00 (cancelada)'], array_slice($lista, 1, 3));
        $this->enviar('notas da semana');
        $this->assertStringStartsWith('Notas emitidas nesta semana (21/12 a 24/12): 2 notas, total R$ 470,00', $this->ultimaResposta());
        $this->enviar('notas de 01/12 a 15/12');
        $this->assertStringContainsString('Nenhuma nota válida emitida de 01/12/2026 a 15/12/2026: a única emitida foi cancelada.', $this->ultimaResposta());
        $this->assertStringNotContainsString('nº 15', $this->ultimaResposta());
        $this->enviar('quanto faturei em novembro?');
        $this->assertSame('Notas emitidas em novembro/2026: 1 nota, total R$ 90,00', $this->ultimaResposta());
        $this->enviar('notas de outubro de 2025');
        $this->assertStringStartsWith('Por aqui consigo consultar as notas dos últimos 12 meses.', $this->ultimaResposta());
        $this->enviar('notas do dia 20/12');
        $this->assertSame('Nenhuma nota emitida em 20/12/2026.', $this->ultimaResposta());
        foreach (['notas de ontem', 'notas de dezembro', 'notas da semana'] as $consulta) {
            $this->enviar($consulta);
            $this->assertStringNotContainsString('999', $this->ultimaResposta(), 'Notas de outra empresa nunca aparecem (A15).');
        }

        $this->enviar('qual foi a última nota?');
        $this->assertSame("A última nota foi a nº 15 em 24/12/2026: Maria Oliveira, R$ 350,00.\n\nPara receber o PDF, responda *PDF*.", $this->ultimaResposta());
        $this->enviar('PDF');
        $this->assertSame('PDF:NFS-e 15.pdf', $this->ultimaResposta());
        $this->enviar('última nota do João');
        $this->assertStringStartsWith('A última nota de João Pereira foi a nº 16 em 23/12/2026', $this->ultimaResposta());
        $this->enviar('Me manda a última nota da Maria');
        $this->assertSame('PDF:NFS-e 15.pdf', $this->ultimaResposta(), 'A9: a mais recente dela, sem perguntar qual.');
        $this->assertSame(0, Solicitacao::query()->count(), 'Consultas não abrem pedido de nota.');
    }

    public function test_pedido_de_atendimento_humano_avisa_pausa_e_volta_ao_automatico(): void
    {
        Mail::fake();
        $this->enviar('nota para Maria Oliveira');
        $s = $this->solicitacao();
        $this->enviar('Quero falar com alguém do escritório sobre essa nota');
        $this->assertStringStartsWith('Pronto, avisei a equipe de ', $this->ultimaResposta());
        $conversa = \App\Models\EmissorVirtual\Conversa::query()->firstOrFail();
        $this->assertTrue($conversa->emAtendimentoHumano());
        $this->assertSame([$this->empresa->id, 'Quero falar com alguém do escritório sobre essa nota'], [(int) $conversa->humano_empresa_id, $conversa->humano_mensagem]);
        Mail::assertQueued(\App\Mail\AtendimentoHumanoEmissorVirtual::class, fn ($m) => $m->hasTo($this->admin->email) && $m->mensagem === 'Quero falar com alguém do escritório sobre essa nota');
        $this->assertSame(1, \App\Models\EmissorVirtual\Evento::query()->where('tipo', 'atendimento_humano_pedido')->count());

        // Pausado: nenhuma resposta automática e o pedido não muda.
        $enviadas = count($this->whatsapp->enviadas);
        $this->enviar('350');
        $this->enviar('sim');
        $this->assertCount($enviadas, $this->whatsapp->enviadas);
        $this->assertSame(['coletando', null], [$s->refresh()->estado, $s->dados['valor'] ?? null]);

        // Resposta pelo WhatsApp do escritório prorroga a pausa.
        $this->travel(3)->hours();
        $this->postJson(route('webhooks.emissor-virtual'), $this->payload(['conversation' => 'Oi, aqui é a Ana do escritório'], self::NUMERO.'@s.whatsapp.net', true),
            ['x-emissor-virtual-token' => app(CredenciaisPlataforma::class)->tokenWebhook($this->canal->nome_instancia)]);
        $this->assertTrue($conversa->refresh()->humano_ate->greaterThan(now()->addHours(3)));

        // O escritório devolve pelo painel.
        Livewire::test(PainelEmissorVirtual::class)->assertSee('Pediram atendimento (1)')->assertSee('sobre essa nota')
            ->call('devolverAtendimento', $conversa->id)->assertSee('O número voltou ao atendimento automático.')->assertDontSee('Pediram atendimento');
        $this->assertNull($conversa->refresh()->humano_ate);
        $this->assertSame(1, \App\Models\EmissorVirtual\Evento::query()->where('tipo', 'atendimento_humano_devolvido')->count());
        $this->enviar('obrigado');
        $this->assertStringStartsWith('Por nada!', $this->ultimaResposta());

        // Sem devolução, volta sozinho depois de 4 horas.
        $this->enviar('quero um atendente');
        $enviadas = count($this->whatsapp->enviadas);
        $this->enviar('oi');
        $this->assertCount($enviadas, $this->whatsapp->enviadas);
        $this->travel(5)->hours();
        $this->enviar('oi');
        $this->assertMatchesRegularExpression('/^(Bom dia|Boa tarde|Boa noite)! Aqui é o Emissor Virtual de /', $this->ultimaResposta());

        // Simulação não avisa ninguém nem pausa.
        $sim = app(ConversaEmissorVirtual::class);
        $this->assertStringEndsWith('(Simulação: ninguém foi avisado e as respostas automáticas não foram pausadas.)', $sim->simular($this->empresa, (int) $this->admin->id, 'quero falar com alguém')['respostas'][0]);
        $this->assertNotEmpty($sim->simular($this->empresa, (int) $this->admin->id, 'oi')['respostas']);
        Mail::assertQueuedCount(2);
    }

    private function atendimentos(): \Illuminate\Support\Collection
    {
        return \App\Models\EmissorVirtual\Atendimento::query()->where('simulacao', false)->orderBy('id')->get();
    }

    public function test_atendimento_comeca_na_primeira_mensagem_e_termina_na_despedida(): void
    {
        $this->enviar('bom dia');
        $this->assertStringStartsWith('Bom dia! Aqui é o Emissor Virtual de ', $this->ultimaResposta());
        $primeiro = $this->atendimentos()->sole();
        $this->assertSame([null, 1, $this->empresa->id], [$primeiro->fim, $primeiro->mensagens, (int) $primeiro->empresa_id]);
        $this->assertSame($primeiro->id, (int) Mensagem::query()->where('direcao', 'entrada')->latest('id')->value('atendimento_id'));

        // Com pedido de nota aberto, a despedida não encerra: lembra o que falta.
        $this->enviar('nota para Maria Oliveira');
        $this->enviar('obrigado, seria isso');
        $this->assertSame('Ainda não encerrei o atendimento. Seu pedido de nota continua aberto: falta o valor. Para desistir, responda *CANCELAR*.', $this->ultimaResposta());
        $this->assertNull($primeiro->refresh()->fim);
        $this->assertSame('coletando', $this->solicitacao()->estado);

        $this->enviar('cancelar');
        $this->enviar('obrigado, seria isso');
        $this->assertSame(EscritorioEmissorVirtual::ENCERRAMENTO_PADRAO, $this->ultimaResposta());
        $this->assertSame(['despedida', 5], [$primeiro->refresh()->motivo_fim, $primeiro->mensagens]);
        $this->assertNotNull($primeiro->fim);

        // Volta meia hora depois: outro atendimento, sem repetir a apresentação.
        $this->travel(30)->minutes();
        $this->enviar('nota para Maria Oliveira');
        $this->assertStringNotContainsString('Aqui é o Emissor Virtual', $this->ultimaResposta());
        $segundo = $this->atendimentos()->last();
        $this->assertNotSame($primeiro->id, $segundo->id);
        $this->assertNull($segundo->fim);

        // Texto de encerramento do escritório.
        \App\Models\EmissorVirtual\Escritorio::query()->updateOrCreate(['empresa_operadora_id' => $this->operadora->id], ['mensagem_encerramento' => 'Até a próxima! Equipe {escritorio}.']);
        $this->enviar('cancelar');
        $this->enviar('valeu, era isso');
        $this->assertStringStartsWith('Até a próxima! Equipe ', $this->ultimaResposta());
        $this->assertSame('despedida', $segundo->refresh()->motivo_fim);
    }

    public function test_atendimento_termina_por_inatividade_e_na_devolucao_do_humano(): void
    {
        Mail::fake();
        $this->enviar('nota para Maria Oliveira');
        $primeiro = $this->atendimentos()->sole();
        $ultima = $primeiro->ultima_mensagem_em;

        // 2 horas sem mensagem: fecha na hora da última mensagem e o próximo contato recebe a apresentação.
        $this->travel(3)->hours();
        $this->enviar('oi');
        $this->assertMatchesRegularExpression('/^(Bom dia|Boa tarde|Boa noite)! Aqui é o Emissor Virtual de /', $this->ultimaResposta());
        $this->assertSame(['inatividade', $ultima->toDateTimeString()], [$primeiro->refresh()->motivo_fim, $primeiro->fim->toDateTimeString()]);
        $segundo = $this->atendimentos()->last();
        $this->assertNull($segundo->fim);

        // Durante o atendimento humano, o atendimento não expira e conta as mensagens; a devolução o encerra.
        $this->enviar('quero falar com alguém');
        $this->travel(3)->hours();
        $this->enviar('alguém aí?');
        $this->assertNull($segundo->refresh()->fim);
        $this->assertSame(3, $segundo->mensagens);
        $conversa = \App\Models\EmissorVirtual\Conversa::query()->firstOrFail();
        Livewire::test(PainelEmissorVirtual::class)->call('devolverAtendimento', $conversa->id);
        $this->assertSame('humano_devolvido', $segundo->refresh()->motivo_fim);
        $this->enviar('oi');
        $this->assertCount(3, $this->atendimentos());

        // Simulação: atendimento próprio, encerrado pela despedida e apagado ao recomeçar a simulação.
        $sim = app(ConversaEmissorVirtual::class);
        $this->assertSame([EscritorioEmissorVirtual::ENCERRAMENTO_PADRAO], $sim->simular($this->empresa, (int) $this->admin->id, 'obrigado')['respostas']);
        $simulado = \App\Models\EmissorVirtual\Atendimento::query()->where('simulacao', true)->sole();
        $this->assertSame('despedida', $simulado->motivo_fim);
        $sim->encerrarSimulacoes($this->empresa, (int) $this->admin->id);
        $this->assertSame(0, \App\Models\EmissorVirtual\Atendimento::query()->where('simulacao', true)->count());

        // Retenção de 90 dias.
        $this->travel(91)->days();
        $this->assertSame(3, app(LimpezaEmissorVirtual::class)->executar()['atendimentos']);
    }

    public function test_historico_do_atendimento_para_a_ia(): void
    {
        $historico = fn () => \App\Services\EmissorVirtual\HistoricoAtendimento::paraIa($this->atendimentos()->last());
        $this->enviar('oi');
        $this->enviar('nota para Maria Oliveira');
        $this->enviar('notas de hoje');
        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('ok');
        // Resposta como rótulo da etapa; CPF mascarado (já foi lido por regra na mensagem em que chegou).
        $this->assertSame(implode("\n", [
            'Solicitante: oi', 'Atendimento: [cumprimentou e pediu os dados da nota]',
            'Solicitante: nota para Maria Oliveira', 'Atendimento: [pediu: o valor]',
            'Solicitante: notas de hoje', 'Atendimento: [mostrou a consulta de notas]',
            'Solicitante: CPF [CPF informado], 350', 'Atendimento: [mostrou o resumo e pediu SIM]',
            'Solicitante: ok', 'Atendimento: [pediu SIM para emitir]',
        ]), $historico());
        $this->assertStringNotContainsString('529', (string) json_encode($this->atendimentos()->last()->historico));

        // Só as 8 últimas trocas.
        foreach (range(1, 5) as $n) {
            $this->enviar('como funciona?');
        }
        $trocas = $this->atendimentos()->last()->historico;
        $this->assertCount(\App\Services\EmissorVirtual\HistoricoAtendimento::LIMITE, $trocas);
        $this->assertSame(['notas de hoje', '[mostrou o que o atendimento faz]'], [$trocas[0]['solicitante'], $trocas[7]['atendimento']]);

        // O histórico termina com o atendimento; o seguinte começa vazio.
        $this->enviar('cancelar');
        $this->enviar('obrigado, seria isso');
        $this->assertNull($this->atendimentos()->last()->historico);
        $this->enviar('notas de hoje');
        $this->assertSame("Solicitante: notas de hoje\nAtendimento: [mostrou a consulta de notas]", $historico());

        // Durante o atendimento humano nada é respondido nem entra no histórico.
        $this->enviar('quero falar com alguém');
        $this->enviar('alguém aí?');
        $this->assertCount(2, $this->atendimentos()->last()->historico);

        // Simulação: histórico próprio.
        $sim = app(ConversaEmissorVirtual::class);
        $sim->simular($this->empresa, (int) $this->admin->id, 'qual a previsão do tempo?');
        $simulado = \App\Models\EmissorVirtual\Atendimento::query()->where('simulacao', true)->sole();
        $this->assertEquals([['solicitante' => 'qual a previsão do tempo?', 'atendimento' => '[não entendeu a mensagem]']], $simulado->historico);
    }

    public function test_texto_do_historico_mascara_documentos_e_limita_o_tamanho(): void
    {
        $h = \App\Services\EmissorVirtual\HistoricoAtendimento::class;
        $this->assertSame('cliente [CNPJ informado] e [CPF informado], tel 5599999', $h::textoSolicitante("cliente 12.345.678/0001-95\n e 52998224725, tel 5599999"));
        $longo = $h::textoSolicitante(str_repeat('a ', 400));
        $this->assertSame($h::TAMANHO, mb_strlen($longo));
        $this->assertStringEndsWith('…', $longo);
        $this->assertSame('', $h::paraIa(null));
    }

    public function test_nome_solto_abre_o_pedido_e_pede_o_nome_completo(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->enviar('Oi');
        $this->enviar('valdecir');
        $this->assertStringContainsString('Não encontrei "valdecir" no cadastro. Envie o nome completo e o CPF ou CNPJ', $this->ultimaResposta());
        $this->enviar('Valdecir Dal Ongaro');
        $this->assertStringContainsString('Não encontrei "Valdecir Dal Ongaro" no cadastro. Qual é o CPF ou CNPJ', $this->ultimaResposta());
        $this->enviar('11.222.333/0001-81');
        $s = $this->solicitacao();
        $this->assertSame('Valdecir Dal Ongaro', $s->dados['nome'], 'O nome completo já informado não é pedido de novo.');
        $this->assertNotSame('nome', $s->dados['aguardando']);
        $this->assertSame(1, Solicitacao::query()->count());
        $this->enviar('cancelar');

        // Nome e documento na mesma resposta.
        $this->enviar('valdecir');
        $this->enviar('Valdecir Dal Ongaro, 11.222.333/0001-81');
        $this->assertSame('Valdecir Dal Ongaro', $this->solicitacao()->dados['nome']);
        $this->assertSame('11222333000181', $this->solicitacao()->dados['documento']);
        $this->enviar('cancelar');

        // Cliente cadastrado: segue para o valor, sem pergunta a mais; com o valor, vai ao resumo.
        $this->enviar('maria');
        $this->assertSame('Qual é o valor da nota?', $this->ultimaResposta());
        $this->enviar('cancelar');
        $this->enviar('Maria Oliveira 350');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->assertSame($this->maria->id, $this->solicitacao()->resumo['tomador_id']);
        $this->assertSame('350.00', $this->solicitacao()->resumo['valor']);
    }

    public function test_nome_solto_com_duas_empresas_pergunta_a_empresa_e_mantem_o_nome(): void
    {
        $outra = $this->empresaEmissora('Consultório Dois');
        [$servico] = $this->cadastros($outra);
        $this->ativar($outra, $servico);
        $this->enviar('Maria Oliveira');
        $this->assertStringContainsString('Para qual empresa é a nota?', $this->ultimaResposta());
        $this->enviar('1');
        $this->assertSame('Qual é o valor da nota?', $this->ultimaResposta());
    }

    public function test_nome_parecido_e_sugerido_e_so_vale_com_a_escolha(): void
    {
        $valdecir = app(PreparacaoNfse::class)->salvarTomador($this->empresa->id, null, ['documento' => '11222333000181', 'nome' => 'Valdecir Dal Ongaro', 'ativo' => true]);
        $outra = $this->empresaEmissora('Sem vínculo');
        app(PreparacaoNfse::class)->salvarTomador($outra->id, null, ['documento' => '11222333000181', 'nome' => 'Valdemir Dalongaro', 'ativo' => true]);

        $this->enviar('Valdeci Dalongaro 350');
        $this->assertStringContainsString("Seria este cliente?\nValdecir Dal Ongaro", $this->ultimaResposta());
        $this->assertStringNotContainsString('Valdemir', $this->ultimaResposta(), 'Clientes de outra empresa nunca aparecem.');
        $this->assertArrayNotHasKey('tomador_id', $this->solicitacao()->dados);
        $this->enviar('sim');
        $this->assertSame($valdecir->id, $this->solicitacao()->dados['tomador_id']);
        $this->assertNull($this->solicitacao()->confirmada_em, 'O sim aceita o cliente, não emite.');
        $this->enviar('cancelar');

        // "Não" recusa a sugestão e mantém o pedido.
        $this->enviar('Valdeci Dalongaro 350');
        $this->enviar('não');
        $this->assertSame('coletando', $this->solicitacao()->estado);
        $this->assertSame('350.00', $this->solicitacao()->dados['valor']);
        $this->assertStringContainsString('Qual é o CPF ou CNPJ', $this->ultimaResposta());
        $this->enviar('cancelar');

        // Outro sobrenome não aceita a sugestão.
        $this->enviar('Valdeci Dalongaro');
        $this->enviar('Valdecir Souza');
        $this->assertArrayNotHasKey('tomador_id', $this->solicitacao()->dados);
        $this->assertStringContainsString('Não encontrei "Valdecir Souza"', $this->ultimaResposta());
    }

    /** A IA responde à identificação com os nomes indicados (posição na lista enviada) e não ajuda no resto. */
    private function iaIdentifica(array $porNome, string $certeza = 'alta'): void
    {
        app(CredenciaisPlataforma::class)->definir(CredenciaisPlataforma::IA_CLAUDE, 'chave-teste', null);
        Http::fake(['api.anthropic.com/*' => function (\Illuminate\Http\Client\Request $request) use ($porNome, $certeza) {
            $prompt = json_encode($request->data(), JSON_UNESCAPED_UNICODE);
            if (! str_contains($prompt, '<clientes>')) {
                return Http::response([], 500);
            }
            $conteudo = $request['messages'][0]['content'];
            preg_match('~<nome>(.*)</nome>$~', $conteudo, $nome);
            preg_match_all('~^(\d+)\. (.+)$~m', $conteudo, $linhas);
            $lista = array_combine($linhas[2], array_map('intval', $linhas[1]));
            $numeros = array_map(fn ($n) => is_int($n) ? $n : ($lista[$n] ?? 999), $porNome[$nome[1]] ?? []);

            return Http::response(['content' => [['type' => 'text', 'text' => json_encode(['numeros' => $numeros, 'certeza' => $certeza])]],
                'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 50, 'output_tokens' => 5]]);
        }]);
    }

    private function cliente(string $nome, string $documento, ?Empresa $empresa = null): Tomador
    {
        return app(PreparacaoNfse::class)->salvarTomador(($empresa ?? $this->empresa)->id, null, ['documento' => $documento, 'nome' => $nome, 'ativo' => true]);
    }

    private function identificacoes(): int
    {
        return ConsumoIa::query()->where('modalidade', 'cliente')->count();
    }

    public function test_ia_identifica_o_cliente_escrito_de_outro_jeito_e_o_solicitante_confirma(): void
    {
        $sirlei = $this->cliente('SIRLEI TEREZINHA MARION CEOLIN', '11144477735');
        $outra = $this->empresaEmissora('Sem vínculo');
        $this->cliente('Sirlei de Outra Empresa', '11144477735', $outra);
        $this->iaIdentifica(['Shirley Teresinha' => ['SIRLEI TEREZINHA MARION CEOLIN']]);

        $this->enviar('Preciso emitir uma nota para o Shirley Teresinha de 300 reais.');
        $this->assertStringNotContainsString('Shirley', $this->ultimaResposta(), 'O nome ouvido no áudio não é repetido.');
        $this->assertStringEndsWith("Seria este cliente?\nSIRLEI TEREZINHA MARION CEOLIN (•••.444.777-••)\nResponda *SIM* ou *NÃO*.", $this->ultimaResposta());
        $this->assertArrayNotHasKey('tomador_id', $this->solicitacao()->dados);
        Http::assertSent(function (\Illuminate\Http\Client\Request $r) {
            $corpo = json_encode($r->data(), JSON_UNESCAPED_UNICODE);

            return str_contains($corpo, '<clientes>') && ! str_contains($corpo, '11144477735') && ! str_contains($corpo, '444')
                && ! str_contains($corpo, 'Outra Empresa');
        });
        // Outra mensagem sobre o mesmo nome não consulta a IA de novo.
        $this->enviar('o valor é R$ 320,00');
        $this->assertStringStartsWith('Seria este cliente?', $this->ultimaResposta());
        $this->assertSame(1, $this->identificacoes());
        $this->enviar('sim');
        $this->assertSame($sirlei->id, $this->solicitacao()->dados['tomador_id']);
        $this->assertSame('320.00', $this->solicitacao()->dados['valor']);
        $this->assertNull($this->solicitacao()->confirmada_em, 'O sim aceita o cliente, não emite.');
    }

    public function test_ia_com_varios_clientes_possiveis_pede_o_numero_e_nao_recusa_todos(): void
    {
        $this->cliente('Terezinha Cardoso Duarte da Silva', '11144477735');
        $duarte = $this->cliente('Terezinha Duarte', '11222333000181');
        $this->iaIdentifica(['Teresinha Duarte' => ['Terezinha Duarte', 'Terezinha Cardoso Duarte da Silva']], 'media');

        $this->enviar('nota para Teresinha Duarte, 200 reais');
        $this->assertStringContainsString("Qual destes clientes?\n1 - Terezinha Duarte (", $this->ultimaResposta());
        $this->assertStringContainsString("\n2 - Terezinha Cardoso Duarte da Silva (", $this->ultimaResposta());
        $this->enviar('1');
        $this->assertSame($duarte->id, $this->solicitacao()->dados['tomador_id']);
        $this->enviar('cancelar');

        $this->enviar('nota para Teresinha Duarte, 200 reais');
        $this->enviar('não');
        $this->assertSame('Certo. Qual é o CPF ou CNPJ do cliente?', $this->ultimaResposta());
        $this->assertSame('200.00', $this->solicitacao()->dados['valor']);
    }

    public function test_ia_sem_correspondencia_ou_com_numero_fora_da_lista_nao_sugere_ninguem(): void
    {
        $this->cliente('Valdecir Dal Ongaro', '11222333000181');
        $this->iaIdentifica(['Valdeci Dalongaro' => [], 'Joana Prado' => [0, 77, -1]]);
        foreach (['Valdeci Dalongaro', 'Joana Prado'] as $nome) {
            $this->enviar("nota para {$nome}, 200 reais");
            $this->assertStringContainsString("Não encontrei \"{$nome}\" no cadastro.", $this->ultimaResposta());
            $this->assertStringNotContainsString('Valdecir', $this->ultimaResposta());
            $this->enviar('cancelar');
        }
        // Nome escrito como no cadastro não precisa da IA.
        $antes = $this->identificacoes();
        $this->enviar('nota para Valdecir, 200 reais');
        $this->assertNotEmpty($this->solicitacao()->dados['tomador_id']);
        $this->assertSame($antes, $this->identificacoes());
    }

    public function test_falha_ou_limite_da_ia_mantem_a_sugestao_por_escrita_parecida(): void
    {
        $this->cliente('Valdecir Dal Ongaro', '11222333000181');
        app(CredenciaisPlataforma::class)->definir(CredenciaisPlataforma::IA_CLAUDE, 'chave-teste', null);
        Http::fake(['api.anthropic.com/*' => Http::response([], 500)]);
        $this->enviar('nota para Valdeci Dalongaro, 200 reais');
        $this->assertStringContainsString("Seria este cliente?\nValdecir Dal Ongaro", $this->ultimaResposta());
        $this->enviar('cancelar');
        config(['emissor_virtual.ia.limite_diario_empresa' => 0]);
        $this->enviar('nota para Valdeci Dalongaro, 200 reais');
        $this->assertStringContainsString("Seria este cliente?\nValdecir Dal Ongaro", $this->ultimaResposta());
    }

    public function test_ia_identifica_o_cliente_nas_consultas_e_no_pdf(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $sirlei = $this->cliente('SIRLEI TEREZINHA MARION CEOLIN', '11144477735');
        $this->notaEmitida($this->empresa, $sirlei, '300.00', '21');
        $this->notaEmitida($this->empresa, $this->maria, '350.00', '22');
        $this->iaIdentifica(['shirley teresinha' => ['SIRLEI TEREZINHA MARION CEOLIN'], 'Shirley Teresinha' => ['SIRLEI TEREZINHA MARION CEOLIN']]);

        $conversa = app(ConversaEmissorVirtual::class);
        $r = $conversa->simular($this->empresa, $this->admin->id, 'quais as notas emitidas para Shirley Teresinha este mês?');
        $this->assertStringContainsString('para SIRLEI TEREZINHA MARION CEOLIN', $r['respostas'][0]);
        $this->assertStringContainsString('300,00', $r['respostas'][0]);
        $this->assertStringNotContainsString('350,00', $r['respostas'][0]);

        // PDF de cliente deduzido: mostra a nota, não envia direto.
        $r = $conversa->simular($this->empresa, $this->admin->id, 'PDF da Shirley Teresinha');
        $this->assertStringContainsString('nº 21', $r['respostas'][0]);
        $this->assertStringContainsString('Envie *PDF* e o número', $r['respostas'][0]);
    }

    public function test_mensagem_nao_entendida_orienta_e_na_segunda_oferece_o_escritorio(): void
    {
        $this->enviar('vocês sabem se vai chover amanhã');
        $this->assertStringContainsString('envie o nome completo ou o CPF/CNPJ do cliente e o valor', $this->ultimaResposta());
        $this->assertStringNotContainsString('falar com alguém', $this->ultimaResposta());
        $this->enviar('mas será que vai chover');
        $this->assertStringContainsString('escreva *falar com alguém*', $this->ultimaResposta());
        $this->enviar('ajuda');
        $this->enviar('mas será que vai chover');
        $this->assertStringNotContainsString('falar com alguém', $this->ultimaResposta(), 'Só na segunda vez seguida.');
        $this->assertSame(0, Solicitacao::query()->count());
    }

    public function test_cancelar_logo_apos_emitir_explica_como_cancelar_a_nota(): void
    {
        $nota = $this->notaEmitida($this->empresa, $this->maria, '350.00', '15');
        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('sim');
        $this->enviar('cancelar');
        $this->assertStringContainsString('já foi encaminhado ao escritório', $this->ultimaResposta());

        $this->solicitacao()->forceFill(['estado' => 'emitindo'])->save();
        $this->enviar('cancelar');
        $this->assertStringContainsString('está sendo emitida', $this->ultimaResposta());

        Solicitacao::query()->whereKey($this->solicitacao()->id)->update(['estado' => 'emitida', 'nota_id' => $nota->id]);
        $this->enviar('cancelar');
        $this->assertStringContainsString('A nota nº 15 (Maria Oliveira, R$ 350,00) já foi emitida.', $this->ultimaResposta());
        $this->assertStringContainsString('envie *cancelar nota 15*', $this->ultimaResposta());
        $this->assertSame(0, PedidoCancelamento::daEmpresa($this->empresa)->count(), 'Só orienta: nada é cancelado.');
        $this->enviar('não');
        $this->assertSame(EscritorioEmissorVirtual::CONVITE, $this->ultimaResposta());
    }

    public function test_leitura_do_nome_solto(): void
    {
        $i = new \App\Services\EmissorVirtual\InterpretadorMensagem;
        foreach (['valdecir' => 'valdecir', 'Valdecir Dal Ongaro 350' => 'Valdecir Dal Ongaro', 'nota Valdecir R$ 350,00' => 'Valdecir', 'é a Maria' => 'Maria',
            'São José Materiais Ltda, 1.200,00' => 'São José Materiais Ltda', 'João da Silva, CPF 529.982.247-25' => 'João da Silva'] as $texto => $nome) {
            $this->assertSame($nome, $i->nomeSolto($texto), $texto);
        }
        foreach (['350', 'CPF 529.982.247-25', 'não sei', 'kkkk', 'valdecir?', 'manda o boleto', 'consulta de rotina 350', 'boa tarde pessoal', 'trezentos reais', 'mensalidade de dezembro'] as $texto) {
            $this->assertNull($i->nomeSolto($texto, ['consulta']), $texto);
        }
        $this->assertTrue($i::nomeParecido('Valdeci Dalongaro', 'VALDECIR DAL ONGARO'));
        $this->assertTrue($i::nomeParecido('Jose Pereria', 'José Pereira'));
        $this->assertFalse($i::nomeParecido('Valdecir Souza', 'Valdecir Dal Ongaro'));
        $this->assertFalse($i::nomeParecido('Ana', 'Ivo Santos'));
    }

    public function test_sem_o_documento_explica_e_oferece_o_escritorio_com_o_pedido_aberto(): void
    {
        $this->enviar('valdecir');
        $this->enviar('não sei o cpf dele');
        $this->assertStringContainsString('preciso do CPF ou CNPJ', $this->ultimaResposta());
        $this->assertStringContainsString('*falar com alguém*', $this->ultimaResposta());
        $s = $this->solicitacao();
        $this->assertSame('coletando', $s->estado);
        $this->assertSame('documento', $s->dados['aguardando']);
        $this->assertSame('valdecir', $s->dados['nome_busca']);
        $this->enviar('Maria Oliveira');
        $this->assertSame('Qual é o valor da nota?', $this->ultimaResposta(), 'O pedido segue de onde parou.');

        $i = new \App\Services\EmissorVirtual\InterpretadorMensagem;
        foreach (['não tenho aqui', 'ainda não tenho o CNPJ', 'estou sem o cpf', 'Não lembro'] as $texto) {
            $this->assertTrue($i->semDocumento($texto), $texto);
        }
        foreach (['Valdecir Souza', 'não sei o cpf, valor 350', 'não', 'cpf 529.982.247-25'] as $texto) {
            $this->assertFalse($i->semDocumento($texto), $texto);
        }
    }

    public function test_nome_em_minusculas_vai_com_iniciais_maiusculas_para_o_cadastro(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->mock(ConsultaCepNfse::class, fn ($m) => $m->shouldReceive('consultar')->andReturn(['logradouro' => 'Rua do Acampamento', 'bairro' => 'Centro', 'ibge' => '4316907', 'uf' => 'RS']));
        foreach (['valdecir dal ongaro', '11.222.333/0001-81', '150', '97010-000', '45'] as $texto) {
            $this->enviar($texto);
        }
        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertSame('Valdecir Dal Ongaro', $s->resumo['novo_tomador']['nome']);
        $this->assertStringContainsString('Tomador: Valdecir Dal Ongaro', $this->ultimaResposta());

        foreach (['joão da silva e souza' => 'João da Silva e Souza', 'móveis élan ltda' => 'Móveis Élan Ltda', 'padaria central me' => 'Padaria Central ME',
            'iFood Serviços' => 'iFood Serviços', 'PIONEIRA LTDA' => 'PIONEIRA LTDA'] as $digitado => $esperado) {
            $this->assertSame($esperado, \App\Services\EmissorVirtual\InterpretadorMensagem::nomeParaCadastro($digitado));
        }
    }

    public function test_apresentacao_do_escritorio_sai_sem_o_convite_quando_o_pedido_ja_veio(): void
    {
        $casos = [
            'Olá! Aqui é o *Emissor Virtual Exemplo*, aguardo as informações para emitir a nota.' => 'Olá! Aqui é o *Emissor Virtual Exemplo*.',
            "Olá! Aqui é a equipe de notas.\nEnvie os dados do cliente." => 'Olá! Aqui é a equipe de notas.',
            'Olá! Aqui é a equipe de notas. Envie *ajuda* para ver as opções.' => 'Olá! Aqui é a equipe de notas. Envie *ajuda* para ver as opções.',
            'Aguardo as informações da nota.' => 'Aguardo as informações da nota.',
        ];
        foreach ($casos as $texto => $esperado) {
            \App\Models\EmissorVirtual\Escritorio::withoutGlobalScopes()->updateOrCreate(['empresa_operadora_id' => $this->operadora->id], ['mensagem_saudacao' => $texto]);
            $this->assertSame($esperado, EscritorioEmissorVirtual::apresentacao($this->operadora->id, comPedido: true));
            $this->assertSame($texto, EscritorioEmissorVirtual::saudacao($this->operadora->id), 'A resposta a "oi" não muda.');
        }
    }

    public function test_cep_sem_rua_e_bairro_pergunta_ao_solicitante_so_quando_o_endereco_e_exigido(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->mock(ConsultaCepNfse::class, fn ($m) => $m->shouldReceive('consultar')->andReturnUsing(fn ($cep) => preg_replace('/\D/', '', (string) $cep) === '97010000'
            ? ['logradouro' => 'Rua do Acampamento', 'bairro' => 'Centro', 'ibge' => '4316907', 'uf' => 'RS'] : ['logradouro' => '', 'bairro' => '', 'ibge' => '4302105', 'uf' => 'RS']));
        $this->enviar('CNPJ 11.222.333/0001-81, 100');
        $this->enviar('Empresa Cliente Ltda');
        $this->enviar('95700-000');
        $this->assertStringContainsString('Qual é a rua', $this->ultimaResposta());
        $this->enviar('não sei');
        $this->assertStringContainsString('exige o endereço completo', $this->ultimaResposta());
        $this->assertSame('logradouro', $this->solicitacao()->dados['aguardando']);
        $this->enviar('rua 7 de setembro');
        $this->assertStringContainsString('bairro', $this->ultimaResposta());
        $this->enviar('são roque');
        $this->assertStringContainsString('número do endereço', $this->ultimaResposta());
        $this->enviar('120');
        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertEquals(100, (float) $s->resumo['valor'], 'Números da rua não viram valor.');
        $this->assertArrayNotHasKey('referencia', $s->dados, '"Setembro" na rua não vira mês de referência.');
        $e = $s->resumo['novo_tomador']['endereco'];
        $this->assertSame(['Rua 7 de Setembro', 'São Roque', '120', '4302105'], [$e['logradouro'], $e['bairro'], $e['numero'], $e['codigo_municipio_ibge']]);

        $this->enviar('o bairro é Cidade Alta');
        $s->refresh();
        $this->assertSame(['aguardando_confirmacao', 'Cidade Alta'], [$s->estado, $s->resumo['novo_tomador']['endereco']['bairro']]);
        $this->enviar('cancelar');

        // Tudo em uma mensagem, e CEP corrigido no lugar da resposta.
        foreach (['CNPJ 11.222.333/0001-81, 100', 'Empresa Cliente Ltda', '95700-000', 'Av. Rio Branco, 45, Centro'] as $texto) {
            $this->enviar($texto);
        }
        $e = $this->solicitacao()->resumo['novo_tomador']['endereco'];
        $this->assertSame(['Av. Rio Branco', '45', 'Centro'], [$e['logradouro'], $e['numero'], $e['bairro']]);
        $this->enviar('cancelar');
        foreach (['CNPJ 11.222.333/0001-81, 100', 'Empresa Cliente Ltda', '95700-000', 'errei, o CEP é 97010-000', '9'] as $texto) {
            $this->enviar($texto);
        }
        $e = $this->solicitacao()->resumo['novo_tomador']['endereco'];
        $this->assertSame(['Rua do Acampamento', '4316907', '9'], [$e['logradouro'], $e['codigo_municipio_ibge'], $e['numero']]);
        $this->enviar('cancelar');

        // Combinação que dispensa o endereço: nada é perguntado.
        $this->perfilTributario($this->empresa, $this->servico->id, ['iss_retido' => 'nao', 'ibscbs' => 'dispensado']);
        $this->enviar('CNPJ 11.222.333/0001-81, 100');
        $this->enviar('Empresa Cliente Ltda');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->assertSame([], $this->solicitacao()->resumo['novo_tomador']['endereco']);
    }

    public function test_leitura_da_rua_separa_numero_e_bairro_sem_quebrar_nomes_com_numero(): void
    {
        $i = new \App\Services\EmissorVirtual\InterpretadorMensagem;
        foreach ([
            'Avenida Rio Branco 1234' => ['logradouro' => 'Avenida Rio Branco', 'numero' => '1234'],
            'Rua 15' => ['logradouro' => 'Rua 15'],
            'Rodovia BR 287' => ['logradouro' => 'Rodovia BR 287'],
            'Rua das Flores, s/n - bairro Camobi' => ['logradouro' => 'Rua das Flores', 'numero' => 'S/N', 'bairro' => 'Camobi'],
            'Rua das Flores nº 12, apto 302, Centro' => ['logradouro' => 'Rua das Flores', 'numero' => '12', 'complemento' => 'apto 302', 'bairro' => 'Centro'],
        ] as $texto => $esperado) {
            $this->assertEquals($esperado, $i->enderecoDigitado($texto, 'logradouro'), $texto);
        }
        foreach (['o valor é 380', 'CEP 97010-000', '120', 'qual rua?', 'não sei'] as $texto) {
            $this->assertNull($i->enderecoDigitado($texto, 'logradouro'), $texto);
        }
        $this->assertSame(['bairro' => 'Camobi'], $i->enderecoDigitado('é no bairro Camobi', 'bairro'));
        $this->assertSame(['logradouro' => 'Rua Sete de Setembro'], $i->correcaoEndereco('a rua é sete de setembro'));
    }

    public function test_canceladas_na_consulta_e_filtro_e_nao_pedido_de_cancelamento(): void
    {
        $this->notaEmitida($this->empresa, $this->maria, '350.00', '15');
        $this->notaEmitida($this->empresa, $this->maria, '120.00', '16');
        $this->enviar('quais notas foram canceladas neste mês?');
        $this->assertStringContainsString('foi cancelada', $this->ultimaResposta());
        $this->assertStringContainsString('Nenhuma', $this->ultimaResposta());
        $this->notaEmitida($this->empresa, $this->maria, '7.00', '17', ['cancelamento' => ['estado' => 'cancelada']]);

        $this->enviar('pdf da nota 15');
        $this->enviar('preciso do total do mês, sem as notas canceladas');
        $this->assertStringContainsString('sem as canceladas: 2 notas, total R$ 470,00', $this->ultimaResposta());
        $this->assertStringNotContainsString('cancelar nota', $this->ultimaResposta());

        $this->enviar('lista das notas deste mês sem as canceladas');
        $this->assertStringContainsString('nº 15', $this->ultimaResposta());
        $this->assertStringNotContainsString('nº 17', $this->ultimaResposta());
        $this->enviar('quais notas foram canceladas neste mês?');
        $this->assertStringContainsString('1 nota, soma R$ 7,00', $this->ultimaResposta());
        $this->assertStringContainsString('nº 17', $this->ultimaResposta());
        $this->assertStringNotContainsString('nº 15', $this->ultimaResposta());
        $this->enviar('notas do mês');
        $this->assertStringContainsString('2 notas, total R$ 470,00', $this->ultimaResposta());
        $this->assertStringNotContainsString('cancelada', $this->ultimaResposta(), 'Sem citar canceladas, só as válidas.');
        $this->enviar('notas do mês com as canceladas');
        $this->assertStringContainsString('(1 cancelada, fora do total)', $this->ultimaResposta());
        $this->assertStringContainsString('nº 17', $this->ultimaResposta());
        $this->assertSame(0, PedidoCancelamento::query()->count());

        $i = new \App\Services\EmissorVirtual\InterpretadorMensagem;
        foreach (['notas canceladas' => 'so', 'total do mês sem cancelamentos' => 'sem', 'notas do mês que não foram canceladas' => 'sem', 'e sem as canceladas?' => 'sem',
            'total do mês com as canceladas' => 'todas', 'notas do mês' => 'validas'] as $texto => $filtro) {
            $this->assertSame($filtro, $i->consultaNotas($texto)['canceladas'] ?? null, $texto);
        }
        foreach (['cancelar nota 15' => 'cancelar_nota', 'cancela essa nota' => 'cancelar_ambiguo', 'preciso cancelar as notas do mês' => 'cancelar_ambiguo',
            'as notas do mês precisam ser canceladas' => 'cancelar_ambiguo', 'as notas 15 e 16 têm que ser canceladas' => 'cancelar_ambiguo'] as $texto => $intencao) {
            $this->assertSame($intencao, $i->intencao($texto), $texto);
        }
    }

    public function test_consulta_de_notas_por_data_e_periodo(): void
    {
        $i = new \App\Services\EmissorVirtual\InterpretadorMensagem;
        $agora = \Illuminate\Support\Carbon::parse('2026-12-30 10:00');
        foreach ([
            'notas do dia 15/12' => ['2026-12-15', '2026-12-15'], 'notas do dia 15' => ['2026-12-15', '2026-12-15'], 'notas do dia 31' => null,
            'notas do dia 15 de novembro' => ['2026-11-15', '2026-11-15'], 'notas do dia 15 do mês passado' => ['2026-11-15', '2026-11-15'],
            'notas de 01/12 a 15/12' => ['2026-12-01', '2026-12-15'], 'notas entre 01/12 e 15/12' => ['2026-12-01', '2026-12-15'],
            'notas de 01/12 a 31/12' => ['2026-12-01', '2026-12-30'], 'notas do dia 10 ao dia 20' => ['2026-12-10', '2026-12-20'],
            'notas de 1 a 15 de dezembro' => ['2026-12-01', '2026-12-15'], 'notas de janeiro a março' => ['2026-01-01', '2026-03-31'],
            'notas de novembro de 2025 a janeiro de 2026' => ['2025-11-01', '2026-01-31'], 'notas desde 01/12' => ['2026-12-01', '2026-12-30'],
            'notas a partir de novembro' => ['2026-11-01', '2026-12-30'], 'total dos últimos 3 meses' => ['2026-09-30', '2026-12-30'],
            'me manda a lista das notas deste mês' => ['2026-12-01', '2026-12-30'], 'notas de novembro' => ['2026-11-01', '2026-11-30'],
        ] as $texto => $esperado) {
            $c = $i->consultaNotas($texto, $agora);
            $this->assertSame($esperado, $c ? [$c['inicio']->toDateString(), $c['fim']->toDateString()] : null, $texto);
            $this->assertNull($c['cliente'] ?? null, $texto);
        }
        foreach (['nota de 350 para a Maria', 'notas 350', 'faz uma nota para a Maria', 'preciso de uma nota para a Maria', 'notas para a Maria'] as $texto) {
            $this->assertNull($i->consultaNotas($texto, $agora), $texto);
        }
    }

    public function test_consulta_de_notas_de_um_cliente(): void
    {
        $joao = app(PreparacaoNfse::class)->salvarTomador($this->empresa->id, null, ['documento' => '11144477735', 'nome' => 'João Pereira', 'ativo' => true]);
        $this->notaEmitida($this->empresa, $this->maria, '350.00', '15');
        $this->notaEmitida($this->empresa, $joao, '120.00', '16');
        $this->notaEmitida($this->empresa, $joao, '7.00', '17', ['cancelamento' => ['estado' => 'cancelada']]);
        $this->notaEmitida($this->empresa, $joao, '90.00', '9', [], now()->startOfMonth()->subDays(20)->toDateTimeString());

        $this->enviar('notas do João deste mês');
        $this->assertStringContainsString('Notas emitidas para João Pereira em', $this->ultimaResposta());
        $this->assertStringContainsString('1 nota, total R$ 120,00', $this->ultimaResposta());
        $this->assertStringNotContainsString('Maria', $this->ultimaResposta());
        foreach (['notas do João', 'lista de notas do cliente João Pereira', 'notas do CPF 111.444.777-35'] as $texto) {
            $this->enviar($texto);
            $this->assertStringContainsString('para João Pereira nos últimos 12 meses: 2 notas, total R$ 210,00', $this->ultimaResposta(), $texto);
        }
        $this->enviar('quanto faturei para o João este mês, com as canceladas?');
        $this->assertStringContainsString('1 nota, total R$ 120,00 (1 cancelada, fora do total)', $this->ultimaResposta());
        $this->enviar('notas do Carlos deste mês');
        $this->assertStringContainsString('Não encontrei o cliente "carlos"', $this->ultimaResposta());
        $this->enviar('notas do Joao Pereyra');
        $this->assertStringContainsString('• João Pereira', $this->ultimaResposta());
        $this->enviar('notas canceladas do João');
        $this->assertStringContainsString('1 nota, soma R$ 7,00', $this->ultimaResposta());
        $this->assertSame(0, Solicitacao::query()->count(), 'Consulta não abre pedido.');
    }
}
