<?php

namespace Tests\Unit;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class NfseViewsTest extends TestCase
{
    public function test_todas_as_telas_e_parciais_nfse_compilam_para_php_valido(): void
    {
        $arquivos = array_merge(
            glob(resource_path('views/livewire/nfse/*.blade.php')),
            glob(resource_path('views/livewire/nfse/partials/*.blade.php')),
            glob(resource_path('views/components/nfse/*.blade.php')),
        );
        foreach ($arquivos as $arquivo) {
            try {
                token_get_all(Blade::compileString(file_get_contents($arquivo)), TOKEN_PARSE);
                $this->addToAssertionCount(1);
            } catch (\ParseError $e) {
                $this->fail(basename($arquivo).': '.$e->getMessage());
            }
        }
    }
}
