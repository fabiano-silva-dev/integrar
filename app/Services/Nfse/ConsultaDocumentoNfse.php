<?php

namespace App\Services\Nfse;

use App\Models\CertificadoDigital;
use App\Rules\CnpjValido;
use App\Rules\CpfValido;
use App\Services\AutomacaoFiscal\CertificadoDigitalService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class ConsultaDocumentoNfse
{
    public function consultar(string $documento, ?int $empresaId = null): ?array
    {
        $documento = preg_replace('/\D/', '', $documento) ?? '';
        if (! $this->valido($documento)) {
            return null;
        }
        $chave = 'nfse:doc:v1:'.$documento;
        $cache = Cache::get($chave);
        if (is_array($cache)) {
            return $cache;
        }
        $cadastro = strlen($documento) === 14
            ? ($this->brasilApi($documento) ?? $this->minhaReceita($documento) ?? $this->openCnpj($documento) ?? $this->cnpjWs($documento))
            : null;
        $cadastro ??= $this->cnc($documento, $empresaId);
        if ($cadastro) {
            Cache::put($chave, $cadastro, now()->addDays(7));
        }

        return $cadastro;
    }

    private function valido(string $documento): bool
    {
        return match (strlen($documento)) {
            11 => CpfValido::isValid($documento),
            14 => CnpjValido::isValid($documento),
            default => false,
        };
    }

    private function brasilApi(string $cnpj): ?array
    {
        $dados = $this->json('https://brasilapi.com.br/api/cnpj/v1/'.$cnpj);
        if (! is_array($dados)) {
            return null;
        }

        return $this->montar(
            (string) ($dados['razao_social'] ?? ''),
            (string) ($dados['email'] ?? ''),
            $dados['ddd_telefone_1'] ?? '',
            (string) ($dados['cep'] ?? ''),
            (string) ($dados['logradouro'] ?? ''),
            (string) ($dados['numero'] ?? ''),
            (string) ($dados['complemento'] ?? ''),
            (string) ($dados['bairro'] ?? ''),
            (string) ($dados['municipio'] ?? ''),
            (string) ($dados['uf'] ?? ''),
            (string) ($dados['codigo_municipio_ibge'] ?? ''),
            '',
        );
    }

    private function minhaReceita(string $cnpj): ?array
    {
        $dados = $this->json('https://minhareceita.org/'.$cnpj);
        if (! is_array($dados)) {
            return null;
        }
        $tipo = trim((string) ($dados['descricao_tipo_de_logradouro'] ?? ''));
        $logradouro = trim((string) ($dados['logradouro'] ?? ''));
        if ($tipo !== '' && $logradouro !== '' && ! str_starts_with(mb_strtolower($logradouro), mb_strtolower($tipo))) {
            $logradouro = $tipo.' '.$logradouro;
        }

        return $this->montar(
            (string) ($dados['razao_social'] ?? ''),
            (string) ($dados['email'] ?? ''),
            $dados['ddd_telefone_1'] ?? '',
            (string) ($dados['cep'] ?? ''),
            $logradouro,
            (string) ($dados['numero'] ?? ''),
            (string) ($dados['complemento'] ?? ''),
            (string) ($dados['bairro'] ?? ''),
            (string) ($dados['municipio'] ?? ''),
            (string) ($dados['uf'] ?? ''),
            (string) ($dados['codigo_municipio_ibge'] ?? $dados['codigo_municipio'] ?? ''),
            '',
        );
    }

    private function openCnpj(string $cnpj): ?array
    {
        $dados = $this->json('https://api.opencnpj.org/'.$cnpj);
        if (! is_array($dados)) {
            return null;
        }

        return $this->montar(
            (string) ($dados['razao_social'] ?? ''),
            (string) ($dados['email'] ?? ''),
            $dados['telefones'] ?? '',
            (string) ($dados['cep'] ?? ''),
            (string) ($dados['logradouro'] ?? ''),
            (string) ($dados['numero'] ?? ''),
            (string) ($dados['complemento'] ?? ''),
            (string) ($dados['bairro'] ?? ''),
            (string) ($dados['municipio'] ?? ''),
            (string) ($dados['uf'] ?? ''),
            (string) ($dados['codigo_municipio_ibge'] ?? ''),
            '',
        );
    }

    private function cnpjWs(string $cnpj): ?array
    {
        $dados = $this->json('https://publica.cnpj.ws/cnpj/'.$cnpj);
        if (! is_array($dados)) {
            return null;
        }
        $estabelecimento = is_array($dados['estabelecimento'] ?? null) ? $dados['estabelecimento'] : [];
        $tipo = trim((string) ($estabelecimento['tipo_logradouro'] ?? ''));
        $logradouro = trim((string) ($estabelecimento['logradouro'] ?? ''));
        if ($tipo !== '' && $logradouro !== '' && ! str_starts_with(mb_strtolower($logradouro), mb_strtolower($tipo))) {
            $logradouro = $tipo.' '.$logradouro;
        }
        $cidade = is_array($estabelecimento['cidade'] ?? null) ? $estabelecimento['cidade'] : [];
        $estado = is_array($estabelecimento['estado'] ?? null) ? $estabelecimento['estado'] : [];
        $telefone = trim((string) ($estabelecimento['ddd1'] ?? '').(string) ($estabelecimento['telefone1'] ?? ''));

        return $this->montar(
            (string) ($dados['razao_social'] ?? ''),
            (string) ($estabelecimento['email'] ?? ''),
            $telefone,
            (string) ($estabelecimento['cep'] ?? ''),
            $logradouro,
            (string) ($estabelecimento['numero'] ?? ''),
            (string) ($estabelecimento['complemento'] ?? ''),
            (string) ($estabelecimento['bairro'] ?? ''),
            (string) ($cidade['nome'] ?? ''),
            (string) ($estado['sigla'] ?? ''),
            (string) ($cidade['ibge_id'] ?? ''),
            '',
        );
    }

    private function cnc(string $documento, ?int $empresaId): ?array
    {
        foreach ($this->certificados($empresaId) as $certificado) {
            $cadastro = $this->consultarCnc($documento, $certificado);
            if ($cadastro) {
                return $cadastro;
            }
        }

        return null;
    }

    private function consultarCnc(string $documento, CertificadoDigital $certificado): ?array
    {
        try {
            $mtls = app(CertificadoDigitalService::class)->materializarCredenciaisMtls($certificado);
        } catch (Throwable) {
            return null;
        }
        try {
            $resposta = Http::withOptions([
                'cert' => $mtls['cert'],
                'ssl_key' => $mtls['key'],
                'connect_timeout' => 3,
                'timeout' => 6,
            ])->acceptJson()->get('https://adn.nfse.gov.br/cnc/consulta/cad', [
                'inscricaoFederal' => $documento,
            ]);
        } catch (Throwable) {
            return null;
        } finally {
            ($mtls['cleanup'])();
        }
        if (! $resposta->successful()) {
            return null;
        }
        $dados = $resposta->json();

        return is_array($dados) ? $this->interpretarCnc($dados) : null;
    }

    private function interpretarCnc(array $dados): ?array
    {
        $status = (string) ($dados['StatusProcessamento'] ?? $dados['statusProcessamento'] ?? '');
        if ($status !== '' && $status !== 'DOCUMENTOS_LOCALIZADOS') {
            return null;
        }
        $lista = $dados['ListaCadastroMunicipal'] ?? $dados['listaCadastroMunicipal'] ?? [];
        $item = is_array($lista) ? ($lista[0] ?? null) : null;
        if (! is_array($item)) {
            return null;
        }
        $info = $item['InfCad'] ?? $item['infCad'] ?? $item;
        if (! is_array($info)) {
            return null;
        }
        $endereco = $info['Endereco'] ?? $info['endereco'] ?? [];
        if (! is_array($endereco)) {
            $endereco = [];
        }

        return $this->montar(
            (string) ($info['Nome'] ?? $info['nome'] ?? ''),
            (string) ($info['Email'] ?? $info['email'] ?? ''),
            (string) ($info['Telefone'] ?? $info['telefone'] ?? ''),
            (string) ($endereco['CEP'] ?? $endereco['cep'] ?? ''),
            (string) ($endereco['Logradouro'] ?? $endereco['logradouro'] ?? ''),
            (string) ($endereco['Numero'] ?? $endereco['numero'] ?? ''),
            (string) ($endereco['Complemento'] ?? $endereco['complemento'] ?? ''),
            (string) ($endereco['Bairro'] ?? $endereco['bairro'] ?? ''),
            (string) ($endereco['NomeMunicipio'] ?? $endereco['nomeMunicipio'] ?? ''),
            (string) ($endereco['UF'] ?? $endereco['uf'] ?? ''),
            (string) ($endereco['CodigoMunicipio'] ?? $endereco['codigoMunicipio'] ?? ''),
            (string) ($info['InscricaoMunicipal'] ?? $info['inscricaoMunicipal'] ?? ''),
        );
    }

    /** @return list<CertificadoDigital> */
    private function certificados(?int $empresaId): array
    {
        try {
            $empresa = $empresaId
                ? CertificadoDigital::query()->where('empresa_id', $empresaId)->where('ativo', true)->where('tipo', 'A1')
                    ->where(function ($q) {
                        $q->whereNull('valido_de')->orWhere('valido_de', '<=', now());
                    })
                    ->where(function ($q) {
                        $q->whereNull('valido_ate')->orWhere('valido_ate', '>=', now());
                    })
                    ->orderByDesc('valido_ate')->first()
                : null;
            $escritorio = app(CertificadoDigitalService::class)->resolverCertificadoEscritorio();
        } catch (Throwable) {
            return [];
        }
        $lista = [];
        if ($empresa) {
            $lista[] = $empresa;
        }
        if ($escritorio && $escritorio->id !== $empresa?->id) {
            $lista[] = $escritorio;
        }

        return $lista;
    }

    private function json(string $url): ?array
    {
        try {
            $resposta = Http::acceptJson()->withHeaders(['User-Agent' => 'IntegraExpert'])->connectTimeout(2)->timeout(4)->get($url);
        } catch (Throwable) {
            return null;
        }
        if (! $resposta->successful()) {
            return null;
        }
        $dados = $resposta->json();

        return is_array($dados) ? $dados : null;
    }

    private function montar(
        string $nome,
        string $email,
        mixed $telefone,
        string $cep,
        string $logradouro,
        string $numero,
        string $complemento,
        string $bairro,
        string $cidade,
        string $uf,
        string $ibge,
        string $inscricaoMunicipal,
    ): ?array {
        $nome = $this->texto($nome);
        if ($nome === '') {
            return null;
        }
        $uf = strtoupper(trim($uf));
        if (! preg_match('/^[A-Z]{2}$/D', $uf)) {
            $uf = '';
        }
        $municipios = app(MunicipiosIbge::class);
        $ibge = preg_replace('/\D/', '', $ibge) ?? '';
        if (! preg_match('/^[1-9]\d{6}$/D', $ibge) || $municipios->rotulo($ibge) === null) {
            $ibge = $uf !== '' ? ($municipios->porNome($cidade, $uf) ?? '') : '';
        }
        if ($ibge !== '') {
            $uf = $municipios->uf($ibge) ?? $uf;
        }
        $email = trim($email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $email = '';
        }

        return [
            'nome' => $nome,
            'email' => $email,
            'telefone' => $this->telefone($telefone),
            'cep' => preg_replace('/\D/', '', $cep) ?? '',
            'logradouro' => $this->texto($logradouro),
            'numero' => $this->texto($numero, 30),
            'complemento' => $this->texto($complemento),
            'bairro' => $this->texto($bairro),
            'ibge' => $ibge,
            'uf' => $uf,
            'inscricao_municipal' => $this->texto($inscricaoMunicipal, 50),
        ];
    }

    private function telefone(mixed $valor): string
    {
        if (is_array($valor)) {
            $primeiro = $valor[0] ?? [];
            $valor = is_array($primeiro) ? (($primeiro['ddd'] ?? '').($primeiro['numero'] ?? '')) : '';
        }
        $digitos = preg_replace('/\D/', '', (string) $valor) ?? '';
        if (strlen($digitos) > 11) {
            $digitos = substr($digitos, -11);
        }

        return strlen($digitos) >= 10 ? $digitos : '';
    }

    private function texto(string $valor, int $limite = 255): string
    {
        $valor = trim($valor);

        return mb_strlen($valor) <= $limite ? $valor : mb_substr($valor, 0, $limite);
    }
}
