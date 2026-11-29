<?php

namespace Tests\Unit;

use App\Services\Nfse\CatalogoServicosNfse;
use Tests\TestCase;

class NfseCatalogoServicosTest extends TestCase
{
    public function test_anexo_b_carrega_codigos_com_zeros_e_descarta_cabecalhos(): void
    {
        $r = (new CatalogoServicosNfse)->ler();
        $this->assertSame('Advocacia', $r['nacional']['171401']);
        $this->assertSame('Análise e desenvolvimento de sistemas.', $r['nacional']['010101']);
        $this->assertArrayNotHasKey('010000', $r['nacional']);
        $this->assertArrayHasKey('101011100', $r['nbs']);
        $this->assertArrayNotHasKey('10101', $r['nbs']);
        foreach (array_keys($r['nbs']) as $codigo) {
            $this->assertMatchesRegularExpression('/^\d{9}$/D', (string) $codigo);
        }
    }

    public function test_pesquisa_por_codigo_pontuado_e_descricao_sem_acentos(): void
    {
        $catalogo = app(CatalogoServicosNfse::class);
        $this->assertSame('171401', $catalogo->buscar('nacional', '17.14')[0]['codigo']);
        $this->assertSame('171401', $catalogo->buscar('nacional', 'advocacia')[0]['codigo']);
        $this->assertSame('010101', $catalogo->buscar('nacional', 'analise desenvolvimento sistemas')[0]['codigo']);
        $this->assertSame('101011100', $catalogo->buscar('nbs', '1.0101.11.00')[0]['codigo']);
        $this->assertLessThanOrEqual(30, count($catalogo->buscar('nbs', '')));
    }

    public function test_nbs_e_complemento_municipal_acompanham_o_codigo_nacional(): void
    {
        $catalogo = app(CatalogoServicosNfse::class);
        $this->assertSame(['113022100', '113022200', '113022300'], $catalogo->nbsDoNacional('171901'));
        $this->assertTrue($catalogo->nbsCorresponde('171901', '113022100'));
        $this->assertFalse($catalogo->nbsCorresponde('171901', '101011100'));
        $this->assertSame('113011000', $catalogo->buscarNbsDoNacional('171401', 'criminal')[0]['codigo']);
        $this->assertSame([], $catalogo->buscarNbsDoNacional('171401', '1.0101.11.00'));
        $this->assertSame([], $catalogo->nbsDoNacional('990101'));
        $this->assertSame('17.19.01', CatalogoServicosNfse::pontuarNacional('171901'));
        $this->assertSame('17.19.01.001', CatalogoServicosNfse::pontuarMunicipal('171901', '001'));
    }
}
