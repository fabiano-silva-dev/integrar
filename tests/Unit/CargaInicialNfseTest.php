<?php

namespace Tests\Unit;

use App\Services\Nfse\CargaInicialNfse;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class CargaInicialNfseTest extends TestCase
{
    public function test_fim_de_mes_bissexto_nao_transborda_e_nao_perde_dias(): void
    {
        $janelas = CargaInicialNfse::janelas(CarbonImmutable::parse('2024-08-31', 'America/Sao_Paulo'));
        self::assertSame(['2024-08-02', '2024-08-31'], $janelas[0]);
        self::assertSame('2024-02-29', $janelas[count($janelas) - 1][0]);
        $dias = [];
        foreach ($janelas as [$inicio, $fim]) {
            $data = CarbonImmutable::parse($inicio);
            while ($data->toDateString() <= $fim) {
                $dias[] = $data->toDateString();
                $data = $data->addDay();
            }
        }
        self::assertSame(count($dias), count(array_unique($dias)));
        self::assertCount(185, $dias);
    }
}
