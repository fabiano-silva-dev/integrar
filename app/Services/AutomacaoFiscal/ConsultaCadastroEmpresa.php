<?php

namespace App\Services\AutomacaoFiscal;

use App\Models\CertificadoDigital;
use App\Rules\CnpjValido;
use App\Services\Nfse\MunicipiosIbge;
use App\Services\OperadoraContext;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class ConsultaCadastroEmpresa
{
    public function __construct(private MunicipiosIbge $municipios, private CertificadoDigitalService $certificados) {}

    public function consultarPublico(string $cnpj): array
    {
        $cnpj = CnpjValido::digits($cnpj);
        if (! CnpjValido::isValid($cnpj)) {
            throw new RuntimeException('CNPJ inválido.');
        }
        $resposta = Http::acceptJson()->connectTimeout(3)->timeout(6)
            ->get('https://brasilapi.com.br/api/cnpj/v1/'.$cnpj);
        if (! $resposta->successful()) {
            throw new RuntimeException('Consulta cadastral indisponível ou CNPJ não localizado.');
        }
        $dados = $resposta->json();
        if (! is_array($dados) || CnpjValido::digits((string) ($dados['cnpj'] ?? '')) !== $cnpj) {
            throw new RuntimeException('A consulta retornou um CNPJ divergente.');
        }
        $mapa = [
            'razao_social' => 'razao_social', 'nome_fantasia' => 'nome_fantasia',
            'uf' => 'uf', 'municipio' => 'municipio', 'cep' => 'cep',
            'logradouro' => 'logradouro', 'numero' => 'numero', 'complemento' => 'complemento',
            'bairro' => 'bairro', 'email' => 'email', 'telefone' => 'ddd_telefone_1',
            'situacao_cadastral' => 'descricao_situacao_cadastral',
            'cnae_principal' => 'cnae_fiscal', 'descricao_cnae' => 'cnae_fiscal_descricao',
        ];
        $saida = [];
        foreach ($mapa as $campo => $origem) {
            if (is_scalar($dados[$origem] ?? null) && trim((string) $dados[$origem]) !== '') {
                $saida[$campo] = trim((string) $dados[$origem]);
            }
        }
        if (! empty($dados['descricao_tipo_de_logradouro']) && ! empty($saida['logradouro'])) {
            $tipo = trim((string) $dados['descricao_tipo_de_logradouro']);
            if (! str_starts_with(mb_strtolower($saida['logradouro']), mb_strtolower($tipo).' ')) {
                $saida['logradouro'] = $tipo.' '.$saida['logradouro'];
            }
        }
        $codigo = (string) ($dados['codigo_municipio_ibge'] ?? '');
        $municipio = ($saida['municipio'] ?? '').' '.($saida['uf'] ?? '');
        if (preg_match('/^[1-9]\d{6}$/D', $codigo) && $this->municipios->rotulo($codigo)) {
            $saida['codigo_municipio_ibge'] = $codigo;
        } elseif (trim($municipio) !== '') {
            foreach ($this->municipios->buscar($municipio, 20) as $item) {
                if (Str::lower(Str::ascii($item['nome'].' '.$item['uf'])) === Str::lower(Str::ascii($municipio))) {
                    $saida['codigo_municipio_ibge'] = $item['codigo'];
                    break;
                }
            }
        }
        if (($dados['opcao_pelo_mei'] ?? null) === true) {
            $saida['enquadramento_cadastral'] = 'MEI';
        } elseif (($dados['opcao_pelo_simples'] ?? null) === true) {
            $saida['enquadramento_cadastral'] = 'Simples Nacional';
        } elseif (($dados['opcao_pelo_simples'] ?? null) === false) {
            $saida['enquadramento_cadastral'] = 'Não optante pelo Simples';
        }
        return $saida;
    }

    /** Consulta somente leitura. UF inicial homologável: RS. */
    public function consultarEstadual(string $cnpj, string $uf, ?CertificadoDigital $proprio = null): array
    {
        $cnpj = CnpjValido::digits($cnpj);
        if (! CnpjValido::isValid($cnpj) || $uf !== 'RS') {
            throw new RuntimeException('Consulta estadual disponível inicialmente para o RS.');
        }
        $operadora = OperadoraContext::requireId();
        $certificado = $proprio ?? $this->certificados->resolverCertificadoEscritorio();
        if (! $certificado || (int) $certificado->empresa_operadora_id !== $operadora ||
            ! $this->certificados->utilizavel($certificado) ||
            (! $certificado->ehDoEscritorio() && CnpjValido::digits($certificado->documento_titular) !== $cnpj)) {
            throw new RuntimeException('Certificado A1 autorizado não disponível.');
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'
            .'<soap12:Envelope xmlns:soap12="http://www.w3.org/2003/05/soap-envelope"><soap12:Body>'
            .'<consultaCadastro xmlns="http://www.portalfiscal.inf.br/nfe/wsdl/CadConsultaCadastro4"><nfeDadosMsg>'
            .'<ConsCad xmlns="http://www.portalfiscal.inf.br/nfe" versao="2.00"><infCons><xServ>CONS-CAD</xServ>'
            .'<UF>RS</UF><CNPJ>'.$cnpj.'</CNPJ></infCons></ConsCad>'
            .'</nfeDadosMsg></consultaCadastro></soap12:Body></soap12:Envelope>';
        $mtls = $this->certificados->materializarCredenciaisMtls($certificado);
        try {
            $resposta = Http::connectTimeout(4)->timeout(8)
                ->withOptions(['cert' => $mtls['cert'], 'ssl_key' => $mtls['key'], 'verify' => true, 'allow_redirects' => false])
                ->withBody($xml, 'application/soap+xml; charset=utf-8; action="http://www.portalfiscal.inf.br/nfe/wsdl/CadConsultaCadastro4/consultaCadastro"')
                ->post('https://cad.svrs.rs.gov.br/ws/cadconsultacadastro/cadconsultacadastro4.asmx');
            if (! $resposta->successful()) {
                throw new RuntimeException('Consulta SEFAZ indisponível.');
            }
            return $this->interpretarEstadual($resposta->body(), $cnpj);
        } finally {
            ($mtls['cleanup'])();
        }
    }

    public function interpretarEstadual(string $xml, string $cnpj): array
    {
        if (stripos($xml, '<!DOCTYPE') !== false) {
            throw new RuntimeException('Resposta SEFAZ inválida.');
        }
        $doc = @simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
        if ($doc === false) {
            throw new RuntimeException('Resposta SEFAZ inválida.');
        }
        $status = (string) ($doc->xpath('//*[local-name()="infCons"]/*[local-name()="cStat"]')[0] ?? '');
        if (! in_array($status, ['111', '112'], true)) {
            throw new RuntimeException('SEFAZ não confirmou o cadastro ('.$status.').');
        }
        $inscricoes = [];
        foreach ($doc->xpath('//*[local-name()="infCad"]') ?: [] as $item) {
            $get = static fn ($tag) => (string) ($item->xpath('./*[local-name()="'.$tag.'"]')[0] ?? '');
            if (CnpjValido::digits($get('CNPJ')) === $cnpj && $get('UF') === 'RS' && $get('IE') !== '' && $get('cSit') === '1') {
                $inscricoes[$get('IE')] = true;
            }
        }
        if (count($inscricoes) !== 1) {
            throw new RuntimeException('Nenhuma inscrição estadual ativa única; confira manualmente.');
        }
        return ['inscricao_estadual' => (string) array_key_first($inscricoes)];
    }
}
