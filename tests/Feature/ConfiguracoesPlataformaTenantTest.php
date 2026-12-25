<?php

namespace Tests\Feature;

use App\Livewire\Plataforma\ConfiguracoesPlataforma;
use App\Models\ConfiguracaoPlataforma;
use App\Models\EmissorVirtual\Canal;
use App\Models\EmpresasOperadora;
use App\Models\User;
use App\Services\EmissorVirtual\LiberacaoEmissorVirtual;
use App\Services\EmissorVirtual\TransporteWhatsapp;
use App\Services\Plataforma\CredenciaisPlataforma;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class ConfiguracoesPlataformaTenantTest extends TestCase
{
    use DatabaseTransactions;

    private User $superAdmin;

    private object $whatsapp;

    protected function setUp(): void
    {
        parent::setUp();
        ConfiguracaoPlataforma::query()->delete();
        $this->superAdmin = User::factory()->create(['empresa_operadora_id' => null, 'role' => 'super_admin', 'ativo' => true]);
        $this->whatsapp = new class implements TransporteWhatsapp {
            public array $webhooks = [];
            public bool $falhar = false;
            public function conectar($canal): ?string { return null; }
            public function configurarWebhook($canal): void { if ($this->falhar) { throw new \RuntimeException('x'); } $this->webhooks[] = $canal->id; }
            public function estado($canal): array { return ['estado' => 'open', 'numero' => null]; }
            public function desconectar($canal): void {}
            public function enviarTexto($canal, string $numero, string $texto): ?string { return null; }
            public function enviarDocumento($canal, string $numero, string $base64, string $nomeArquivo, string $legenda): ?string { return null; }
            public function baixarMidia($canal, array $dados): ?array { return null; }
        };
        $this->app->instance(TransporteWhatsapp::class, $this->whatsapp);
    }

    public function test_superadmin_cadastra_troca_e_revoga_chave_criptografada(): void
    {
        $this->actingAs($this->superAdmin);
        Livewire::test(ConfiguracoesPlataforma::class)
            ->call('abrirTroca', CredenciaisPlataforma::IA_CLAUDE)
            ->set('novaChave', 'sk-ant-chave-primeira-1234')
            ->call('salvarChave')
            ->assertSet('editando', null)
            ->assertSee('termina em •••• 1234')
            ->assertDontSee('sk-ant-chave-primeira');

        $registro = ConfiguracaoPlataforma::query()->where('chave', CredenciaisPlataforma::IA_CLAUDE)->first();
        $this->assertNotSame('sk-ant-chave-primeira-1234', $registro->getRawOriginal('valor'));
        $this->assertArrayNotHasKey('valor', $registro->toArray());
        $this->assertSame($this->superAdmin->id, $registro->atualizado_por);
        $credenciais = app(CredenciaisPlataforma::class);
        $this->assertSame('sk-ant-chave-primeira-1234', $credenciais->chaveIa('claude'));

        Livewire::test(ConfiguracoesPlataforma::class)
            ->call('abrirTroca', CredenciaisPlataforma::IA_CLAUDE)->set('novaChave', 'curta')->call('salvarChave')->assertHasErrors('novaChave')
            ->set('novaChave', 'sk-ant-chave-segunda-9876')->call('salvarChave')->assertHasNoErrors();
        $this->assertSame('sk-ant-chave-segunda-9876', $credenciais->chaveIa('claude'));

        Livewire::test(ConfiguracoesPlataforma::class)->call('revogar', CredenciaisPlataforma::IA_CLAUDE)->assertSee('Não cadastrada');
        $this->assertSame('', $credenciais->chaveIa('claude'));
        $this->assertSame('', $credenciais->chaveIa('gemini'));
    }

    public function test_chave_do_env_nao_e_usada(): void
    {
        config(['emissor_virtual.ia.claude_api_key' => 'chave-no-env', 'emissor_virtual.webhook_secret' => 'segredo-no-env']);
        $credenciais = app(CredenciaisPlataforma::class);
        $this->assertSame('', $credenciais->chaveIa('claude'));
        $this->assertFalse($credenciais->tokenWebhookValido('ev-teste', 'segredo-no-env'));
        $this->postJson(route('webhooks.emissor-virtual'), ['instance' => 'ev-teste'], ['x-emissor-virtual-token' => 'segredo-no-env'])->assertStatus(401);
    }

    public function test_somente_superadmin_acessa(): void
    {
        $operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        $admin = User::factory()->create(['empresa_operadora_id' => $operadora->id, 'role' => 'admin', 'ativo' => true]);
        $this->actingAs($admin)->get(route('plataforma.configuracoes'))->assertForbidden();
        Livewire::actingAs($admin)->test(ConfiguracoesPlataforma::class)->assertForbidden();
        $this->actingAs($this->superAdmin)->get(route('plataforma.configuracoes'))->assertOk()->assertSee('Configurações da plataforma');
    }

    public function test_segredo_do_webhook_e_gerado_trocado_e_reaplicado_com_tolerancia(): void
    {
        $credenciais = app(CredenciaisPlataforma::class);
        $primeiro = $credenciais->segredoWebhook();
        $this->assertSame(64, strlen($primeiro));
        $this->assertSame($primeiro, $credenciais->segredoWebhook());

        $operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        LiberacaoEmissorVirtual::definir($operadora->id, 'rascunho', null, null);
        $canal = Canal::withoutGlobalScopes()->create(['empresa_operadora_id' => $operadora->id, 'escopo' => 'operadora', 'nome_instancia' => 'ev-teste', 'estado' => 'conectado']);

        $this->actingAs($this->superAdmin);
        $tokenAntigo = $credenciais->tokenWebhook('ev-teste');
        Livewire::test(ConfiguracoesPlataforma::class)->call('gerarNovoSegredo')->assertSee('aplicado a 1 número');
        $this->assertSame([$canal->id], $this->whatsapp->webhooks);
        $novo = $credenciais->segredoWebhook();
        $this->assertNotSame($primeiro, $novo);
        $token = $credenciais->tokenWebhook('ev-teste');
        $this->assertNotSame($novo, $token, 'O token enviado ao WhatsApp é derivado, nunca o segredo.');
        $this->assertTrue($credenciais->tokenWebhookValido('ev-teste', $token));
        $this->assertTrue($credenciais->tokenWebhookValido('ev-teste', $tokenAntigo));
        $this->assertFalse($credenciais->tokenWebhookValido('ev-outro-escritorio', $token), 'O token de um número não vale para outro.');
        $this->assertFalse($credenciais->tokenWebhookValido('ev-teste', $novo));
        $this->postJson(route('webhooks.emissor-virtual'), ['instance' => 'ev-teste'], ['x-emissor-virtual-token' => $token])->assertOk();
        $this->postJson(route('webhooks.emissor-virtual'), ['instance' => 'ev-outro'], ['x-emissor-virtual-token' => $token])->assertStatus(401);

        $this->travel(CredenciaisPlataforma::TOLERANCIA_SEGREDO_ANTERIOR_MINUTOS + 1)->minutes();
        $this->assertFalse($credenciais->tokenWebhookValido('ev-teste', $tokenAntigo));

        $antesDoVazamento = $credenciais->tokenWebhook('ev-teste');
        Livewire::test(ConfiguracoesPlataforma::class)->call('gerarNovoSegredo', true);
        $this->assertFalse($credenciais->tokenWebhookValido('ev-teste', $antesDoVazamento), 'Invalidar agora não deixa tolerância.');

        $this->whatsapp->falhar = true;
        Livewire::test(ConfiguracoesPlataforma::class)->call('gerarNovoSegredo')->assertSee('não foram reconfigurados');
    }

    public function test_superadmin_libera_escritorio_sem_env_e_escolhe_emissao_real(): void
    {
        $operadora = EmpresasOperadora::factory()->create(['ativo' => true, 'razao_social' => 'Contabilidade Cliente Novo Ltda', 'nome_fantasia' => 'Contabilidade Cliente Novo']);
        $this->assertFalse(LiberacaoEmissorVirtual::habilitado($operadora->id), 'Escritório novo começa desligado.');
        config(['emissor_virtual.habilitado' => true, 'emissor_virtual.emissao_real' => true]);
        $this->assertFalse(LiberacaoEmissorVirtual::habilitado($operadora->id), 'Variáveis de servidor não ligam o módulo.');

        $this->actingAs($this->superAdmin);
        Livewire::test(ConfiguracoesPlataforma::class)->assertSee('Contabilidade Cliente Novo')
            ->call('abrirEscritorio', $operadora->id)->assertSet('modoEscritorio', 'desligado')
            ->set('modoEscritorio', 'emissao_real')->assertSee('passam a emitir notas reais')
            ->set('limiteIaEscritorio', '50')->call('salvarEscritorio')
            ->assertSet('escritorioId', null)->assertSee('Emissão real no portal');
        $this->assertTrue(LiberacaoEmissorVirtual::emissaoReal($operadora->id));
        $this->assertSame(50, LiberacaoEmissorVirtual::limiteIaDiario($operadora->id));

        Livewire::test(ConfiguracoesPlataforma::class)->call('abrirEscritorio', $operadora->id)
            ->set('modoEscritorio', 'qualquer')->call('salvarEscritorio')->assertHasErrors('modoEscritorio')
            ->set('modoEscritorio', 'rascunho')->set('limiteIaEscritorio', '')->call('salvarEscritorio')->assertHasNoErrors();
        $this->assertTrue(LiberacaoEmissorVirtual::habilitado($operadora->id));
        $this->assertFalse(LiberacaoEmissorVirtual::emissaoReal($operadora->id));
        $this->assertSame(LiberacaoEmissorVirtual::LIMITE_IA_PADRAO, LiberacaoEmissorVirtual::limiteIaDiario($operadora->id));

        $outra = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->assertFalse(LiberacaoEmissorVirtual::habilitado($outra->id), 'A liberação é de cada escritório.');
        $admin = User::factory()->create(['empresa_operadora_id' => $outra->id, 'role' => 'admin', 'ativo' => true]);
        Livewire::actingAs($admin)->test(ConfiguracoesPlataforma::class)->assertForbidden();
    }

    public function test_modo_ia_por_escritorio_e_independente_da_liberacao_fiscal(): void
    {
        $operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        $outra = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->actingAs($this->superAdmin);
        $this->assertSame('desligada', LiberacaoEmissorVirtual::iaCaminho($operadora->id));

        $tela = Livewire::test(ConfiguracoesPlataforma::class)->call('abrirEscritorio', $operadora->id)
            ->assertSet('iaCaminhoEscritorio', 'desligada')
            ->set('modoEscritorio', 'rascunho')->set('iaCaminhoEscritorio', 'sombra')->call('salvarEscritorio')
            ->assertHasNoErrors()->assertSee('Sombra (só registra)');
        $this->assertSame('sombra', LiberacaoEmissorVirtual::iaCaminho($operadora->id));
        $this->assertSame('desligada', LiberacaoEmissorVirtual::iaCaminho($outra->id));
        $this->assertFalse(LiberacaoEmissorVirtual::emissaoReal($operadora->id));

        $tela->call('abrirEscritorio', $operadora->id)->assertSet('iaCaminhoEscritorio', 'sombra')
            ->set('iaCaminhoEscritorio', 'invalida')->set('modoEscritorio', 'emissao_real')->call('salvarEscritorio')
            ->assertHasErrors('iaCaminhoEscritorio');
        $this->assertSame('sombra', LiberacaoEmissorVirtual::iaCaminho($operadora->id));
        $this->assertFalse(LiberacaoEmissorVirtual::emissaoReal($operadora->id));

        $tela->set('modoEscritorio', 'rascunho')->set('iaCaminhoEscritorio', 'ligada')->call('salvarEscritorio')->assertHasNoErrors();
        $this->assertSame('ligada', LiberacaoEmissorVirtual::iaCaminho($operadora->id));
        $tela->call('abrirEscritorio', $operadora->id)->set('iaCaminhoEscritorio', 'desligada')->call('salvarEscritorio')->assertHasNoErrors();
        $this->assertSame('desligada', LiberacaoEmissorVirtual::iaCaminho($operadora->id));
    }

    public function test_endereco_de_recebimento_e_definido_na_tela_e_reaplicado(): void
    {
        $credenciais = app(CredenciaisPlataforma::class);
        $this->assertSame(route('webhooks.emissor-virtual'), $credenciais->urlWebhook());
        $operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        $canal = Canal::withoutGlobalScopes()->create(['empresa_operadora_id' => $operadora->id, 'escopo' => 'operadora', 'nome_instancia' => 'ev-url', 'estado' => 'conectado']);
        $this->actingAs($this->superAdmin);
        Livewire::test(ConfiguracoesPlataforma::class)->call('abrirUrl')
            ->set('urlWebhook', 'ftp://errado')->call('salvarUrl')->assertHasErrors('urlWebhook')
            ->set('urlWebhook', 'http://app:8000/webhooks/emissor-virtual')->call('salvarUrl')->assertHasNoErrors()
            ->assertSee('aplicado a 1 número');
        $this->assertSame('http://app:8000/webhooks/emissor-virtual', $credenciais->urlWebhook());
        $this->assertSame([$canal->id], $this->whatsapp->webhooks);
        Livewire::test(ConfiguracoesPlataforma::class)->call('abrirUrl')->set('urlWebhook', '')->call('salvarUrl');
        $this->assertSame(route('webhooks.emissor-virtual'), $credenciais->urlWebhook());
    }

    public function test_webhook_de_escritorio_desligado_e_descartado(): void
    {
        $operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        Canal::withoutGlobalScopes()->create(['empresa_operadora_id' => $operadora->id, 'escopo' => 'operadora', 'nome_instancia' => 'ev-desligado', 'estado' => 'conectado']);
        $token = app(CredenciaisPlataforma::class)->tokenWebhook('ev-desligado');
        $payload = ['event' => 'messages.upsert', 'instance' => 'ev-desligado', 'data' => [
            'key' => ['remoteJid' => '5555991112222@s.whatsapp.net', 'fromMe' => false, 'id' => 'X1'], 'message' => ['conversation' => 'oi']]];
        $this->postJson(route('webhooks.emissor-virtual'), $payload, ['x-emissor-virtual-token' => $token])->assertOk()->assertJson(['aceitas' => 0]);
        $this->assertSame(0, \App\Models\EmissorVirtual\Mensagem::withoutGlobalScopes()->where('empresa_operadora_id', $operadora->id)->count());
    }
}
