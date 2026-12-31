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
            ->assertSee('Cobrar em dezembro/2026')->assertSeeInOrder(['Cobrar em dezembro/2026', '1', 'a emitir', 'Contratos mensais', '5'])
            ->assertSee('Emita aqui as notas dos contratos mensais de dezembro/2026')
            ->assertSee('Para emitir')->assertSee('Precisa de atenção')->assertSee('Emitir 1 nota · R$ 100,00')
            ->assertSee('Reativar tomador')->assertDontSeeHtml('onclick="return confirm');
    }

    public function test_marca_e_desmarca_todas_pelo_cabecalho_respeitando_o_filtro(): void
    {
        $a = $this->contrato('Alfa', '100.00');
        $b = $this->contrato('Beta', '150.00');
        $c = $this->contrato('Gama', '175.50');
        $tela = $this->tela()->assertSee('Desmarcar todas as notas para emitir')->assertSee('Desmarcar todas');
        $this->assertCount(3, $tela->get('selecionados'));

        $tela->call('alternarTodas')->assertSet('selecionados', [])
            ->assertSee('Marcar todas as notas para emitir (3)')->assertSee('Marcar todas (3)');
        $tela->call('alternarSelecao', $a->id, $this->tela()->get('selecionados')[$a->id])
            ->assertSeeHtml('$el.indeterminate = true')->call('alternarTodas');
        $this->assertCount(3, $tela->get('selecionados'), 'Com parte marcada, o cabeçalho marca as que faltam.');

        $tela->set('buscaFaturamento', 'Beta')->call('alternarTodas');
        $this->assertEqualsCanonicalizing([$a->id, $c->id], array_keys($tela->get('selecionados')), 'Desmarca só as que aparecem no filtro.');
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

    private function notaAcervo(string $valor, array $extra = []): \App\Models\DocumentoFiscal
    {
        static $n = 100;
        $n++;

        return \App\Models\DocumentoFiscal::create($extra + [
            'empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'empresa_id' => $this->empresa->id,
            'tipo_documento' => 'nfse', 'entrada_saida' => 'S', 'origem' => 'nfse_nacional_extrato_txt',
            'chave_acesso' => str_pad((string) $n, 50, '4', STR_PAD_LEFT), 'numero' => (string) $n, 'competencia' => '2026-12',
            'data_emissao' => '2026-12-05', 'cnpj_destinatario' => '529.982.247-25', 'valor_total' => $valor, 'situacao' => 'P100_GERADA',
        ]);
    }

    private function linhaDe(int $id, string $mes = '2026-12'): array
    {
        return collect($this->service->previa($this->empresa->id, $mes)['linhas'])->firstWhere('id', $id);
    }

    public function test_nota_do_acervo_de_mesmo_valor_marca_contrato_como_faturado_fora(): void
    {
        $c = $this->contrato('A', '100.00');
        $outro = $this->contrato('B', '300.00', $this->preparo->salvarTomador($this->empresa->id, null, ['documento' => '11144477735', 'nome' => 'Outro', 'ativo' => true])->id);
        $doc = $this->notaAcervo('100.00');
        $this->notaAcervo('100.00', ['situacao' => 'P104_NFSE_CANCELADA']);
        $novembro = $this->notaAcervo('100.00', ['competencia' => '2026-11']);

        $linha = $this->linhaDe($c->id);
        $this->assertSame(['faturada_fora', 'faturado', 'NFS-e nº '.$doc->numero.' emitida fora do IntegraExpert'], [$linha['situacao'], $linha['grupo'], $linha['detalhe']]);
        $this->assertSame('pendente', $this->linhaDe($outro->id)['situacao'], 'Nota de outro tomador não interfere.');
        $this->assertSame([$doc->id], array_column($linha['acervo'], 'id'), 'Nota cancelada ou de outro mês não conta.');
        $this->assertSame([$novembro->id], array_column($this->linhaDe($c->id, '2026-11')['acervo'], 'id'), 'Cada mês usa a própria competência.');
        $tela = $this->tela()->assertDontSee('Ver nota do acervo')->set('grupo', 'faturado')->assertSee('Ver nota do acervo');
        $this->assertSame([$outro->id], array_keys($tela->get('selecionados')), 'Contrato faturado fora não vem marcado.');
        $this->expectException(ValidationException::class);
        $this->service->prepararFaturamento($this->empresa->id, '2026-12', [$c->id => $linha['hash']]);
    }

    public function test_nota_do_acervo_diferente_bloqueia_ate_o_usuario_decidir(): void
    {
        $c = $this->contrato('A', '100.00');
        $doc = $this->notaAcervo('80.00');
        $linha = $this->linhaDe($c->id);
        $this->assertSame(['duplicidade', 'atencao', 'acervo'], [$linha['situacao'], $linha['grupo'], $linha['correcao']]);
        $this->assertStringContainsString('R$ 80,00', $linha['detalhe']);

        $tela = $this->tela()->assertSet('selecionados', [])->call('abrirAcervo', $c->id)
            ->assertSee('Nota emitida fora do IntegraExpert')->assertSee('NFS-e nº '.$doc->numero)->assertSee('Não é esta cobrança')
            ->call('decidirAcervo', 'liberada')->assertHasNoErrors()->assertSet('conferindoAcervo', null);
        $this->assertSame('pendente', $this->linhaDe($c->id)['situacao']);
        $this->assertSame([$c->id], array_keys($tela->get('selecionados')), 'Liberado, o contrato volta marcado para emitir.');

        $novo = $this->notaAcervo('100.00');
        $this->assertSame('duplicidade', $this->linhaDe($c->id)['situacao'], 'Uma nota nova no acervo volta a bloquear.');
        $this->assertCount(2, $this->linhaDe($c->id)['acervo']);

        $this->service->conciliar($this->empresa->id, '2026-12', $c->id, $this->linhaDe($c->id)['hash'], 'faturada', $novo->id);
        $linha = $this->linhaDe($c->id);
        $this->assertSame(['faturada_fora', 'faturado'], [$linha['situacao'], $linha['grupo']]);
        $this->assertSame($novo->id, $linha['acervo'][0]['id']);

        $novo->forceFill(['cancelado_em' => now()])->save();
        $this->assertSame('duplicidade', $this->linhaDe($c->id)['situacao'], 'Nota vinculada cancelada depois volta a exigir atenção.');
        $this->service->desfazerConciliacao($this->empresa->id, '2026-12', $c->id);
        $this->assertNull($this->linhaDe($c->id)['conciliacao']);
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count(), 'Nenhuma nota foi criada nas decisões.');
    }

    public function test_vincular_nota_do_acervo_descarta_o_rascunho_do_mes(): void
    {
        $c = $this->contrato('A', '100.00');
        $this->service->prepararFaturamento($this->empresa->id, '2026-12', [$c->id => $this->linhaDe($c->id)['hash']]);
        $this->assertSame('rascunho', $this->linhaDe($c->id)['situacao']);
        $doc = $this->notaAcervo('100.00');
        $linha = $this->linhaDe($c->id);
        $this->assertSame('duplicidade', $linha['situacao'], 'Com rascunho interno, a nota do acervo não é vinculada sozinha.');

        $this->tela()->call('abrirAcervo', $c->id)->assertSee('O rascunho criado para este mês será descartado')
            ->call('decidirAcervo', 'faturada', $doc->id)->assertHasNoErrors();
        $this->assertSame('descartada', Nota::daEmpresa($this->empresa)->sole()->status);
        $this->assertSame('faturada_fora', $this->linhaDe($c->id)['situacao']);
        $this->expectException(ValidationException::class);
        $this->service->desfazerConciliacao($this->empresa->id, '2026-12', $c->id);
    }

    public function test_nota_emitida_pelo_integraexpert_nao_e_contada_de_novo_pelo_acervo(): void
    {
        $c = $this->contrato('A', '100.00');
        $s2 = $this->preparo->salvarServico($this->empresa->id, null, ['codigo' => 'S2', 'nome' => 'Outro serviço', 'descricao' => 'Outro', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $avulsa = $this->preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), ['tomador_id' => $this->dados['tomador_id'], 'servico_id' => $s2->id,
            'competencia' => '2026-12-10', 'descricao' => 'Avulsa', 'valor' => '100.00']);
        $doc = $this->notaAcervo('100.00');
        $avulsa->forceFill(['status' => 'emitida', 'portal' => ['estado' => 'emitida', 'chave' => $doc->chave_acesso]])->saveQuietly();

        $this->assertSame('pendente', $this->linhaDe($c->id)['situacao']);
    }

    public function test_ajuste_somente_do_mes_nao_altera_o_contrato(): void
    {
        $c = $this->contrato('A', '100.00');
        $tela = $this->tela()->call('abrirAjuste', $c->id)->assertSee('Somente a nota de 12/2026')
            ->set('ajuste.valor', '150.00')->set('ajuste.descricao', 'Mensalidade com extra')->set('ajuste.data', '2027-01-02')
            ->call('salvarAjuste')->assertHasErrors('data');
        $tela->set('ajuste.data', '2026-12-10')->call('salvarAjuste')->assertHasNoErrors()->assertSet('ajustando', null);

        $nota = Nota::daEmpresa($this->empresa)->sole();
        $this->assertSame(['150.00', 'Mensalidade com extra', '2026-12-10', $c->id], [(string) $nota->valor, $nota->descricao, $nota->competencia->toDateString(), $nota->recorrencia_id]);
        $linha = $this->linhaDe($c->id);
        $this->assertSame(['rascunho', 'emitir', 'Ajustado só neste mês (contrato: R$ 100,00)'], [$linha['situacao'], $linha['grupo'], $linha['detalhe']]);
        $this->assertSame([$c->id => $linha['hash']], $tela->get('selecionados'), 'O contrato continua marcado depois do ajuste.');
        $this->assertSame('100.00', (string) $this->linhaDe($c->id, '2027-01')['valor'], 'O mês seguinte mantém o valor do contrato.');

        $this->service->ajustarMes($this->empresa->id, '2026-12', $c->id, $linha['hash'], ['valor' => '160.00', 'descricao' => 'Outra', 'data' => '2026-12-11'], false);
        $this->assertSame(['160.00', 1], [(string) $nota->fresh()->valor, Nota::daEmpresa($this->empresa)->count()], 'Novo ajuste altera o mesmo rascunho.');
    }

    public function test_ajuste_daqui_em_diante_altera_o_contrato_a_partir_do_mes(): void
    {
        $c = $this->contrato('A', '100.00');
        $this->tela()->call('abrirAjuste', $c->id)->set('ajuste.escopo', 'contrato')->assertSee('Alterar contrato')
            ->set('ajuste.valor', '120.00')->set('ajuste.descricao', 'Nova mensalidade {mes}/{ano}')->call('salvarAjuste')->assertHasNoErrors();

        $this->assertSame(['100.00', '120.00', '120.00'], [(string) $this->linhaDe($c->id, '2026-11')['valor'],
            (string) $this->linhaDe($c->id)['valor'], (string) $this->linhaDe($c->id, '2027-01')['valor']]);
        $this->assertSame('Nova mensalidade 01/2027', $this->linhaDe($c->id, '2027-01')['descricao']);
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count());

        $this->expectException(ValidationException::class);
        $this->service->ajustarMes($this->empresa->id, '2026-12', $c->id, $this->linhaDe($c->id)['hash'], ['valor' => '130.00', 'descricao' => 'X'], true);
    }

    public function test_reativa_tomador_inativo_pela_lista(): void
    {
        $inativo = $this->preparo->salvarTomador($this->empresa->id, null, ['documento' => '11144477735', 'nome' => 'Inativo', 'ativo' => true]);
        $c = $this->contrato('A', '100.00', $inativo->id);
        $this->preparo->salvarTomador($this->empresa->id, $inativo->id, ['documento' => '11144477735', 'nome' => 'Inativo', 'ativo' => false]);
        $this->assertSame('tomador', $this->linhaDe($c->id)['correcao']);

        $tela = $this->tela()->assertSee('Reativar tomador')->call('reativarCadastro', $c->id)->assertHasNoErrors();
        $this->assertTrue($inativo->fresh()->ativo);
        $this->assertSame([$c->id], array_keys($tela->get('selecionados')));
    }

    public function test_emissao_reconfere_o_acervo_depois_da_confirmacao(): void
    {
        $c = $this->contrato('A', '100.00');
        $this->partialMock(\App\Services\Nfse\EmissaoLoteNfse::class, fn ($mock) => $mock->shouldNotReceive('iniciar'));
        $resumo = $this->service->prepararFaturamento($this->empresa->id, '2026-12', [$c->id => $this->linhaDe($c->id)['hash']]);
        $this->notaAcervo('100.00');
        try {
            session(['empresa_selecionada_id' => $this->empresa->id]);
            $this->service->emitirFaturamento($this->empresa->id, '2026-12', $resumo['itens']);
            $this->fail('Emitiu apesar de nota no acervo.');
        } catch (ValidationException) {
        }
        $this->assertSame(0, \App\Models\Nfse\Lote::daEmpresa($this->empresa)->count());
        $this->assertSame('rascunho', Nota::daEmpresa($this->empresa)->sole()->status);
    }
}
