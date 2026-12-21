<?php

namespace Tests\Unit;

use App\Services\Nfse\DescricaoNfse;
use PHPUnit\Framework\TestCase;

class NfseDescricaoCompetenciaTest extends TestCase
{
    public function test_resolve_mes_e_ano_pela_competencia_informada(): void
    {
        $modelo = 'Honorários {mes}/{ano} - referência {ano}-{mes}';
        $this->assertSame('Honorários 12/2026 - referência 2026-12', DescricaoNfse::renderizar($modelo, '2026-12-01'));
        $this->assertSame('Honorários 01/2027 - referência 2027-01', DescricaoNfse::renderizar($modelo, '2027-01-31'));
        $this->assertSame('Serviço sem referência', DescricaoNfse::renderizar('Serviço sem referência', '2026-11-01'));
    }

    public function test_nao_substitui_por_data_atual_quando_competencia_e_invalida(): void
    {
        $modelo = 'Honorários {mes}/{ano}';
        foreach ([null, '', '2026-11', '2026-13-01', '2026-02-29', '2026-12-00'] as $data) {
            $this->assertSame($modelo, DescricaoNfse::renderizar($modelo, $data));
        }
        $this->assertSame('Honorários 02/2028', DescricaoNfse::renderizar($modelo, '2028-02-29'));
    }

    public function test_inserir_referencia_nao_duplica_marcadores(): void
    {
        $modelo = 'Honorários {mes}/{ano}';
        $this->assertSame($modelo, DescricaoNfse::incluirReferencia('Honorários'));
        $this->assertSame($modelo, DescricaoNfse::incluirReferencia($modelo));
        $this->assertSame('Honorários {mes} {ano}', DescricaoNfse::incluirReferencia('Honorários {mes}'));
    }
}
