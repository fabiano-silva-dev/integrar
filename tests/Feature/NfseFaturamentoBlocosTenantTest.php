<?php

namespace Tests\Feature;

use App\Livewire\Nfse\Recorrencias;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Faturamento;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\User;
use App\Services\Nfse\EmissaoLoteNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\RecorrenciasNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

/** Etapa 5: faturamento acima de um lote, em blocos emitidos um após o outro com uma única confirmação. */
class NfseFaturamentoBlocosTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private PreparacaoNfse $preparo;
    private RecorrenciasNfse $service;
    private int $servicoId;
    /** Lotes iniciados, na ordem; o motor de emissão é simulado e cada lote fica "emitindo". */
    private array $iniciados = [];

    protected function setUp(): void
    {
        parent::setUp();
        $a = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $a->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $a->id, 'role' => 'admin', 'ativo' => true]));
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $this->preparo = app(PreparacaoNfse::class);
        $this->service = app(RecorrenciasNfse::class);
        $this->preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true]);
        $this->servicoId = $this->preparo->salvarServico($this->empresa->id, null, ['codigo' => 'S1', 'nome' => 'Serviço', 'descricao' => 'Serviço {mes}/{ano}',
            'codigo_tributacao_nacional' => '170101', 'ativo' => true])->id;
        $this->partialMock(EmissaoLoteNfse::class, function ($mock) {
            $mock->shouldReceive('iniciar')->andReturnUsing(function ($empresaId, $loteId) {
                $this->assertFalse(Lote::daEmpresa($this->empresa)->where('status', 'emitindo')->exists(), 'Nunca dois lotes emitindo ao mesmo tempo.');
                Lote::daEmpresa($this->empresa)->findOrFail($loteId)->update(['status' => 'emitindo']);
                $this->iniciados[] = $loteId;
            });
        });
    }

    private static function cpf(int $n): string
    {
        $b = str_pad((string) $n, 9, '0', STR_PAD_LEFT);
        for ($t = 9; $t < 11; $t++) {
            $s = 0;
            for ($i = 0; $i < $t; $i++) {
                $s += (int) $b[$i] * (($t + 1) - $i);
            }
            $b .= ((10 * $s) % 11) % 10;
        }

        return $b;
    }

    /** @return list<int> IDs dos contratos */
    private function contratos(int $quantidade, int $de = 0): array
    {
        $ids = [];
        for ($i = $de; $i < $de + $quantidade; $i++) {
            $t = $this->preparo->salvarTomador($this->empresa->id, null, ['documento' => self::cpf(200000000 + $i * 13), 'nome' => sprintf('Cliente %03d', $i), 'ativo' => true]);
            $ids[] = $this->service->cadastrar($this->empresa->id, ['referencia' => 'C'.$i, 'tomador_id' => $t->id, 'servico_id' => $this->servicoId, 'inicio' => '2026-11',
                'fim' => null, 'dia' => 10, 'valor' => (string) (100 + $i), 'descricao' => 'Mensalidade {mes}/{ano}'])->id;
        }

        return $ids;
    }

    private function tela()
    {
        return Livewire::test(Recorrencias::class, ['empresaId' => $this->empresa->id, 'mesInicial' => '2026-12']);
    }

    /** Simula o fim do lote no motor de emissão. */
    private function terminar(int $loteId, string $status = 'concluido'): void
    {
        $lote = Lote::daEmpresa($this->empresa)->findOrFail($loteId);
        if ($status === 'concluido') {
            Nota::daEmpresa($this->empresa)->where('lote_id', $loteId)->get()
                ->each(fn ($n) => $n->forceFill(['status' => 'emitida', 'portal' => ['estado' => 'emitida', 'chave' => str_pad((string) $n->id, 50, '1', STR_PAD_LEFT)]])->saveQuietly());
        }
        $lote->update(['status' => $status]);
    }

    private function faturamento(): Faturamento
    {
        return Faturamento::daEmpresa($this->empresa)->latest('id')->firstOrFail();
    }

    public function test_250_contratos_em_varias_paginas_saem_em_dois_blocos_com_uma_confirmacao(): void
    {
        $ids = $this->contratos(250);
        $tela = $this->tela()->assertSee('250 notas marcadas')->assertSee('Emitir 250 notas');
        $this->assertCount(250, $tela->get('selecionados'), 'Todas as páginas vêm marcadas.');
        $tela->assertSee('estão em outra página ou fora do filtro atual');
        $hash = $tela->get('selecionados')[$ids[240]];
        $tela->call('alternarSelecao', $ids[240], $hash)->assertSee('Emitir 249 notas')
            ->call('abrirConfirmacao')->assertHasNoErrors()->assertSee('a emissão acontece em 2 blocos')
            ->call('confirmarFaturamento')->assertHasNoErrors()->assertSee('bloco 1 de 2')->assertSeeHtml('wire:poll.2s="acompanharFaturamento"');

        $f = $this->faturamento();
        $this->assertSame([Faturamento::ANDAMENTO, 249, [200, 49], ['emitindo', 'aguardando']],
            [$f->status, (int) $f->quantidade, array_map(fn ($b) => count($b['itens']), $f->blocos), array_column($f->blocos, 'status')]);
        $this->assertCount(1, $this->iniciados);
        $this->assertSame(200, (int) Lote::findOrFail($this->iniciados[0])->quantidade);
        $this->assertSame(49, Nota::daEmpresa($this->empresa)->where('status', 'rascunho')->count(), 'O segundo bloco espera como rascunho.');
        $this->assertNull(Nota::daEmpresa($this->empresa)->where('recorrencia_id', $ids[240])->first(), 'O contrato desmarcado não entra.');

        $tela->call('acompanharFaturamento');
        $this->assertCount(1, $this->iniciados, 'Enquanto o bloco emite, o próximo espera.');
        $this->terminar($this->iniciados[0]);
        $tela->call('acompanharFaturamento')->assertSee('bloco 2 de 2');
        $this->assertCount(2, $this->iniciados);
        $this->assertSame(49, (int) Lote::findOrFail($this->iniciados[1])->quantidade);

        $this->terminar($this->iniciados[1]);
        $tela->call('acompanharFaturamento')->assertSee('249 de 249 emitidas')->assertDontSeeHtml('wire:poll.2s');
        $this->assertSame(Faturamento::CONCLUIDO, $this->faturamento()->status);
        $this->assertCount(2, $this->iniciados);
        $tela->call('fecharFaturamento')->call('abrirConfirmacao')->assertHasNoErrors()->assertSee('Emitir 1 nota');
    }

    public function test_bloco_seguinte_e_conferido_de_novo_e_deixa_de_fora_o_que_mudou(): void
    {
        $ids = $this->contratos(205);
        $tela = $this->tela()->call('abrirConfirmacao')->call('confirmarFaturamento')->assertHasNoErrors();
        $segundo = array_column($this->faturamento()->blocos[1]['itens'], 'nota_id');
        $pausada = Nota::findOrFail($segundo[0]);
        $pausada->forceFill(['status' => 'descartada'])->saveQuietly(); // descartada na central de conferência
        $alterada = Nota::findOrFail($segundo[1]);
        $alterada->forceFill(['versao' => $alterada->versao + 1])->saveQuietly();

        $this->terminar($this->iniciados[0]);
        $tela->call('acompanharFaturamento');
        $bloco = $this->faturamento()->blocos[1];
        $this->assertSame(['emitindo', 3], [$bloco['status'], (int) Lote::findOrFail($this->iniciados[1])->quantidade]);
        $this->assertEqualsCanonicalizing([$pausada->id, $alterada->id], array_column($bloco['pendencias'], 'nota_id'));
        $this->assertSame('rascunho', $alterada->fresh()->status, 'Nota alterada não é enviada.');
        $this->terminar($this->iniciados[1]);
        $tela->call('acompanharFaturamento')->assertDontSeeHtml('wire:poll.2s')->assertSee('203 de 205 emitidas');
        $this->assertSame(Faturamento::CONCLUIDO, $this->faturamento()->status);
        $tela->call('fecharFaturamento')->assertSee('Emitir 1 nota');
    }

    public function test_interrupcao_para_os_proximos_blocos_ate_o_usuario_decidir(): void
    {
        $this->contratos(205);
        $tela = $this->tela()->call('abrirConfirmacao')->call('confirmarFaturamento');
        $this->terminar($this->iniciados[0], 'interrompido');
        $tela->call('acompanharFaturamento')->assertSee('A emissão foi interrompida no bloco 1')->assertDontSeeHtml('wire:poll.2s')->assertDontSee('Emitindo NFS-e');
        $this->assertSame(Faturamento::INTERROMPIDO, $this->faturamento()->status);
        $this->assertCount(1, $this->iniciados, 'Interrupção do portal não segue sozinha para o próximo bloco.');

        $tela->call('fecharFaturamento')->assertSee('a emissão foi interrompida no bloco 1')->assertSee('Continuar emissão')->assertSee('Encerrar faturamento')
            ->call('abrirConfirmacao')->assertHasErrors('faturamento')->assertSee('Há um faturamento em blocos em andamento');
        $tela->call('continuarEmissao')->assertHasNoErrors();
        $this->assertCount(2, $this->iniciados);
        $this->assertSame([Faturamento::ANDAMENTO, 'interrompido', 'emitindo'], [$this->faturamento()->status, ...array_column($this->faturamento()->blocos, 'status')]);
    }

    public function test_encerrar_devolve_as_notas_restantes_para_a_lista(): void
    {
        $this->contratos(205);
        $tela = $this->tela()->call('abrirConfirmacao')->call('confirmarFaturamento');
        $tela->call('fecharFaturamento')->call('encerrarFaturamento')->assertHasErrors('faturamento')->assertSee('Aguarde ele terminar');
        $this->terminar($this->iniciados[0], 'interrompido');
        $tela->call('acompanharFaturamento')->call('encerrarFaturamento')->assertHasNoErrors()->assertSee('Faturamento encerrado');
        $this->assertSame([Faturamento::ENCERRADO, 'descartado'], [$this->faturamento()->status, $this->faturamento()->blocos[1]['status']]);
        $this->assertSame(5, Nota::daEmpresa($this->empresa)->where('status', 'rascunho')->count());
        $tela->assertSee('Emitir 5 notas')->call('abrirConfirmacao')->assertHasNoErrors()->call('confirmarFaturamento')->assertHasNoErrors();
        $this->assertCount(2, $this->iniciados);
    }

    public function test_quem_sai_da_tela_continua_explicitamente_e_outra_emissao_espera(): void
    {
        $this->contratos(205);
        $this->tela()->call('abrirConfirmacao')->call('confirmarFaturamento');
        $this->terminar($this->iniciados[0]);
        $outro = new Lote(['competencia' => '2026-12-01', 'status' => 'emitindo', 'quantidade' => 0, 'valor_total' => '0.00', 'snapshot' => [], 'usuario_id' => auth()->id()]);
        $outro->empresa_id = $this->empresa->id;
        $outro->empresa_operadora_id = $this->empresa->empresa_operadora_id;
        $outro->save();

        $volta = $this->tela()->assertSee('5 notas aguardam o próximo bloco')->assertDontSeeHtml('wire:poll.5s="acompanharFaturamento"');
        $volta->call('continuarEmissao');
        $this->assertCount(1, $this->iniciados, 'Outra emissão na empresa: o bloco espera, sem iniciar em paralelo.');
        $outro->update(['status' => 'concluido']);
        $volta->call('continuarEmissao')->assertSee('emitindo o bloco 2')->assertSeeHtml('wire:poll.5s="acompanharFaturamento"');
        $this->assertCount(2, $this->iniciados);
    }

    public function test_limite_por_faturamento_e_lista_com_consultas_constantes(): void
    {
        $this->contratos(10);
        $consultas = function () {
            $n = 0;
            DB::listen(function () use (&$n) {
                $n++;
            });
            $this->service->previa($this->empresa->id, '2026-12');

            return $n;
        };
        $poucos = $consultas();
        $this->contratos(30, 10);
        $this->assertSame($poucos, $consultas(), 'A lista do mês não faz consulta por contrato.');

        $selecao = array_fill_keys(range(1, RecorrenciasNfse::LIMITE_FATURAMENTO + 1), str_repeat('a', 64));
        try {
            $this->service->prepararFaturamento($this->empresa->id, '2026-12', $selecao);
            $this->fail('Seleção acima do limite deveria ser recusada.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertSame('Selecione até 500 contratos por vez.', collect($e->errors())->flatten()->first());
        }
    }

    public function test_faturamento_de_outra_empresa_nao_aparece_nem_continua(): void
    {
        $this->contratos(205);
        $this->tela()->call('abrirConfirmacao')->call('confirmarFaturamento');
        $id = $this->faturamento()->id;
        $outra = Empresa::factory()->create(['empresa_operadora_id' => EmpresasOperadora::factory()->create(['ativo' => true])->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $outra->empresa_operadora_id, 'role' => 'admin', 'ativo' => true]));
        session(['empresa_selecionada_id' => $outra->id]);
        $this->preparo->salvarConfiguracao($outra->id, ['habilitado_preparo' => true]);

        $this->assertNull($this->service->faturamentoEmBlocos($outra->id));
        $this->assertNull($this->service->continuarFaturamento($outra->id));
        $this->assertSame(Faturamento::ANDAMENTO, Faturamento::withoutGlobalScopes()->whereKey($id)->value('status'));
    }
}
