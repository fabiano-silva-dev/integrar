<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Nota;
use App\Models\User;
use App\Services\Nfse\ConferenciaNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\RecorrenciasNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class NfseRecorrenciasTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private RecorrenciasNfse $service;
    private PreparacaoNfse $preparo;
    private array $dados;

    protected function setUp(): void
    {
        parent::setUp();
        $a = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $a->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $a->id, 'role' => 'admin', 'ativo' => true]));
        $this->preparo = app(PreparacaoNfse::class);
        $this->service = app(RecorrenciasNfse::class);
        $this->preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true]);
        $t = $this->preparo->salvarTomador($this->empresa->id, null, ['documento' => '52998224725', 'nome' => 'Tomador teste', 'ativo' => true]);
        $s = $this->preparo->salvarServico($this->empresa->id, null, ['codigo' => 'S1', 'nome' => 'Serviço teste', 'descricao' => 'Serviço teste', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $this->dados = ['referencia' => 'C1', 'tomador_id' => $t->id, 'servico_id' => $s->id, 'inicio' => '2026-11', 'fim' => null, 'dia' => 31, 'valor' => '100.01', 'descricao' => 'Mensalidade {mes}/{ano}'];
    }

    private function gerar(string $mes): int
    {
        $p = $this->service->previa($this->empresa->id, $mes);
        return $this->service->gerar($this->empresa->id, $mes, $p['conferencia']);
    }

    public function test_geracao_mensal_idempotente_e_data_ajustada(): void
    {
        $r = $this->service->cadastrar($this->empresa->id, $this->dados);
        $p = $this->service->previa($this->empresa->id, '2027-02');
        $this->assertSame('2027-02-28', $p['linhas'][0]['data']);
        $this->assertSame(1, $this->service->gerar($this->empresa->id, '2027-02', $p['conferencia']));
        $n = Nota::daEmpresa($this->empresa)->where('recorrencia_id', $r->id)->firstOrFail();
        $this->assertSame('rascunho', $n->status);
        $this->assertSame('Mensalidade 02/2027', $n->descricao);
        $this->assertSame(0, $this->service->previa($this->empresa->id, '2027-02')['aptas']);
        $this->expectException(ValidationException::class);
        $this->service->gerar($this->empresa->id, '2027-02', $p['conferencia']);
    }

    public function test_reajuste_respeita_vigencia_e_nao_altera_nota_antiga(): void
    {
        $r = $this->service->cadastrar($this->empresa->id, $this->dados);
        $this->gerar('2026-11');
        $this->service->reajustar($this->empresa->id, $r->id, '2026-12', ['valor' => '150.00', 'descricao' => 'Reajustada']);
        $this->gerar('2026-12');
        $this->assertSame(['100.01', '150.00'], Nota::daEmpresa($this->empresa)->orderBy('id')->pluck('valor')->all());
    }

    public function test_pausa_retomada_e_encerramento(): void
    {
        $r = $this->service->cadastrar($this->empresa->id, $this->dados);
        $this->service->pausar($this->empresa->id, $r->id, '2026-11', true);
        $this->assertSame('pausada', $this->service->previa($this->empresa->id, '2026-11')['linhas'][0]['status']);
        $this->service->pausar($this->empresa->id, $r->id, '2026-11', false);
        $this->assertSame(1, $this->gerar('2026-11'));
        $this->service->encerrar($this->empresa->id, $r->id, '2026-11');
        $this->assertSame([], $this->service->previa($this->empresa->id, '2026-12')['linhas']);
    }

    public function test_avulsa_com_mesmo_tomador_servico_bloqueia_geracao(): void
    {
        $this->service->cadastrar($this->empresa->id, $this->dados);
        $this->preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), ['tomador_id' => $this->dados['tomador_id'], 'servico_id' => $this->dados['servico_id'], 'competencia' => '2026-11-01', 'valor' => '99.00', 'descricao' => 'Avulsa']);
        $this->assertSame('outra_origem', $this->service->previa($this->empresa->id, '2026-11')['linhas'][0]['status']);
    }

    public function test_descartada_nao_e_recriada_e_mes_nao_pode_ser_trocado(): void
    {
        $this->service->cadastrar($this->empresa->id, $this->dados);
        $this->gerar('2026-11');
        $n = Nota::daEmpresa($this->empresa)->firstOrFail()->refresh();
        $c = app(ConferenciaNfse::class);
        try {
            $c->editar($this->empresa->id, '2026-11', [$n->id => $n->versao], ['competencia' => '2026-12-01']);
            $this->fail('A troca de competência deveria falhar.');
        } catch (ValidationException) {
            $this->assertSame('2026-11-30', $n->refresh()->competencia->toDateString());
        }
        $c->descartar($this->empresa->id, '2026-11', [$n->id => $n->versao]);
        $this->assertSame(0, $this->service->previa($this->empresa->id, '2026-11')['aptas']);
    }

    public function test_nao_permite_vincular_tomador_de_outro_prestador(): void
    {
        $outra = Empresa::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'ativo' => true]);
        $this->preparo->salvarConfiguracao($outra->id, ['habilitado_preparo' => true]);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $this->service->cadastrar($outra->id, $this->dados);
    }

    public function test_contratos_abrem_formulario_em_modal_e_retornam_apos_salvar(): void
    {
        $r = $this->service->cadastrar($this->empresa->id, $this->dados);
        \Livewire\Livewire::test(\App\Livewire\Nfse\Recorrencias::class, ['empresaId' => $this->empresa->id, 'mesInicial' => '2026-11'])
            ->call('mudarAba', 'contratos')->assertSet('formularioAberto', false)->assertSee('C1')
            ->assertDontSee('wire:submit="cadastrar"', false)
            ->set('busca', 'Tomador')->call('novoContrato')->assertSet('formularioAberto', true)
            ->assertSeeHtml('role="dialog"')->assertSeeHtml('wire:submit="cadastrar"')
            ->set('form.referencia', 'Alteração cancelada')->call('voltarListagem')
            ->assertSet('formularioAberto', false)->assertSet('form', [])->assertSet('busca', 'Tomador')
            ->call('abrirReajuste', $r->id)->assertSet('reajustando', $r->id)->assertSet('reajuste.valor', '100.01')
            ->call('cancelarReajuste')->assertSet('reajustando', null)
            ->call('novoContrato')
            ->set('form.tomador_id', $this->dados['tomador_id'])
            ->set('form.servico_id', $this->dados['servico_id'])
            ->set('form.inicio', '2026-12')
            ->set('form.valor', '200.00')->set('form.descricao', 'Segundo contrato')
            ->call('cadastrar')->assertHasNoErrors()
            ->assertSet('formularioAberto', false)->assertSee('Tomador teste — Serviço teste');
    }

    public function test_referencia_e_sugerida_quando_fica_em_branco(): void
    {
        $sem = ['referencia' => ''] + $this->dados;
        $this->assertSame('Tomador teste — Serviço teste', $this->service->cadastrar($this->empresa->id, $sem)->referencia);
        $this->assertSame('Tomador teste — Serviço teste (2)', $this->service->cadastrar($this->empresa->id, $sem)->referencia);
    }

    private function contrato(string $referencia, string $valor, ?int $tomadorId = null): \App\Models\Nfse\Recorrencia
    {
        return $this->service->cadastrar($this->empresa->id, ['referencia' => $referencia, 'valor' => $valor, 'inicio' => '2026-11',
            'tomador_id' => $tomadorId ?? $this->dados['tomador_id']] + $this->dados);
    }

    private function tela(string $mes = '2026-12')
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);

        return \Livewire\Livewire::test(\App\Livewire\Nfse\Recorrencias::class, ['empresaId' => $this->empresa->id, 'mesInicial' => $mes]);
    }

    public function test_faturamento_agrupa_situacoes_para_o_usuario(): void
    {
        $apto = $this->contrato('A', '100.00');
        $repetido1 = $this->contrato('B1', '200.00');
        $repetido2 = $this->contrato('B2', '200.00');
        $pausado = $this->contrato('P', '300.00');
        $this->service->pausar($this->empresa->id, $pausado->id, '2026-12', true);
        $inativo = $this->preparo->salvarTomador($this->empresa->id, null, ['documento' => '11144477735', 'nome' => 'Inativo', 'ativo' => true]);
        $semCadastro = $this->contrato('I', '400.00', $inativo->id);
        $this->preparo->salvarTomador($this->empresa->id, $inativo->id, ['documento' => '11144477735', 'nome' => 'Inativo', 'ativo' => false]);

        $linhas = collect($this->service->previa($this->empresa->id, '2026-12')['linhas'])->keyBy('id');
        $this->assertSame('emitir', $linhas[$apto->id]['grupo']);
        $this->assertSame('pendente', $linhas[$apto->id]['situacao']);
        $this->assertSame(['duplicidade', 'duplicidade'], [$linhas[$repetido1->id]['situacao'], $linhas[$repetido2->id]['situacao']]);
        $this->assertSame('atencao', $linhas[$repetido1->id]['grupo']);
        $this->assertSame('fora', $linhas[$pausado->id]['grupo']);
        $this->assertSame(['cadastro', 'tomador'], [$linhas[$semCadastro->id]['situacao'], $linhas[$semCadastro->id]['correcao']]);

        $this->tela()->assertSet('selecionados', [$apto->id => $linhas[$apto->id]['hash']])
            ->assertSee('Para emitir')->assertSee('Precisa de atenção')->assertSee('Emitir 1 nota · R$ 100,00')
            ->assertSee('Abrir tomadores')->assertDontSeeHtml('onclick="return confirm');
    }

    public function test_emite_somente_os_selecionados_com_uma_confirmacao(): void
    {
        $a = $this->contrato('A', '100.00');
        $b = $this->contrato('B', '150.00');
        $c = $this->contrato('C', '175.50');
        $iniciado = null;
        $this->partialMock(\App\Services\Nfse\EmissaoLoteNfse::class, function ($mock) use (&$iniciado) {
            $mock->shouldReceive('iniciar')->once()->andReturnUsing(function ($empresaId, $loteId) use (&$iniciado) {
                $iniciado = [$empresaId, $loteId];
            });
        });
        $tela = $this->tela();
        $this->assertCount(3, $tela->get('selecionados'));
        $hash = $tela->get('selecionados')[$c->id];
        $tela->call('alternarSelecao', $c->id, $hash)->assertSee('Emitir 2 notas · R$ 250,00')
            ->call('abrirConfirmacao')->assertHasNoErrors()
            ->assertSee('Emitir NFS-e de 12/2026')->assertSee('R$ 250,00')->assertSee('Depois de autorizada');
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->where('status', '!=', 'rascunho')->count(), 'Nada é transmitido antes da confirmação.');
        $this->assertSame([$a->id, $b->id], array_keys($tela->get('selecionados')), 'O preparo não desfaz a marcação do usuário.');
        $tela->assertSee('2 notas marcadas')->call('fecharFaturamento')->assertSet('confirmacao', [])
            ->assertSee('2 notas marcadas')->call('abrirConfirmacao')->assertHasNoErrors();
        $this->assertSame(2, Nota::daEmpresa($this->empresa)->count(), 'Reabrir a confirmação reaproveita os rascunhos.');

        $tela->call('confirmarFaturamento')->assertHasNoErrors()->assertSee('Emitindo NFS-e de 12/2026')->assertSeeHtml('wire:poll.2s');
        $notas = Nota::daEmpresa($this->empresa)->orderBy('recorrencia_id')->get();
        $this->assertSame([$a->id, $b->id], $notas->pluck('recorrencia_id')->all());
        $this->assertSame(['em_lote', 'em_lote'], $notas->pluck('status')->all());
        $this->assertSame([$this->empresa->id, $notas->first()->lote_id], $iniciado);
        $lote = \App\Models\Nfse\Lote::findOrFail($notas->first()->lote_id);
        $this->assertSame([2, '250.00', null], [(int) $lote->quantidade, (string) $lote->valor_total, $lote->justificativa_alertas]);

        $notas->each(fn ($n) => $n->forceFill(['status' => 'emitida', 'portal' => ['estado' => 'emitida', 'numero_nfse' => (string) $n->id]])->saveQuietly());
        $tela->call('$refresh')->assertSee('NFS-e emitidas')->assertSee('2 de 2 emitidas')->assertDontSeeHtml('wire:poll.2s')
            ->call('fecharFaturamento')->assertSet('confirmacao', [])->assertSet('selecionados', [$c->id => $hash]);
    }

    public function test_mudanca_em_item_selecionado_exige_nova_confirmacao_e_nao_selecionado_nao_bloqueia(): void
    {
        $a = $this->contrato('A', '100.00');
        $b = $this->contrato('B', '150.00');
        $this->partialMock(\App\Services\Nfse\EmissaoLoteNfse::class, fn ($mock) => $mock->shouldNotReceive('iniciar'));
        $tela = $this->tela();
        $this->service->reajustar($this->empresa->id, $a->id, '2026-12', ['valor' => '120.00', 'descricao' => 'Reajustada']);
        $tela->call('abrirConfirmacao')->assertHasErrors('faturamento')->assertSet('confirmacao', [])->assertSee('A situação de A mudou');
        $this->assertSame([$b->id], array_keys($tela->get('selecionados')));
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count());

        $this->service->reajustar($this->empresa->id, $a->id, '2027-01', ['valor' => '130.00', 'descricao' => 'Outra']);
        $tela->call('abrirConfirmacao')->assertHasNoErrors()->assertSee('Emitir 1 nota');
        $this->assertSame([$b->id], Nota::daEmpresa($this->empresa)->pluck('recorrencia_id')->all());
    }

    public function test_reune_nota_ja_preparada_e_rascunho_novo_no_mesmo_lote(): void
    {
        $a = $this->contrato('A', '100.00');
        $b = $this->contrato('B', '150.00');
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $this->gerar('2026-12');
        $notaA = Nota::daEmpresa($this->empresa)->where('recorrencia_id', $a->id)->firstOrFail();
        $notaB = Nota::daEmpresa($this->empresa)->where('recorrencia_id', $b->id)->firstOrFail();
        app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-12', [$notaA->id => $notaA->versao], '');
        $situacoes = collect($this->service->previa($this->empresa->id, '2026-12')['linhas'])->pluck('situacao', 'id');
        $this->assertSame(['preparada', 'rascunho'], [$situacoes[$a->id], $situacoes[$b->id]]);
        $this->partialMock(\App\Services\Nfse\EmissaoLoteNfse::class, fn ($mock) => $mock->shouldReceive('iniciar')->once());

        $this->tela()->call('abrirConfirmacao')->assertHasNoErrors()->call('confirmarFaturamento')->assertHasNoErrors();
        $lotes = Nota::daEmpresa($this->empresa)->whereIn('id', [$notaA->id, $notaB->id])->pluck('lote_id')->unique();
        $this->assertCount(1, $lotes);
        $this->assertSame(2, (int) \App\Models\Nfse\Lote::findOrFail($lotes->first())->quantidade);
        $this->assertSame(2, Nota::daEmpresa($this->empresa)->count(), 'Nenhum rascunho duplicado.');
    }

    public function test_emissao_em_andamento_bloqueia_antes_da_confirmacao(): void
    {
        $this->contrato('A', '100.00');
        $lote = new \App\Models\Nfse\Lote(['competencia' => '2026-12-01', 'status' => 'emitindo', 'quantidade' => 0, 'valor_total' => '0.00', 'snapshot' => [], 'usuario_id' => auth()->id()]);
        $lote->empresa_id = $this->empresa->id;
        $lote->empresa_operadora_id = $this->empresa->empresa_operadora_id;
        $lote->save();
        $this->tela()->assertSee('Há uma emissão em andamento')->assertSeeHtml('wire:poll.5s')
            ->call('abrirConfirmacao')->assertHasErrors('faturamento')->assertSet('confirmacao', []);
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count());
    }

    public function test_nao_fatura_contrato_de_outra_empresa(): void
    {
        $outra = Empresa::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'ativo' => true]);
        $this->preparo->salvarConfiguracao($outra->id, ['habilitado_preparo' => true]);
        $t = $this->preparo->salvarTomador($outra->id, null, ['documento' => '52998224725', 'nome' => 'Tomador da outra', 'ativo' => true]);
        $s = $this->preparo->salvarServico($outra->id, null, ['codigo' => 'S1', 'nome' => 'Serviço', 'descricao' => 'Serviço', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $alheio = $this->service->cadastrar($outra->id, ['tomador_id' => $t->id, 'servico_id' => $s->id] + $this->dados);
        try {
            $this->service->prepararFaturamento($this->empresa->id, '2026-12', [$alheio->id => str_repeat('a', 64)]);
            $this->fail('Contrato de outra empresa não pode ser faturado.');
        } catch (ValidationException) {
            $this->assertSame(0, Nota::query()->where('recorrencia_id', $alheio->id)->count());
        }
    }
}
