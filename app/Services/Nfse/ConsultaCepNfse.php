<?php

namespace App\Services\Nfse;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

class ConsultaCepNfse
{
    public function consultar(string $cep): ?array
    {
        $cep = preg_replace('/\D/', '', $cep) ?? '';
        if (! preg_match('/^\d{8}$/D', $cep)) {
            return null;
        }
        $chave = 'nfse:cep:form:v1:'.$cep;
        $cache = Cache::get($chave);
        if (is_array($cache)) {
            return $cache;
        }
        $endereco = $this->viacep($cep) ?? $this->brasilApi($cep) ?? $this->openCep($cep);
        if ($endereco) {
            Cache::put($chave, $endereco, now()->addDays(30));
        }

        return $endereco;
    }

    private function viacep(string $cep): ?array
    {
        $dados = $this->json('https://viacep.com.br/ws/'.$cep.'/json/');
        if (! is_array($dados) || ! empty($dados['erro'])) {
            return null;
        }

        return $this->montar(
            (string) ($dados['logradouro'] ?? ''),
            (string) ($dados['bairro'] ?? ''),
            (string) ($dados['localidade'] ?? ''),
            (string) ($dados['uf'] ?? ''),
            (string) ($dados['ibge'] ?? ''),
        );
    }

    private function brasilApi(string $cep): ?array
    {
        $dados = $this->json('https://brasilapi.com.br/api/cep/v2/'.$cep);
        if (! is_array($dados)) {
            return null;
        }

        return $this->montar(
            (string) ($dados['street'] ?? ''),
            (string) ($dados['neighborhood'] ?? ''),
            (string) ($dados['city'] ?? ''),
            (string) ($dados['state'] ?? ''),
            (string) ($dados['ibge'] ?? ''),
        );
    }

    private function openCep(string $cep): ?array
    {
        $dados = $this->json('https://opencep.com/v1/'.$cep);
        if (! is_array($dados)) {
            return null;
        }

        return $this->montar(
            (string) ($dados['logradouro'] ?? ''),
            (string) ($dados['bairro'] ?? ''),
            (string) ($dados['localidade'] ?? ''),
            (string) ($dados['uf'] ?? ''),
            (string) ($dados['ibge'] ?? ''),
        );
    }

    private function json(string $url): ?array
    {
        try {
            $resposta = Http::acceptJson()->connectTimeout(2)->timeout(4)->get($url);
        } catch (Throwable) {
            return null;
        }
        if (! $resposta->successful()) {
            return null;
        }
        $dados = $resposta->json();

        return is_array($dados) ? $dados : null;
    }

    private function montar(string $logradouro, string $bairro, string $cidade, string $uf, string $ibge): ?array
    {
        $uf = strtoupper(trim($uf));
        if (! preg_match('/^[A-Z]{2}$/D', $uf)) {
            return null;
        }
        $municipios = app(MunicipiosIbge::class);
        $ibge = preg_replace('/\D/', '', $ibge) ?? '';
        if (! preg_match('/^[1-9]\d{6}$/D', $ibge) || $municipios->rotulo($ibge) === null) {
            $ibge = $municipios->porNome($cidade, $uf) ?? '';
        }
        if ($ibge !== '') {
            $uf = $municipios->uf($ibge) ?? $uf;
        }

        return [
            'logradouro' => $this->texto($logradouro),
            'bairro' => $this->texto($bairro),
            'ibge' => $ibge,
            'uf' => $uf,
        ];
    }

    private function texto(string $valor): string
    {
        $valor = trim($valor);

        return mb_strlen($valor) <= 255 ? $valor : mb_substr($valor, 0, 255);
    }
}
