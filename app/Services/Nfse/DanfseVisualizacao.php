<?php

namespace App\Services\Nfse;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Dompdf\Dompdf;
use Dompdf\Options;
use RuntimeException;

class DanfseVisualizacao
{
    public function gerar(string $chave, array $secoes): string
    {
        if (! preg_match('/^[A-Za-z0-9]{50}$/D', $chave) || count($secoes) > 50 || ! $secoes) {
            throw new RuntimeException('Dados da visualização inválidos.');
        }

        $normalizar = static fn (string $s): string => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(\Illuminate\Support\Str::ascii(str_replace(['º', '°'], 'o', $s)))));
        $numero = $emissao = $servico = $valor = false;
        $html = '';
        foreach ($secoes as $secao) {
            if (! is_array($secao) || ! is_string($secao['titulo'] ?? null) || ! is_array($secao['campos'] ?? null)
                || mb_strlen($secao['titulo']) > 250 || count($secao['campos']) > 150) {
                throw new RuntimeException('Seção inválida.');
            }
            $titulo = $secao['titulo'];
            $grupo = $normalizar($titulo);
            $html .= '<h2>'.e($titulo).'</h2><table>';
            $colunas = 0;
            foreach ($secao['campos'] as $campo) {
                if (! is_array($campo) || ! is_string($campo['rotulo'] ?? null) || ! is_string($campo['valor'] ?? null)
                    || mb_strlen($campo['rotulo']) > 250 || mb_strlen($campo['valor']) > 20000) {
                    throw new RuntimeException('Campo inválido.');
                }
                $r = $campo['rotulo'];
                $v = $campo['valor'];
                $label = $normalizar($r);
                $preenchido = trim($v) !== '' && trim($v) !== '-';
                if ($preenchido) {
                    $numero = $numero || (! str_contains($label, 'dps')
                        && (bool) preg_match('/^(?:numero|n|no|nr|nro)(?:\s+(?:d[ao]|de))?\s+(?:nfs e|nfse|nota(?: fiscal)?)(?:\s|$)|^(?:numero|n|no|nr|nro)$/', $label)
                        && (bool) preg_match('/\d/', $v)
                        && (! in_array($label, ['numero', 'n', 'no', 'nr', 'nro'], true) || (! str_contains($grupo, 'dps') && (bool) preg_match('/nota|nfs e|nfse|identificacao/', $grupo))));
                    $emissao = $emissao || ((str_contains($label, 'emissao') || (str_contains($label, 'geracao') && (bool) preg_match('/nfs e|nfse|nota/', $grupo))) && ! str_contains($label, 'dps') && (! str_contains($grupo, 'dps') || (bool) preg_match('/nfs e|nfse|nota/', $label)) && (bool) preg_match('/\d{2}[\/-]\d{2}[\/-]\d{4}|\d{4}-\d{2}-\d{2}/', $v));
                    $servico = $servico || ((str_contains($label, 'descri') || str_contains($label, 'discrimin') || str_contains($label, 'detalhamento'))
                        && (str_contains($label, 'servico') || str_contains($grupo, 'servico')));
                    $valor = $valor || (bool) preg_match('/valor.*(servico|operacao|liquido|total)/', $label) && ! preg_match('/ibs|cbs|iss|retenc|tribut|feder|descont/', $label);
                }
                if (mb_strlen($v) > 180) {
                    if ($colunas) {
                        $html .= '<td></td></tr>';
                        $colunas = 0;
                    }
                    $html .= '<tr><td colspan="2"><b>'.e($r).'</b><div>'.nl2br(e($v)).'</div></td></tr>';
                    continue;
                }
                if ($colunas === 0) $html .= '<tr>';
                $html .= '<td><b>'.e($r).'</b><div>'.nl2br(e($v)).'</div></td>';
                if (++$colunas === 2) {
                    $html .= '</tr>';
                    $colunas = 0;
                }
            }
            if ($colunas) $html .= '<td></td></tr>';
            $html .= '</table>';
        }
        // A visualização incompleta não deve produzir uma representação fiscal enganosa.
        if (! $numero || ! $emissao || ! $servico || ! $valor) {
            $faltantes = array_keys(array_filter(['número da NFS-e' => ! $numero, 'data de emissão' => ! $emissao,
                'descrição do serviço' => ! $servico, 'valor do serviço' => ! $valor]));
            throw new DadosDanfseIncompletos('Campos não localizados na visualização: '.implode(', ', $faltantes).'.');
        }

        $url = 'https://www.nfse.gov.br/ConsultaPublica?tpc=1&chave='.$chave;
        $svg = (new Writer(new ImageRenderer(new RendererStyle(140), new SvgImageBackEnd)))->writeString($url);
        $qr = 'data:image/svg+xml;base64,'.base64_encode($svg);
        $documento = '<!doctype html><html lang="pt-BR"><head><meta charset="UTF-8"><style>
            @page { margin: 15px 16px 24px; }
            body { font-family: DejaVu Sans, sans-serif; font-size: 8px; color: #111; }
            h1 { font-size: 14px; margin: 2px 0; text-align: center; }
            h2 { font-size: 9px; text-transform: uppercase; margin: 5px 0 0; padding: 3px; background: #e8e8e8; border-top: 1px solid #222; page-break-after: avoid; }
            table { width: 100%; border-collapse: collapse; table-layout: fixed; }
            td { width: 50%; padding: 3px; vertical-align: top; border-bottom: 1px solid #ddd; word-wrap: break-word; }
            b { font-size: 7px; } .centro { text-align: center; } .chave { font-size: 10px; } .rodape { font-size: 7px; }
            </style></head><body><h1>DANFSe v2.0</h1><div class="centro">Documento Auxiliar da NFS-e</div>
            <table><tr><td style="width:80%"><b>CHAVE DE ACESSO DA NFS-e</b><div class="chave">'.e($chave).'</div>
            <p>Verifique a autenticidade no Portal Nacional da NFS-e pela chave ou pelo QR Code.</p></td>
            <td style="width:20%;text-align:center"><img width="74" height="74" src="'.$qr.'" alt="QR Code"></td></tr></table>'
            .$html.'<p class="rodape">Representação gerada pelo IntegraExpert a partir da visualização autenticada do Portal Nacional. Não substitui o documento eletrônico autorizado. Campos não exibidos pelo portal não são inferidos.</p></body></html>';

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('isPhpEnabled', false);
        $options->set('isJavascriptEnabled', false);
        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($documento, 'UTF-8');
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $pdf = $dompdf->output();
        if (! is_string($pdf) || ! str_starts_with($pdf, '%PDF')) {
            throw new RuntimeException('Falha na geração do PDF.');
        }

        return $pdf;
    }
}
