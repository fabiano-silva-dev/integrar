<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Servico;
use App\Models\User;
use App\Services\AcessoEmpresas;
use App\Services\EmissorVirtual\AutorizacaoEmissorVirtual;
use App\Services\EmissorVirtual\ConfiguracaoEmissorVirtual;
use App\Services\EmissorVirtual\NumeroWhatsapp;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class EmissorVirtualConfiguracaoTenantTest extends TestCase
{
    use DatabaseTransactions;

    private EmpresasOperadora $operadora;
    private Empresa $empresa;
    private User $admin;
    private Servico $servico;
    private ConfiguracaoEmissorVirtual $config;

    protected function setUp(): void
    {
        parent::setUp();
        $this->operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'rascunho', null, null);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'ativo' => true]);
        $this->admin = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'admin', 'ativo' => true]);
        $this->actingAs($this->admin);
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true]);
        $this->servico = $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'S1', 'nome' => 'Consulta', 'descricao' => 'Consulta', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);
        $this->config = app(ConfiguracaoEmissorVirtual::class);
    }

    private function dados(array $extra = []): array
    {
        return array_merge([
            'nome_atendimento' => 'Clínica', 'contexto' => 'Somos uma clínica.', 'servicos_permitidos' => [$this->servico->id],
            'servico_padrao_id' => $this->servico->id, 'aliases_servicos' => [['alias' => 'Consulta', 'servico_id' => $this->servico->id]],
            'complemento_descricao' => 'nao', 'responsavel_id' => $this->admin->id,
        ], $extra);
    }

    public function test_libera_e_retira_cancelamento_pela_tela_do_numero_autorizado(): void
    {
        $remetente = $this->config->adicionarRemetente($this->empresa->id, '5555991234567', 'Recepção', $this->admin->id);
        $this->assertFalse($remetente->refresh()->pode_cancelar_nfse);
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Livewire\Livewire::test(\App\Livewire\Nfse\EmissorVirtualConfiguracao::class)
            ->assertSee('Liberar cancelamento')
            ->call('definirCancelamentoRemetente', $remetente->id, true)->assertHasNoErrors()
            ->assertSee('Pode cancelar NFS-e pelo WhatsApp')->assertSee('Retirar cancelamento')
            ->call('definirCancelamentoRemetente', $remetente->id, false)->assertHasNoErrors()
            ->assertDontSee('Pode cancelar NFS-e pelo WhatsApp');
        $this->assertFalse($remetente->refresh()->pode_cancelar_nfse);
    }

    public function test_responsavel_operador_nao_pode_ser_usado_para_cancelamento_direto(): void
    {
        $operador = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'operador', 'ativo' => true]);
        $remetente = $this->config->adicionarRemetente($this->empresa->id, '5555991234567', 'Recepção', $operador->id);
        $this->expectException(ValidationException::class);
        $this->config->definirCancelamentoRemetente($this->empresa->id, $remetente->id, true);
    }

    public function test_recusa_descricao_sem_texto_no_servico_e_no_emissor(): void
    {
        try {
            app(PreparacaoNfse::class)->salvarServico($this->empresa->id, $this->servico->id,
                array_merge($this->servico->toArray(), ['descricao' => '...']));
            $this->fail('Descrição sem texto aceita.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('descricao', $e->errors());
        }
        $this->expectException(ValidationException::class);
        $this->config->salvar($this->empresa->id, $this->dados(['descricao_padrao' => '. {mes}/{ano}']), null);
    }

    public function test_salva_configuracao_versionada_e_normaliza_apelidos(): void
    {
        $c = $this->config->salvar($this->empresa->id, $this->dados(), null);
        $this->assertSame(1, $c->versao);
        $this->assertFalse($c->ativo);
        $this->assertSame('consulta', $c->aliases_servicos[0]['alias']);
        $c = $this->config->salvar($this->empresa->id, $this->dados(['teto_valor' => '500.00']), 1);
        $this->assertSame(2, $c->versao);
        $this->expectException(ValidationException::class);
        $this->config->salvar($this->empresa->id, $this->dados(), 1);
    }

    public function test_recusa_servico_de_outra_empresa_e_documento_no_contexto(): void
    {
        $outra = Empresa::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'ativo' => true]);
        app(PreparacaoNfse::class)->salvarConfiguracao($outra->id, ['habilitado_preparo' => true]);
        $alheio = app(PreparacaoNfse::class)->salvarServico($outra->id, null, ['codigo' => 'X', 'nome' => 'Outro', 'descricao' => 'Outro', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);
        try {
            $this->config->salvar($this->empresa->id, $this->dados(['servicos_permitidos' => [$alheio->id], 'servico_padrao_id' => null, 'aliases_servicos' => []]), null);
            $this->fail('Serviço de outra empresa aceito.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('servicos_permitidos.0', $e->errors());
        }
        $this->expectException(ValidationException::class);
        $this->config->salvar($this->empresa->id, $this->dados(['contexto' => 'Cliente 529.982.247-25 sempre paga']), null);
    }

    public function test_ativacao_exige_prontidao_por_evidencia(): void
    {
        $this->config->salvar($this->empresa->id, $this->dados(), null);
        try {
            $this->config->ativar($this->empresa->id);
            $this->fail('Ativou sem prontidão.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Número de atendimento', $e->errors()['ativacao'][0]);
        }
        Canal::query()->create(['empresa_operadora_id' => $this->operadora->id, 'nome_instancia' => 'ev-teste-'.$this->operadora->id, 'estado' => 'conectado', 'numero' => '5555999990000']);
        $this->config->adicionarRemetente($this->empresa->id, '(55) 99111-2222', 'Recepção', $this->admin->id);
        $this->config->registrarSimulacao($this->empresa, 1);
        $this->assertTrue($this->config->ativar($this->empresa->id)->ativo);
    }

    public function test_vinculos_aceitam_variante_do_nono_digito_e_respeitam_revogacao_e_escritorio(): void
    {
        $this->config->salvar($this->empresa->id, $this->dados(), null);
        Configuracao::daEmpresa($this->empresa)->update(['ativo' => true]);
        $remetente = $this->config->adicionarRemetente($this->empresa->id, '55991112222', 'Recepção', $this->admin->id);
        $this->assertSame('5555991112222', $remetente->numero);
        $autorizacao = app(AutorizacaoEmissorVirtual::class);
        $this->assertCount(1, $autorizacao->vinculos($this->operadora->id, '555591112222'));
        $outra = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->assertCount(0, $autorizacao->vinculos($outra->id, '5555991112222'));
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'desligado', null, null);
        $this->assertCount(0, $autorizacao->vinculos($this->operadora->id, '5555991112222'));
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'rascunho', null, null);
        $this->config->revogarRemetente($this->empresa->id, $remetente->id);
        $this->assertCount(0, $autorizacao->vinculos($this->operadora->id, '5555991112222'));
    }

    public function test_responsavel_sem_acesso_a_empresa_bloqueia_vinculo(): void
    {
        $operador = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'operador', 'ativo' => true]);
        $this->config->salvar($this->empresa->id, $this->dados(), null);
        Configuracao::daEmpresa($this->empresa)->update(['ativo' => true]);
        $this->config->adicionarRemetente($this->empresa->id, '55991113333', 'Financeiro', $operador->id);
        $autorizacao = app(AutorizacaoEmissorVirtual::class);
        $this->assertCount(1, $autorizacao->vinculos($this->operadora->id, '5555991113333'));
        $operador->forceFill(['modo_acesso_empresas' => 'somente', 'versao_acesso_empresas' => 2])->save();
        $this->assertCount(0, $autorizacao->vinculos($this->operadora->id, '5555991113333'));
        $operador->forceFill(['modo_acesso_empresas' => 'todas', 'ativo' => false])->save();
        $this->assertCount(0, $autorizacao->vinculos($this->operadora->id, '5555991113333'));
    }

    public function test_responsavel_de_outro_escritorio_e_recusado(): void
    {
        $outra = EmpresasOperadora::factory()->create(['ativo' => true]);
        $estranho = User::factory()->create(['empresa_operadora_id' => $outra->id, 'role' => 'admin', 'ativo' => true]);
        $this->expectException(ValidationException::class);
        $this->config->adicionarRemetente($this->empresa->id, '55991114444', 'Estranho', $estranho->id);
    }

    public function test_usuario_sem_acesso_individual_nao_configura_empresa(): void
    {
        $gerente = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'gerente', 'ativo' => true,
            'modo_acesso_empresas' => 'exceto']);
        $gerente->empresasAcesso()->sync([$this->empresa->id]);
        $this->actingAs($gerente);
        $this->assertTrue(AcessoEmpresas::restrito());
        $this->assertThrows(fn () => $this->config->empresa($this->empresa->id));
    }

    public function test_telas_ficam_indisponiveis_com_modulo_desligado(): void
    {
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'desligado', null, null);
        $this->get(route('nfse.emissor-virtual'))->assertNotFound();
        $this->get(route('nfse.emissor-virtual.configuracao'))->assertNotFound();
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'rascunho', null, null);
        $this->withSession(['empresa_selecionada_id' => $this->empresa->id])
            ->get(route('nfse.emissor-virtual.configuracao'))->assertOk()->assertSee('Números autorizados');
        $this->get(route('nfse.emissor-virtual'))->assertOk()->assertSee('Número de atendimento do escritório');
    }

    public function test_numero_whatsapp_normaliza_e_gera_variantes(): void
    {
        $this->assertSame('5555991112222', NumeroWhatsapp::normalizar('(55) 99111-2222'));
        $this->assertSame(['5555991112222', '555591112222'], NumeroWhatsapp::variantes('5555991112222'));
        $this->assertSame(['555591112222', '5555991112222'], NumeroWhatsapp::variantes('555591112222'));
        $this->assertNull(NumeroWhatsapp::normalizar('123'));
        $this->assertSame('(55) 99111-2222', NumeroWhatsapp::formatar('5555991112222'));
    }

    private function telaConfiguracao(): \Livewire\Features\SupportTesting\Testable
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);

        return \Livewire\Livewire::test(\App\Livewire\Nfse\EmissorVirtualConfiguracao::class);
    }

    public function test_assistente_sugere_pelo_cadastro_sem_ia_e_registra_a_origem(): void
    {
        $tela = $this->telaConfiguracao()->assertSee('Não configurado')->assertSee('Sugerir apelidos pelo cadastro')
            ->call('sugerir')->assertSet('sugestao.origem', 'cadastro')->assertSee('Sugestão para revisar');
        $this->assertNull(Configuracao::query()->where('empresa_id', $this->empresa->id)->first(), 'Sugerir não grava nada.');
        $tela->call('usarSugestao')->assertSet('sugestao', null);
        $this->assertContains('consulta', array_column($tela->get('form')['aliases_servicos'], 'alias'));
        $this->assertContains((string) $this->servico->id, $tela->get('form')['servicos_permitidos']);
        $tela->set('form.responsavel_id', (string) $this->admin->id)->call('salvar')->assertHasNoErrors()
            ->assertSee('Pronto para simular');
        $config = Configuracao::query()->where('empresa_id', $this->empresa->id)->firstOrFail();
        $this->assertSame('cadastro', $config->origem['tipo']);
        $this->assertSame($this->admin->id, $config->origem['adotado_por']);
    }

    public function test_assistente_com_ia_filtra_documentos_e_servicos_de_fora(): void
    {
        app(\App\Services\Plataforma\CredenciaisPlataforma::class)->definir(\App\Services\Plataforma\CredenciaisPlataforma::IA_CLAUDE, 'chave-teste-claude', null);
        $outraEmpresa = Empresa::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'ativo' => true]);
        app(PreparacaoNfse::class)->salvarConfiguracao($outraEmpresa->id, ['habilitado_preparo' => true]);
        $estranho = app(PreparacaoNfse::class)->salvarServico($outraEmpresa->id, null, ['codigo' => 'X', 'nome' => 'Outro', 'descricao' => 'Outro', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);
        \Illuminate\Support\Facades\Http::fake(['api.anthropic.com/*' => \Illuminate\Support\Facades\Http::response(['content' => [['type' => 'text', 'text' => json_encode([
            'contexto' => 'Clientes pedem consulta pelo WhatsApp. Exemplo do CPF 529.982.247-25.',
            'apelidos' => [['apelido' => 'retorno', 'servico_id' => $this->servico->id], ['apelido' => 'pacote 10', 'servico_id' => $this->servico->id],
                ['apelido' => 'invasor', 'servico_id' => $estranho->id]],
        ])]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 50, 'output_tokens' => 30]])]);
        $tela = $this->telaConfiguracao()->assertSee('Sugerir texto e apelidos')->call('sugerir')->assertSet('sugestao.origem', 'ia');
        $sugestao = $tela->get('sugestao');
        $this->assertStringNotContainsString('529', $sugestao['contexto']);
        $this->assertSame([['alias' => 'retorno', 'servico_id' => $this->servico->id]], $sugestao['aliases']);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => ! str_contains($r->body(), '529.982') && str_contains($r->body(), 'Consulta'));
        $this->assertSame(1, \App\Models\EmissorVirtual\ConsumoIa::query()->where('modalidade', 'onboarding')->where('empresa_id', $this->empresa->id)->count());
    }

    public function test_copia_preferencias_com_previa_sem_dados_fiscais_e_respeitando_acesso(): void
    {
        $origem = Empresa::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'ativo' => true, 'razao_social' => 'Clínica Matriz']);
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarConfiguracao($origem->id, ['habilitado_preparo' => true]);
        $consultaOrigem = $preparo->salvarServico($origem->id, null, ['codigo' => 'S9', 'nome' => 'Consulta', 'descricao' => 'Consulta', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);
        $exame = $preparo->salvarServico($origem->id, null, ['codigo' => 'S8', 'nome' => 'Exame', 'descricao' => 'Exame', 'codigo_tributacao_nacional' => '040102', 'ativo' => true]);
        $this->config->salvar($origem->id, [
            'nome_atendimento' => 'Matriz', 'contexto' => 'Somos uma rede de clínicas.', 'servicos_permitidos' => [$consultaOrigem->id, $exame->id],
            'servico_padrao_id' => $consultaOrigem->id, 'aliases_servicos' => [['alias' => 'sessão', 'servico_id' => $consultaOrigem->id], ['alias' => 'exame de sangue', 'servico_id' => $exame->id]],
            'complemento_descricao' => 'obrigatorio', 'responsavel_id' => $this->admin->id, 'aceita_audio' => true, 'teto_valor' => '99.00',
        ], null);
        $outroEscritorio = EmpresasOperadora::factory()->create(['ativo' => true]);
        $alheia = Empresa::factory()->create(['empresa_operadora_id' => $outroEscritorio->id, 'ativo' => true]);

        $tela = $this->telaConfiguracao()->call('abrirCopia')->assertSee('Clínica Matriz')->set('copiarDe', (string) $alheia->id)
            ->assertSet('previaCopia', null)->assertHasErrors('copia')
            ->set('copiarDe', (string) $origem->id)->assertSee('O que muda no formulário')->assertSee('Somos uma rede de clínicas.');
        $previa = $tela->get('previaCopia');
        $this->assertSame([['alias' => 'sessão', 'servico_id' => $this->servico->id, 'servico' => 'Consulta']], $previa['aliases']);
        $this->assertSame(['exame de sangue'], $previa['sem_correspondencia']);
        $this->assertNotContains('teto_valor', array_column($previa['campos'], 'campo'));
        $tela->call('aplicarCopia')->assertSet('modalCopia', false)
            ->assertSet('form.contexto', 'Somos uma rede de clínicas.')->assertSet('form.complemento_descricao', 'obrigatorio')->assertSet('form.aceita_audio', true)
            ->assertSet('form.teto_valor', '')->assertSet('form.responsavel_id', '')
            ->set('form.responsavel_id', (string) $this->admin->id)->call('salvar')->assertHasNoErrors();
        $config = Configuracao::query()->where('empresa_id', $this->empresa->id)->firstOrFail();
        $this->assertEquals(['tipo' => 'copia', 'empresa_id' => $origem->id, 'versao' => 1], array_intersect_key($config->origem, array_flip(['tipo', 'empresa_id', 'versao'])));
        $this->assertNull($config->teto_valor);
        $this->assertSame(0, \App\Models\EmissorVirtual\Remetente::query()->where('empresa_id', $this->empresa->id)->count());

        $restrito = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'admin', 'ativo' => true, 'modo_acesso_empresas' => 'exceto']);
        \Illuminate\Support\Facades\DB::table('usuario_empresa_acessos')->insert(['user_id' => $restrito->id, 'empresa_id' => $origem->id]);
        $this->actingAs($restrito);
        $this->assertTrue(app(\App\Services\EmissorVirtual\AssistenteConfiguracaoEmissorVirtual::class)->origensParaCopia($this->empresa)->isEmpty(),
            'Sem acesso à empresa de origem, ela não é oferecida.');
    }

    public function test_mensagem_de_teste_para_numero_autorizado(): void
    {
        $fake = new class implements \App\Services\EmissorVirtual\TransporteWhatsapp {
            public array $enviadas = [];
            public function conectar($canal): ?string { return null; }
            public function configurarWebhook($canal): void {}
            public function estado($canal): array { return ['estado' => 'open', 'numero' => null]; }
            public function desconectar($canal): void {}
            public function enviarTexto($canal, string $numero, string $texto): ?string { $this->enviadas[] = [$numero, $texto]; return 't'; }
            public function enviarDocumento($canal, string $numero, string $base64, string $nomeArquivo, string $legenda): ?string { return null; }
            public function baixarMidia($canal, array $dados): ?array { return null; }
        };
        $this->app->instance(\App\Services\EmissorVirtual\TransporteWhatsapp::class, $fake);
        $this->config->salvar($this->empresa->id, $this->dados(), null);
        $remetente = $this->config->adicionarRemetente($this->empresa->id, '(55) 99111-2222', 'Recepção', $this->admin->id);
        $this->telaConfiguracao()->call('enviarTeste', $remetente->id)->assertHasErrors('teste');
        Canal::query()->create(['empresa_operadora_id' => $this->operadora->id, 'nome_instancia' => 'ev-teste-'.$this->operadora->id, 'estado' => 'conectado', 'numero' => '5555999990000']);
        $this->telaConfiguracao()->call('enviarTeste', $remetente->id)->assertHasNoErrors()->assertSee('Mensagem de teste enviada')
            ->call('enviarTeste', $remetente->id)->assertHasErrors('teste');
        $this->assertCount(1, $fake->enviadas);
        $this->assertSame('5555991112222', $fake->enviadas[0][0]);
        $this->assertStringContainsString('está autorizado', $fake->enviadas[0][1]);
    }

    public function test_erros_de_validacao_aparecem_na_tela_sem_erro_de_servidor(): void
    {
        $this->telaConfiguracao()->set('form.servicos_permitidos', [(string) $this->servico->id])->call('salvar')
            ->assertHasErrors('form.responsavel_id')->assertSee('Selecione o responsável interno.');
        $this->telaConfiguracao()->call('abrirRemetente')->set('remetente.nome', '')->call('salvarRemetente')
            ->assertHasErrors('remetente.numero')->assertSet('modalRemetente', true);
        $this->assertNull(Configuracao::query()->where('empresa_id', $this->empresa->id)->first());
    }
}
