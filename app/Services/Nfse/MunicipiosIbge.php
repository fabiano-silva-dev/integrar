<?php

namespace App\Services\Nfse;

use Illuminate\Support\Str;

class MunicipiosIbge
{
    /** @var array<string, array{nome: string, uf: string}>|null */
    private static ?array $indice = null;

    public function rotulo(string $codigo): ?string
    {
        $item = $this->indice()[$codigo] ?? null;

        return $item ? $item['nome'].'/'.$item['uf'] : null;
    }

    public function buscar(string $termo, int $limite = 15): array
    {
        $termo = $this->normalizar($termo);
        if (mb_strlen($termo) < 2) {
            return [];
        }
        $saida = [];
        foreach ($this->indice() as $codigo => $item) {
            $alvo = $this->normalizar($item['nome'].' '.$item['uf']);
            if (! str_contains($alvo, $termo) && $codigo !== preg_replace('/\D/', '', $termo)) {
                continue;
            }
            $saida[] = ['codigo' => (string) $codigo, 'nome' => $item['nome'], 'uf' => $item['uf']];
            if (count($saida) >= $limite) {
                break;
            }
        }

        return $saida;
    }

    /** @return array<string, array{nome: string, uf: string}> */
    private function indice(): array
    {
        if (self::$indice !== null) {
            return self::$indice;
        }
        $lista = json_decode((string) file_get_contents(resource_path('nfse/municipios-ibge.json')), true);
        $indice = [];
        foreach (is_array($lista) ? $lista : [] as $item) {
            if (! is_array($item) || count($item) !== 3 || ! preg_match('/^[1-9]\d{6}$/D', (string) $item[0])) {
                continue;
            }
            $indice[(string) $item[0]] = ['nome' => (string) $item[1], 'uf' => (string) $item[2]];
        }

        return self::$indice = $indice;
    }

    private function normalizar(string $texto): string
    {
        return trim(preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii($texto))) ?? '');
    }
}
