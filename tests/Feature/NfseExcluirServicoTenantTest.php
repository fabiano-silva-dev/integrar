<?php

namespace Tests\Feature;

use App\Livewire\Nfse\CentralEmissao;
use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Atividade;
use App\Models\Nfse\PerfilTributario;
use App\Models\Nfse\Servico;
use App\Models\User;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class NfseExcluirServicoTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private Servico $servico;

    protected function setUp(): void
    {
        parent::setUp();
        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $op->id, 'role' => 'admin', 'ativo' => true]));
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true, 'regime_tributario' => 'normal']);
        $this->servico = $preparo->salvarServico($this->empresa->id, null, ['codigo' => '1', 'nome' => 'Manutenção predial', 'descricao' => 'Manutenção', 'codigo_tributacao_nacional' => '171901', 'ativo' => true]);
        session(['empresa_selecionada_id' => $this->empresa->id]);
    }

    public function test_exclui_servico_sem_uso_com_perfis_e_libera_notas_do_acervo(): void
    {
        $perfil = new PerfilTributario(['servico_id' => $this->servico->id, 'usuario_id' => auth()->id(), 'escopo' => 'servico:'.$this->servico->id, 'vigencia' => '2026-01-01', 'dados' => []]);
        $perfil->forceFill(['empresa_id' => $this->empresa->id, 'empresa_operadora_id' => $this->empresa->empresa_operadora_id])->save();
        $acervo = DocumentoFiscal::create([
            'empresa_operadora_id' => $this->empresa->empresa_operadora_id,
            'empresa_id' => $this->empresa->id, 'tipo_documento' => 'nfse', 'entrada_saida' => 'S',
            'situacao' => 'P100_GERADA', 'numero' => '456', 'data_emissao' => '2026-10-10',
            'valor_total' => 150, 'nfse_enriquecimento_status' => 'xml_confirmado',
        ]);
        $acervo->forceFill(['nfse_servico_id' => $this->servico->id, 'nfse_grupo' => str_repeat('a', 64)])->save();

        Livewire::test(CentralEmissao::class)->call('mudarAba', 'servicos')
            ->assertSee('Excluir')
            ->call('editar', $this->servico->id)->assertSee('Excluir serviço')
            ->call('excluirServico', $this->servico->id)->assertHasNoErrors()
            ->assertSet('formularioAberto', false)->assertSee('Serviço excluído.');

        $this->assertNull(Servico::find($this->servico->id));
        $this->assertNull(PerfilTributario::find($perfil->id));
        $this->assertNull($acervo->refresh()->nfse_servico_id);
        $this->assertSame(str_repeat('a', 64), $acervo->nfse_grupo);
        $this->assertTrue(Atividade::where('acao', 'excluir_servico')->where('registro_id', $this->servico->id)->exists());
    }

    public function test_bloqueia_servico_usado_em_nota_mesmo_rascunho_excluido(): void
    {
        $preparo = app(PreparacaoNfse::class);
        $tomador = $preparo->salvarTomador($this->empresa->id, null, ['documento' => '52998224725', 'nome' => 'Tomador', 'ativo' => true]);
        $nota = $preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), ['tomador_id' => $tomador->id, 'servico_id' => $this->servico->id, 'competencia' => '2026-12-16', 'descricao' => 'Rascunho', 'valor' => '10.00']);
        $preparo->excluirRascunho($this->empresa->id, $nota->id, $nota->versao);

        Livewire::test(CentralEmissao::class)->call('mudarAba', 'servicos')
            ->call('excluirServico', $this->servico->id)
            ->assertHasErrors('servico')
            ->assertSee('incluindo rascunhos excluídos')->assertSee('Desmarque');

        $this->assertNotNull(Servico::find($this->servico->id));
    }

    public function test_nao_exclui_servico_de_outro_escritorio(): void
    {
        $outraOp = EmpresasOperadora::factory()->create(['ativo' => true]);
        $outra = Empresa::factory()->create(['empresa_operadora_id' => $outraOp->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $outraOp->id, 'role' => 'admin', 'ativo' => true]));
        session(['empresa_selecionada_id' => $outra->id]);

        try {
            app(PreparacaoNfse::class)->excluirServico($outra->id, $this->servico->id);
            $this->fail('Serviço de outro escritório não pode ser excluído.');
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException|\Symfony\Component\HttpKernel\Exception\HttpException) {
        }
        $this->assertTrue(Servico::withoutGlobalScopes()->whereKey($this->servico->id)->exists());
    }
}
