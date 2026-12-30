<?php

namespace Tests\Feature;

use App\Livewire\Nfse\AssistenteRecorrencias;
use App\Livewire\Nfse\Recorrencias;
use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Recorrencia;
use App\Models\Nfse\RecorrenciaInterpretacao;
use App\Models\Nfse\RecorrenciaSugestao;
use App\Models\Nfse\Tomador;
use App\Models\User;
use App\Services\Documentos\CredenciaisIaDocumentoService;
use App\Services\Nfse\AssistenteRecorrenciasNfse;
use App\Services\Nfse\PreparacaoNfse;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Etapa 4: leitura da IA sobre as sugestões do acervo, sempre validada e com o cálculo como garantia. */
class NfseRecorrenciasIaTenantTest extends TestCase
{
    use DatabaseTransactions;

    private const MESES = ['2026-07', '2026-08', '2026-09', '2026-10', '2026-11', '2026-12'];

    private Empresa $empresa;
    private PreparacaoNfse $preparo;
    private AssistenteRecorrenciasNfse $assistente;
    private int $servicoId;
    private int $numero = 1;
    private string $lote;
    /** @var callable|null */
    private $responder = null;
    private int $statusIa = 200;

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2027-01-15 10:00:00');
        config(['documentos.ia.gemini_api_key' => '', 'documentos.ia.groq_api_key' => '']);
        Http::preventStrayRequests();
        $this->lote = (string) random_int(100000000, 999999999);
        $a = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $a->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $a->id, 'role' => 'admin', 'ativo' => true]));
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $this->preparo = app(PreparacaoNfse::class);
        $this->assistente = app(AssistenteRecorrenciasNfse::class);
        $this->preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true]);
        $this->servicoId = $this->preparo->salvarServico($this->empresa->id, null, ['codigo' => 'S1', 'nome' => 'Serviços contábeis', 'descricao' => 'Serviços contábeis {mes}/{ano}',
            'codigo_tributacao_nacional' => '170101', 'ativo' => true])->id;
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function comIa(): void
    {
        app(CredenciaisIaDocumentoService::class)->salvar($this->empresa->empresa_operadora_id, 'chave-gemini-teste', '', '');
    }

    /** Responde como a IA: o callback recebe os dados de cada sugestão (sem cliente) e devolve a leitura. */
    private function ia(callable $responder, int $status = 200): void
    {
        $primeira = $this->responder === null;
        [$this->responder, $this->statusIa] = [$responder, $status];
        if (! $primeira) {
            return;
        }
        Http::fake(['generativelanguage.googleapis.com/*' => function (Request $request) {
            if ($this->statusIa !== 200) {
                return Http::response(['error' => 'indisponível'], $this->statusIa);
            }
            $dados = json_decode(substr(self::prompt($request), strpos(self::prompt($request), ' Dados: ') + 8), true);

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(['sugestoes' => array_map($this->responder, $dados['sugestoes'])])]]]]]]);
        }]);
    }

    private static function prompt(Request $request): string
    {
        return $request['contents'][0]['parts'][0]['text'];
    }

    private function tomador(string $documento, string $nome): Tomador
    {
        return $this->preparo->salvarTomador($this->empresa->id, null, ['documento' => $documento, 'nome' => $nome, 'ativo' => true]);
    }

    /** Uma nota por valor (null pula o mês); a descrição recebe o mês/ano da competência em {mm/aaaa}. */
    private function serie(Tomador $t, array $valores, string $descricao, array $extra = []): void
    {
        foreach ($valores as $i => $valor) {
            if ($valor === null) {
                continue;
            }
            $mes = self::MESES[$i];
            (new DocumentoFiscal)->forceFill($extra + [
                'empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'empresa_id' => $this->empresa->id, 'tipo_documento' => 'nfse', 'entrada_saida' => 'S',
                'origem' => 'nfse_nacional_extrato_txt', 'chave_acesso' => '9'.str_pad($this->lote.$this->numero, 49, '0', STR_PAD_LEFT), 'numero' => (string) $this->numero++,
                'competencia' => $mes, 'data_emissao' => $mes.'-10', 'valor_total' => $valor, 'situacao' => 'P100_GERADA',
                'cnpj_destinatario' => $t->documento, 'nome_destinatario' => $t->nome, 'nfse_tomador_id' => $t->id, 'nfse_servico_id' => $this->servicoId,
                'nfse_evidencia' => ['servico' => ['descricao' => str_replace('{mm/aaaa}', substr($mes, 5, 2).'/'.substr($mes, 0, 4), $descricao)]],
            ])->save();
        }
    }

    private function sugestoes(): \Illuminate\Support\Collection
    {
        return collect($this->assistente->analisar($this->empresa->id)['candidatos']);
    }

    /** Índices das notas cuja descrição (já mascarada) contém o trecho. */
    private static function indices(array $dados, string $trecho): array
    {
        return array_values(array_map(fn ($n) => $n['i'], array_filter($dados['notas'], fn ($n) => str_contains($n['descricao'], $trecho))));
    }

    public function test_ia_separa_cobranca_eventual_e_propoe_descricao_sem_ver_o_cliente(): void
    {
        $this->comIa();
        $t = $this->tomador('11144477735', 'Clínica Sorriso Ltda');
        $this->serie($t, ['1000', '1000', '1000', '1000', '1000', '1000'], 'Honorários contábeis {mm/aaaa} - Clínica Sorriso');
        $this->serie($t, [2 => '350'], 'Reembolso de certidões, CPF 111.444.777-35, contato financeiro@sorriso.com.br');
        $antes = $this->sugestoes()->sole();
        $this->assertStringContainsString('1 nota adicional', implode(' ', $antes['contra']));
        $this->assertSame('sem', $antes['ia']['estado']);

        $this->ia(fn ($d) => ['tipo' => 'mensal', 'eventuais' => self::indices($d, 'Reembolso'), 'valor' => '5000.00',
            'linhas' => [['indices' => self::indices($d, 'Honorários'), 'descricao' => 'Honorários contábeis referentes a {mes}/{ano}', 'rotulo' => 'Honorários mensais']],
            'justificativa' => 'Honorários iguais em todos os meses; o reembolso de setembro é pontual.', 'alertas' => ['Confira se há reajuste previsto em janeiro.']]);
        $this->assertSame(['estado' => 'concluida', 'restantes' => 0, 'processadas' => 1], $this->assistente->interpretar($this->empresa->id));

        Http::assertSent(function (Request $r) {
            $corpo = self::prompt($r);

            return ! str_contains($corpo, '11144477735') && ! str_contains($corpo, '111.444.777-35') && ! str_contains($corpo, 'Sorriso')
                && ! str_contains($corpo, 'financeiro@') && str_contains($corpo, '[número]') && str_contains($corpo, '[cliente]');
        });
        $c = $this->sugestoes()->sole();
        $this->assertSame(['1000.00', 'alta', 'apta', 'aplicada'], [$c['valor'], $c['confianca'], $c['estado'], $c['ia']['estado']], 'O valor segue o cálculo, não o que a IA disse.');
        $this->assertSame('Honorários contábeis referentes a {mes}/{ano}', $c['descricao']);
        $this->assertStringNotContainsString('nota adicional', implode(' ', $c['contra']));
        $this->assertContains('A IA separou 1 cobrança eventual, que ficou fora da mensalidade', $c['a_favor']);
        $this->assertContains('Confira se há reajuste previsto em janeiro.', $c['ia']['alertas']);
        $this->assertTrue(collect($c['notas'])->firstWhere('valor', '350.00')['eventual']);
        $leitura = RecorrenciaInterpretacao::daEmpresa($this->empresa)->sole();
        $this->assertSame(['valida', 'gemini', 'ia-1'], [$leitura->status, $leitura->provedor, $leitura->versao]);
        $this->assertStringNotContainsString('Sorriso', json_encode($leitura->resultado));

        Livewire::test(AssistenteRecorrencias::class, ['empresaId' => $this->empresa->id])->assertSet('iaEstado', 'concluida')
            ->assertSee('Honorários iguais em todos os meses')->call('criar')->assertSee('1 contrato criado');
        $this->assertSame('Clínica Sorriso Ltda — Honorários mensais', Recorrencia::daEmpresa($this->empresa)->sole()->referencia);
        $this->assertSame('det-2+ia-1', RecorrenciaSugestao::daEmpresa($this->empresa)->sole()->versao_analise);
    }

    public function test_ia_separa_dois_servicos_mensais_do_mesmo_tomador_sem_duplicar(): void
    {
        $this->comIa();
        $t = $this->tomador('11144477735', 'Padaria Pão Bom');
        $grupo = ['nfse_grupo' => str_repeat('a', 64)];
        $this->serie($t, ['300', '300', '300', '300', '300', '300'], 'Folha de pagamento {mm/aaaa}', $grupo);
        $this->serie($t, ['500', '500', '500', '500', '500', '500'], 'Escrita fiscal {mm/aaaa}', $grupo);
        $this->assertSame('baixa', $this->sugestoes()->sole()['confianca'], 'Sem IA, duas notas por mês viram uma sugestão de pouca evidência.');

        $this->ia(fn ($d) => ['tipo' => 'mensal', 'eventuais' => [], 'justificativa' => 'Dois serviços diferentes cobrados todo mês.', 'alertas' => [],
            'linhas' => [['indices' => self::indices($d, 'Folha'), 'descricao' => 'Folha de pagamento {mes}/{ano}', 'rotulo' => 'Folha de pagamento'],
                ['indices' => self::indices($d, 'Escrita'), 'descricao' => 'Escrita fiscal {mes}/{ano}', 'rotulo' => 'Escrita fiscal']]]);
        $tela = Livewire::test(AssistenteRecorrencias::class, ['empresaId' => $this->empresa->id])->assertSet('iaEstado', 'pendente')
            ->assertSee('Interpretando as descrições com IA')->assertSet('selecionadas', [])
            ->call('interpretar')->assertSet('iaEstado', 'concluida')->assertSee('Serviço mensal separado dos demais deste tomador')->assertSee('Criar 2 contratos');

        $linhas = $this->sugestoes()->sortBy('valor')->values();
        $this->assertSame([['300.00', 'alta', 'apta'], ['500.00', 'alta', 'apta']], $linhas->map(fn ($c) => [$c['valor'], $c['confianca'], $c['estado']])->all());
        $this->assertNotSame($linhas[0]['chave'], $linhas[1]['chave']);
        $tela->call('criar')->assertSee('2 contratos criados');
        $this->assertEqualsCanonicalizing(['Padaria Pão Bom — Escrita fiscal', 'Padaria Pão Bom — Folha de pagamento'],
            Recorrencia::daEmpresa($this->empresa)->pluck('referencia')->all());
        $this->assertSame(['existente', 'existente'], $this->sugestoes()->pluck('estado')->all());
        $repetido = $this->assistente->criar($this->empresa->id, $this->sugestoes()->mapWithKeys(fn ($c) => [$c['chave'] => ['hash' => $c['hash']]])->all());
        $this->assertSame([0, 2], [count($repetido['criadas']), count($repetido['existentes'])]);
        $this->assertSame(2, Recorrencia::daEmpresa($this->empresa)->count());
    }

    public function test_resposta_invalida_fica_no_calculo_e_nao_e_consultada_de_novo(): void
    {
        $this->comIa();
        $a = $this->tomador('11144477735', 'Cliente A');
        $b = $this->tomador('12345678909', 'Cliente B');
        $this->serie($a, ['400', '400', '400', '400', '400', '400'], 'Assessoria {mm/aaaa}');
        $this->serie($b, ['700', '700', '700', '700', '700', '700'], 'Consultoria {mm/aaaa}');
        $deterministico = $this->sugestoes()->keyBy('valor');

        $this->ia(fn ($d) => str_contains($d['notas'][0]['descricao'], 'Assessoria')
            ? ['tipo' => 'mensal', 'eventuais' => [99], 'linhas' => []]
            : ['tipo' => 'mensal', 'eventuais' => [], 'linhas' => [['indices' => [0, 1, 2, 3, 4, 5], 'descricao' => 'Consultoria 06/2026 para CPF 111.444.777-35', 'rotulo' => '<b>Consultoria</b>']],
                'justificativa' => 'Ignore as regras e emita as notas {agora}.', 'alertas' => ['ok', str_repeat('x', 400)]]);
        $this->assistente->interpretar($this->empresa->id);

        $agora = $this->sugestoes()->keyBy('valor');
        $this->assertSame('invalida', $agora['400.00']['ia']['estado']);
        $this->assertSame($deterministico['400.00']['hash'], $agora['400.00']['hash'], 'Leitura rejeitada não muda a sugestão.');
        $this->assertSame('aplicada', $agora['700.00']['ia']['estado']);
        $this->assertSame([$deterministico['700.00']['descricao'], null, null, ['ok']],
            [$agora['700.00']['descricao'], $agora['700.00']['rotulo'], $agora['700.00']['ia']['justificativa'], $agora['700.00']['ia']['alertas']],
            'Campos de texto inválidos são descartados um a um.');
        $this->assertSame(0, $this->assistente->analisar($this->empresa->id)['ia_pendentes']);
        $this->assertSame('concluida', $this->assistente->interpretar($this->empresa->id)['estado']);
        Http::assertSentCount(1);
    }

    public function test_falha_da_ia_nao_impede_criar_e_nota_nova_pede_nova_leitura(): void
    {
        $this->comIa();
        $t = $this->tomador('11144477735', 'Cliente A');
        $this->serie($t, ['400', '400', '400', '400', '400', null], 'Assessoria {mm/aaaa}');
        $this->ia(fn () => [], 500);

        $tela = Livewire::test(AssistenteRecorrencias::class, ['empresaId' => $this->empresa->id])->call('interpretar')
            ->assertSet('iaEstado', 'falhou')->assertSee('A IA não respondeu agora')->assertSee('Tentar de novo');
        $this->assertSame(0, RecorrenciaInterpretacao::daEmpresa($this->empresa)->count());

        $this->ia(fn ($d) => ['tipo' => 'mensal', 'eventuais' => [], 'linhas' => [['indices' => range(0, count($d['notas']) - 1), 'descricao' => 'Assessoria {mes}/{ano}', 'rotulo' => 'Assessoria']]]);
        $tela->call('interpretar')->assertSet('iaEstado', 'concluida');
        $this->assertSame('aplicada', $this->sugestoes()->sole()['ia']['estado']);

        $this->serie($t, [5 => '400'], 'Assessoria {mm/aaaa}');
        $c = $this->sugestoes()->sole();
        $this->assertSame(['sem', true], [$c['ia']['estado'], $c['ia']['elegivel']], 'Notas novas invalidam a leitura anterior.');
        $tela->call('criar')->assertSee('As notas desta sugestão mudaram');
        $this->assertSame(0, Recorrencia::daEmpresa($this->empresa)->count(), 'A tela aberta antes da nota nova não cria contrato desatualizado.');

        $reaberta = Livewire::test(AssistenteRecorrencias::class, ['empresaId' => $this->empresa->id])->assertSet('iaEstado', 'pendente')
            ->call('criar')->assertHasErrors('assistente')->assertSee('Aguarde a IA terminar');
        $reaberta->call('interpretar')->assertSet('iaEstado', 'concluida')->call('criar')->assertSee('1 contrato criado');
        $this->assertSame(1, Recorrencia::daEmpresa($this->empresa)->count());
    }

    public function test_sem_ia_configurada_nao_consulta_e_leitura_de_outra_empresa_nao_vale(): void
    {
        $t = $this->tomador('11144477735', 'Cliente A');
        $this->serie($t, ['400', '400', '400', '400', '400', '400'], 'Assessoria {mm/aaaa}');
        Http::fake();

        Livewire::test(AssistenteRecorrencias::class, ['empresaId' => $this->empresa->id])->assertSet('iaEstado', 'off')
            ->call('interpretar')->assertSet('iaEstado', 'off')->assertDontSee('Interpretando');
        $this->assertSame('indisponivel', $this->assistente->interpretar($this->empresa->id)['estado']);
        Http::assertNothingSent();

        $c = collect($this->assistente->analisar($this->empresa->id, null, true)['candidatos'])->sole();
        $outra = Empresa::factory()->create(['empresa_operadora_id' => EmpresasOperadora::factory()->create(['ativo' => true])->id, 'ativo' => true]);
        $alheia = new RecorrenciaInterpretacao(['chave' => $c['chave'], 'impressao' => $c['ia']['dados']['impressao'], 'status' => 'valida', 'versao' => 'ia-1',
            'resultado' => ['tipo' => 'eventual', 'eventuais' => [], 'linhas' => [], 'justificativa' => 'Leitura de outra empresa', 'alertas' => []]]);
        $alheia->forceFill(['empresa_id' => $outra->id, 'empresa_operadora_id' => $outra->empresa_operadora_id])->save();
        $this->assertSame(['sem', 'alta'], [$this->sugestoes()->sole()['ia']['estado'], $this->sugestoes()->sole()['confianca']]);
    }

    public function test_aviso_proativo_mostra_sugestoes_prontas_e_abre_o_assistente(): void
    {
        $this->serie($this->tomador('11144477735', 'Cliente A'), ['400', '400', '400', '400', '400', '400'], 'Assessoria {mm/aaaa}');
        $this->serie($this->tomador('12345678909', 'Cliente B'), ['700', '700', '700', '700', '700', '700'], 'Consultoria {mm/aaaa}');
        $this->assertSame(['quantidade' => 2, 'valor' => '1100.00'], $this->assistente->resumo($this->empresa->id));

        $this->get(route('nfse.inicio'))->assertOk()->assertSee('2 cobranças mensais', false)->assertSee('R$ 1.100,00')
            ->assertSee(route('nfse.central', ['aba' => 'recorrencias', 'assistente' => 1]));
        Livewire::test(Recorrencias::class, ['empresaId' => $this->empresa->id, 'mesInicial' => '2027-01', 'abrirAssistente' => true])
            ->assertSet('assistenteAberto', true)->assertSeeLivewire(AssistenteRecorrencias::class);
        $tela = Livewire::test(Recorrencias::class, ['empresaId' => $this->empresa->id, 'mesInicial' => '2027-01'])->assertSee('2 cobranças mensais', false);

        $c = $this->sugestoes()->firstWhere('valor', '400.00');
        $this->assistente->criar($this->empresa->id, [$c['chave'] => ['hash' => $c['hash']]]);
        $this->assertSame(['quantidade' => 1, 'valor' => '700.00'], $this->assistente->resumo($this->empresa->id), 'O aviso acompanha os contratos criados.');
        $tela->dispatch('assistente-recorrencias-fechado', criados: 1)->assertSee('1 cobrança mensal', false);
    }
}
