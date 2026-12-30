<?php

namespace Tests\Feature;

use App\Livewire\Nfse\Conferencia;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\ConferenciaEvento;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\User;
use App\Services\Nfse\ConferenciaNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class NfseConferenciaTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private Empresa $outra;
    private PreparacaoNfse $preparo;
    private ConferenciaNfse $conferencia;
    private array $dados;

    protected function setUp(): void
    {
        parent::setUp();
        $a = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $a->id, 'ativo' => true]);
        $this->outra = Empresa::factory()->create(['empresa_operadora_id' => $a->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $a->id, 'role' => 'admin', 'ativo' => true]));
        $this->preparo = app(PreparacaoNfse::class);
        $this->conferencia = app(ConferenciaNfse::class);
        $this->dados = $this->configurar($this->empresa);
    }

    private function configurar(Empresa $empresa): array
    {
        $this->preparo->salvarConfiguracao($empresa->id, ['habilitado_preparo' => true]);
        $tomador = $this->preparo->salvarTomador($empresa->id, null, ['documento' => '52998224725', 'nome' => 'Tomador teste', 'ativo' => true]);
        $servico = $this->preparo->salvarServico($empresa->id, null, ['codigo' => 'S1', 'nome' => 'Serviço teste', 'descricao' => 'Serviço teste', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        return ['tomador_id' => $tomador->id, 'servico_id' => $servico->id, 'competencia' => '2026-11-01', 'descricao' => 'Serviço teste', 'valor' => '100.01'];
    }

    private function nota(array $alteracoes = []): Nota
    {
        return $this->preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), array_replace($this->dados, $alteracoes))->refresh();
    }

    public function test_edicao_em_massa_preserva_identidade_e_audita(): void
    {
        $a = $this->nota();
        $b = $this->nota(['valor' => '100.02']);
        $this->conferencia->editar($this->empresa->id, '2026-11', [$a->id => 1, $b->id => 1], ['valor' => '150.55']);
        $this->assertSame('150.55', $a->refresh()->valor);
        $this->assertSame('150.55', $b->refresh()->valor);
        $this->assertSame(2, $a->versao);
        $this->assertSame($this->dados['tomador_id'], $a->tomador_id);
        $evento = ConferenciaEvento::daEmpresa($this->empresa)->where('nota_id', $a->id)->firstOrFail();
        $this->assertSame('100.01', $evento->antes['valor']);
        $this->assertSame('150.55', $evento->depois['valor']);
    }

    public function test_versao_desatualizada_nao_sobrescreve_rascunho(): void
    {
        $nota = $this->nota();
        $this->conferencia->editar($this->empresa->id, '2026-11', [$nota->id => 1], ['valor' => '125.00']);
        $this->expectException(ValidationException::class);
        $this->conferencia->editar($this->empresa->id, '2026-11', [$nota->id => 1], ['valor' => '999.00']);
    }

    public function test_lote_preserva_snapshot_total_e_retorna_a_rascunho(): void
    {
        $a = $this->nota();
        $b = $this->nota(['valor' => '0.02']);
        $lote = $this->conferencia->prepararLote($this->empresa->id, '2026-11', [$a->id => 1, $b->id => 1], '');
        $this->assertSame('100.03', $lote->valor_total);
        $this->assertSame('preparado', $lote->status);
        $this->assertSame('em_lote', $a->refresh()->status);
        $this->assertEquals($lote->id, $a->lote_id);
        $this->assertCount(2, $lote->snapshot);
        $this->conferencia->desfazerLote($this->empresa->id, $lote->id);
        $this->assertSame('rascunho', $a->refresh()->status);
        $this->assertNull($a->lote_id);
        $this->assertSame(3, $a->versao);
        $this->assertSame('desfeito', $lote->refresh()->status);
        $this->assertCount(2, $lote->snapshot);
    }

    public function test_reune_selecao_parcial_de_lotes_sem_mover_notas_restantes(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $a = $this->nota();
        $b = $this->nota(['valor' => '200.02']);
        $c = $this->nota(['valor' => '300.03']);
        $lote1 = $this->conferencia->prepararLote($this->empresa->id, '2026-11', [$a->id => 1], '');
        $lote2 = $this->conferencia->prepararLote($this->empresa->id, '2026-11', [$b->id => 1, $c->id => 1], '');
        $novo = $this->conferencia->reunirPreparadas($this->empresa->id, [$a->id => 2, $b->id => 2]);
        $this->assertSame('300.03', $novo->valor_total);
        $this->assertEquals($novo->id, $a->refresh()->lote_id);
        $this->assertEquals($novo->id, $b->refresh()->lote_id);
        $this->assertEquals($lote2->id, $c->refresh()->lote_id);
        $this->assertEquals(1, $lote2->refresh()->quantidade);
        $this->assertSame('300.03', $lote2->valor_total);
        $this->assertSame('preparado', $lote2->status);
        $this->assertSame('desfeito', $lote1->refresh()->status);
        $this->assertSame(3, $a->versao);
        $this->assertSame(2, $c->versao);
        $this->assertEquals(2, ConferenciaEvento::daEmpresa($this->empresa)->where('acao', 'reagrupar_lote')->count());
    }

    public function test_resumo_a_emitir_inclui_notas_em_lote(): void
    {
        $a = $this->nota();
        $b = $this->nota(['valor' => '200.02']);
        $this->conferencia->prepararLote($this->empresa->id, '2026-11', [$a->id => 1], '');
        $dados = app(\App\Services\Nfse\ListagemNotasNfse::class)->consultar($this->empresa, '2026-11', '', 'a_emitir', '', 'id', 'desc', 20);
        $this->assertSame(2, $dados['resumo']['a_emitir']);
        $this->assertEquals(300.03, $dados['resumo']['valor_a_emitir']);
        $this->assertSame(1, $dados['resumo']['lotes']);
        $this->assertSame(1, $dados['resumo']['rascunhos']);
        $this->assertSame(2, $dados['registros']->total());
        $this->assertSame(1, $dados['prontas']->count());
        $this->assertEquals($a->id, $dados['prontas']->first()->id);
    }

    public function test_possivel_duplicidade_exige_justificativa(): void
    {
        $a = $this->nota();
        $b = $this->nota();
        try {
            $this->conferencia->prepararLote($this->empresa->id, '2026-11', [$a->id => 1, $b->id => 1], '');
            $this->fail('O lote deveria exigir justificativa.');
        } catch (ValidationException) {
            $this->assertSame(0, Lote::daEmpresa($this->empresa)->count());
        }
        $lote = $this->conferencia->prepararLote($this->empresa->id, '2026-11', [$a->id => 1, $b->id => 1], 'Dois atendimentos distintos.');
        $this->assertSame('Dois atendimentos distintos.', $lote->justificativa_alertas);
    }

    public function test_nao_permite_selecionar_nota_de_outra_empresa(): void
    {
        $nota = $this->preparo->salvarRascunho($this->outra->id, (string) Str::uuid(), $this->configurar($this->outra))->refresh();
        $this->expectException(ValidationException::class);
        $this->conferencia->prepararLote($this->empresa->id, '2026-11', [$nota->id => 1], '');
    }

    public function test_nao_permite_editar_item_em_lote(): void
    {
        $nota = $this->nota();
        $this->conferencia->prepararLote($this->empresa->id, '2026-11', [$nota->id => 1], '');
        $this->expectException(ValidationException::class);
        $this->conferencia->editar($this->empresa->id, '2026-11', [$nota->id => 2], ['valor' => '99.99']);
    }

    public function test_descartar_preserva_historico_e_nao_considera_na_comparacao(): void
    {
        $anterior = $this->nota(['competencia' => '2026-10-01', 'valor' => '80.00']);
        $atual = $this->nota();
        $this->assertSame('80.00', $this->conferencia->anterior($this->empresa, $atual));
        $this->conferencia->descartar($this->empresa->id, '2026-10', [$anterior->id => 1]);
        $this->assertSame('descartada', $anterior->refresh()->status);
        $this->assertNull($this->conferencia->anterior($this->empresa, $atual));
    }

    public function test_preparacao_do_lote_atualiza_cadastros_sem_edicao_manual(): void
    {
        $nota = $this->nota();
        $segunda = $this->nota(['valor' => '210.00']);
        $this->preparo->salvarTomador($this->empresa->id, $nota->tomador_id, ['documento' => '52998224725', 'nome' => 'Tomador revisado', 'ativo' => true]);
        $this->preparo->salvarServico($this->empresa->id, $nota->servico_id, ['codigo' => 'S1', 'nome' => 'Serviço revisado', 'descricao' => 'Descrição padrão revisada', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $lote = $this->conferencia->prepararLote($this->empresa->id, '2026-11', [$nota->id => $nota->versao, $segunda->id => $segunda->versao], '');
        $this->assertSame('310.01', $lote->valor_total);
        $this->assertSame('preparado', $lote->status);
        foreach ([$nota, $segunda] as $n) {
            $n->refresh();
            $item = collect($lote->snapshot)->firstWhere('id', $n->id);
            $this->assertSame('Tomador revisado', $item['snapshot']['tomador']['nome']);
            $this->assertSame('Serviço revisado', $item['snapshot']['servico']['nome']);
            $this->assertSame('Serviço teste', $n->descricao);
            $this->assertSame('em_lote', $n->status);
            $this->assertSame($item['versao'] + 1, $n->versao);
            $this->assertSame($this->normalizarObjetoJson($item['snapshot']), $this->normalizarObjetoJson($n->snapshot));
            $this->assertDatabaseHas('nfse_conferencia_eventos', ['nota_id' => $n->id, 'acao' => 'atualizar_tributacao']);
        }
        $this->assertSame('100.01', $nota->valor);
        $this->assertSame('210.00', $segunda->valor);
    }

    public function test_edicao_individual_pode_corrigir_competencia(): void
    {
        $nota = $this->nota();
        $this->conferencia->editar($this->empresa->id, '2026-11', [$nota->id => 1], ['competencia' => '2026-12-01']);
        $this->assertSame('2026-12-01', $nota->refresh()->competencia->toDateString());
        $this->assertSame(0, $this->conferencia->consulta($this->empresa->id, '2026-11')->count());
    }

    public function test_tela_exclui_individualmente_e_em_lote_preservando_historico(): void
    {
        $a = $this->nota();
        $b = $this->nota(['valor' => '100.02']);
        $c = $this->nota(['valor' => '100.03']);
        $tela = Livewire::test(Conferencia::class, ['empresaId' => $this->empresa->id])->set('mes', '2026-11')
            ->call('selecionarTodas')
            ->assertSee('Excluir selecionadas (3)')
            ->call('excluirRascunho', $a->id, $a->versao)
            ->assertHasNoErrors()
            ->assertSet('selecionadas', [$b->id => 1, $c->id => 1])
            ->assertSee('Excluir selecionadas (2)');
        $this->assertSame('descartada', $a->refresh()->status);
        $tela->call('descartar')->assertHasNoErrors()->assertSet('selecionadas', [])
            ->assertSee('Nenhuma nota encontrada.');
        foreach ([$a, $b, $c] as $nota) {
            $this->assertSame('descartada', $nota->refresh()->status);
            $this->assertDatabaseHas('nfse_conferencia_eventos', ['nota_id' => $nota->id, 'acao' => 'descartar']);
        }
    }

    public function test_exclusao_em_lote_e_atomica_quando_ha_tentativa_de_emissao(): void
    {
        $a = $this->nota();
        $b = $this->nota(['valor' => '100.02']);
        $b->portal = ['estado' => 'erro', 'tentativa_emissao' => true];
        $b->save();
        try {
            $this->conferencia->descartar($this->empresa->id, '2026-11', [$a->id => $a->versao, $b->id => $b->versao]);
            $this->fail('A exclusão deveria ter sido bloqueada.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('conferencia', $e->errors());
        }
        $this->assertSame('rascunho', $a->refresh()->status);
        $this->assertSame('rascunho', $b->refresh()->status);
    }

    public function test_exclusao_individual_bloqueia_outra_empresa_e_versao_antiga(): void
    {
        $nota = $this->nota();
        $outra = $this->preparo->salvarRascunho($this->outra->id, (string) Str::uuid(), $this->configurar($this->outra))->refresh();
        $tela = Livewire::test(Conferencia::class, ['empresaId' => $this->empresa->id])->set('mes', '2026-11');
        $tela->call('excluirRascunho', $outra->id, $outra->versao)->assertHasErrors('conferencia');
        $tela->call('excluirRascunho', $nota->id, $nota->versao + 1)->assertHasErrors('conferencia');
        $this->assertSame('rascunho', $outra->refresh()->status);
        $this->assertSame('rascunho', $nota->refresh()->status);
    }

    public function test_tela_seleciona_rascunhos_da_competencia(): void
    {
        $a = $this->nota();
        $b = $this->nota(['valor' => '100.02']);
        $this->nota(['competencia' => '2026-10-01']);
        Livewire::test(Conferencia::class, ['empresaId' => $this->empresa->id])->set('mes', '2026-11')
            ->assertSee('Selecionar todas (2)')
            ->call('selecionarTodas')->assertSet('selecionadas', [$a->id => 1, $b->id => 1])->assertSee('200,03')
            ->call('alternar', $a->id)->assertSet('selecionadas', [$b->id => 1])
            ->call('selecionarTodas')->assertSet('selecionadas', [$a->id => 1, $b->id => 1])
            ->call('limparSelecao')->assertSet('selecionadas', []);
    }

    public function test_conferencia_e_lotes_fica_no_menu_somente_dos_perfis_avancados(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $item = '>Conferência e lotes</a>';
        $this->get(route('nfse.central', ['aba' => 'importar']))->assertOk()->assertSee($item, false);

        $operador = User::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'role' => 'operador', 'ativo' => true]);
        $this->actingAs($operador);
        $this->get(route('nfse.central', ['aba' => 'importar']))->assertOk()->assertDontSee($item, false);
        $this->get(route('nfse.inicio'))->assertOk()->assertDontSee('Conferência e lotes');
        // O endereço continua aberto para os links de correção de lote que partem das notas.
        $this->get(route('nfse.central', ['aba' => 'conferencia']))->assertOk()->assertSee('Ferramenta avançada');
    }
}
