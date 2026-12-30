<?php

namespace App\Console\Commands;

use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Services\Nfse\EnriquecimentoAcervoNfse;
use App\Services\Nfse\XmlAcervoNfse;
use Illuminate\Console\Command;

class NfseReconferirXmlAcervo extends Command
{
    protected $signature = 'nfse:reconferir-xml-acervo {--empresa=* : IDs das empresas; sem a opção, todas com XML guardado sem conferência}';
    protected $description = 'Confere de novo o XML já guardado das NFS-e do acervo que ficaram sem conferência, sem acessar portal ou API';

    public function handle(EnriquecimentoAcervoNfse $enriquecimento): int
    {
        $ids = array_map('intval', (array) $this->option('empresa'));
        $empresas = DocumentoFiscal::withoutGlobalScopes()->where('tipo_documento', 'nfse')->where('entrada_saida', 'S')
            ->whereIn('nfse_enriquecimento_status', ['detalhes_portal', 'falha'])->where('nfse_xml_validacao', XmlAcervoNfse::INCONCLUSIVO)
            ->whereNotNull('xml_storage_path')->when($ids !== [], fn ($q) => $q->whereIn('empresa_id', $ids))
            ->distinct()->pluck('empresa_id');
        $total = 0;
        foreach (Empresa::withoutGlobalScopes()->whereIn('id', $empresas)->where('ativo', true)->orderBy('id')->get() as $empresa) {
            $r = $enriquecimento->reconferirXmlGuardado($empresa);
            $total += $r['confirmadas'];
            $this->line('Empresa #'.$empresa->id.': '.$r['confirmadas'].' de '.$r['analisadas'].' notas conferidas.');
        }
        $this->info($total.' notas passaram a ter o XML conferido.');

        return self::SUCCESS;
    }
}
