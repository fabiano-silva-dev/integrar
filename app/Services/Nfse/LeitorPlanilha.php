<?php

namespace App\Services\Nfse;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use SimpleXMLElement;
use ZipArchive;

class LeitorPlanilha
{
    public const MAX_LINHAS = 200;
    public const MAX_COLUNAS = 40;
    public const MAX_BYTES = 2097152;

    private const TITULOS_NOME = [
        'nome completo', 'nome', 'cliente', 'tomador', 'nome cliente', 'nome do cliente', 'nome tomador',
        'nome do tomador', 'razao social', 'nome razao social', 'cliente contratante', 'contratante', 'nome do contratante',
    ];

    public function ler(string $path, string $tipo, int $cabecalho, string $delimitador = ';', int $aba = 0): array
    {
        if (! is_file($path) || filesize($path) > self::MAX_BYTES || $cabecalho < 1 || $cabecalho > 20 || $aba < 0 || $aba > 19 || ! in_array($delimitador, [';', ',', "\t"], true)) {
            $this->falhar('Arquivo ou configuração fora dos limites de importação.');
        }
        $bruto = $this->lerBruto($path, $tipo, $delimitador, $aba);
        return $this->tabela($bruto, $cabecalho);
    }

    public function detectar(string $path, string $tipo, ?int $abaSelecionada = null): array
    {
        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            $this->falhar('Arquivo fora dos limites de importação.');
        }
        $melhor = null;
        $alternativa = null;
        $abas = $this->abas($path, $tipo);
        if ($tipo !== 'csv' && $abaSelecionada !== null && ! array_key_exists($abaSelecionada, $abas)) {
            $this->falhar('Aba não encontrada.');
        }
        // Sem aba escolhida, a leitura começa sempre na primeira. Outra aba só entra se o usuário selecionar.
        $opcoes = $tipo === 'csv' ? array_map(fn ($d) => [0, $d], [';', ',', "\t"]) : [[$abaSelecionada ?? 0, ';']];
        foreach ($opcoes as [$aba, $delimitador]) {
            try {
                $bruto = $this->lerBruto($path, $tipo, $delimitador, $aba);
            } catch (ValidationException $e) {
                continue;
            }
            for ($r = 1; $r <= 20; $r++) {
                try {
                    $tabela = $this->tabela($bruto, $r);
                } catch (ValidationException $e) {
                    continue;
                }
                if (count($tabela['colunas']) < 2 || isset($bruto['formulas'][$r])) {
                    continue;
                }
                $sugestoes = $this->sugerir($tabela['colunas']);
                $pontos = count($sugestoes) * 100 + count($tabela['colunas']);
                if (! isset($sugestoes['coluna_tomador'], $sugestoes['coluna_valor'])) {
                    // Cabeçalhos desconhecidos: somente sugerir linhas de títulos textuais,
                    // sem interpretar a primeira linha de dados como um cabeçalho numérico.
                    $rotulos = array_filter($tabela['colunas'], fn ($v) => preg_match('/\pL/u', $v) && mb_strlen($v) <= 100);
                    if (count($rotulos) === count($tabela['colunas']) && ! isset($bruto['numericas'][$r])
                        && ($alternativa === null || $pontos > $alternativa['pontos'])) {
                        $alternativa = $tabela + ['cabecalho' => $r, 'aba' => $aba, 'delimitador' => $delimitador, 'sugestoes' => $sugestoes, 'pontos' => $pontos];
                    }
                    continue;
                }
                if ($melhor === null || $pontos > $melhor['pontos']) {
                    $melhor = $tabela + ['cabecalho' => $r, 'aba' => $aba, 'delimitador' => $delimitador, 'sugestoes' => $sugestoes, 'pontos' => $pontos];
                }
            }
            if ($melhor !== null && $tipo !== 'csv') {
                break;
            }
        }
        $melhor ??= $alternativa;
        if ($melhor === null) {
            // Não impedir o mapeamento manual de uma planilha com títulos desconhecidos.
            $this->falhar('Não foi possível sugerir o cabeçalho automaticamente. Selecione a aba, linha do cabeçalho e separador e clique em Ler colunas.');
        }
        return $melhor + ['abas' => $abas];
    }

    public function sugerir(array $colunas): array
    {
        $aliases = [
            'coluna_tomador' => ['cpf', 'cnpj', 'cpf cnpj', 'cnpj cpf', 'documento', 'documento tomador', 'cpf do cliente', 'cpf do tomador', 'cnpj do cliente', 'cnpj do tomador', 'cpf cliente', 'cnpj cliente'],
            'coluna_nome' => self::TITULOS_NOME,
            'coluna_valor' => ['valor pago', 'valor', 'valor do servico', 'valor servico', 'valor total', 'valor recebido', 'valor da nota', 'mensalidade', 'total pago'],
            'coluna_endereco' => ['endereco completo', 'endereco', 'endereco do cliente', 'endereco tomador', 'endereco completo com cep', 'endereco completo com cep situacao', 'endereco com cep situacao', 'endereco situacao'],
            'coluna_servico' => ['codigo servico', 'codigo do servico', 'codigo interno do servico'],
            'coluna_descricao' => ['descricao', 'descricao do servico', 'discriminacao', 'discriminacao dos servicos'],
            'coluna_cep' => ['cep'], 'coluna_logradouro' => ['logradouro', 'rua'], 'coluna_numero' => ['numero', 'numero endereco'],
            'coluna_bairro' => ['bairro'], 'coluna_complemento' => ['complemento'], 'coluna_municipio' => ['codigo municipio ibge', 'codigo ibge', 'ibge'],
            'coluna_cidade' => ['cidade', 'municipio', 'nome municipio', 'nome do municipio', 'cidade do tomador', 'municipio do tomador'],
            'coluna_uf' => ['uf', 'estado'], 'coluna_email' => ['email', 'e mail'], 'coluna_telefone' => ['telefone', 'celular'],
        ];
        $normalizadas = array_map($this->normalizarTitulo(...), $colunas);
        $sugestoes = [];
        foreach ($aliases as $campo => $nomes) {
            $indices = array_keys(array_filter($normalizadas, fn ($v) => in_array($v, $nomes, true)));
            if (count($indices) === 1) {
                $sugestoes[$campo] = $indices[0];
            }
        }
        return $sugestoes;
    }

    public function nomeAmbiguo(array $colunas): bool
    {
        return count(array_filter($colunas, fn ($titulo) => in_array($this->normalizarTitulo($titulo), self::TITULOS_NOME, true))) > 1;
    }

    public function colunaEnderecoMisto(string $titulo): bool
    {
        $titulo = $this->normalizarTitulo($titulo);
        return in_array($titulo, ['endereco completo com cep situacao', 'endereco com cep situacao', 'endereco situacao'], true);
    }

    /** Coluna de quem pagou, quando é separada da do cliente. */
    public function colunaPagador(array $colunas): ?int
    {
        $indices = array_keys(array_filter($colunas, fn ($t) => in_array($this->normalizarTitulo($t), ['pagador', 'nome pagador', 'nome do pagador'], true)));

        return count($indices) === 1 ? $indices[0] : null;
    }

    /** Endereço da célula; na coluna mista ("endereço / situação"), observações não são endereço e viram texto vazio. */
    public function textoEndereco(string $titulo, string $texto): string
    {
        if (! $this->colunaEnderecoMisto($titulo)) {
            return $texto;
        }
        $texto = (string) preg_replace('/^\s*endere[cç]o\s*:\s*/iu', '', $texto);

        // Um CEP isolado em uma observação não comprova que o restante é endereço.
        return preg_match('/^(?:rua|r\.?|avenida|av\.?|travessa|tv\.?|alameda|estrada|rodovia|praça|largo|servidão)\s+/iu', trim($texto)) ? $texto : '';
    }

    private function normalizarTitulo(string $titulo): string
    {
        return trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(Str::ascii($titulo))));
    }

    private function lerBruto(string $path, string $tipo, string $delimitador, int $aba): array
    {
        return match ($tipo) {
            'csv' => ['linhas' => $this->csv($path, $delimitador), 'numericas' => [], 'formulas' => [], 'invalidas' => [], 'nome_aba' => 'CSV'],
            'xls', 'xlsx' => $this->excel($path, $tipo, $aba),
            default => $this->falhar('Use CSV, XLS ou XLSX.'),
        };
    }

    private function tabela(array $bruto, int $cabecalho): array
    {
        $bruto = $this->semColunasVazias($bruto, $cabecalho);
        $linhas = $bruto['linhas'];
        $colunas = $linhas[$cabecalho] ?? [];
        while ($colunas !== [] && end($colunas) === '') {
            array_pop($colunas);
        }
        if ($colunas === [] || isset($bruto['formulas'][$cabecalho]) || isset($bruto['invalidas'][$cabecalho]) || in_array('', $colunas, true) || count(array_unique($colunas)) !== count($colunas)) {
            $this->falhar('O cabeçalho precisa conter nomes preenchidos e distintos.');
        }
        $dados = [];
        $ignoradas = [];
        $depoisDoTotal = false;
        foreach ($linhas as $numero => $linha) {
            if ($numero <= $cabecalho || (count(array_filter($linha, fn ($v) => $v !== '')) === 0 && empty($bruto['formulas'][$numero]) && empty($bruto['invalidas'][$numero]))) {
                continue;
            }
            $preenchidas = array_values(array_filter($linha, fn ($v) => $v !== ''));
            $rotulo = rtrim(strtolower(Str::ascii($preenchidas[0] ?? '')), ' :');
            if (in_array($rotulo, ['total', 'total geral', 'subtotal', 'totais', 'soma'], true)
                && $this->linhaDeTotal(array_slice($preenchidas, 1))) {
                $ignoradas[] = $numero;
                $depoisDoTotal = true;
                continue;
            }
            // Rodapé ("Fonte: ...", "Gerado em ..."): texto sozinho na linha, depois do total.
            if ($depoisDoTotal && count($preenchidas) === 1 && count($colunas) > 2 && empty($bruto['formulas'][$numero]) && empty($bruto['invalidas'][$numero])) {
                $ignoradas[] = $numero;
                continue;
            }
            if (count($dados) >= self::MAX_LINHAS || count(array_filter(array_slice($linha, count($colunas)), fn ($v) => $v !== '')) > 0) {
                $this->falhar('Limite de 200 linhas de dados ou colunas sem cabeçalho excedido.');
            }
            $dados[$numero] = array_pad(array_slice($linha, 0, count($colunas)), count($colunas), '');
        }
        if ($dados === []) {
            $this->falhar('Não há linhas de dados para conferir.');
        }
        return ['colunas' => $colunas, 'linhas' => $dados, 'assinatura' => hash('sha256', json_encode($colunas, JSON_THROW_ON_ERROR)), 'ignoradas' => $ignoradas, 'numericas' => $bruto['numericas'], 'formulas' => $bruto['formulas'], 'invalidas' => $bruto['invalidas'], 'nome_aba' => $bruto['nome_aba']];
    }

    /** Total: o valor somado e, às vezes, um texto de apoio. Com CPF/CNPJ na linha, é um cliente e não some da conferência. */
    private function linhaDeTotal(array $celulas): bool
    {
        if ($celulas === []) {
            return true;
        }
        if (array_filter($celulas, fn ($v) => preg_match('/^(?:\d{11}|\d{14})$/D', (string) preg_replace('/[.\/\-\s]/', '', $v)) && LeitorListaNfse::documentoValido((string) preg_replace('/\D/', '', $v))) !== []) {
            return false;
        }

        return count(array_filter($celulas, fn ($v) => preg_match('/^(?:R\$\s*)?[\d.,]+$/D', $v))) > 0;
    }

    /** Colunas sem título e sem nenhum dado (margem à esquerda, espaçador) não fazem parte da tabela. */
    private function semColunasVazias(array $bruto, int $cabecalho): array
    {
        $titulos = $bruto['linhas'][$cabecalho] ?? [];
        $vazias = array_keys($titulos, '', true);
        foreach ($bruto['linhas'] as $numero => $linha) {
            if ($vazias === []) {
                break;
            }
            if ($numero > $cabecalho) {
                $vazias = array_filter($vazias, fn ($c) => ($linha[$c] ?? '') === '' && ! isset($bruto['formulas'][$numero][$c]) && ! isset($bruto['invalidas'][$numero][$c]));
            }
        }
        if ($vazias === []) {
            return $bruto;
        }
        $novo = array_flip(array_values(array_diff(array_keys($titulos), $vazias)));
        foreach ($bruto['linhas'] as $numero => $linha) {
            // Células além do cabeçalho continuam no fim da linha, para a checagem de colunas sem título.
            $bruto['linhas'][$numero] = array_values(array_diff_key($linha, array_flip($vazias)));
        }
        foreach (['numericas', 'formulas', 'invalidas'] as $marca) {
            foreach ($bruto[$marca] as $numero => $celulas) {
                $marcadas = [];
                foreach (array_keys($celulas) as $c) {
                    if (isset($novo[$c]) || $c >= count($titulos)) {
                        $marcadas[$novo[$c] ?? $c - count($vazias)] = true;
                    }
                }
                if ($marcadas === []) {
                    unset($bruto[$marca][$numero]);
                } else {
                    $bruto[$marca][$numero] = $marcadas;
                }
            }
        }

        return $bruto;
    }

    private function csv(string $path, string $delimitador): array
    {
        $handle = fopen($path, 'rb');
        if (! $handle) {
            $this->falhar('Não foi possível ler o CSV.');
        }
        $linhas = [];
        try {
            while (($linha = fgetcsv($handle, 0, $delimitador, '"', '')) !== false) {
                if (count($linhas) >= self::MAX_LINHAS + 20 || count($linha) > self::MAX_COLUNAS) {
                    $this->falhar('Planilha excede os limites de linhas ou colunas.');
                }
                $numero = count($linhas) + 1;
                $linhas[$numero] = array_map(fn ($v) => $this->texto($v), $linha);
                if ($numero === 1) {
                    $linhas[1][0] = preg_replace('/^\xEF\xBB\xBF/', '', $linhas[1][0]);
                }
            }
        } finally {
            fclose($handle);
        }
        return $linhas;
    }

    public function abas(string $path, string $tipo): array
    {
        if (! is_file($path) || filesize($path) > self::MAX_BYTES) {
            $this->falhar('Arquivo fora dos limites de importação.');
        }
        if ($tipo === 'csv') {
            return [];
        }
        if (! in_array($tipo, ['xls', 'xlsx'], true)) {
            $this->falhar('Use CSV, XLS ou XLSX.');
        }
        $this->verificarZip($path, $tipo);
        try {
            $reader = $tipo === 'xlsx' ? new Xlsx : new Xls;
            $abas = $reader->listWorksheetNames($path);
        } catch (\Throwable) {
            $this->falhar('Não foi possível reconhecer as abas do Excel.');
        }
        if (count($abas) > 20 || $abas === []) {
            $this->falhar('Use uma planilha com 1 a 20 abas.');
        }
        return array_values($abas);
    }

    private function verificarZip(string $path, string $tipo): void
    {
        if ($tipo === 'xlsx') {
            $zip = new ZipArchive;
            if ($zip->open($path) !== true) {
                $this->falhar('Arquivo XLSX inválido.');
            }
            try {
                $total = 0;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $stat = $zip->statIndex($i);
                    $total += $stat['size'] ?? 0;
                    if ($i >= 500 || $total > 16777216) {
                        $this->falhar('XLSX excede o limite de descompactação.');
                    }
                }
            } finally {
                $zip->close();
            }
        }
    }

    private function excel(string $path, string $tipo, int $aba): array
    {
        $this->verificarZip($path, $tipo);
        $reader = $tipo === 'xlsx' ? new Xlsx : new Xls;
        try {
            $info = $reader->listWorksheetInfo($path);
            $sheet = $info[$aba] ?? null;
            if (! $sheet || $sheet['totalRows'] > self::MAX_LINHAS + 20 || $sheet['totalColumns'] > self::MAX_COLUNAS) {
                $this->falhar('Aba inexistente ou planilha excede os limites.');
            }
            $larguras = $reader instanceof Xlsx ? $this->largurasDocumentoXlsx($path, $reader, $sheet['worksheetName']) : [];
            $reader->setReadDataOnly(true);
            $reader->setLoadSheetsOnly($sheet['worksheetName']);
            $book = $reader->load($path);
            try {
                $worksheet = $book->getSheet(0);
                $linhas = $numericas = $formulas = $invalidas = [];
                for ($r = 1; $r <= $sheet['totalRows']; $r++) {
                    for ($c = 1; $c <= $sheet['totalColumns']; $c++) {
                        $coordenada = Coordinate::stringFromColumnIndex($c).$r;
                        $cell = $worksheet->getCell($coordenada);
                        // Nunca executar fórmulas, inclusive links externos. Utilizar somente valor salvo pelo Excel.
                        $valor = $cell->getValue();
                        if ($cell->isFormula()) {
                            $valor = $cell->getOldCalculatedValue();
                            $formulas[$r][$c - 1] = true;
                        }
                        if ($cell->getDataType() === \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_ERROR
                            || ($cell->isFormula() && ($valor === null || (is_string($valor) && str_starts_with($valor, '#'))))) {
                            $invalidas[$r][$c - 1] = true;
                            $valor = null;
                        }
                        if (is_int($valor) || is_float($valor)) {
                            $numericas[$r][$c - 1] = true;
                            if (isset($larguras[$coordenada]) && ctype_digit((string) $valor)) {
                                $valor = str_pad((string) $valor, $larguras[$coordenada], '0', STR_PAD_LEFT);
                            }
                        }
                        $linhas[$r][] = $this->texto($valor);
                    }
                }
                return ['linhas' => $linhas, 'numericas' => $numericas, 'formulas' => $formulas, 'invalidas' => $invalidas, 'nome_aba' => $sheet['worksheetName']];
            } finally {
                $book->disconnectWorksheets();
            }
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->falhar('Não foi possível ler a planilha Excel. Verifique se o arquivo está íntegro.');
        }
    }

    private function largurasDocumentoXlsx(string $path, Xlsx $reader, string $nomeAba): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return [];
        }
        try {
            // Ler apenas as máscaras numéricas do pacote sem carregar desenhos ou fórmulas.
            $scanner = $reader->getSecurityScannerOrThrow();
            $lerXml = static function (string $entrada) use ($zip, $scanner): ?SimpleXMLElement {
                $xml = $zip->getFromName($entrada);

                return $xml === false ? null : (simplexml_load_string($scanner->scan($xml), options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) ?: null);
            };
            $arquivoLivro = $namespace = '';
            foreach ($lerXml('_rels/.rels')?->Relationship ?? [] as $relacao) {
                if (str_ends_with((string) $relacao['Type'], '/officeDocument') && (string) $relacao['TargetMode'] !== 'External') {
                    $arquivoLivro = ltrim((string) $relacao['Target'], '/');
                    $namespace = dirname((string) $relacao['Type']);
                    break;
                }
            }
            if ($arquivoLivro === '') {
                return [];
            }
            $pasta = dirname($arquivoLivro) === '.' ? '' : dirname($arquivoLivro).'/';
            $relacoes = [];
            $estilos = null;
            foreach ($lerXml($pasta.'_rels/'.basename($arquivoLivro).'.rels')?->Relationship ?? [] as $relacao) {
                if ((string) $relacao['TargetMode'] === 'External') {
                    continue;
                }
                $alvo = (string) $relacao['Target'];
                $entrada = str_starts_with($alvo, '/') ? ltrim($alvo, '/') : $pasta.$alvo;
                if ((string) $relacao['Type'] === $namespace.'/styles') {
                    $estilos = $lerXml($entrada);
                } elseif ((string) $relacao['Type'] === $namespace.'/worksheet') {
                    $relacoes[(string) $relacao['Id']] = $entrada;
                }
            }
            $formatos = [];
            foreach ($estilos?->numFmts?->numFmt ?? [] as $formato) {
                $codigo = (string) $formato['formatCode'];
                if (in_array($codigo, ['00000000000', '00000000000000'], true)) {
                    $formatos[(string) $formato['numFmtId']] = strlen($codigo);
                }
            }
            if ($formatos === []) {
                return [];
            }
            $largurasPorEstilo = [];
            foreach ($estilos->cellXfs?->xf ?? [] as $xf) {
                $largurasPorEstilo[] = $formatos[(string) $xf['numFmtId']] ?? null;
            }
            foreach ($lerXml($arquivoLivro)?->sheets?->sheet ?? [] as $aba) {
                $id = (string) ($aba->attributes($namespace)['id'] ?? '');
                if ((string) $aba['name'] !== $nomeAba || ! isset($relacoes[$id])) {
                    continue;
                }
                $larguras = [];
                foreach ($lerXml($relacoes[$id])?->sheetData?->row ?? [] as $linha) {
                    foreach ($linha->c as $celula) {
                        $estilo = (int) $celula['s'];
                        if (isset($largurasPorEstilo[$estilo])) {
                            $larguras[(string) $celula['r']] = $largurasPorEstilo[$estilo];
                        }
                    }
                }

                return $larguras;
            }

            return [];
        } finally {
            $zip->close();
        }
    }

    private function texto(mixed $valor): string
    {
        if ($valor !== null && ! is_scalar($valor)) {
            $this->falhar('Planilha contém uma célula não suportada.');
        }
        $texto = trim((string) $valor);
        if (strlen($texto) > 8000 || ! mb_check_encoding($texto, 'UTF-8')) {
            $this->falhar('Célula muito longa ou codificação inválida. Use UTF-8.');
        }
        return $texto;
    }

    private function falhar(string $mensagem): never
    {
        throw ValidationException::withMessages(['arquivo' => $mensagem]);
    }
}
