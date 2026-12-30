<?php

namespace Tests\Feature;

use App\Livewire\Nfse\AssistenteRecorrencias;
use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Recorrencia;
use App\Models\Nfse\Tomador;
use App\Models\User;
use App\Services\Nfse\AssistenteRecorrenciasNfse;
use App\Services\Nfse\PreparacaoNfse;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class NfseAssistenteRecorrenciasTenantTest extends TestCase
{
    use DatabaseTransactions;

    private const MESES = ['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'];

    private Empresa $empresa;
    private PreparacaoNfse $preparo;
    private AssistenteRecorrenciasNfse $assistente;
    private int $servicoId;
    private int $numero = 1;
    private string $lote;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2027-01-15 10:00:00');
        $this->lote = (string) random_int(100000000, 999999999);
        $a = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $a->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $a->id, 'role' => 'admin', 'ativo' => true]));
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $this->preparo = app(PreparacaoNfse::class);
        $this->assistente = app(AssistenteRecorrenciasNfse::class);
        $this->preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true]);
        $this->servicoId = $this->preparo->salvarServico($this->empresa->id, null, ['codigo' => 'S1', 'nome' => 'Honorários', 'descricao' => 'Honorários contábeis {mes}/{ano}',
            'codigo_tributacao_nacional' => '170101', 'ativo' => true])->id;
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function tomador(string $documento, string $nome): Tomador
    {
        return $this->preparo->salvarTomador($this->empresa->id, null, ['documento' => $documento, 'nome' => $nome, 'ativo' => true]);
    }

    /** Uma nota do acervo por valor; null deixa o mês sem nota. */
    private function serie(?Tomador $t, array $valores, array $extra = [], ?Empresa $empresa = null, string $documento = ''): void
    {
        $empresa ??= $this->empresa;
        foreach ($valores as $i => $valor) {
            if ($valor === null) {
                continue;
            }
            $mes = self::MESES[$i] ?? $i;
            (new DocumentoFiscal)->forceFill($extra + [
                'empresa_operadora_id' => $empresa->empresa_operadora_id, 'empresa_id' => $empresa->id, 'tipo_documento' => 'nfse', 'entrada_saida' => 'S',
                'origem' => 'nfse_nacional_extrato_txt', 'chave_acesso' => '9'.str_pad($this->lote.$this->numero, 49, '0', STR_PAD_LEFT), 'numero' => (string) $this->numero++,
                'competencia' => $mes, 'data_emissao' => $mes.'-10', 'valor_total' => $valor, 'situacao' => 'P100_GERADA',
                'cnpj_destinatario' => $t?->documento ?? $documento, 'nome_destinatario' => $t?->nome ?? 'Cliente sem cadastro',
                'nfse_tomador_id' => $t?->id, 'nfse_servico_id' => $this->servicoId,
            ])->save();
        }
    }

    private function sugestoes(): \Illuminate\Support\Collection
    {
        return collect($this->assistente->analisar($this->empresa->id)['candidatos'])->keyBy('tomador');
    }

    public function test_sugere_valor_reajuste_e_confianca_como_nos_exemplos_do_plano(): void
    {
        $this->serie($this->tomador('52998224725', 'Estável'), ['500', '500', '500', '500', '500', '500']);
        $this->serie($this->tomador('11144477735', 'Reajuste'), ['500', '500', '500', '550', '550', '550']);
        $extra = $this->tomador('12345678909', 'Extra');
        $this->serie($extra, ['1000', '1000', '1000', '1000', '1000', '1000']);
        $this->serie($extra, [2 => '350']);
        $this->serie($this->tomador('98765432100', 'Pequena variação'), ['800', '810', '790', '805', '800', '800']);
        $this->serie($this->tomador('39053344705', 'Última diferente'), ['500', '500', '500', '500', '500', '1200']);
        $this->serie($this->tomador('15350946056', 'Irregular'), ['300', null, '450', null, '150', null]);

        $s = $this->sugestoes();
        $this->assertSame(['500.00', 'alta', 'apta', 10, '2027-01'], [$s['Estável']['valor'], $s['Estável']['confianca'], $s['Estável']['estado'], $s['Estável']['dia'], $s['Estável']['inicio']]);
        $this->assertSame(['550.00', 'alta', 10.0], [$s['Reajuste']['valor'], $s['Reajuste']['confianca'], $s['Reajuste']['reajuste']['percentual']]);
        $this->assertSame('500.00', $s['Reajuste']['reajuste']['anterior']);
        $this->assertSame(['1000.00', 'alta'], [$s['Extra']['valor'], $s['Extra']['confianca']]);
        $this->assertStringContainsString('1 nota adicional', implode(' ', $s['Extra']['contra']));
        $this->assertSame(['800.00', 'alta'], [$s['Pequena variação']['valor'], $s['Pequena variação']['confianca']]);
        $this->assertSame(['500.00', 'media'], [$s['Última diferente']['valor'], $s['Última diferente']['confianca']]);
        $this->assertSame('baixa', $s['Irregular']['confianca']);
        $this->assertSame('Honorários contábeis {mes}/{ano}', $s['Estável']['descricao'], 'Sem mês na descrição das notas, usa o modelo do serviço.');
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count(), 'Analisar não grava nada.');
        $this->assertSame(0, Recorrencia::daEmpresa($this->empresa)->count());
    }

    public function test_cria_somente_as_selecionadas_sem_duplicar_e_sem_emitir(): void
    {
        $a = $this->tomador('52998224725', 'Cliente A');
        $b = $this->tomador('11144477735', 'Cliente B');
        $this->serie($a, ['500', '500', '500', '500', '500', '500']);
        $this->serie($b, ['700', '700', '700', '700', '700', '700']);
        $s = $this->sugestoes();

        $tela = Livewire::test(AssistenteRecorrencias::class, ['empresaId' => $this->empresa->id])
            ->assertSee('Criar 2 contratos')->assertSee('R$ 1.200,00')
            ->call('alternar', $s['Cliente B']['chave'], $s['Cliente B']['hash'])
            ->call('editar', $s['Cliente A']['chave'])->set('edicao.valor', '520.00')->set('edicao.dia', 5)->call('salvarEdicao')->assertHasNoErrors()
            ->assertSee('Revisada')->assertSee('Criar 1 contrato')
            ->call('criar')->assertHasNoErrors()->assertSee('1 contrato criado')->assertSee('Nenhuma nota foi emitida');

        $contrato = Recorrencia::daEmpresa($this->empresa)->sole();
        $this->assertSame([$a->id, $this->servicoId, 5, '2027-01-01', null], [$contrato->tomador_id, $contrato->servico_id, (int) $contrato->dia, $contrato->inicio->toDateString(), $contrato->fim]);
        $this->assertSame('Cliente A — Honorários', $contrato->referencia);
        $this->assertSame('520.00', (string) \App\Models\Nfse\RecorrenciaReajuste::daEmpresa($this->empresa)->sole()->valor);
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count());
        $this->assertSame('existente', $this->sugestoes()['Cliente A']['estado']);

        $repetido = $this->assistente->criar($this->empresa->id, [$s['Cliente A']['chave'] => ['hash' => $this->sugestoes()['Cliente A']['hash']]]);
        $this->assertSame([[], 1], [$repetido['criadas'], count($repetido['existentes'])], 'Clique repetido ou outra sessão não duplica o contrato.');
        $mudou = $this->assistente->criar($this->empresa->id, [$s['Cliente B']['chave'] => ['hash' => str_repeat('0', 64)]]);
        $this->assertCount(1, $mudou['pendencias']);
        $this->assertSame(1, Recorrencia::daEmpresa($this->empresa)->count());
        $tela->call('fechar')->assertDispatched('assistente-recorrencias-fechado', criados: 1);
    }

    public function test_ignorada_so_volta_com_nota_nova(): void
    {
        $a = $this->tomador('52998224725', 'Cliente A');
        $this->serie($a, ['500', '500', '500', '500', '500', null]);
        $c = $this->sugestoes()['Cliente A'];
        $this->assistente->ignorar($this->empresa->id, $c['chave'], $c['hash']);
        $this->assertSame('ignorada', $this->sugestoes()['Cliente A']['estado']);

        $this->serie($a, [5 => '500']);
        $volta = $this->sugestoes()['Cliente A'];
        $this->assertSame('apta', $volta['estado']);
        $this->assertContains('Há notas novas desde que esta sugestão foi ignorada', $volta['a_favor']);
    }

    public function test_tomador_sem_cadastro_e_cadastrado_pela_sugestao(): void
    {
        $this->serie(null, ['500', '500', '500', '500', '500', '500'], documento: '52998224725');
        $c = collect($this->assistente->analisar($this->empresa->id)['candidatos'])->sole();
        $this->assertSame(['pendente', 'tomador', 'Cliente sem cadastro'], [$c['estado'], $c['pendencia'], $c['tomador']]);

        $tela = Livewire::test(AssistenteRecorrencias::class, ['empresaId' => $this->empresa->id])->assertSee('Cadastrar tomador')
            ->assertSee('Criar 0 contratos')->call('prepararTomador', $c['chave'])->assertHasNoErrors();
        $tomador = Tomador::daEmpresa($this->empresa)->where('documento', '52998224725')->sole();
        $this->assertTrue($tomador->ativo);
        $novo = collect($this->assistente->analisar($this->empresa->id)['candidatos'])->sole();
        $this->assertSame(['apta', 't:'.$tomador->id], [$novo['estado'], explode('|', $novo['chave'])[0]]);
        $tela->assertSee('Criar 1 contrato');
    }

    public function test_servico_nao_identificado_exige_escolha_antes_de_criar(): void
    {
        $a = $this->tomador('52998224725', 'Cliente A');
        $this->serie($a, ['500', '500', '500', '500', '500', '500'], ['nfse_servico_id' => null]);
        $c = $this->sugestoes()['Cliente A'];
        $this->assertSame(['pendente', 'servico'], [$c['estado'], $c['pendencia']]);

        $sem = $this->assistente->criar($this->empresa->id, [$c['chave'] => ['hash' => $c['hash']]]);
        $this->assertCount(1, $sem['pendencias']);
        Livewire::test(AssistenteRecorrencias::class, ['empresaId' => $this->empresa->id])->assertSee('Escolher serviço e revisar')
            ->call('editar', $c['chave'])->set('edicao.servico_id', $this->servicoId)->call('salvarEdicao')->assertHasNoErrors()
            ->assertSet('selecionadas', [$c['chave'] => $c['hash']])->call('criar')->assertSee('1 contrato criado');
        $this->assertSame($this->servicoId, (int) Recorrencia::daEmpresa($this->empresa)->sole()->servico_id);
    }

    public function test_notas_canceladas_e_de_outra_empresa_ficam_fora(): void
    {
        $a = $this->tomador('52998224725', 'Cliente A');
        $this->serie($a, ['500', '500', '500', '500', '500', '500'], ['situacao' => 'P104_NFSE_CANCELADA']);
        $outra = Empresa::factory()->create(['empresa_operadora_id' => EmpresasOperadora::factory()->create(['ativo' => true])->id, 'ativo' => true]);
        $this->serie(null, ['500', '500', '500', '500', '500', '500'], ['nfse_servico_id' => null], $outra, '52998224725');

        $analise = $this->assistente->analisar($this->empresa->id);
        $this->assertSame([0, []], [$analise['notas'], $analise['candidatos']]);
        $falsa = $this->assistente->criar($this->empresa->id, ['t:'.$a->id.'|s:'.$this->servicoId => ['hash' => str_repeat('a', 64)]]);
        $this->assertSame([[], 1], [$falsa['criadas'], count($falsa['pendencias'])]);
    }

    public function test_assistente_abre_pela_aba_contratos_e_atualiza_ao_fechar(): void
    {
        $this->serie($this->tomador('52998224725', 'Cliente A'), ['500', '500', '500', '500', '500', '500']);
        Livewire::test(\App\Livewire\Nfse\Recorrencias::class, ['empresaId' => $this->empresa->id, 'mesInicial' => '2027-01'])
            ->assertSee('Sugerir contratos pelas notas já emitidas')->call('mudarAba', 'contratos')->assertSee('Sugerir pelo acervo')
            ->call('abrirAssistente')->assertSet('assistenteAberto', true)->assertSeeLivewire(AssistenteRecorrencias::class)
            ->dispatch('assistente-recorrencias-fechado', criados: 2)->assertSet('assistenteAberto', false)->assertSee('2 contratos criados pelo assistente.');
    }
}
