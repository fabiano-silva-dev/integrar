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

    /** Rótulo Cidade/UF a partir do cadastro do emitente (código IBGE ou nome e UF). */
    public function rotuloCadastro(?string $codigo, ?string $nome, ?string $uf): string
    {
        $codigo = preg_replace('/\D/', '', (string) $codigo) ?? '';
        $rotulo = $this->rotulo($codigo);
        if ($rotulo !== null) {
            return $rotulo;
        }
        $resolvido = $this->porNome((string) $nome, (string) $uf);

        return $resolvido !== null
            ? (string) $this->rotulo($resolvido)
            : $this->rotuloLivre((string) $nome, (string) $uf);
    }

    public function uf(string $codigo): ?string
    {
        return $this->indice()[$codigo]['uf'] ?? null;
    }

    public function porNome(string $nome, string $uf): ?string
    {
        $nome = $this->normalizar($nome);
        $uf = strtoupper(trim($uf));
        if ($nome === '' || ! preg_match('/^[A-Z]{2}$/D', $uf)) {
            return null;
        }
        foreach ($this->indice() as $codigo => $item) {
            if ($item['uf'] === $uf && $this->normalizar($item['nome']) === $nome) {
                return (string) $codigo;
            }
        }

        return null;
    }

    /** Candidato único de grafia próxima, somente na UF já informada. */
    public function candidatoGrafia(string $nome, string $uf): ?string
    {
        $nome = $this->normalizar($nome);
        $uf = strtoupper(trim($uf));
        if (strlen($nome) < 5 || ! preg_match('/^[A-Z]{2}$/D', $uf) || $this->porNome($nome, $uf) !== null) {
            return null;
        }
        $melhor = strlen($nome) >= 10 ? 2 : 1;
        $codigos = [];
        foreach ($this->indice() as $codigo => $item) {
            if ($item['uf'] !== $uf) continue;
            $distancia = levenshtein($nome, $this->normalizar($item['nome']));
            if ($distancia > $melhor) continue;
            if ($distancia < $melhor) {
                $melhor = $distancia;
                $codigos = [];
            }
            $codigos[] = (string) $codigo;
        }
        return count($codigos) === 1 ? $codigos[0] : null;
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
            if (! str_contains($alvo, $termo) && (string) $codigo !== preg_replace('/\D/', '', $termo)) {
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

    private function rotuloLivre(string $nome, string $uf): string
    {
        $nome = trim($nome);
        $uf = strtoupper(trim($uf));
        if ($nome === '') {
            return '';
        }

        return preg_match('/^[A-Z]{2}$/D', $uf) ? $nome.'/'.$uf : $nome;
    }

    private function normalizar(string $texto): string
    {
        return trim(preg_replace('/\s+/', ' ', mb_strtolower(Str::ascii($texto))) ?? '');
    }
}
