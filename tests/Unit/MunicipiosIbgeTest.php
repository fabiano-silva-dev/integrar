<?php

namespace Tests\Unit;

use App\Livewire\Nfse\SeletorMunicipio;
use App\Services\Nfse\MunicipiosIbge;
use Livewire\Livewire;
use Tests\TestCase;

class MunicipiosIbgeTest extends TestCase
{
    public function test_busca_pelo_nome_e_resolve_o_codigo(): void
    {
        $municipios = app(MunicipiosIbge::class);

        $this->assertSame('Santa Maria/RS', $municipios->rotulo('4316907'));
        $this->assertSame('RS', $municipios->uf('4316907'));
        $this->assertSame('4316907', $municipios->porNome('Santa Maria', 'rs'));
        $this->assertNull($municipios->rotulo('0000000'));

        $achou = collect($municipios->buscar('santa maria'))->firstWhere('codigo', '4316907');
        $this->assertSame(['codigo' => '4316907', 'nome' => 'Santa Maria', 'uf' => 'RS'], $achou);
        $this->assertSame([['codigo' => '4316907', 'nome' => 'Santa Maria', 'uf' => 'RS']], $municipios->buscar('4316907'));
        $this->assertSame([], $municipios->buscar('x'));
        $this->assertSame('Faxinal do Soturno/RS', $municipios->rotuloCadastro('4308003', null, null));
        $this->assertSame('Faxinal do Soturno/RS', $municipios->rotuloCadastro(null, 'FAXINAL DO SOTURNO', 'rs'));
        $this->assertSame('Cidade fictícia/RS', $municipios->rotuloCadastro(null, 'Cidade fictícia', 'RS'));
    }

    public function test_seletor_grava_o_codigo_ao_escolher_o_nome(): void
    {
        Livewire::test(SeletorMunicipio::class)
            ->set('busca', 'faxinal do soturno')
            ->call('escolher', '4308003')
            ->assertSet('codigo', '4308003')
            ->assertSet('busca', 'Faxinal do Soturno/RS')
            ->assertDontSee('Limpar seleção')
            ->set('codigo', '4316907')
            ->assertSet('busca', 'Santa Maria/RS')
            ->set('busca', 'Faxinal do Soturno/RS')
            ->set('busca', 'faxinal')
            ->assertSet('codigo', '')
            ->assertSee('Faxinal do Soturno/RS');
    }
}
