<?php

namespace Tests\Feature;

use App\Services\Nfse\TabelaIbptNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Tests\TestCase;

class NfseTabelaIbptTenantTest extends TestCase
{
    use DatabaseTransactions;

    private function csv(string $versao = '26.2.A', string $nbs = '101011000'): string
    {
        $c = 'codigo;ex;tipo;descricao;nacionalfederal;importadosfederal;estadual;municipal;vigenciainicio;vigenciafim;chave;versao;fonte';
        $l = [
            '01012100;;0;"Cavalo";4.20;6.20;18.00;0.00;01/12/2026;31/12/2026;X;'.$versao.';IBPT',
            $nbs.';;1;"Servi\xe7os de constru\xe7\xe3o";13.45;15.45;0.00;4.18;01/12/2026;31/12/2026;X;'.$versao.';IBPT',
            '0107;;2;"Suporte t\xe9cnico";13.45;15.45;0.00;2.00;01/12/2026;31/12/2026;X;'.$versao.';IBPT',
        ];

        return $c."\n".implode("\n", $l)."\n"; // Windows-1252, como o arquivo do IBPT
    }

    public function test_importa_somente_servicos_e_calcula_pela_nbs_no_formato_do_dps(): void
    {
        $svc = app(TabelaIbptNfse::class);
        $v = $svc->importar($this->csv());
        $this->assertSame(2, (int) $v->quantidade);
        $this->assertSame($v->id, $svc->importar($this->csv())->id, 'Reimportar o mesmo arquivo é idempotente.');

        $r = $svc->percentuais('101011000', null, '2026-12');
        $this->assertSame(['13.45', '0.00', '4.18'], [$r['pTotTribFed'], $r['pTotTribEst'], $r['pTotTribMun']]);
        $this->assertStringContainsString('NBS 101011000', $r['origem']);
    }

    public function test_sem_nbs_usa_item_da_lc116_e_fora_da_vigencia_nao_presume_valor(): void
    {
        $svc = app(TabelaIbptNfse::class);
        $svc->importar($this->csv());
        $this->assertSame('2.00', $svc->percentuais(null, '010701', '2026-12-15')['pTotTribMun']);
        $this->assertNull($svc->percentuais('999999999', '990101', '2026-12'));
        $this->assertNull($svc->percentuais('101011000', null, '2027-01'), 'Tabela vencida não deve ser usada.');
        $this->assertNull($svc->percentuais('101011000', null, 'lixo'));
    }

    public function test_rejeita_cabecalho_invalido_e_versao_conflitante(): void
    {
        $svc = app(TabelaIbptNfse::class);
        try {
            $svc->importar("a;b\n1;2\n");
            $this->fail('Cabeçalho inválido deveria falhar.');
        } catch (InvalidArgumentException) {
            $this->assertTrue(true);
        }
        $svc->importar($this->csv());
        $this->expectException(InvalidArgumentException::class);
        $svc->importar($this->csv('26.2.A', '101012000'));
    }

    public function test_api_ibpt_so_vale_na_vigencia_e_nao_guarda_falhas(): void
    {
        $this->travelTo('2026-12-20 10:00');
        config(['services.ibpt' => ['url' => 'https://ibpt.teste', 'token' => 'tk', 'cnpj' => '14557191000100']]);
        Cache::flush();
        Http::fake(['ibpt.teste/*' => Http::sequence()
            ->push(['Codigo' => '101011000', 'Nacional' => 13.45, 'Estadual' => 0.0, 'Municipal' => 3.84, 'VigenciaInicio' => '17/11/2026', 'VigenciaFim' => '31/12/2026', 'Versao' => '26.2.D'])
            ->push('erro', 500)]);
        $svc = app(TabelaIbptNfse::class);

        $r = $svc->calcular('101011000', null, 'rs', '2026-12');
        $this->assertSame(['13.45', '0.00', '3.84'], [$r['pTotTribFed'], $r['pTotTribEst'], $r['pTotTribMun']]);
        Http::assertSent(fn ($req) => $req['codigo'] === '101011000' && $req['uf'] === 'RS' && $req['cnpj'] === '14557191000100');
        $this->assertNull($svc->calcular('101011000', null, 'RS', '2027-02'), 'Fora da vigência da API.');
        Http::assertSentCount(1); // segunda consulta veio do cache

        Cache::flush();
        $this->assertNull($svc->calcular('999999999', null, 'RS', '2026-12'), 'Erro HTTP não presume valor.');
        $this->assertNull($svc->calcular('101011000', null, null, '2026-12'), 'Sem UF não consulta.');
    }

    public function test_tabela_guardada_que_venceu_e_consultada_de_novo(): void
    {
        config(['services.ibpt' => ['url' => 'https://ibpt.teste', 'token' => 'tk', 'cnpj' => '14557191000100']]);
        Cache::flush();
        $tabela = fn (string $ini, string $fim, float $federal) => ['Nacional' => $federal, 'Estadual' => 0.0, 'Municipal' => 3.84, 'VigenciaInicio' => $ini, 'VigenciaFim' => $fim, 'Versao' => 'X'];
        Http::fake(['ibpt.teste/*' => Http::sequence()->push($tabela('17/11/2026', '31/12/2026', 13.45))
            ->push($tabela('17/11/2026', '31/12/2026', 13.45))->push($tabela('01/01/2027', '28/02/2027', 14.10))]);
        $svc = app(TabelaIbptNfse::class);
        $this->travelTo('2026-12-31 20:00');
        $this->assertSame('13.45', $svc->calcular('101011000', null, 'RS', '2026-12-31')['pTotTribFed']);
        $this->travelTo('2027-01-01 01:00');
        $this->assertNull($svc->calcular('101011000', null, 'RS', '2027-01-01'), 'O IBPT ainda devolve a vencida.');
        $this->assertNull($svc->calcular('101011000', null, 'RS', '2027-01-01'));
        Http::assertSentCount(2);
        $this->travelTo('2027-01-01 01:31');
        $this->assertSame('14.10', $svc->calcular('101011000', null, 'RS', '2027-01-01')['pTotTribFed']);
    }

    public function test_uf_e_derivada_do_codigo_ibge_do_municipio(): void
    {
        $this->assertSame('RS', TabelaIbptNfse::ufPorIbge('4316907'));
        $this->assertSame('SP', TabelaIbptNfse::ufPorIbge('3550308'));
        $this->assertNull(TabelaIbptNfse::ufPorIbge(null));
        $this->assertNull(TabelaIbptNfse::ufPorIbge('9999999'));
    }
}
