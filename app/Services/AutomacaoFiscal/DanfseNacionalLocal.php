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
    public const CANCELADA = 'CANCELADA';

    public const SUBSTITUIDA = 'SUBSTITUÍDA';

    /**
     * O XML autorizado mantém cStat 100 depois do cancelamento (o evento é um
     * documento à parte), então a situação registrada no sistema define a marca.
     */
    private ?string $marcaDagua = null;

    public function comMarcaDagua(?string $marca): static
    {
        $this->marcaDagua = in_array($marca, [self::CANCELADA, self::SUBSTITUIDA], true) ? $marca : null;

        return $this;
    }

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
        return $this->aplicarMarcaDagua($html);
    }

    /** Marca d'água diagonal, clara e sem cobrir a leitura, como no DANFSe do portal nacional. */
    private function aplicarMarcaDagua(string $html): string
    {
        if ($this->marcaDagua !== null && ! str_contains($html, 'class="watermark-danfse"')) {
            $div = '<div class="watermark-danfse">'.htmlspecialchars($this->marcaDagua, ENT_QUOTES, 'UTF-8').'</div>';
            $html = preg_replace('/<body\b[^>]*>/i', '$0'.$div, $html, 1) ?? $html;
        }
        if (! str_contains($html, 'class="watermark-danfse"')) {
            return $html;
        }
        $estilo = '<style>.watermark-danfse{top:52%;left:50%;font-size:96pt;font-weight:normal;'
            .'color:#000000;opacity:0.22;transform:translate(-50%,-50%) rotate(-38deg);}</style>';

        return preg_replace('/<\/head>/i', $estilo.'</head>', $html, 1) ?? $html;
    }
}
