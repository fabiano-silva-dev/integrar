<?php

namespace Tests\Unit;

use App\Services\Nfse\PerfisTributariosNfse;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class NfseTributacaoDpsTest extends TestCase
{
    public function test_tributacao_automatica_compativel_pode_ser_conferida_sem_descartar_dados(): void
    {
        $fiscal = ['municipio_prestacao' => '4316907', 'percentuais_tributos' => ['pTotTribFed' => '1.00', 'pTotTribEst' => '0.00', 'pTotTribMun' => '2.00']];
        $tributacao = ['municipio_prestacao' => '4316907', 'ibscbs' => '0', 'iss_retido' => '0', 'regime_especial' => '0', 'percentual_federal' => '1.00', 'percentual_estadual' => '0.00', 'percentual_municipal' => '2.00'];
        $svc = app(PerfisTributariosNfse::class);
        $svc->conferirTributacaoDps($tributacao, $fiscal);
        foreach ([['iss_retido' => '2'], ['irrf' => '10.00'], ['percentual_federal' => '9.00'], ['ibscbs' => '1']] as $mudanca) {
            try {
                $svc->conferirTributacaoDps(array_replace($tributacao, $mudanca), $fiscal);
                $this->fail('Tributação incompatível não pode ser omitida no XML.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('perfil_tributario', $e->errors());
            }
        }
    }
}
