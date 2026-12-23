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
}
