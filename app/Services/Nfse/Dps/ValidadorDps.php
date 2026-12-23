<?php

namespace App\Services\Nfse\Dps;

use DOMDocument;
use RuntimeException;

class ValidadorDps
{
    /** Apenas XSD oficial instalado pelo administrador, nunca caminho fornecido por operador. */
    public function garantirDisponivel(int $ambiente = 2): string
    {
        if ($ambiente === 1) {
            // Leiaute 1.01 aplicado pela API SEFIN de produção (pacote oficial versionado, sem configuração).
            $configurado = resource_path('nfse/xsd/producao/DPS_v1.01.xsd');
            $raiz = realpath(resource_path('nfse/xsd/producao'));
        } else {
            $configurado = (string) config('automacao_fiscal.nfse_dps_xsd_restrita', '');
            $raiz = realpath(resource_path('nfse/xsd/restrita'));
        }
        $schema = $configurado !== '' ? realpath($configurado) : false;
        if (! $schema || ! $raiz || ! str_starts_with($schema, $raiz.DIRECTORY_SEPARATOR) || ! is_file($schema)
            || strtolower(pathinfo($schema, PATHINFO_EXTENSION)) !== 'xsd') {
            throw new RuntimeException($ambiente === 1 ? 'Instale o pacote XSD oficial de produção.'
                : 'Instale o pacote XSD oficial de produção restrita e configure o arquivo raiz.');
        }
        return $schema;
    }

    /** Pedido de registro de evento (cancelamento) no esquema oficial do mesmo pacote da DPS. */
    public function validarPedidoEvento(string $xml): void
    {
        $this->validarEsquema($xml, 'pedRegEvento', 'infPedReg', 'pedRegEvento_v1.01.xsd', 'Pedido de evento');
    }

    public function validar(string $xml): void
    {
        $this->validarEsquema($xml, 'DPS', 'infDPS', null, 'DPS');
    }

    private function validarEsquema(string $xml, string $raiz, string $grupo, ?string $arquivo, string $nome): void
    {
        if ($xml === '' || strlen($xml) > 1048576 || stripos($xml, '<!DOCTYPE') !== false) {
            throw new RuntimeException('XML do documento inválido.');
        }
        $anterior = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $doc = new DOMDocument;
            $carregado = $doc->loadXML($xml, LIBXML_NONET);
            // O esquema segue o ambiente declarado na própria DPS: produção (1) ou produção restrita (2).
            $ambiente = $carregado ? (new \DOMXPath($doc))->evaluate('string(/*[local-name()="'.$raiz.'"]/*[local-name()="'.$grupo.'"]/*[local-name()="tpAmb"])') : '';
            $dps = $this->garantirDisponivel($ambiente === '1' ? 1 : 2);
            // Os demais esquemas raiz ficam no mesmo diretório oficial da DPS.
            $schema = $arquivo === null ? $dps : dirname($dps).DIRECTORY_SEPARATOR.$arquivo;
            if (! $carregado || $doc->doctype || $doc->documentElement?->localName !== $raiz || ! is_file($schema) || ! $doc->schemaValidate($schema)) {
                // Não expõe conteúdo fiscal, caminhos internos nem dados do certificado.
                $codigo = libxml_get_last_error()?->code ?? 0;
                throw new RuntimeException($nome.' não passou no XSD oficial (código '.$codigo.').');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($anterior);
        }
    }
}
