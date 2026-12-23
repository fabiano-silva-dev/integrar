<?php

namespace App\Services\Nfse\Dps;

use DateTimeImmutable;
use DOMDocument;
use DOMElement;
use InvalidArgumentException;

/**
 * Geração local da DPS: serviço nacional tributado, regular, com destinatário
 * igual ao tomador, sem retenções, benefícios ou deduções. O grupo IBS/CBS
 * declarado (operação, CST e classificação) é opcional.
 * Não atribui números oficiais nem determina enquadramento fiscal.
 */
class GeradorDps
{
    public const NS = 'http://www.sped.fazenda.gov.br/nfse';
    public const VERSAO = '1.01';
    // A versão 1.01 tem dois leiautes: o de produção (resources/nfse/xsd/producao), aplicado pela API
    // SEFIN de produção, e o de produção restrita (resources/nfse/xsd/restrita), já com a estrutura 1.02.

    public function gerar(array $dados): DOMDocument
    {
        $prestador = $this->documento($dados['prestador'] ?? '');
        $tomador = $this->documento($dados['tomador'] ?? '');
        $municipio = $this->formato($dados['municipio_emissor'] ?? '', '/^[1-9]\d{6}$/D', 'Município emissor');
        $local = $this->formato($dados['municipio_prestacao'] ?? '', '/^[1-9]\d{6}$/D', 'Município da prestação');
        $serie = $this->formato($dados['serie'] ?? '', '/^[1-9]\d{0,4}$/D', 'Série');
        $numero = $this->formato($dados['numero'] ?? '', '/^[1-9]\d{0,14}$/D', 'Número de DPS de teste');
        $data = $this->formato($dados['competencia'] ?? '', '/^\d{4}-\d{2}-\d{2}$/D', 'Competência');
        $competencia = DateTimeImmutable::createFromFormat('!Y-m-d', $data);
        $emissao = $dados['emissao'] ?? null;
        if (! $competencia || $competencia->format('Y-m-d') !== $data || ! $emissao instanceof DateTimeImmutable
            || $data > $emissao->format('Y-m-d')) {
            throw new InvalidArgumentException('Data de competência ou emissão inválida.');
        }
        $regime = $this->formato($dados['opSimpNac'] ?? '', '/^[123]$/D', 'Opção pelo Simples Nacional');
        $ambiente = $this->formato($dados['ambiente'] ?? '2', '/^[12]$/D', 'Ambiente');
        $ibscbs = $dados['ibscbs'] ?? null;
        if ($ibscbs !== null) {
            if (! is_array($ibscbs)) {
                throw new InvalidArgumentException('Grupo IBS/CBS inválido.');
            }
            $ibscbs = [
                'cIndOp' => $this->formato($ibscbs['cIndOp'] ?? '', '/^\d{6}$/D', 'Indicador da operação IBS/CBS'),
                'CST' => $this->formato($ibscbs['CST'] ?? '', '/^\d{3}$/D', 'CST IBS/CBS'),
                'cClassTrib' => $this->formato($ibscbs['cClassTrib'] ?? '', '/^\d{6}$/D', 'Classificação tributária IBS/CBS'),
            ];
            if (! str_starts_with($ibscbs['cClassTrib'], $ibscbs['CST'])) {
                throw new InvalidArgumentException('CST e classificação tributária IBS/CBS não correspondem.');
            }
        }
        if (($dados['escopo_confirmado'] ?? false) !== true || ($ibscbs === null && ($dados['ibscbs_nao_exigido'] ?? false) !== true)) {
            throw new InvalidArgumentException('Confirme expressamente o escopo fiscal limitado e informe o grupo IBS/CBS ou a sua dispensa.');
        }
        $apuracao = $dados['regApTribSN'] ?? null;
        if ($regime === '3') {
            $apuracao = $this->formato($apuracao, '/^[123]$/D', 'Regime de apuração do Simples');
        } elseif ($apuracao !== null && $apuracao !== '') {
            throw new InvalidArgumentException('Regime de apuração do Simples incompatível.');
        }

        $valor = $this->formato($dados['valor'] ?? '', '/^(?:0|[1-9]\d{0,12})\.\d{2}$/D', 'Valor do serviço');
        if ($valor === '0.00') {
            throw new InvalidArgumentException('Valor deve ser positivo.');
        }
        $tributacao = $this->formato($dados['codigo_tributacao_nacional'] ?? '', '/^\d{6}$/D', 'Código de tributação nacional');
        $nome = $this->texto($dados['nome_tomador'] ?? '', 150, 'Nome do tomador');
        $descricao = $this->texto($dados['descricao'] ?? '', 2000, 'Descrição do serviço');
        $id = self::id($municipio, $prestador, $serie, $numero);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->formatOutput = false;
        $root = $doc->createElementNS(self::NS, 'DPS');
        $producao = $ambiente === '1';
        $root->setAttribute('versao', self::VERSAO);
        $doc->appendChild($root);
        $inf = $this->no($root, 'infDPS');
        $inf->setAttribute('Id', $id);
        foreach (['tpAmb' => $ambiente, 'dhEmi' => $emissao->format('Y-m-d\TH:i:sP'), 'verAplic' => 'IntegraExpert-0.1',
            'serie' => $serie, 'nDPS' => $numero, 'dCompet' => $data, 'tpEmit' => '1', 'finNFSe' => '0', 'cLocEmi' => $municipio] as $tag => $v) {
            if ($tag !== 'finNFSe' || ! $producao) { // no leiaute de produção, finNFSe fica no grupo IBSCBS
                $this->no($inf, $tag, $v);
            }
        }
        $prest = $this->no($inf, 'prest');
        $this->no($prest, strlen($prestador) === 14 ? 'CNPJ' : 'CPF', $prestador);
        $this->opcional($prest, 'IM', $dados['im_prestador'] ?? null, '/^\d{1,15}$/D');
        $reg = $this->no($prest, 'regTrib');
        $this->no($reg, 'opSimpNac', $regime);
        if ($regime === '3') {
            $this->no($reg, 'regApTribSN', $apuracao);
        }
        $this->no($reg, 'regEspTrib', '0');

        $toma = $this->no($inf, 'toma');
        $this->no($toma, strlen($tomador) === 14 ? 'CNPJ' : 'CPF', $tomador);
        $this->opcional($toma, 'IM', $dados['im_tomador'] ?? null, '/^\d{1,15}$/D');
        $this->no($toma, 'xNome', $nome);
        $endereco = $dados['endereco_tomador'] ?? [];
        if ($endereco !== []) {
            if (! is_array($endereco)) {
                throw new InvalidArgumentException('Endereço inválido.');
            }
            $end = $this->no($toma, 'end');
            $nac = $this->no($end, 'endNac');
            $this->no($nac, 'cMun', $this->formato($endereco['municipio'] ?? '', '/^[1-9]\d{6}$/D', 'Município do tomador'));
            $this->no($nac, 'CEP', $this->formato($endereco['cep'] ?? '', '/^\d{8}$/D', 'CEP'));
            $this->no($end, 'xLgr', $this->texto($endereco['logradouro'] ?? '', 255, 'Logradouro'));
            $this->no($end, 'nro', $this->texto($endereco['numero'] ?? '', 60, 'Número'));
            if (filled($endereco['complemento'] ?? null)) {
                $this->no($end, 'xCpl', $this->texto($endereco['complemento'], 156, 'Complemento'));
            }
            $this->no($end, 'xBairro', $this->texto($endereco['bairro'] ?? '', 60, 'Bairro'));
        }
        if (! $producao) {
            $this->no($inf, 'indDest', '0');
        }
        $serv = $this->no($inf, 'serv');
        $this->no($this->no($serv, 'locPrest'), 'cLocPrestacao', $local);
        $cs = $this->no($serv, 'cServ');
        $this->no($cs, 'cTribNac', $tributacao);
        $this->opcional($cs, 'cTribMun', $dados['codigo_tributacao_municipal'] ?? null, '/^\d{3}$/D');
        // Produção: xDescServ antes de cNBS; produção restrita: cNBS antes de xDescServ.
        if ($producao) {
            $this->no($cs, 'xDescServ', $descricao);
        }
        $this->opcional($cs, 'cNBS', $dados['nbs'] ?? null, '/^\d{9}$/D');
        if (! $producao) {
            $this->no($cs, 'xDescServ', $descricao);
        }
        $val = $this->no($inf, 'valores');
        $this->no($this->no($val, 'vServPrest'), 'vServ', $valor);
        $trib = $this->no($val, 'trib');
        $mun = $this->no($trib, 'tribMun');
        $this->no($mun, 'tribISSQN', '1');
        $this->no($mun, 'tpRetISSQN', '1');
        $tot = $this->no($trib, 'totTrib');
        // Percentuais informados explicitamente, nunca presumidos zero.
        $percentuais = $dados['percentuais_tributos'] ?? [];
        $pt = $this->no($tot, 'pTotTrib');
        foreach (['pTotTribFed', 'pTotTribEst', 'pTotTribMun'] as $tag) {
            $p = $this->formato($percentuais[$tag] ?? '', '/^(?:0|[1-9]\d{0,2})\.\d{2}$/D', $tag);
            if ((float) $p > 100) {
                throw new InvalidArgumentException('Percentual de tributos acima de 100.');
            }
            $this->no($pt, $tag, $p);
        }
        if ($ibscbs !== null) {
            // Mesma estrutura declarada pelo Emissor Web em cada leiaute: nota regular, consumo pessoal não,
            // destinatário igual ao tomador, operação e classificação informadas.
            $grupo = $this->no($inf, 'IBSCBS');
            if ($producao) {
                $this->no($grupo, 'finNFSe', '0');
            }
            $this->no($grupo, 'indFinal', '0');
            $this->no($grupo, 'cIndOp', $ibscbs['cIndOp']);
            if ($producao) {
                $this->no($grupo, 'indDest', '0');
            }
            $trib = $this->no($this->no($grupo, 'valores'), 'trib');
            if ($producao) {
                $trib = $this->no($trib, 'gIBSCBS');
            }
            $this->no($trib, 'CST', $ibscbs['CST']);
            $this->no($trib, 'cClassTrib', $ibscbs['cClassTrib']);
        }
        return $doc;
    }

    public static function id(string $municipio, string $documento, string $serie, string $numero): string
    {
        if (! preg_match('/^[1-9]\d{6}$/D', $municipio) || ! preg_match('/^(?:\d{11}|\d{14})$/D', $documento)
            || ! preg_match('/^[1-9]\d{0,4}$/D', $serie) || ! preg_match('/^[1-9]\d{0,14}$/D', $numero)) {
            throw new InvalidArgumentException('Identificação da DPS inválida.');
        }
        return 'DPS'.$municipio.(strlen($documento) === 11 ? '1' : '2')
            .str_pad($documento, 14, '0', STR_PAD_LEFT).str_pad($serie, 5, '0', STR_PAD_LEFT).str_pad($numero, 15, '0', STR_PAD_LEFT);
    }

    private function documento(mixed $valor): string
    {
        return $this->formato($valor, '/^(?:\d{11}|\d{14})$/D', 'CPF/CNPJ');
    }

    private function formato(mixed $valor, string $regex, string $campo): string
    {
        if (! is_string($valor) || ! preg_match($regex, $valor)) {
            throw new InvalidArgumentException($campo.' inválido ou ausente.');
        }
        return $valor;
    }

    private function texto(mixed $valor, int $max, string $campo): string
    {
        if (! is_string($valor) || trim($valor) === '' || mb_strlen($valor) > $max || ! mb_check_encoding($valor, 'UTF-8')
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $valor)) {
            throw new InvalidArgumentException($campo.' inválido ou ausente.');
        }
        return trim($valor);
    }

    private function no(DOMElement $pai, string $tag, ?string $valor = null): DOMElement
    {
        $doc = $pai->ownerDocument;
        $no = $doc->createElementNS(self::NS, $tag);
        if ($valor !== null) {
            $no->appendChild($doc->createTextNode($valor));
        }
        $pai->appendChild($no);
        return $no;
    }

    private function opcional(DOMElement $pai, string $tag, mixed $valor, string $regex): void
    {
        if ($valor !== null && $valor !== '') {
            $this->no($pai, $tag, $this->formato($valor, $regex, $tag));
        }
    }
}
