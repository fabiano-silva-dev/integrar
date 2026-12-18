<?php

namespace Tests\Feature;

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
use App\Services\Nfse\OnboardingAutomacaoNfse;
use Database\Seeders\PortaisIntegracaoSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class NfseOnboardingAutomacaoTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;

    private PortalIntegracao $portal;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(PortaisIntegracaoSeeder::class);
        $operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $operadora->id, 'cnpj' => '11222333000181', 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $operadora->id, 'role' => 'operador', 'ativo' => true]));
        $this->portal = PortalIntegracao::query()->where('codigo', 'nfse_nacional')->firstOrFail();
        Queue::fake();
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

        // A fase de provisionamento não consulta o portal nem dispara uma execução manual.
        Queue::assertNothingPushed();
        $this->assertSame(0, AutomacaoExecucao::query()->where('empresa_id', $this->empresa->id)->count());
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
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $operadora->id, 'role' => 'operador', 'ativo' => true]));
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

    public function test_catalogo_indisponivel_preserva_acesso_sem_inventar_automacao(): void
    {
        $this->portal->update(['ativo' => false]);
        $this->salvarSenha();
        $this->assertSame('indisponivel', app(OnboardingAutomacaoNfse::class)->situacao($this->empresa));
        $this->assertFalse(EmpresaIntegracao::query()->where('empresa_id', $this->empresa->id)->exists());
    }
}
