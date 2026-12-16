<?php

namespace App\Services\AutomacaoFiscal;

use DanfseNacional\DanfseGenerator;
use DanfseNacional\Dto\NFSe;
use DanfseNacional\Template\DanfseTemplate;
use DOMDocument;
use DOMXPath;

/** Adapta apenas os dados de renderização; o XML autorizado é mantido intacto. */
class DanfseNacionalLocal extends DanfseGenerator
{
    public function parseXml(string $xml): NFSe
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml, LIBXML_NONET);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');
        $dps = '/n:NFSe/n:infNFSe/n:DPS/n:infDPS';
        $ibs = $xp->query($dps.'/n:IBSCBS')->item(0);
        $indDest = $xp->query($dps.'/n:indDest')->item(0);
        if ($ibs && $indDest && $xp->query($dps.'/n:IBSCBS/n:indDest')->length === 0) {
            $ibs->appendChild($indDest->cloneNode(true));
        }
        $trib = $xp->query($dps.'/n:IBSCBS/n:valores/n:trib')->item(0);
        if ($trib && $xp->query($dps.'/n:IBSCBS/n:valores/n:trib/n:gIBSCBS')->length === 0
            && $xp->query($dps.'/n:IBSCBS/n:valores/n:trib/n:CST')->length > 0) {
            $group = $doc->createElementNS('http://www.sped.fazenda.gov.br/nfse', 'gIBSCBS');
            foreach ($trib->childNodes as $child) if ($child instanceof \DOMElement) $group->appendChild($child->cloneNode(true));
            $trib->appendChild($group);
        }
        return parent::parseXml($doc->saveXML());
    }

    public function generateHtml(NFSe $nfse): string
    {
        $html = parent::generateHtml($nfse);
        $data = (new DanfseTemplate)->buildData($nfse);
        $dps = $nfse->infNFSe?->DPS?->infDPS;
        foreach (['emitente' => $nfse->infNFSe?->emit?->enderNac, 'tomador' => $dps?->toma?->end, 'intermediario' => $dps?->interm?->end] as $person => $address) {
            if (! $address) continue;
            $full = implode(', ', array_filter([$address->xLgr, $address->nro, $address->xCpl, $address->xBairro], fn ($v) => trim($v) !== ''));
            $short = $data[$person]['endereco'] ?? '';
            if ($short && str_ends_with($short, '...')) {
                $html = str_replace('>'.htmlspecialchars($short, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</span>',
                    '>'.htmlspecialchars($full, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</span>', $html);
            }
        }
        return $html;
    }
}
