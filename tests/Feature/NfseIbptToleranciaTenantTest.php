<?php

namespace Tests\Feature;

use App\Livewire\Nfse\CentralEmissao;
use App\Livewire\Nfse\PerfisTributarios;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\Servico;
use App\Models\User;
use App\Services\Nfse\InicioNfse;
use App\Services\Nfse\PerfisTributariosNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\TabelaIbptNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

class NfseIbptToleranciaTenantTest extends TestCase
{
    use DatabaseTransactions;

    private const AVISO = 'vencida em 31/12/2026';

    private Empresa $empresa;

    private Servico $servico;

    private array|int $resposta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 10:00');
        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'cnpj' => '11.222.333/0001-81', 'ativo' => true, 'uf' => 'RS', 'codigo_municipio_ibge' => '4316907']);
        $this->actingAs(User::factory()->admin()->create(['empresa_operadora_id' => $op->id]))->withSession(['empresa_selecionada_id' => $this->empresa->id]);
        Configuracao::forceCreate(['empresa_id' => $this->empresa->id, 'empresa_operadora_id' => $op->id, 'habilitado_preparo' => true, 'regime_tributario' => 'normal', 'serie_dps' => '1']);
        $this->servico = app(PreparacaoNfse::class)->salvarServico($this->empresa->id, null, ['codigo' => 'IBPT1', 'nome' => 'Contabilidade', 'descricao' => 'Serviço',
            'codigo_tributacao_nacional' => '171901', 'nbs' => '113022100', 'ativo' => true]);
        $perfis = app(PerfisTributariosNfse::class);
        $perfis->cadastrar($this->empresa->id, null, '2026-12', ['regime' => 'normal', 'regime_especial' => 'nao'], separarEscopos: true, somenteEmpresa: true);
        $perfis->cadastrar($this->empresa->id, $this->servico->id, '2026-12', ['municipio_prestacao' => '4316907', 'iss' => 'tributado', 'iss_retido' => 'nao',
            'deducoes_beneficios' => 'nao', 'retencoes' => array_fill_keys(PerfisTributariosNfse::RETENCOES, 'nao'), 'ibscbs' => 'dispensado'], separarEscopos: true);

        config(['services.ibpt' => ['url' => 'https://ibpt.teste', 'token' => 'tk', 'cnpj' => '14557191000100']]);
        Cache::flush();
        $this->resposta = $this->tabela('17/11/2026', '31/12/2026', 13.45);
        Http::fake(['ibpt.teste/*' => fn () => is_int($this->resposta) ? Http::response('erro', $this->resposta) : Http::response($this->resposta)]);
    }

    private function tabela(string $inicio, string $fim, float $federal): array
    {
        return ['Nacional' => $federal, 'Estadual' => 0.0, 'Municipal' => 4.61, 'VigenciaInicio' => $inicio, 'VigenciaFim' => $fim, 'Versao' => '26.2.D'];
    }

    private function percentuais(): ?array
    {
        return app(TabelaIbptNfse::class)->paraServico($this->empresa, '113022100', '171901');
    }

    public function test_tabela_vencida_vale_por_trinta_dias_com_aviso_e_a_nova_assume_sozinha(): void
    {
        $this->assertNull(TabelaIbptNfse::aviso($this->percentuais()), 'Vigente não avisa.');

        $this->travelTo('2027-01-01 08:00');
        $r = $this->percentuais();
        $this->assertSame(['13.45', '2026-12-31'], [$r['pTotTribFed'], $r['vencida_em']]);
        $this->assertStringContainsString(self::AVISO, TabelaIbptNfse::aviso($r));

        $this->travelTo('2027-01-30 23:00');
        $this->assertSame('13.45', $this->percentuais()['pTotTribFed'], 'Último dia da tolerância.');
        $this->travelTo('2027-01-31 00:30');
        $this->assertNull($this->percentuais());
        $this->assertStringContainsString('venceu em 31/12/2026', app(TabelaIbptNfse::class)->motivoIndisponivel($this->empresa, '113022100', '171901'));

        $this->resposta = $this->tabela('01/01/2027', '28/02/2027', 14.10);
        $this->travelTo('2027-01-31 01:31');
        $r = $this->percentuais();
        $this->assertSame('14.10', $r['pTotTribFed']);
        $this->assertArrayNotHasKey('vencida_em', $r);
    }

    public function test_api_fora_do_ar_depois_do_vencimento_usa_a_ultima_recebida(): void
    {
        $this->percentuais();
        $this->resposta = 500;
        $this->travelTo('2027-01-02 08:00');
        $this->assertSame('13.45', $this->percentuais()['pTotTribFed']);
    }

    public function test_tabela_importada_vencida_tambem_tem_tolerancia(): void
    {
        $this->resposta = 500;
        app(TabelaIbptNfse::class)->importar(implode(';', TabelaIbptNfse::CABECALHO)."\n113022100;;1;Contabilidade;12.00;15.45;0.00;4.00;01/12/2026;31/12/2026;X;26.2.A;IBPT\n");
        $this->travelTo('2027-01-10 08:00');
        $this->assertSame(['12.00', '2026-12-31'], [$this->percentuais()['pTotTribFed'], $this->percentuais()['vencida_em']]);
        $this->travelTo('2027-02-10 08:00');
        $this->assertNull($this->percentuais());
    }

    public function test_telas_avisam_sem_pendencia_na_tolerancia_e_explicam_o_motivo_depois(): void
    {
        $this->travelTo('2027-01-01 08:00');
        $servicos = app(InicioNfse::class)->dados($this->empresa->id, '2027-01')['etapas'][3];
        $this->assertSame([], $servicos[3]);
        $this->assertTrue($servicos[1]);
        $this->get('/nfse/inicio?mes=2027-01')->assertOk()->assertSee(self::AVISO);
        Livewire::test(PerfisTributarios::class, ['servicoFixoId' => $this->servico->id, 'empresaEsperadaId' => $this->empresa->id])->assertSee(self::AVISO);
        Livewire::test(CentralEmissao::class)->call('novaNota')->set('nota.servico_id', (string) $this->servico->id)
            ->assertSet('nota.tributacao.percentual_federal', '13.45')->assertSee(self::AVISO);

        $this->travelTo('2027-02-15 08:00');
        $pendencia = implode(' ', app(InicioNfse::class)->dados($this->empresa->id, '2027-02')['etapas'][3][3]);
        $this->assertStringContainsString('a tabela do IBPT venceu em 31/12/2026', $pendencia);
        $this->assertStringNotContainsString('Informe percentual aproximado', $pendencia);
        Livewire::test(PerfisTributarios::class, ['servicoFixoId' => $this->servico->id, 'empresaEsperadaId' => $this->empresa->id])
            ->assertSee('A tabela do IBPT venceu em 31/12/2026');
    }
}
