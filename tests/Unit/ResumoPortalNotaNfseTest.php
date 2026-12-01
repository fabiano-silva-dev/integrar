<?php

namespace Tests\Unit;

use App\Services\Nfse\ResumoPortalNotaNfse;
use PHPUnit\Framework\TestCase;

class ResumoPortalNotaNfseTest extends TestCase
{
    public function test_preserva_campos_repetidos_textos_e_valores_sem_inferir_tributos(): void
    {
        $texto = "Pessoas\nNome/Razão Social:\nCliente fictício\nServiço\nDescrição:\nLinha um\nLinha dois\nIBS/CBS\nValor IBS Total:\nR$ 0,34\nValor CBS Total:\nR$ 3,09\nValor líquido da NFS-e\nValor líquido da NFS-e:\nR$ 490,00\nValor total de tributos retidos:\nR$ 0,00\nISSQN:\n-\nIBS/CBS\nValor IBS Total:\nR$ 0,35";
        $secoes = ResumoPortalNotaNfse::organizar($texto);
        $this->assertSame('Pessoas', $secoes[0]['titulo']);
        $this->assertSame("Linha um\nLinha dois", $secoes[1]['itens'][0]['valor']);
        $this->assertSame('IBS/CBS', $secoes[4]['titulo']);
        $this->assertSame([
            'Valor líquido informado' => 'R$ 490,00',
            'Tributos retidos' => 'R$ 0,00',
            'CBS total' => 'R$ 3,09',
        ], ResumoPortalNotaNfse::totais($secoes));
    }

    public function test_resumo_legado_sem_rotulos_continua_visivel(): void
    {
        $secoes = ResumoPortalNotaNfse::organizar("Texto anterior\nSem classificação");
        $this->assertSame('Texto anterior', $secoes[0]['itens'][0]['valor']);
        $this->assertSame('Sem classificação', $secoes[0]['itens'][1]['valor']);
        $this->assertSame([], ResumoPortalNotaNfse::totais($secoes));
    }
}
