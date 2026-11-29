<?php

namespace App\Services\Nfse;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use RuntimeException;

class CatalogoServicosNfse
{
    public const ARQUIVO = 'nfse/oficiais/anexo-b-nbs2-lista-servico-nacional-snnfse-v1.01-20260122.xlsx';
    public const GIT_BLOB = 'a2eab7f0e2fa54a7f22bce0ad29b1b7b751f64d1';
    public const FONTE = 'https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/anexo-b-nbs2-lista-servico-nacional-snnfse-v1.01-20260122.xlsx';
    public const CORRELACAO = 'nfse/oficiais/anexo_viii-tabela-correlacao-v01-02-00-20261026.xlsx';
    public const CORRELACAO_SHA256 = '12cc80bc92687856b47e961b98cdbaa3f8cae568c099b3ef71994e73482ac7d0';

    public function catalogos(): array
    {
        return Cache::remember('nfse:servicos:'.self::GIT_BLOB, now()->addDays(30), fn () => $this->ler());
    }

    public function ler(): array
    {
        $path = resource_path(self::ARQUIVO);
        $bytes = is_file($path) ? file_get_contents($path) : false;
        if (! is_string($bytes) || ! hash_equals(self::GIT_BLOB, sha1('blob '.strlen($bytes)."\0".$bytes))) {
            throw new RuntimeException('Anexo B ausente ou alterado. Atualize os arquivos do IntegraExpert.');
        }
        $reader = new Xlsx;
        $reader->setReadDataOnly(true);
        $book = $reader->load($path);
        try {
            $servicos = $book->getSheetByName('LISTA.SERV.NAC.');
            $nbs = $book->getSheetByName('LISTA.NBS_v2.0');
            if (! $servicos || ! $nbs || $servicos->getCell('A1')->getValue() !== 'CÓDIGO DE TRIBUTAÇÃO NACIONAL'
                || $nbs->getCell('A1')->getValue() !== 'CÓDIGO NBS') {
                throw new RuntimeException('Estrutura do Anexo B divergente.');
            }
            $resultado = ['nacional' => [], 'nbs' => []];
            foreach (array_slice($servicos->toArray(null, false, false, false), 1) as $row) {
                if (! filled($row[0] ?? null)) {
                    continue;
                }
                $codigo = str_pad((string) $row[0], 6, '0', STR_PAD_LEFT);
                if (! preg_match('/^\d{6}$/D', $codigo) || $codigo !== sprintf('%02d%02d%02d', $row[1], $row[2], $row[3])
                    || (int) $row[3] === 0 || ! filled($row[4] ?? null) || isset($resultado['nacional'][$codigo])) {
                    throw new RuntimeException('Código nacional inválido ou duplicado no Anexo B.');
                }
                $resultado['nacional'][$codigo] = trim((string) $row[4]);
            }
            foreach (array_slice($nbs->toArray(null, false, false, false), 1) as $row) {
                $codigo = str_replace('.', '', trim((string) ($row[0] ?? '')));
                // Não disponibilizar títulos de posição/subposição nem entradas sem descrição.
                if (! preg_match('/^\d{9}$/D', $codigo) || ! filled($row[1] ?? null)) {
                    continue;
                }
                if (isset($resultado['nbs'][$codigo])) {
                    throw new RuntimeException('NBS duplicada no Anexo B.');
                }
                $resultado['nbs'][$codigo] = trim((string) $row[1]);
            }
            if (count($resultado['nacional']) < 300 || count($resultado['nbs']) < 500) {
                throw new RuntimeException('Anexo B incompleto.');
            }
            return $resultado;
        } finally {
            $book->disconnectWorksheets();
        }
    }

    public function descricao(string $tipo, string $codigo): ?string
    {
        return $this->catalogos()[$tipo][$codigo] ?? null;
    }

    public function buscar(string $tipo, string $busca): array
    {
        return $this->filtrar($this->catalogos()[$tipo] ?? [], $busca);
    }

    /** NBS do Anexo VIII ligadas ao item do código nacional (17.19.01 → item 17.19). */
    public function nbsDoNacional(string $nacional): array
    {
        if (! preg_match('/^\d{6}$/D', $nacional)) {
            return [];
        }
        $mapa = $this->correlacao();
        $codigos = $mapa[$nacional] ?? $mapa[substr($nacional, 0, 4)] ?? [];
        $catalogo = $this->catalogos()['nbs'] ?? [];

        return array_values(array_filter($codigos, fn ($codigo) => isset($catalogo[$codigo])));
    }

    public function nbsCorresponde(string $nacional, string $nbs): bool
    {
        return in_array($nbs, $this->nbsDoNacional($nacional), true);
    }

    public function buscarNbsDoNacional(string $nacional, string $busca): array
    {
        $lista = [];
        $catalogo = $this->catalogos()['nbs'] ?? [];
        foreach ($this->nbsDoNacional($nacional) as $codigo) {
            $lista[$codigo] = $catalogo[$codigo];
        }

        return $this->filtrar($lista, $busca);
    }

    public static function pontuarNacional(string $codigo): string
    {
        return preg_match('/^\d{6}$/D', $codigo)
            ? substr($codigo, 0, 2).'.'.substr($codigo, 2, 2).'.'.substr($codigo, 4, 2)
            : $codigo;
    }

    public static function pontuarMunicipal(string $nacional, string $municipal): string
    {
        return preg_match('/^\d{6}$/D', $nacional) && preg_match('/^\d{3}$/D', $municipal)
            ? self::pontuarNacional($nacional).'.'.$municipal
            : $municipal;
    }

    /** @param  array<string, string>  $lista */
    private function filtrar(array $lista, string $busca): array
    {
        $busca = trim(mb_substr($busca, 0, 100));
        $numero = preg_match('/^[\d.\s]+$/D', $busca) ? preg_replace('/\D/', '', $busca) : null;
        $termos = preg_split('/\s+/', Str::lower(Str::ascii($busca)), -1, PREG_SPLIT_NO_EMPTY);
        $resultado = [];
        foreach ($lista as $codigo => $descricao) {
            $codigo = (string) $codigo;
            $texto = Str::lower(Str::ascii($descricao));
            if ($numero !== null ? ! str_starts_with($codigo, $numero) : array_filter($termos, fn ($t) => ! str_contains($texto, $t))) {
                continue;
            }
            $resultado[] = ['codigo' => $codigo, 'descricao' => $descricao];
            if (count($resultado) >= 30) {
                break;
            }
        }

        return $resultado;
    }

    /** @return array<string, list<string>> */
    private function correlacao(): array
    {
        return Cache::remember('nfse:correlacao-nbs:'.self::CORRELACAO_SHA256, now()->addDays(30), function () {
            $path = resource_path(self::CORRELACAO);
            $bytes = is_file($path) ? file_get_contents($path) : false;
            if (! is_string($bytes) || ! hash_equals(self::CORRELACAO_SHA256, hash('sha256', $bytes))) {
                throw new RuntimeException('Tabela de correlação ausente ou alterada. Atualize os arquivos do IntegraExpert.');
            }
            $reader = new Xlsx;
            $reader->setReadDataOnly(true);
            $book = $reader->load($path);
            try {
                $sheet = $book->getSheetByName('tabela geral');
                if (! $sheet || $sheet->getCell('A1')->getValue() !== 'Item LC 116' || $sheet->getCell('C1')->getValue() !== 'NBS') {
                    throw new RuntimeException('Estrutura da correlação item/NBS divergente.');
                }
                $mapa = [];
                $item = '';
                foreach (array_slice($sheet->toArray(null, false, false, false), 1) as $row) {
                    if (filled($row[0] ?? null)) {
                        $item = preg_replace('/\D/', '', (string) $row[0]) ?? '';
                    }
                    $nbs = preg_replace('/\D/', '', (string) ($row[2] ?? '')) ?? '';
                    if (! preg_match('/^(?:\d{4}|\d{6})$/D', $item) || ! preg_match('/^\d{9}$/D', $nbs)) {
                        continue;
                    }
                    $mapa[$item][$nbs] = $nbs;
                }
                if (count($mapa) < 100) {
                    throw new RuntimeException('Correlação item/NBS incompleta.');
                }

                return array_map(fn (array $codigos) => array_values($codigos), $mapa);
            } finally {
                $book->disconnectWorksheets();
            }
        });
    }
}
