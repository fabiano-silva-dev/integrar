<?php

namespace App\Console\Commands;

use App\Services\Nfse\TabelaIbptNfse;
use Illuminate\Console\Command;
use InvalidArgumentException;

class NfseImportarIbpt extends Command
{
    protected $signature = 'nfse:importar-ibpt {arquivo : CSV da tabela IBPT (De Olho no Imposto)}';
    protected $description = 'Importa a tabela IBPT de tributos aproximados (serviços: NBS e LC 116) para uma vigência';

    public function handle(TabelaIbptNfse $ibpt): int
    {
        $arquivo = (string) $this->argument('arquivo');
        if (! is_file($arquivo) || ! is_readable($arquivo) || filesize($arquivo) > 20971520) {
            $this->error('Arquivo local inválido ou maior que 20 MB.');
            return self::FAILURE;
        }
        try {
            $v = $ibpt->importar((string) file_get_contents($arquivo));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $this->info('Versão '.$v->versao.' (#'.$v->id.') registrada: '.$v->quantidade.' serviços, vigência '.$v->vigencia_inicio.' a '.$v->vigencia_fim.'.');
        return self::SUCCESS;
    }
}
