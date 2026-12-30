<?php

namespace Tests\Feature;

use App\Jobs\AutomacaoFiscal\ExecutarAutomacaoPortalJob;
use App\Models\AgendaAutomacao;
use App\Models\AutomacaoExecucao;
use App\Models\CertificadoDigital;
use App\Models\Empresa;
use App\Models\EmpresaIntegracao;
use App\Models\EmpresaIntegracaoRecurso;
use App\Models\EmpresasOperadora;
use App\Models\PortalIntegracao;
use App\Models\User;
use App\Services\AutomacaoFiscal\EmpresaIntegracaoService;
use App\Services\Nfse\AcessoEmissaoNfse;
use App\Services\Nfse\CargaInicialNfse;
use App\Services\Nfse\PortalWebNfseRunner;
use App\Services\AutomacaoFiscal\AutomacaoExecucaoService;
use App\Services\AutomacaoFiscal\ExtratoNfseParser;
use Carbon\CarbonImmutable;
use App\Services\Nfse\OnboardingAutomacaoNfse;
use Database\Seeders\PortaisIntegracaoSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;
use App\Models\DocumentoFiscal;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Services\Nfse\CadastrosAcervoNfse;
use App\Services\Nfse\XmlAcervoNfse;
use App\Livewire\Nfse\AcervoHistorico;
use App\Livewire\Nfse\PerfisTributarios;
use App\Models\Nfse\Atividade;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\PerfilTributario;
use App\Services\Documentos\CredenciaisIaDocumentoService;
use App\Services\Nfse\AprovacaoPerfilFiscalNfse;
use App\Services\Nfse\InicioNfse;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;

class NfseOnboardingAutomacaoTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;

    private PortalIntegracao $portal;

    private mixed $filaReal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PortaisIntegracaoSeeder::class);
        $operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $operadora->id, 'cnpj' => '11222333000181', 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $operadora->id, 'role' => 'gerente', 'ativo' => true]));
        \App\Models\Nfse\Configuracao::forceCreate(['empresa_id' => $this->empresa->id, 'empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'habilitado_preparo' => true, 'serie_dps' => '1']);
        $this->portal = PortalIntegracao::query()->where('codigo', 'nfse_nacional')->firstOrFail();
        config(['automacao_fiscal.fake_mode' => false]);
        $this->filaReal = Queue::getFacadeRoot();
        Queue::fake();
    }

    private function administradorPlataforma(): void
    {
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'role' => 'super_admin', 'ativo' => true]));
        session(['operadora_context_id' => $this->empresa->empresa_operadora_id, 'empresa_selecionada_id' => $this->empresa->id]);
    }

    private function salvarSenha(?Empresa $empresa = null): void
    {
        $empresa ??= $this->empresa;
        app(AcessoEmissaoNfse::class)->salvar($empresa->id, [
            'modo' => 'senha_propria', 'canal' => 'portal',
            'login' => preg_replace('/\D/', '', $empresa->cnpj), 'senha' => 'apenas-senha-teste',
        ]);
    }

    private function integracao(): EmpresaIntegracao
    {
        return EmpresaIntegracao::query()->where('empresa_id', $this->empresa->id)
            ->where('portal_integracao_id', $this->portal->id)->firstOrFail();
    }

    private function emitidas(EmpresaIntegracao $integracao): EmpresaIntegracaoRecurso
    {
        return $integracao->recursos()->whereHas('portalRecurso', fn ($q) => $q->where('codigo', 'nfse_emitidas'))->firstOrFail();
    }

    public function test_salvar_acesso_provisiona_recurso_e_agenda_sem_duplicar_credenciais(): void
    {
        $this->assertSame(0, EmpresaIntegracao::query()->where('empresa_id', $this->empresa->id)->count());
        $this->salvarSenha();
        $integracao = $this->integracao();
        $vinculo = $this->emitidas($integracao);
        $this->assertTrue($integracao->ativo);
        $this->assertSame('senha_propria', $integracao->modo_autenticacao);
        $this->assertNull($integracao->certificado_digital_id);
        $this->assertNotEmpty($integracao->configuracoes['acesso_emissao_id']);
        $this->assertStringNotContainsString('apenas-senha-teste', json_encode($integracao->toArray()));
        $this->assertTrue($vinculo->ativo);
        $this->assertSame(['mes_atual', 'mes_anterior'], $vinculo->parametros['periodo_modos']);
        $this->assertSame(['06:00'], $vinculo->agenda->horarios);
        $this->assertNotNull($vinculo->next_run_at);
        $this->assertSame(1, $integracao->recursos()->count());
        $this->assertSame('configurada', app(OnboardingAutomacaoNfse::class)->situacao($this->empresa));

        // A carga é registrada e somente uma janela é enfileirada.
        $this->assertSame(7, $this->janelas()->count());
        $this->assertSame(1, $this->janelas()->where('status', 'na_fila')->count());
        Queue::assertPushed(ExecutarAutomacaoPortalJob::class, 1);
    }

    public function test_repetir_salvamento_preserva_agenda_e_pausa_explicita(): void
    {
        $this->salvarSenha();
        $integracao = $this->integracao();
        $vinculo = $this->emitidas($integracao);
        $vinculo->update(['ativo' => false, 'next_run_at' => null]);
        $this->salvarSenha();

        $this->assertSame($integracao->id, $this->integracao()->id);
        $this->assertSame($vinculo->id, $this->emitidas($integracao)->id);
        $this->assertFalse($vinculo->fresh()->ativo);
        $this->assertNull($vinculo->fresh()->next_run_at);
        $this->assertSame(1, AgendaAutomacao::query()->where('nome', OnboardingAutomacaoNfse::AGENDA_PADRAO)->count());
        $this->assertSame('pausada', app(OnboardingAutomacaoNfse::class)->situacao($this->empresa));
        $this->assertSame(7, $this->janelas()->count());
        Queue::assertPushed(ExecutarAutomacaoPortalJob::class, 1);
    }

    public function test_preserva_recursos_e_agenda_personalizada(): void
    {
        $agenda = AgendaAutomacao::create([
            'empresa_operadora_id' => $this->empresa->empresa_operadora_id,
            'nome' => 'Agenda personalizada', 'ativo' => true, 'frequencia' => 'diaria',
            'timezone' => 'America/Sao_Paulo', 'horarios' => ['17:30'],
        ]);
        $service = app(EmpresaIntegracaoService::class);
        $service->sincronizar($this->empresa, [[
            'portal_codigo' => 'nfse_nacional', 'ativo' => true, 'recursos' => [
                'nfse_emitidas' => ['ativo' => true, 'agenda_automacao_id' => $agenda->id, 'parametros' => ['periodo_modo' => 'mes_atual']],
                'nfse_recebidas' => ['ativo' => true, 'agenda_automacao_id' => $agenda->id, 'parametros' => ['busca' => 'teste']],
            ],
        ]]);
        $integracao = $this->integracao();
        $emitidas = $this->emitidas($integracao);
        $recebidas = $integracao->recursos()->whereHas('portalRecurso', fn ($q) => $q->where('codigo', 'nfse_recebidas'))->firstOrFail();
        $this->salvarSenha();

        $this->assertSame($agenda->id, $emitidas->fresh()->agenda_automacao_id);
        $this->assertSame(['periodo_modo' => 'mes_atual'], $emitidas->fresh()->parametros);
        $this->assertTrue($recebidas->fresh()->ativo);
        $this->assertSame(['busca' => 'teste'], $recebidas->fresh()->parametros);
        $this->assertSame('senha_propria', $integracao->fresh()->modo_autenticacao);
        $this->assertSame(0, AgendaAutomacao::query()->where('nome', OnboardingAutomacaoNfse::AGENDA_PADRAO)->count());
        $service->sincronizar($this->empresa, [[
            'portal_codigo' => 'nfse_nacional', 'ativo' => true, 'recursos' => [
                'nfse_emitidas' => ['ativo' => true, 'agenda_automacao_id' => $agenda->id],
            ],
        ]]);
        $this->assertTrue($recebidas->fresh()->ativo);
    }

    public function test_agenda_e_reutilizada_no_mesmo_escritorio_e_isolada_de_outro(): void
    {
        $this->salvarSenha();
        $agenda = $this->emitidas($this->integracao())->agenda_automacao_id;
        $outra = Empresa::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'cnpj' => '04.756.684/0001-07', 'ativo' => true]);
        $this->salvarSenha($outra);
        $integracao = EmpresaIntegracao::query()->where('empresa_id', $outra->id)->firstOrFail();
        $this->assertSame($agenda, $this->emitidas($integracao)->agenda_automacao_id);

        $operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        $empresa = Empresa::factory()->create(['empresa_operadora_id' => $operadora->id, 'cnpj' => '04.756.684/0001-07', 'ativo' => true]);
        try {
            $this->salvarSenha($empresa);
            $this->fail('Acesso a outra operadora deveria ser rejeitado.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('empresa_id', $e->errors());
        }
        $this->assertFalse(EmpresaIntegracao::withoutGlobalScope('operadora')->where('empresa_id', $empresa->id)->exists());
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $operadora->id, 'role' => 'gerente', 'ativo' => true]));
        $this->salvarSenha($empresa);
        $integracaoOutro = EmpresaIntegracao::query()->where('empresa_id', $empresa->id)->firstOrFail();
        $this->assertNotSame($agenda, $this->emitidas($integracaoOutro)->agenda_automacao_id);
        $this->assertSame($operadora->id, $this->emitidas($integracaoOutro)->agenda->empresa_operadora_id);
    }

    public function test_certificado_central_prevalece_sobre_configuracao_generica(): void
    {
        $certificado = CertificadoDigital::create([
            'empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'empresa_id' => $this->empresa->id,
            'nome' => 'A1 de teste', 'tipo' => 'A1', 'arquivo_path' => 'teste.pfx', 'senha_criptografada' => 'ficticia',
            'documento_titular' => $this->empresa->cnpj, 'ativo' => true,
            'valido_de' => now()->subDay(), 'valido_ate' => now()->addMonth(),
        ]);
        app(AcessoEmissaoNfse::class)->salvar($this->empresa->id, [
            'modo' => 'certificado_proprio', 'canal' => 'api', 'certificado_digital_id' => $certificado->id,
        ]);
        $integracao = $this->integracao();
        $this->assertSame('certificado_proprio', $integracao->modo_autenticacao);
        $this->assertSame($certificado->id, $integracao->certificado_digital_id);

        app(EmpresaIntegracaoService::class)->sincronizar($this->empresa, [[
            'portal_codigo' => 'nfse_nacional', 'ativo' => true, 'certificado_digital_id' => null,
            'recursos' => ['nfse_emitidas' => ['ativo' => true, 'agenda_automacao_id' => $this->emitidas($integracao)->agenda_automacao_id]],
        ]]);
        $this->assertSame('certificado_proprio', $integracao->fresh()->modo_autenticacao);
        $this->assertSame($certificado->id, $integracao->fresh()->certificado_digital_id);

        $this->salvarSenha();
        $this->assertSame('senha_propria', $integracao->fresh()->modo_autenticacao);
        $this->assertNull($integracao->fresh()->certificado_digital_id);
    }

    public function test_modalidades_de_representacao_nao_confundem_senha_e_certificado(): void
    {
        $certificado = CertificadoDigital::create([
            'empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'empresa_id' => null,
            'nome' => 'Certificado do escritório', 'tipo' => 'A1', 'arquivo_path' => 'teste.pfx', 'senha_criptografada' => 'ficticia',
            'documento_titular' => '52998224725', 'ativo' => true,
            'valido_de' => now()->subDay(), 'valido_ate' => now()->addMonth(),
        ]);
        $acessos = app(AcessoEmissaoNfse::class);
        $acessos->salvar($this->empresa->id, [
            'modo' => 'certificado_representante', 'canal' => 'portal',
            'certificado_digital_id' => $certificado->id, 'procuracao_ate' => now()->addMonth()->toDateString(),
        ]);
        $integracao = $this->integracao();
        $this->assertSame('certificado_representante', $integracao->modo_autenticacao);
        $this->assertSame($certificado->id, $integracao->certificado_digital_id);
        $acessos->salvar($this->empresa->id, [
            'modo' => 'senha_representante', 'canal' => 'portal', 'login' => '52998224725', 'senha' => 'ficticia',
        ]);
        $this->assertSame('senha_representante', $integracao->fresh()->modo_autenticacao);
        $this->assertNull($integracao->fresh()->certificado_digital_id);
        $this->assertSame(1, $integracao->recursos()->count());
    }

    public function test_acompanhamento_distingue_configuracao_fila_execucao_e_simulacao(): void
    {
        $servico = app(\App\Services\Nfse\AcompanhamentoOnboardingNfse::class);
        $this->assertSame('sem_acesso', $servico->consultar($this->empresa)['estado']);
        $this->salvarSenha();
        $andamento = $servico->consultar($this->empresa);
        $this->assertSame('na_fila', $andamento['estado']);
        $this->assertSame(7, $andamento['total']);
        $this->assertSame(0, $andamento['prontas']);
        $this->janelas()->where('status', 'na_fila')->update(['status' => 'executando']);
        $this->assertSame('executando', $servico->consultar($this->empresa)['estado']);
        config(['automacao_fiscal.fake_mode' => true]);
        $this->assertSame('simulacao', $servico->consultar($this->empresa)['estado']);
        config(['automacao_fiscal.fake_mode' => false]);
        $this->janelas()->where('status', 'executando')->update(['status' => 'sucesso_parcial']);
        $this->assertSame('parcial', $servico->consultar($this->empresa)['estado']);
        $this->janelas()->update(['status' => 'sucesso', 'finalizada_em' => now()]);
        $andamento = $servico->consultar($this->empresa);
        $this->assertSame('consulta_concluida', $andamento['estado']);
        $this->assertSame(7, $andamento['prontas']);
        $this->assertNotNull($andamento['consulta_concluida_em']);
    }

    public function test_lista_de_notas_nao_exibe_onboarding_e_acervo_preserva_andamento(): void
    {
        $this->salvarSenha();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $andamento = app(\App\Services\Nfse\AcompanhamentoOnboardingNfse::class)->consultar($this->empresa);
        $this->assertTrue($andamento['acompanhar']);

        Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)
            ->assertSee('Notas de serviço')
            ->assertDontSee('Ver andamento')
            ->assertDontSee($andamento['titulo']);

        Livewire::test(AcervoHistorico::class, ['empresaId' => $this->empresa->id])
            ->assertSee('Preparação da empresa')
            ->assertSee('Busca das notas dos últimos seis meses')
            ->assertSee($andamento['titulo'])
            ->assertSee('0 de 7 períodos completos')
            ->assertDontSee('Diagnóstico das automações')
            ->call('continuarProcessamento')->assertForbidden();

        $this->janelas()->orderByDesc('periodo_fim')->limit(2)->update(['status' => 'sucesso', 'finalizada_em' => now()]);
        $this->janelas()->where('status', 'pendente')->orderByDesc('periodo_fim')->limit(1)->update(['status' => 'sucesso_parcial', 'finalizada_em' => now()]);
        Livewire::test(AcervoHistorico::class, ['empresaId' => $this->empresa->id])
            ->assertSee('2 de 7 períodos completos')
            ->assertSee('Incompleto')
            ->assertSee('Solicite ao suporte a retomada da busca')
            ->assertDontSee('Tentar recuperar XMLs pendentes');
        $this->administradorPlataforma();
        Livewire::test(AcervoHistorico::class, ['empresaId' => $this->empresa->id])
            ->assertSee('Preparação da empresa')
            ->assertSee('Consulta histórica incompleta')
            ->assertSee('Diagnóstico das automações')
            ->assertDontSee('Busca das notas dos últimos seis meses');
    }

    public function test_notificacao_onboarding_so_apos_cobertura_e_leitura_idempotente(): void
    {
        $notificacoes = app(\App\Services\Nfse\NotificacoesOnboardingNfse::class);
        $this->salvarSenha();
        $this->assertSame(0, $notificacoes->naoLidas());
        $this->janelas()->update(['status' => 'sucesso', 'finalizada_em' => now()]);
        $this->assertSame(1, $notificacoes->naoLidas());
        $this->assertSame($this->empresa->id, (int) $notificacoes->recentes()->first()->empresa_id);
        $notificacoes->marcarLidas();
        $notificacoes->marcarLidas();
        $this->assertSame(0, $notificacoes->naoLidas());
        $this->assertCount(1, $notificacoes->recentes());
        $this->assertNotNull($notificacoes->recentes()->first()->lida_em);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'role' => 'operador', 'ativo' => true]));
        $this->assertSame(0, $notificacoes->naoLidas());
        $this->assertCount(0, $notificacoes->recentes());
    }

    public function test_monitor_usa_sinais_reais_e_identifica_ausencia_de_confirmacao(): void
    {
        \Illuminate\Support\Facades\Cache::forget('fila:monitor');
        \Illuminate\Support\Facades\Cache::forget('automacoes:monitor:ultimo_despacho_agendado');
        $monitor = app(\App\Services\AutomacaoFiscal\MonitorOperacionalAutomacoes::class);
        $this->assertSame('sem_sinal', $monitor->consultar()['worker']);
        $this->assertSame('sem_sinal', $monitor->consultar()['agendador']);
        \App\Services\MonitorFila::sinalizar('database', 'automacoes,default');
        $this->assertSame('disponivel', $monitor->consultar()['worker']);
        \App\Services\MonitorFila::sinalizar('database', 'default', true, 900);
        $this->assertSame('ocupado', $monitor->consultar()['worker']);
        \App\Services\AutomacaoFiscal\MonitorOperacionalAutomacoes::sinalizarAgendador();
        $this->assertSame('recente', $monitor->consultar()['agendador']);
        \Illuminate\Support\Facades\Cache::put('automacoes:monitor:ultimo_despacho_agendado', now()->subMinutes(13)->timestamp, 86400);
        $this->assertSame('atrasado', $monitor->consultar()['agendador']);
        \Illuminate\Support\Facades\Cache::forget('fila:monitor');
        \Illuminate\Support\Facades\Cache::forget('automacoes:monitor:ultimo_despacho_agendado');
    }

    public function test_resumo_tributario_preserva_divergencias_e_nao_cria_regras(): void
    {
        $this->salvarSenha();
        $nota = $this->analisarXml(retencao: '2');
        $this->analisarXml(retencao: '1');
        $this->analisarXml(retencao: '3');
        app(CadastrosAcervoNfse::class)->confirmar($this->empresa, $nota->id, []);
        $resumo = app(\App\Services\Nfse\RetencaoAcervoNfse::class)->resumoHistorico($this->empresa);
        $this->assertSame(3, $resumo['notas']);
        $this->assertSame(2, $resumo['retidas']);
        $this->assertSame(1, $resumo['sem_retencao']);
        $this->assertSame(3, $resumo['sem_aliquota']);
        $this->assertSame(1, $resumo['contextos']);
        $this->assertSame(1, $resumo['conflitos']);
        $this->assertSame(0, $resumo['regras_registradas']);
        $this->administradorPlataforma();
        Livewire::test(AcervoHistorico::class, ['empresaId' => $this->empresa->id])
            ->call('alternarResumoTributario')->assertSee('Contextos divergentes')->assertSee('Retido pelo intermediário');
    }

    private function janelas(): \Illuminate\Database\Eloquent\Builder
    {
        return AutomacaoExecucao::query()->where('empresa_id', $this->empresa->id)
            ->where('gatilho', CargaInicialNfse::GATILHO);
    }

    public function test_carga_tem_janelas_contiguas_e_reutiliza_datas_ao_salvar_novamente(): void
    {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-18 12:00:00', 'America/Sao_Paulo'));
        try {
            $this->salvarSenha();
            $janelas = $this->janelas()->orderByDesc('periodo_fim')->get();
            $this->assertCount(7, $janelas);
            $this->assertSame('2026-12-18', $janelas->first()->periodo_fim->toDateString());
            $this->assertSame('2026-06-18', $janelas->last()->periodo_inicio->toDateString());
            foreach ($janelas as $i => $janela) {
                $this->assertLessThanOrEqual(29, $janela->periodo_inicio->diffInDays($janela->periodo_fim));
                if ($i > 0) {
                    $this->assertSame($janelas[$i - 1]->periodo_inicio->copy()->subDay()->toDateString(), $janela->periodo_fim->toDateString());
                }
            }
            CarbonImmutable::setTestNow(CarbonImmutable::parse('2027-01-30', 'America/Sao_Paulo'));
            $this->salvarSenha();
            $this->assertSame($janelas->pluck('id')->all(), $this->janelas()->orderByDesc('periodo_fim')->pluck('id')->all());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_despacho_recupera_janela_pendente_e_respeita_erro_e_correcao(): void
    {
        $service = app(CargaInicialNfse::class);
        $id = (int) $this->empresa->empresa_operadora_id;
        $this->salvarSenha();
        $primeira = $this->janelas()->where('status', 'na_fila')->firstOrFail();
        $this->assertFalse($service->despachar($id));
        $primeira->update(['status' => 'sucesso']);
        $this->assertTrue($service->despachar($id));
        $segunda = $this->janelas()->where('status', 'na_fila')->firstOrFail();
        $this->assertNotSame($primeira->id, $segunda->id);
        $segunda->update(['status' => 'falha']);
        $this->assertFalse($service->despachar($id));

        app(AcessoEmissaoNfse::class)->salvar($this->empresa->id, [
            'modo' => 'senha_propria', 'canal' => 'portal',
            'login' => $this->empresa->cnpj, 'senha' => 'senha-corrigida',
        ]);
        $this->assertSame('sucesso', $primeira->refresh()->status);
        $this->assertSame('na_fila', $segunda->refresh()->status);
        $this->assertSame(2, $segunda->tentativa);
        $this->assertSame(7, $this->janelas()->count());
    }

    public function test_worker_respeita_pausa_sem_consultar_portal(): void
    {
        $this->salvarSenha();
        $execucao = $this->janelas()->where('status', 'na_fila')->firstOrFail();
        $this->emitidas($this->integracao())->update(['ativo' => false]);
        $runner = \Mockery::mock(PortalWebNfseRunner::class);
        $runner->shouldNotReceive('consultar');
        $this->app->instance(PortalWebNfseRunner::class, $runner);
        (new ExecutarAutomacaoPortalJob($execucao->id))->handle(app(AutomacaoExecucaoService::class));
        $this->assertSame('pendente', $execucao->refresh()->status);
        $this->assertFalse(app(CargaInicialNfse::class)->despachar((int) $this->empresa->empresa_operadora_id));
    }

    public function test_worker_importa_periodo_vazio_confirmado_com_datas_da_execucao(): void
    {
        Storage::fake(config('filesystems.default'));
        $this->salvarSenha();
        $execucao = $this->janelas()->where('status', 'na_fila')->firstOrFail();
        $execucao->update(['parametros' => ['periodo_inicial' => '2020-01-01', 'busca' => 'filtro indevido']]);
        $runner = \Mockery::mock(PortalWebNfseRunner::class);
        $runner->shouldReceive('consultar')->once()->withArgs(fn ($entrada) =>
            $entrada['params'] === [
                'tipo' => 'emitidas', 'periodoInicial' => $execucao->periodo_inicio->toDateString(),
                'periodoFinal' => $execucao->periodo_fim->toDateString(), 'busca' => '',
            ] && $entrada['access']['companyDocument'] === '11222333000181')->andReturn([
                'code' => 'ACCESS_CONFIRMED', 'identityConfirmed' => true,
                'representationConfirmed' => false, 'quantidade' => 0, 'coberturaConfirmada' => true,
                'extrato' => implode(';', ExtratoNfseParser::COLUNAS)."\n",
            ]);
        $this->app->instance(PortalWebNfseRunner::class, $runner);
        auth()->logout();
        (new ExecutarAutomacaoPortalJob($execucao->id))->handle(app(AutomacaoExecucaoService::class));
        $this->assertSame('sucesso', $execucao->refresh()->status);
        $this->assertSame(0, $execucao->quantidade_encontrada);
        $this->assertSame(1, $this->janelas()->where('status', 'na_fila')->count());
        Queue::assertPushed(ExecutarAutomacaoPortalJob::class, 2);
    }

    private function executarComRespostaDoPortal(array $resposta): AutomacaoExecucao
    {
        $this->salvarSenha();
        $execucao = $this->janelas()->where('status', 'na_fila')->firstOrFail();
        $runner = \Mockery::mock(PortalWebNfseRunner::class);
        $runner->shouldReceive('consultar')->once()->andReturn($resposta + ['identityConfirmed' => false, 'representationConfirmed' => false]);
        $this->app->instance(PortalWebNfseRunner::class, $runner);
        $usuario = auth()->user();
        auth()->logout();
        (new ExecutarAutomacaoPortalJob($execucao->id))->handle(app(AutomacaoExecucaoService::class));
        $this->actingAs($usuario);

        return $execucao->refresh();
    }

    public function test_instabilidade_do_portal_repete_a_janela_com_intervalo_e_limite(): void
    {
        $service = app(CargaInicialNfse::class);
        $execucao = $this->executarComRespostaDoPortal(['code' => 'UNAVAILABLE']);
        $this->assertSame('falha', $execucao->status);
        $this->assertSame(CargaInicialNfse::FALHA_TEMPORARIA, $execucao->etapa_atual);
        $this->assertEquals($execucao->finalizada_em->copy()->addMinutes(10), CargaInicialNfse::proximaTentativa($execucao));

        // Antes do intervalo nada muda; a janela com falha segura as seguintes.
        $this->assertSame(0, $service->repetirFalhasTemporarias());
        $this->assertFalse($service->despachar((int) $this->empresa->empresa_operadora_id));

        $this->travel(11)->minutes();
        $this->assertSame(1, $service->repetirFalhasTemporarias());
        $this->assertSame(0, $service->repetirFalhasTemporarias());
        $this->assertSame('pendente', $execucao->refresh()->status);
        $this->assertSame(2, $execucao->tentativa);
        $this->assertTrue($service->despachar((int) $this->empresa->empresa_operadora_id));
        $this->assertSame('na_fila', $execucao->refresh()->status);

        // Esgotadas as tentativas automáticas, a janela aguarda a retomada manual.
        $execucao->update(['status' => 'falha', 'etapa_atual' => CargaInicialNfse::FALHA_TEMPORARIA,
            'tentativa' => CargaInicialNfse::MAX_TENTATIVAS, 'finalizada_em' => now()->subDay()]);
        $this->assertNull(CargaInicialNfse::proximaTentativa($execucao->refresh()));
        $this->assertSame(0, $service->repetirFalhasTemporarias());
    }

    public function test_falha_de_credencial_nao_e_repetida_automaticamente(): void
    {
        $execucao = $this->executarComRespostaDoPortal(['code' => 'LOGIN_REJECTED']);
        $this->assertSame('falha', $execucao->status);
        $this->assertSame('finalizado', $execucao->etapa_atual);
        $this->assertNull(CargaInicialNfse::proximaTentativa($execucao));
        $this->travel(2)->hours();
        $this->assertSame(0, app(CargaInicialNfse::class)->repetirFalhasTemporarias());
    }

    public function test_acervo_informa_nova_tentativa_automatica(): void
    {
        $execucao = $this->executarComRespostaDoPortal(['code' => 'REPRESENTATION_NOT_CONFIRMED']);
        session(['empresa_selecionada_id' => $this->empresa->id]);
        Livewire::test(AcervoHistorico::class, ['empresaId' => $this->empresa->id])
            ->assertSee('Uma nova tentativa automática está prevista para '.CargaInicialNfse::proximaTentativa($execucao)->format('d/m/Y H:i'))
            ->assertSee('Instabilidade do portal, nova tentativa automática')
            ->assertDontSee('Solicite ao suporte a retomada da busca');
    }

    private function notaPendente(): DocumentoFiscal
    {
        return DocumentoFiscal::create([
            'empresa_operadora_id' => $this->empresa->empresa_operadora_id,
            'empresa_id' => $this->empresa->id, 'tipo_documento' => 'nfse', 'entrada_saida' => 'S',
            'situacao' => 'P100_GERADA', 'numero' => '456', 'data_emissao' => '2026-10-10',
            'valor_total' => 150, 'nfse_enriquecimento_status' => 'pendente',
        ]);
    }

    public function test_ultima_consulta_despacha_xml_sem_depender_do_agendador(): void
    {
        Storage::fake(config('filesystems.default'));
        $this->salvarSenha();
        $execucao = $this->janelas()->where('status', 'na_fila')->firstOrFail();
        $this->janelas()->whereKeyNot($execucao->id)->update(['status' => 'sucesso', 'finalizada_em' => now()]);
        $nota = $this->notaPendente();
        $this->assertFalse(app(\App\Services\Nfse\EnriquecimentoAcervoNfse::class)->despachar((int) $this->empresa->empresa_operadora_id));
        $runner = \Mockery::mock(PortalWebNfseRunner::class);
        $runner->shouldReceive('consultar')->once()->andReturn([
            'code' => 'ACCESS_CONFIRMED', 'identityConfirmed' => true,
            'representationConfirmed' => false, 'quantidade' => 0, 'coberturaConfirmada' => true,
            'extrato' => implode(';', ExtratoNfseParser::COLUNAS)."\n",
        ]);
        $this->app->instance(PortalWebNfseRunner::class, $runner);
        auth()->logout();
        (new ExecutarAutomacaoPortalJob($execucao->id))->handle(app(AutomacaoExecucaoService::class));

        $this->assertSame('sucesso', $execucao->refresh()->status);
        $this->assertSame('na_fila', $nota->refresh()->nfse_enriquecimento_status);
        Queue::assertPushed(\App\Jobs\AutomacaoFiscal\EnriquecerAcervoNfseJob::class, 1);
    }

    public function test_recuperacao_preserva_jobs_reais_e_libera_registros_antigos_sem_job(): void
    {
        $this->salvarSenha();
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        $op = (int) $this->empresa->empresa_operadora_id;
        $janelas = $this->janelas()->orderBy('id')->get();
        $orfao = $janelas[0];
        $comJob = $janelas[1];
        $recente = $janelas[2];
        $historico = $janelas[3];
        $orfao->forceFill(['gatilho'=>'manual', 'status'=>'executando', 'updated_at'=>now()->subHour()])->save();
        $comJob->forceFill(['status'=>'na_fila', 'updated_at'=>now()->subHour()])->save();
        $recente->forceFill(['status'=>'na_fila', 'updated_at'=>now()])->save();
        $historico->forceFill(['status'=>'na_fila', 'updated_at'=>now()->subHour()])->save();
        $job = new ExecutarAutomacaoPortalJob($comJob->id);
        DB::table('jobs')->insert([
            'queue'=>'automacoes', 'payload'=>json_encode(['displayName'=>$job::class, 'data'=>['command'=>serialize($job)]], JSON_THROW_ON_ERROR),
            'attempts'=>1, 'reserved_at'=>time(), 'available_at'=>time(), 'created_at'=>time()-3600,
        ]);
        $recuperacao = app(\App\Services\AutomacaoFiscal\RecuperacaoFilaAutomacoes::class);
        $middleware = (new \Illuminate\Queue\Middleware\WithoutOverlapping('automacao-portal-'.$op))->shared();
        $lock = \Illuminate\Support\Facades\Cache::lock($middleware->getLockKey($job), 60);
        $this->assertTrue($lock->get());
        try {
            $this->assertSame(0, $recuperacao->recuperar($op));
        } finally {
            $lock->release();
        }

        $this->assertSame(2, $recuperacao->recuperar($op));
        $this->assertSame('falha', $orfao->refresh()->status);
        $this->assertSame('pendente', $historico->refresh()->status);
        $this->assertSame('na_fila', $comJob->refresh()->status);
        $this->assertSame('na_fila', $recente->refresh()->status);
    }

    public function test_falha_definitiva_de_consulta_comum_libera_status_ativo(): void
    {
        $this->salvarSenha();
        $consulta = $this->janelas()->where('status', 'na_fila')->firstOrFail();
        $consulta->update(['gatilho'=>'agendado', 'status'=>'executando']);
        (new ExecutarAutomacaoPortalJob($consulta->id))->failed(new \RuntimeException('Interrupção simulada'));
        $this->assertSame('falha', $consulta->refresh()->status);
        $this->assertNotNull($consulta->finalizada_em);
    }

    public function test_continuar_processamento_no_acervo_despacha_apenas_uma_vez(): void
    {
        $this->salvarSenha();
        $this->janelas()->update(['status' => 'sucesso', 'finalizada_em' => now()]);
        $nota = $this->notaPendente();
        $this->administradorPlataforma();
        $tela = Livewire::test(AcervoHistorico::class, ['empresaId' => $this->empresa->id])
            ->assertSee('Continuar processamento')->assertSee('1 aguardando envio')
            ->call('continuarProcessamento')->assertHasNoErrors()->assertSee('Primeiro XML encaminhado')
            ->assertSee('1 na fila');
        $this->assertSame('na_fila', $nota->refresh()->nfse_enriquecimento_status);
        $tela->call('continuarProcessamento');
        Queue::assertPushed(\App\Jobs\AutomacaoFiscal\EnriquecerAcervoNfseJob::class, 1);
    }

    public function test_documentos_parciais_aparecem_incompletos_e_voltam_automaticamente_a_fila(): void
    {
        $this->salvarSenha();
        $this->janelas()->update(['status' => 'sucesso', 'finalizada_em' => now()]);
        $nota = $this->notaPendente();
        $nota->update(['nfse_enriquecimento_status' => 'detalhes_portal']);
        $this->administradorPlataforma();
        Livewire::test(AcervoHistorico::class, ['empresaId' => $this->empresa->id])
            ->assertSee('Histórico consultado, XMLs ainda pendentes')
            ->assertSee('Tentar recuperar XMLs pendentes');
        $servico = app(\App\Services\Nfse\EnriquecimentoAcervoNfse::class);
        $op = (int) $this->empresa->empresa_operadora_id;
        $this->assertTrue($servico->despachar($op));
        $this->assertSame('na_fila', $nota->refresh()->nfse_enriquecimento_status);
        $nota->update(['nfse_enriquecimento_status' => 'detalhes_portal',
            'nfse_enriquecimento_tentativas' => 1, 'nfse_enriquecimento_repetir_em' => now()->addHour()]);
        $this->assertFalse($servico->despachar($op));
        $this->travel(61)->minutes();
        $this->assertTrue($servico->despachar($op));
        $this->travelBack();
        $nota->update(['nfse_enriquecimento_status' => 'detalhes_portal',
            'nfse_enriquecimento_tentativas' => 3, 'nfse_enriquecimento_repetir_em' => null]);
        $this->assertFalse($servico->despachar($op));
    }

    public function test_pendencia_individual_nao_bloqueia_outros_xmls(): void
    {
        $this->salvarSenha();
        $this->janelas()->update(['status' => 'sucesso', 'finalizada_em' => now()]);
        $bloqueada = $this->notaPendente();
        $bloqueada->update(['nfse_enriquecimento_status' => 'acesso_pendente',
            'nfse_enriquecimento_erro' => 'VISUALIZACAO_NAO_CONFIRMADA']);
        $nota = $this->notaPendente();
        $servico = app(\App\Services\Nfse\EnriquecimentoAcervoNfse::class);
        $op = (int) $this->empresa->empresa_operadora_id;
        $this->assertTrue($servico->despachar($op));
        $this->assertSame('na_fila', $nota->refresh()->nfse_enriquecimento_status);
        $nota->update(['nfse_enriquecimento_status' => 'pendente']);
        $bloqueada->update(['nfse_enriquecimento_erro' => 'CONFIGURACAO_INVALIDA']);
        $this->assertFalse($servico->despachar($op));
    }

    public function test_repeticao_de_detalhes_parciais_preserva_detalhes_e_agenda_nova_tentativa(): void
    {
        $this->salvarSenha();
        $this->janelas()->update(['status' => 'sucesso', 'finalizada_em' => now()]);
        $nota = $this->notaPendente();
        $chave = str_repeat('1', 50);
        $detalhes = ['fonte' => 'visualizacao_portal', 'chave' => $chave, 'secoes' => []];
        $nota->update(['chave_acesso' => $chave, 'nfse_enriquecimento_status' => 'na_fila', 'nfse_detalhes_portal' => $detalhes]);
        $this->mock(\App\Services\AutomacaoFiscal\NfseXmlDownloadService::class, function ($mock) {
            $mock->shouldReceive('documentoElegivel')->once()->andReturn(true);
            $mock->shouldReceive('baixar')->once()->andThrow(new \App\Services\AutomacaoFiscal\Sefaz\NfseConsultaXmlException('XML_AINDA_NAO_DISTRIBUIDO', 'Simulado'));
        });
        $this->mock(PortalWebNfseRunner::class)->shouldNotReceive('lerVisualizacao');
        app(\App\Services\Nfse\EnriquecimentoAcervoNfse::class)->processar((int) $this->empresa->empresa_operadora_id, $nota->id);
        $nota->refresh();
        $this->assertSame('detalhes_portal', $nota->nfse_enriquecimento_status);
        $this->assertSame('XML_AINDA_NAO_DISTRIBUIDO', $nota->nfse_enriquecimento_erro);
        $this->assertSame(1, $nota->nfse_enriquecimento_tentativas);
        $this->assertNotNull($nota->nfse_enriquecimento_repetir_em);
        $this->assertEquals($detalhes, $nota->nfse_detalhes_portal);
    }

    public function test_fila_database_persiste_job_e_execucao_juntos(): void
    {
        Queue::swap($this->filaReal);
        $antes = DB::table(config('queue.connections.database.table'))->where('queue', 'automacoes')->count();
        $this->salvarSenha();
        $this->assertSame(1, $this->janelas()->where('status', 'na_fila')->count());
        $this->assertSame($antes + 1, DB::table(config('queue.connections.database.table'))->where('queue', 'automacoes')->count());
    }

    public function test_falha_no_despacho_mantem_janela_pendente_para_reconciliacao(): void
    {
        Queue::shouldReceive('connection')->once()->with('database')->andThrow(new \RuntimeException('Fila indisponível (teste)'));
        $this->salvarSenha();
        $this->assertSame(7, $this->janelas()->where('status', 'pendente')->count());
        Queue::swap($this->filaReal);
        Queue::fake();
        $this->assertTrue(app(CargaInicialNfse::class)->despachar((int) $this->empresa->empresa_operadora_id));
        $this->assertSame(1, $this->janelas()->where('status', 'na_fila')->count());
        Queue::assertPushed(ExecutarAutomacaoPortalJob::class, 1);
    }

    public function test_modo_simulado_nao_enfileira_carga_fiscal_real(): void
    {
        config(['automacao_fiscal.fake_mode' => true]);
        $this->salvarSenha();
        $this->assertSame(7, $this->janelas()->where('status', 'pendente')->count());
        Queue::assertNothingPushed();
    }

    public function test_catalogo_indisponivel_preserva_acesso_sem_inventar_automacao(): void
    {
        $this->portal->update(['ativo' => false]);
        $this->salvarSenha();
        $this->assertSame('indisponivel', app(OnboardingAutomacaoNfse::class)->situacao($this->empresa));
        $this->assertFalse(EmpresaIntegracao::query()->where('empresa_id', $this->empresa->id)->exists());
    }
    private function analisarXml(string $nome = 'Cliente teste', string $email = '', string $situacao = 'P100_GERADA', string $retencao = '2', bool $comTotais = false, string $descricao = 'Consultoria', string $nbs = '', string $competencia = '2026-10-10', string $regTrib = '<opSimpNac>1</opSimpNac><regEspTrib>0</regEspTrib>'): DocumentoFiscal
    {
        $nota = DocumentoFiscal::create([
            'empresa_operadora_id' => $this->empresa->empresa_operadora_id,
            'empresa_id' => $this->empresa->id, 'tipo_documento' => 'nfse', 'entrada_saida' => 'S',
            'situacao' => $situacao, 'nfse_xml_validacao' => 'confirmado', 'nfse_enriquecimento_status' => 'xml_confirmado',
            'numero' => '123', 'data_emissao' => $competencia, 'valor_total' => 150,
        ]);
        $valoresNfse = $comTotais ? '<valores><vTotalRet>0.00</vTotalRet><vLiq>150.00</vLiq></valores>' : '';
        $valorServico = $comTotais ? '<vServPrest><vServ>150.00</vServ></vServPrest>' : '';
        $federais = $comTotais ? '<tribFed><piscofins><tpRetPisCofins>0</tpRetPisCofins></piscofins></tribFed>' : '';
        $xml = <<<XML
        <NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"><infNFSe>{$valoresNfse}<DPS><infDPS>
            <dCompet>{$competencia}</dCompet><prest><CNPJ>11222333000181</CNPJ><regTrib>{$regTrib}</regTrib></prest>
            <toma><CPF>52998224725</CPF><xNome>{$nome}</xNome><email>{$email}</email></toma>
            <serv><locPrest><cLocPrestacao>4316907</cLocPrestacao></locPrest><cServ><cTribNac>170101</cTribNac><xDescServ>{$descricao}</xDescServ>{$nbs}</cServ></serv>
            <valores>{$valorServico}<trib><tribMun><tribISSQN>1</tribISSQN><tpRetISSQN>{$retencao}</tpRetISSQN></tribMun>{$federais}</trib></valores>
        </infDPS></DPS></infNFSe></NFSe>
        XML;
        $mock = $this->mock(XmlAcervoNfse::class);
        $mock->shouldReceive('ler')->andReturn($xml);
        $mock->shouldReceive('verificar')->andReturn('confirmado');
        app(CadastrosAcervoNfse::class)->processar($this->empresa, $nota->id);

        return $nota->refresh();
    }

    public function test_enriquece_sem_sobrescrever_e_sem_reativar(): void
    {
        $this->salvarSenha();
        $nota = $this->analisarXml();
        $this->assertSame('criado', $nota->nfse_cadastro);
        $this->assertSame('2', $nota->nfse_evidencia['iss']['retencao']);
        $this->assertSame('complementado', $this->analisarXml(email: 'teste@example.org')->nfse_cadastro);
        $this->assertSame('divergente', $this->analisarXml('Outra pessoa')->nfse_cadastro);
        $tomador = Tomador::daEmpresa($this->empresa)->sole();
        $this->assertSame('Cliente teste', $tomador->nome);
        $this->assertSame('teste@example.org', $tomador->email);
        $tomador->update(['ativo' => false]);
        $this->assertSame('inativo', $this->analisarXml()->nfse_cadastro);
        $this->assertFalse($tomador->refresh()->ativo);
    }

    public function test_cancelada_e_acesso_revogado_nao_criam_tomador(): void
    {
        $this->salvarSenha();
        $this->assertNull($this->analisarXml(situacao: 'P100_CANCELADA')->nfse_cadastro);
        auth()->user()->update(['ativo' => false]);
        $this->assertSame('revisar', $this->analisarXml()->nfse_cadastro);
        $this->assertSame(0, Tomador::daEmpresa($this->empresa)->count());
    }

    public function test_acervo_exige_empresa_selecionada_e_confirma_grupo_uma_vez(): void
    {
        $this->salvarSenha();
        $nota = $this->analisarXml();
        $outra = $this->analisarXml();
        $this->administradorPlataforma();
        Livewire::test(AcervoHistorico::class, ['empresaId' => $this->empresa->id])
            ->assertSee('Preparação da empresa')->assertSee('Consultoria')
            ->call('abrirDetalhes', $nota->id)->assertSee('Retido pelo tomador')
            ->call('editarSugestao', $outra->id)
            ->set('selecionados', [$outra->id])->call('confirmarServicos')->assertHasNoErrors();
        $this->assertNotNull($nota->refresh()->nfse_servico_id);
        $this->assertSame($nota->nfse_servico_id, $outra->refresh()->nfse_servico_id);
        $this->assertSame(1, Servico::daEmpresa($this->empresa)->count());
        Livewire::test(AcervoHistorico::class, ['empresaId' => $this->empresa->id + 1])->assertForbidden();
    }

    public function test_sugestao_fiscal_usa_todas_evidencias_sem_enviar_dados_a_ia(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 21)->setTime(12, 0));
        $this->salvarSenha();
        $nota = $this->analisarXml();
        $servico = app(CadastrosAcervoNfse::class)->confirmar($this->empresa, $nota->id, []);
        // Simula um XML conferido antes da indexação dos campos fiscais.
        $dados = $nota->refresh()->nfse_evidencia;
        unset($dados['perfil_fiscal']);
        $nota->update(['nfse_evidencia' => $dados]);
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \App\Models\Nfse\PerfilTributario::forceCreate([
            'empresa_id' => $this->empresa->id, 'empresa_operadora_id' => $this->empresa->empresa_operadora_id,
            'escopo' => 'empresa', 'vigencia' => '2026-12-01', 'usuario_id' => auth()->id(),
            'dados' => ['regime' => 'normal', 'regime_especial' => 'nao'],
        ]);
        $this->mock(\App\Services\Documentos\CredenciaisIaDocumentoService::class)
            ->shouldReceive('credenciais')->with((int) $this->empresa->empresa_operadora_id)->andReturn(['gemini' => 'teste']);
        config(['documentos.ia.gemini_modelos' => ['gemini-teste']]);
        \Illuminate\Support\Facades\Http::fake([
            'https://generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode([
                    'campos' => ['iss' => 'tributado', 'iss_retido' => 'nao', 'retencoes.inss' => 'nao'],
                ])]]]]],
            ]),
        ]);
        $resultado = app(\App\Services\Nfse\SugestaoFiscalOnboardingNfse::class)->perfil($this->empresa, $servico->id);
        $this->assertSame('historico', $resultado['origem']);
        $this->assertSame(1, $resultado['amostra']);
        $this->assertSame('tributado', $resultado['campos']['iss']);
        $this->assertSame('tomador', $resultado['campos']['iss_retido']);
        $this->assertSame('4316907', $resultado['campos']['municipio_prestacao']);
        $this->assertArrayNotHasKey('retencoes.inss', $resultado['campos']);
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_sugestao_reanalisa_evidencia_antiga_e_preenche_retencoes_e_deducoes_comprovadas(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 21)->setTime(12, 0));
        $this->salvarSenha();
        $nota = $this->analisarXml(retencao: '1', comTotais: true);
        $servico = app(CadastrosAcervoNfse::class)->confirmar($this->empresa, $nota->id, []);
        $dados = $nota->refresh()->nfse_evidencia;
        // Evidência indexada pela versão anterior não contém deduções e ignora
        // retenções omitidas, embora os totais da nota estejam disponíveis.
        $dados['perfil_fiscal']['versao'] = 1;
        unset($dados['perfil_fiscal']['servico']['deducoes_beneficios']);
        foreach (['irrf', 'csll', 'inss'] as $campo) {
            $dados['perfil_fiscal']['servico']['retencoes.'.$campo] = null;
        }
        $nota->update(['nfse_evidencia' => $dados]);
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \App\Models\Nfse\PerfilTributario::forceCreate([
            'empresa_id' => $this->empresa->id, 'empresa_operadora_id' => $this->empresa->empresa_operadora_id,
            'escopo' => 'empresa', 'vigencia' => '2026-12-01', 'usuario_id' => auth()->id(),
            'dados' => ['regime' => 'normal', 'regime_especial' => 'nao'],
        ]);
        $this->mock(\App\Services\Documentos\CredenciaisIaDocumentoService::class)
            ->shouldReceive('credenciais')->andReturn(['gemini' => 'teste']);
        config(['documentos.ia.gemini_modelos' => ['gemini-teste']]);
        \Illuminate\Support\Facades\Http::fake([
            'https://generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [['content' => ['parts' => [['text' => '{"campos":{"iss":"tributado"}}']]]]],
            ]),
        ]);
        $resultado = app(\App\Services\Nfse\SugestaoFiscalOnboardingNfse::class)->perfil($this->empresa, $servico->id);
        $this->assertSame('historico', $resultado['origem']);
        $this->assertSame(1, $resultado['amostra']);
        foreach (['deducoes_beneficios', 'retencoes.irrf', 'retencoes.csll', 'retencoes.inss'] as $campo) {
            $this->assertSame('nao', $resultado['candidatos'][$campo]);
            $this->assertSame('nao', $resultado['campos'][$campo]);
        }
    }

    public function test_sugestao_fiscal_consolida_seis_meses_e_preserva_divergencias(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 21)->setTime(12, 0));
        $this->salvarSenha();
        $nota = $this->analisarXml();
        $servico = app(CadastrosAcervoNfse::class)->confirmar($this->empresa, $nota->id, []);
        $nota->refresh();
        $copiar = function (string $dia, string $retencao, ?int $servicoId, bool $cancelada = false) use ($nota) {
            $copia = $nota->replicate();
            $copia->data_emissao = $dia;
            $copia->nfse_servico_id = $servicoId;
            $dados = $copia->nfse_evidencia;
            $dados['perfil_fiscal']['servico']['iss_retido'] = $retencao;
            $dados['perfil_fiscal']['competencia'] = $dia;
            $copia->nfse_evidencia = $dados;
            if ($cancelada) {
                $copia->cancelado_em = now();
            }
            $copia->save();
        };
        for ($i = 0; $i < 40; $i++) {
            $copiar('2026-12-10', 'tomador', $servico->id);
        }
        $copiar('2026-07-01', 'nao', $servico->id);
        $copiar('2026-05-01', 'nao', $servico->id);
        $copiar('2026-07-01', 'nao', $servico->id, true);
        $copiar('2026-07-01', 'nao', null);
        $outraEmpresa = Empresa::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'ativo' => true]);
        $externa = $nota->replicate();
        $externa->empresa_id = $outraEmpresa->id;
        $externa->data_emissao = '2026-07-01';
        $externa->save();

        session(['empresa_selecionada_id' => $this->empresa->id]);
        \App\Models\Nfse\PerfilTributario::forceCreate([
            'empresa_id' => $this->empresa->id, 'empresa_operadora_id' => $this->empresa->empresa_operadora_id,
            'escopo' => 'empresa', 'vigencia' => '2026-12-01', 'usuario_id' => auth()->id(),
            'dados' => ['regime' => 'normal', 'regime_especial' => 'nao'],
        ]);
        $this->mock(\App\Services\Documentos\CredenciaisIaDocumentoService::class)
            ->shouldReceive('credenciais')->never()->andReturn(['gemini' => 'teste']);
        config(['documentos.ia.gemini_modelos' => ['gemini-teste']]);
        \Illuminate\Support\Facades\Http::fake([
            'https://generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [['content' => ['parts' => [['text' => '{"campos":{"iss":"tributado","iss_retido":"tomador"}}']]]]],
            ]),
        ]);
        $ia = app(\App\Services\Nfse\SugestaoFiscalOnboardingNfse::class);
        $resultado = $ia->perfil($this->empresa, $servico->id);
        $this->assertSame(42, $resultado['amostra']);
        $this->assertSame(42, $resultado['notas_acervo']);
        $this->assertSame(1, $resultado['tomadores_distintos']);
        $this->assertSame(1, $resultado['grupos_servicos']);
        $this->assertSame(2, $resultado['padroes_fiscais']);
        $this->assertSame('2026-06-21', $resultado['periodo']['inicio']);
        $this->assertSame('tributado', $resultado['campos']['iss']);
        $this->assertArrayNotHasKey('iss_retido', $resultado['campos']);
        $this->assertContains('iss_retido', $resultado['divergencias']);
        $this->assertSame($resultado, $ia->perfil($this->empresa, $servico->id));
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_onboarding_preenche_tributacao_do_servico_sem_sobrescrever_perfil_revisado(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 21)->setTime(12, 0));
        $this->salvarSenha();
        $nota = $this->analisarXml(retencao: '1', comTotais: true);
        $servico = app(CadastrosAcervoNfse::class)->confirmar($this->empresa, $nota->id, []);
        session(['empresa_selecionada_id' => $this->empresa->id]);
        Livewire::test(\App\Livewire\Nfse\PerfisTributarios::class, [
            'modoOnboarding' => true, 'empresaEsperadaId' => $this->empresa->id,
        ])->set('form.regime', 'normal')->set('form.regime_especial', 'nao')->call('salvar')->assertHasNoErrors();

        $parametros = ['modoOnboarding' => true, 'empresaEsperadaId' => $this->empresa->id, 'servicoFixoId' => $servico->id];
        $tela = Livewire::test(\App\Livewire\Nfse\PerfisTributarios::class, $parametros)
            ->call('sugerirHistorico')->assertHasNoErrors()
            ->assertSet('form.iss', 'tributado')
            ->assertSet('form.iss_retido', 'nao')
            ->assertSet('form.retencoes.pis', 'nao')
            ->assertSet('form.retencoes.cofins', 'nao')
            ->assertSet('form.retencoes.csll', 'nao')
            ->assertSet('form.ibscbs', '');
        // O histórico não comprova dispensa de IBS/CBS.
        $tela->set('form.ibscbs', 'indefinido')->set('form.iss_retido', 'tomador')->call('salvar')->assertHasNoErrors();
        $perfil = \App\Models\Nfse\PerfilTributario::daEmpresa($this->empresa)->where('servico_id', $servico->id)->sole();

        Livewire::test(\App\Livewire\Nfse\PerfisTributarios::class, $parametros)
            ->call('sugerirHistorico')->call('aplicarSugestao', true)
            ->assertSet('form.iss_retido', 'tomador');
        $this->assertSame('tomador', $perfil->refresh()->dados['iss_retido']);
    }

    private function prepararAnaliseDoPerfil(string $cenario = 'consistente'): void
    {
        $this->travelTo(now()->setDate(2026, 12, 21)->setTime(12, 0));
        $this->empresa->update(['enquadramento_cadastral' => $cenario === 'cadastro_divergente' ? 'Não optante pelo Simples' : 'Simples Nacional']);
        $this->salvarSenha();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        AutomacaoExecucao::query()->where('empresa_id', $this->empresa->id)->where('gatilho', CargaInicialNfse::GATILHO)
            ->update(['status' => 'sucesso', 'finalizada_em' => now()]);

        $normal = '<opSimpNac>3</opSimpNac><regApTribSN>1</regApTribSN><regEspTrib>0</regEspTrib>';
        $this->analisarXml(competencia: '2026-11-10', regTrib: $normal);
        $outra = match ($cenario) {
            'apuracao_divergente' => str_replace('<regApTribSN>1', '<regApTribSN>2', $normal),
            'codigo_ausente' => str_replace('<regEspTrib>0</regEspTrib>', '', $normal),
            default => $normal,
        };
        $nota = $this->analisarXml(competencia: $cenario === 'sem_competencia' ? '2026-11-11' : '2026-12-10', regTrib: $outra);
        if ($cenario === 'acervo_parcial') {
            $nota->update(['nfse_xml_validacao' => null, 'nfse_enriquecimento_status' => 'pendente']);
        }
        if ($cenario === 'nova_nota_divergente') {
            AutomacaoExecucao::query()->where('empresa_id', $this->empresa->id)->where('gatilho', CargaInicialNfse::GATILHO)
                ->where('periodo_fim', '>', '2026-12-12')->update(['periodo_fim' => '2026-12-12']);
            $this->analisarXml(competencia: '2026-12-19', regTrib: str_replace('<regApTribSN>1', '<regApTribSN>2', $normal));
        }

        $this->mock(CredenciaisIaDocumentoService::class)->shouldReceive('credenciais')->andReturn(['gemini' => 'teste']);
        config(['documentos.ia.gemini_modelos' => ['gemini-teste']]);
        $parecer = $cenario === 'ia_revisa' ? 'revisar' : 'consistente';
        $texto = json_encode(['parecer' => $parecer, 'campos' => [
            'regime' => 'simples_nacional', 'regApTribSN' => $cenario === 'ia_diverge' ? '2' : '1', 'regime_especial' => 'nao',
        ]], JSON_THROW_ON_ERROR);
        Http::fake(['https://generativelanguage.googleapis.com/*' => function () use ($cenario, $texto, $nota) {
            if ($cenario === 'mudou_na_analise') {
                $nota->update(['nfse_xml_validacao' => null, 'nfse_enriquecimento_status' => 'pendente']);
            }
            if ($cenario === 'ia_indisponivel') {
                return Http::response([], 503);
            }
            return Http::response(['candidates' => [['content' => ['parts' => [['text' => $texto]]]]]]);
        }]);
    }

    public function test_aprova_perfil_e_sincroniza_o_regime_quando_acervo_e_ia_concordam(): void
    {
        $this->prepararAnaliseDoPerfil();
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'role' => 'operador']));
        $parametros = ['configurar' => 1, 'empresa' => $this->empresa->id, 'mes' => '2026-12'];
        $tela = Livewire::withQueryParams($parametros)->test(PerfisTributarios::class);
        $outraAba = Livewire::withQueryParams($parametros)->test(PerfisTributarios::class);
        $tela->assertSeeHtml('wire:init="sugerirHistorico"')->call('sugerirHistorico')->assertHasNoErrors()
            ->assertSee('Perfil tributário aprovado automaticamente')->assertSet('formularioAberto', false);

        $perfil = PerfilTributario::daEmpresa($this->empresa)->sole();
        $this->assertSame('simples_nacional', $perfil->dados['regime']);
        $this->assertSame('1', $perfil->dados['regApTribSN']);
        $this->assertSame('nao', $perfil->dados['regime_especial']);
        $this->assertNull($perfil->dados['regime_especial_codigo']);
        $this->assertArrayNotHasKey('iss', $perfil->dados);
        $cfg = Configuracao::daEmpresa($this->empresa)->sole();
        $this->assertSame('simples_nacional', $cfg->regime_tributario);
        $this->assertTrue($cfg->habilitado_preparo);
        $this->assertSame('1', $cfg->serie_dps);
        $this->assertTrue(app(InicioNfse::class)->dados($this->empresa->id, '2026-12')['etapas'][2][1]);

        $outraAba->call('sugerirHistorico')->assertHasNoErrors()->assertSee('Já existe um perfil vigente');
        $registro = Atividade::daEmpresa($this->empresa)->where('acao', AprovacaoPerfilFiscalNfse::ACAO)->sole();
        $this->assertSame($perfil->id, $registro->registro_id);
        $this->assertSame(2, $registro->dados['notas_analisadas']);
        $this->assertSame(1, PerfilTributario::daEmpresa($this->empresa)->count());
    }

    public function test_preparacao_avanca_ao_aprovar_perfil_pelo_acervo(): void
    {
        $this->prepararAnaliseDoPerfil();
        Livewire::test(PerfisTributarios::class, ['modoOnboarding' => true, 'empresaEsperadaId' => $this->empresa->id])
            ->call('sugerirHistorico')->assertHasNoErrors()->assertDispatched('nfse-perfil-onboarding-salvo', automatico: true);
        Livewire::test(\App\Livewire\Nfse\OnboardingFiscal::class)->call('perfilSalvo', true)
            ->assertSee('Perfil tributário aprovado automaticamente')->assertSee('Serviços encontrados nas notas');
    }

    public static function motivosDeRevisaoDoPerfil(): array
    {
        return [
            ['acervo_parcial'], ['sem_competencia'], ['apuracao_divergente'], ['codigo_ausente'], ['nova_nota_divergente'],
            ['cadastro_divergente'], ['ia_revisa'], ['ia_diverge'], ['ia_indisponivel'], ['mudou_na_analise'],
        ];
    }

    #[DataProvider('motivosDeRevisaoDoPerfil')]
    public function test_perfil_fica_pendente_quando_acervo_ou_ia_nao_sustentam_aprovacao(string $cenario): void
    {
        $this->prepararAnaliseDoPerfil($cenario);
        Livewire::test(PerfisTributarios::class, ['modoOnboarding' => true, 'empresaEsperadaId' => $this->empresa->id])
            ->call('sugerirHistorico')->assertHasNoErrors()->assertSet('formularioAberto', true)
            ->assertNotDispatched('nfse-perfil-onboarding-salvo')->assertDontSee('Perfil tributário aprovado automaticamente');
        $this->assertFalse(PerfilTributario::daEmpresa($this->empresa)->exists());
        $this->assertNull(Configuracao::daEmpresa($this->empresa)->value('regime_tributario'));
    }

    public function test_preparacao_fiscal_exige_perfil_antes_de_confirmar_servicos(): void
    {
        $this->salvarSenha();
        $nota = $this->analisarXml();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $this->mock(\App\Services\Documentos\CredenciaisIaDocumentoService::class)
            ->shouldReceive('credenciais')->andReturn([]);
        Livewire::test(\App\Livewire\Nfse\OnboardingFiscal::class)
            ->assertSee('Perfil tributário da empresa')
            ->assertDontSee('Serviços encontrados nas notas')
            ->call('abrirServico', '170101')->assertStatus(422);
        Livewire::test(\App\Livewire\Nfse\PerfisTributarios::class, ['modoOnboarding' => true, 'empresaEsperadaId' => $this->empresa->id])
            ->set('form.regime', 'normal')
            ->set('form.regime_especial', 'nao')
            ->call('salvar')->assertHasNoErrors()
            ->assertDispatched('nfse-perfil-onboarding-salvo');
        $this->assertTrue(app(\App\Services\Nfse\SituacaoOnboardingFiscalNfse::class)->perfilPronto($this->empresa));
        Livewire::test(\App\Livewire\Nfse\OnboardingFiscal::class)
            ->assertSee('Serviços encontrados nas notas')
            ->call('abrirServico', app(CadastrosAcervoNfse::class)->familias($this->empresa)[0]['chave'])
            ->call('confirmarServico')->assertHasNoErrors();
        $this->assertNotNull($nota->refresh()->nfse_servico_id);
        $this->assertCount(1, app(\App\Services\Nfse\SituacaoOnboardingFiscalNfse::class)->servicosPendentes($this->empresa));
    }

    public function test_preparacao_agrupa_descricoes_com_os_mesmos_codigos_e_resume_com_ia(): void
    {
        $this->salvarSenha();
        $consultoria = $this->analisarXml();
        $this->analisarXml();
        $outra = $this->analisarXml(descricao: 'consultoria  ', nbs: '<cTribMun>001</cTribMun><cNBS>106084000</cNBS>');
        $planejamento = $this->analisarXml(descricao: 'Planejamento tributário contrato 12.345.678/0001-90 contato@cliente.com.br');
        session(['empresa_selecionada_id' => $this->empresa->id]);
        Livewire::test(\App\Livewire\Nfse\PerfisTributarios::class, ['modoOnboarding' => true, 'empresaEsperadaId' => $this->empresa->id])
            ->set('form.regime', 'normal')->set('form.regime_especial', 'nao')->call('salvar')->assertHasNoErrors();

        // Mesmo código nacional, mas municipal e NBS diferentes: grupos separados.
        $familias = app(CadastrosAcervoNfse::class)->familias($this->empresa);
        $this->assertCount(2, $familias);
        $this->assertSame([3, 1], $familias->pluck('quantidade')->all());
        $this->assertSame([null, '001'], $familias->pluck('municipal')->all());
        $this->assertSame([null, '106084000'], $familias->pluck('nbs')->all());
        $this->assertSame([2, 1], array_column($familias[0]['descricoes'], 'quantidade'));

        $this->mock(\App\Services\Documentos\CredenciaisIaDocumentoService::class)
            ->shouldReceive('credenciais')->andReturn(['gemini' => 'teste']);
        config(['documentos.ia.gemini_modelos' => ['gemini-teste']]);
        \Illuminate\Support\Facades\Http::fake([
            'https://generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(['servicos' => [$familias[0]['chave'] => [
                    'nome' => 'Consultoria empresarial',
                    'itens' => [['texto' => 'Consultoria', 'indices' => [0]], ['texto' => 'Planejamento tributário', 'indices' => [1]], ['texto' => 'Inválido', 'indices' => [9]]],
                ]]])]]]]],
            ]),
        ]);
        $tela = Livewire::test(\App\Livewire\Nfse\OnboardingFiscal::class)
            ->assertSee('2 grupos com 3 descrições')->assertSee('Sem código municipal')->assertSee('Municipal')
            ->call('organizarDescricoes')
            ->assertSee('Consultoria empresarial')->assertSee('Planejamento tributário')->assertDontSee('Inválido')
            ->call('abrirServico', $familias[0]['chave'])
            ->assertSet('servicosSugeridos.0.nome', 'Consultoria')
            ->assertSet('servicosSugeridos.1.nome', 'Planejamento tributário')
            ->assertSet('servicoForm.codigo_tributacao_municipal', null)
            ->assertSet('servicoForm.codigo', 'SERV-170101')
            ->assertSee('com os mesmos códigos fiscais e 2 descrições diferentes')
            ->assertSee('ainda não tem códigos municipais carregados para este serviço')
            ->call('confirmarServico')->assertHasNoErrors();
        \Illuminate\Support\Facades\Http::assertSentCount(1);
        \Illuminate\Support\Facades\Http::assertSent(fn ($r) => ! str_contains($r->data()['contents'][0]['parts'][0]['text'], 'contato@cliente')
            && ! str_contains($r->data()['contents'][0]['parts'][0]['text'], '12.345.678')
            && ! str_contains($r->data()['contents'][0]['parts'][0]['text'], 'Cliente teste'));
        $servico = $consultoria->refresh()->nfse_servico_id;
        $this->assertNotNull($servico);
        $this->assertNotNull($planejamento->refresh()->nfse_servico_id);
        $this->assertNotSame($servico, $planejamento->nfse_servico_id);
        $this->assertNull($outra->refresh()->nfse_servico_id);

        $tela->call('voltarServicos')->call('abrirServico', $familias[1]['chave'])
            ->assertSet('servicoForm.codigo', 'SERV-170101-3')
            ->assertSet('servicoForm.codigo_tributacao_municipal', null)
            ->assertSet('servicoForm.nbs', '106084000')
            ->assertSee('Nas notas foram usados: 001.')
            ->call('confirmarServico')->assertHasNoErrors();
        $this->assertNotNull($outra->refresh()->nfse_servico_id);
        $this->assertNotSame($servico, $outra->nfse_servico_id);
        $this->assertSame(3, Servico::daEmpresa($this->empresa)->count());
    }

    public function test_onboarding_ia_separa_quatro_servicos_e_reutiliza_cadastro_existente(): void
    {
        $this->salvarSenha();
        $inicial = $this->analisarXml(descricao: 'Consulta inicial');
        $completa = $this->analisarXml(descricao: 'Consulta completa');
        $facial = $this->analisarXml(descricao: 'Procedimento facial');
        $facial2 = $this->analisarXml(descricao: 'Procedimento facial - parcela 2');
        $corporal = $this->analisarXml(descricao: 'Procedimento corporal');
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $this->mock(\App\Services\Documentos\CredenciaisIaDocumentoService::class)
            ->shouldReceive('credenciais')->andReturn([]);
        Livewire::test(\App\Livewire\Nfse\PerfisTributarios::class, ['modoOnboarding' => true, 'empresaEsperadaId' => $this->empresa->id])
            ->set('form.regime', 'normal')->set('form.regime_especial', 'nao')->call('salvar')->assertHasNoErrors();

        $existente = app(\App\Services\Nfse\PreparacaoNfse::class)->salvarServico($this->empresa->id, null, [
            'codigo' => 'FACIAL', 'nome' => 'Procedimento facial', 'descricao' => 'Procedimento facial',
            'codigo_tributacao_nacional' => '170101', 'ativo' => true,
        ]);
        $familia = app(CadastrosAcervoNfse::class)->familias($this->empresa)->sole();
        $indices = array_flip(array_column($familia['descricoes'], 'texto'));
        $rotulos = ['Consulta inicial', 'Consulta completa', 'Procedimento facial', 'Procedimento corporal'];
        $itens = [];
        foreach ($rotulos as $rotulo) {
            $itens[] = ['texto' => $rotulo, 'nome' => $rotulo, 'descricao' => $rotulo, 'indices' => $rotulo === 'Procedimento facial'
                ? [$indices[$rotulo], $indices['Procedimento facial - parcela 2']] : [$indices[$rotulo]]];
        }
        $this->mock(\App\Services\Documentos\CredenciaisIaDocumentoService::class)
            ->shouldReceive('credenciais')->andReturn(['gemini' => 'teste']);
        config(['documentos.ia.gemini_modelos' => ['gemini-teste']]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([
            'https://generativelanguage.googleapis.com/*' => \Illuminate\Support\Facades\Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(['servicos' => [$familia['chave'] => [
                    'nome' => 'Serviços de estética', 'itens' => $itens,
                ]]])]]]]],
            ]),
        ]);
        $tela = Livewire::test(\App\Livewire\Nfse\OnboardingFiscal::class)
            ->call('abrirServico', $familia['chave'])
            ->assertSet('servicosSugeridos.2.existente_id', (string) $existente->id)
            ->assertSet('atribuicoes.'.$indices['Procedimento facial - parcela 2'], '2')
            ->assertSee('Consulta completa')->assertSee('Vincular a Procedimento facial')
            ->call('confirmarServico')->assertHasNoErrors();
        $tela->assertSee('4 serviços cadastrados ou vinculados');
        $this->assertCount(3, $tela->get('filaTributacao'));
        $this->assertNotNull($tela->get('servicoTributacao'));
        $this->assertSame(4, Servico::daEmpresa($this->empresa)->count());
        $this->assertEquals($existente->id, $facial->refresh()->nfse_servico_id);
        $this->assertEquals($existente->id, $facial2->refresh()->nfse_servico_id);
        $ids = collect([$inicial, $completa, $facial, $corporal])->map(fn ($nota) => $nota->refresh()->nfse_servico_id);
        $this->assertFalse($ids->contains(null));
        $this->assertCount(4, $ids->unique());
        $this->assertSame(['170101'], Servico::daEmpresa($this->empresa)->distinct()->pluck('codigo_tributacao_nacional')->all());
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_divisao_preserva_pendencias_e_rejeita_lote_desatualizado_ou_cadastro_de_outra_empresa(): void
    {
        $this->salvarSenha();
        $a = $this->analisarXml(descricao: 'Consultoria');
        $b = $this->analisarXml(descricao: 'Planejamento');
        $outraEmpresa = Empresa::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'ativo' => true]);
        $alheio = Servico::forceCreate([
            'empresa_operadora_id' => $outraEmpresa->empresa_operadora_id, 'empresa_id' => $outraEmpresa->id,
            'codigo' => 'OUTRO', 'nome' => 'Consultoria', 'descricao' => 'Consultoria', 'codigo_tributacao_nacional' => '170101', 'ativo' => true,
        ]);
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $cadastros = app(CadastrosAcervoNfse::class);
        $familia = $cadastros->familias($this->empresa)->sole();
        $versao = $cadastros->versaoFamilia($familia);
        $indices = array_flip(array_column($familia['descricoes'], 'texto'));
        $codigos = ['codigo_tributacao_nacional' => '170101', 'codigo_tributacao_municipal' => null, 'nbs' => null];
        try {
            $cadastros->confirmarDivisao($this->empresa, $familia['chave'], $versao, $codigos,
                [['nome' => 'Consultoria', 'descricao' => 'Consultoria'], ['existente_id' => $alheio->id]],
                [$indices['Consultoria'] => '0', $indices['Planejamento'] => '1']);
            $this->fail('Cadastro de outra empresa não pode ser vinculado.');
        } catch (ValidationException) {
            $this->assertSame(0, Servico::daEmpresa($this->empresa)->count());
            $this->assertNull($a->refresh()->nfse_servico_id);
            $this->assertNull($b->refresh()->nfse_servico_id);
        }
        $cadastros->confirmarDivisao($this->empresa, $familia['chave'], $versao, $codigos,
            [['nome' => 'Consultoria', 'descricao' => 'Consultoria']], [$indices['Consultoria'] => '0', $indices['Planejamento'] => '']);
        $this->assertNotNull($a->refresh()->nfse_servico_id);
        $this->assertNull($b->refresh()->nfse_servico_id);
        $this->expectException(ValidationException::class);
        $cadastros->confirmarDivisao($this->empresa, $familia['chave'], $versao, $codigos,
            [['nome' => 'Planejamento', 'descricao' => 'Planejamento']], [$indices['Planejamento'] => '0']);
    }

    public function test_retencao_exige_confirmacao_respeita_vigencia_e_heranca(): void
    {
        $this->salvarSenha();
        $nota = $this->analisarXml();
        $this->analisarXml(retencao: '1');
        session(['empresa_selecionada_id' => $this->empresa->id]);
        app(CadastrosAcervoNfse::class)->confirmar($this->empresa, $nota->id, []);
        $nota->refresh();
        $iss = app(\App\Services\Nfse\RetencaoAcervoNfse::class);
        $resolver = fn ($data, $cidade = '4316907') => $iss->resolver($this->empresa, $nota->nfse_tomador_id, $nota->nfse_servico_id, $data, $cidade);
        $this->assertCount(2, $iss->historico($this->empresa, $nota));
        $this->assertNull($resolver('2026-12-01'));
        Livewire::test(AcervoHistorico::class, ['empresaId'=>$this->empresa->id])->call('abrirDetalhes', $nota->id)
            ->call('confirmarRetencao')->assertForbidden();
        auth()->user()->update(['role'=>'admin']);
        $tela = Livewire::test(AcervoHistorico::class, ['empresaId'=>$this->empresa->id])->call('abrirDetalhes', $nota->id)
            ->assertSee('Há tratamentos diferentes')->set('vigencia', '2026-10-01');
        foreach (['empresa'=>'0','servico'=>'2','tomador'=>'0','combinacao'=>'2'] as $escopo=>$decisao) {
            $tela->set('escopoIss', $escopo)->set('decisao', $decisao)->call('confirmarRetencao')->assertHasNoErrors();
            $this->assertSame($escopo === 'tomador' ? 'revisar' : $decisao, $resolver('2026-12-01'));
        }
        $preparo = app(\App\Services\Nfse\PreparacaoNfse::class);
        $preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo'=>true]);
        $dados = ['tomador_id'=>$nota->nfse_tomador_id, 'servico_id'=>$nota->nfse_servico_id,
            'competencia'=>'2026-11-01', 'descricao'=>'Consultoria', 'valor'=>'100.00',
            'tributacao'=>['municipio_prestacao'=>'4316907']];
        $rascunho = $preparo->salvarRascunho($this->empresa->id, (string) \Illuminate\Support\Str::uuid(), $dados);
        $this->assertSame('2', $rascunho->snapshot['tributacao']['iss_retido']);
        $dados['tributacao']['iss_retido'] = '0';
        $ajuste = $preparo->salvarRascunho($this->empresa->id, (string) \Illuminate\Support\Str::uuid(), $dados);
        $this->assertSame('0', $ajuste->snapshot['tributacao']['iss_retido']);
        $this->assertNull($resolver('2026-09-01'));
        $this->assertNull($resolver('2026-12-01', '4314902'));
        $tela->set('decisao','herdar')->set('vigencia','2026-12-01')->call('confirmarRetencao')->assertHasNoErrors();
        $this->assertSame('revisar', $resolver('2026-12-01'));
        $this->assertSame('2', $resolver('2026-11-01'));
        $nota->update(['situacao'=>'P100_CANCELADA']);
        $this->assertSame('revisar', $resolver('2026-12-01'));
    }
}
