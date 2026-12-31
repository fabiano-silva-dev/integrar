<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\Importacao;
use App\Models\Nfse\LayoutImportacao;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Rules\CnpjOuCpfValido;
use App\Services\OperadoraStorage;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ImportacaoPlanilha
{
    /** Chave do ajuste de linha que substitui a descrição da nota sem alterar nenhuma célula da planilha. */
    public const AJUSTE_DESCRICAO = 'descricao';

    public const TIPOS = ['csv', 'xls', 'xlsx', 'pdf'];

    public const REGRA_ARQUIVO = 'required|file|max:2048|extensions:csv,xls,xlsx,pdf';

    public const CAMPOS_OPCIONAIS = [
        'coluna_nome' => 'nome', 'coluna_endereco' => 'endereco_integral',
        'coluna_cep' => 'cep', 'coluna_logradouro' => 'logradouro', 'coluna_numero' => 'numero',
        'coluna_bairro' => 'bairro', 'coluna_complemento' => 'complemento',
        'coluna_municipio' => 'codigo_municipio_ibge', 'coluna_cidade' => 'municipio', 'coluna_uf' => 'uf',
        'coluna_email' => 'email', 'coluna_telefone' => 'telefone',
    ];

    public function detectar(int $empresaId, UploadedFile $arquivo, ?int $aba = null): array
    {
        $empresa = $this->empresaHabilitada($empresaId);
        Validator::make(['arquivo' => $arquivo], ['arquivo' => self::REGRA_ARQUIVO])->validate();
        if (strtolower($arquivo->getClientOriginalExtension()) === 'pdf') {
            $tabela = $this->lerPdf($empresa, $arquivo);

            return $tabela + ['cabecalho' => 1, 'aba' => 0, 'delimitador' => ';', 'sugestoes' => $this->leitor->sugerir($tabela['colunas']), 'abas' => []];
        }
        return $this->leitor->detectar($arquivo->getRealPath(), strtolower($arquivo->getClientOriginalExtension()), $aba);
    }

    public function abas(int $empresaId, UploadedFile $arquivo): array
    {
        $this->empresaHabilitada($empresaId);
        Validator::make(['arquivo' => $arquivo], ['arquivo' => self::REGRA_ARQUIVO])->validate();

        if (strtolower($arquivo->getClientOriginalExtension()) === 'pdf') {
            return [];
        }

        return $this->leitor->abas($arquivo->getRealPath(), strtolower($arquivo->getClientOriginalExtension()));
    }

    public function __construct(private PreparacaoNfse $preparo, private LeitorPlanilha $leitor) {}

    /** O PDF vira a mesma tabela da planilha; daqui em diante, a importação não distingue a origem. */
    private function lerPdf(Empresa $empresa, UploadedFile $arquivo): array
    {
        $listas = app(LeitorListaNfse::class);
        $lista = $listas->pdf($empresa, $arquivo->getRealPath());
        $tmp = tempnam(sys_get_temp_dir(), 'nfsepdf');
        try {
            file_put_contents($tmp, $listas->csv($lista));
            $tabela = $this->leitor->ler($tmp, 'csv', 1);
        } finally {
            @unlink($tmp);
        }

        return ['nome_aba' => 'PDF', 'origem' => 'pdf', 'avisos' => $listas->avisos($lista)] + $tabela;
    }

    public function ler(int $empresaId, UploadedFile $arquivo, array $config): array
    {
        $empresa = $this->empresaHabilitada($empresaId);
        $validos = Validator::make($config, [
            'cabecalho' => 'required|integer|min:1|max:20',
            'aba' => 'required|integer|min:0|max:19',
            'delimitador' => 'required|in:ponto_virgula,virgula,tab',
        ])->validate();
        Validator::make(['arquivo' => $arquivo], ['arquivo' => self::REGRA_ARQUIVO])->validate();
        $tipo = strtolower($arquivo->getClientOriginalExtension());
        if ($tipo === 'pdf') {
            return $this->lerPdf($empresa, $arquivo);
        }
        return $this->leitor->ler($arquivo->getRealPath(), $tipo, (int) $validos['cabecalho'], match ($validos['delimitador']) {
            'virgula' => ',', 'tab' => "\t", default => ';',
        }, (int) $validos['aba']);
    }

    public function configuracao(int $empresaId, ?int $layoutId, array $config): array
    {
        $empresa = $this->empresaHabilitada($empresaId);
        if ($layoutId !== null) {
            $salva = LayoutImportacao::daEmpresa($empresa)->findOrFail($layoutId)->configuracao;
            $salva['cadastrar_tomadores'] = $salva['identificacao'] === 'documento';
            return $salva;
        }
        $validos = Validator::make($config, [
            'cabecalho' => 'required|integer|min:1|max:20', 'aba' => 'required|integer|min:0|max:19',
            'delimitador' => 'required|in:ponto_virgula,virgula,tab',
            'identificacao' => 'required|in:documento,codigo_externo',
            'formato_valor' => 'required|in:auto,br,decimal',
            'coluna_tomador' => 'required|integer|min:0|max:39', 'coluna_valor' => 'required|integer|min:0|max:39',
            'coluna_servico' => 'nullable|integer|min:0|max:39', 'coluna_descricao' => 'nullable|integer|min:0|max:39',
            'servico_fixo' => 'nullable|string|max:50',
            'cadastrar_tomadores' => 'sometimes|boolean',
            ...array_fill_keys(array_keys(self::CAMPOS_OPCIONAIS), 'nullable|integer|min:0|max:39'),
        ])->validate();
        $validos['cadastrar_tomadores'] = $validos['identificacao'] === 'documento';
        return $validos;
    }

    public function arquivoHistorico(int $empresaId, int $importacaoId): UploadedFile
    {
        $empresa = $this->empresaHabilitada($empresaId);
        $registro = Importacao::daEmpresa($empresa)->findOrFail($importacaoId);
        $prefixo = OperadoraStorage::diskPath('nfse/importacoes/'.$empresa->id, $empresa->empresa_operadora_id).'/';
        $path = (string) $registro->storage_path;
        $tipo = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($path !== $prefixo.basename($path) || ! in_array($tipo, self::TIPOS, true)
            || ! Storage::disk('local')->exists($path)) {
            $this->falhar('Arquivo original indisponível no histórico. Nenhuma nota foi alterada.');
        }
        $arquivo = new UploadedFile(Storage::disk('local')->path($path), 'planilha.'.$tipo, null, null, true);
        if (! hash_equals($registro->hash_arquivo, (string) hash_file('sha256', $arquivo->getRealPath()))) {
            $this->falhar('O arquivo original mudou. Reprocessamento bloqueado para evitar duplicidade.');
        }
        if ($tipo === 'pdf') {
            // As linhas da importação são as da leitura feita na época, nunca de uma nova leitura.
            $leitura = Storage::disk('local')->get($path.'.leitura');
            if (! is_string($leitura)) {
                $this->falhar('A leitura original do PDF não está disponível no histórico. Nenhuma nota foi alterada.');
            }
            app(LeitorListaNfse::class)->restaurar($empresa, $registro->hash_arquivo, $leitura);
        }
        return $arquivo;
    }

    private function linhasProtegidas(Empresa $empresa, Importacao $registro): array
    {
        // Inclui descartadas e qualquer nota cujo valor ou cadastro tenha mudado.
        $ids = Nota::daEmpresa($empresa)->where('importacao_id', $registro->id)->whereNotNull('linha_importacao')
            ->pluck('linha_importacao')->map(fn ($id) => (int) $id)->all();
        foreach ($registro->relatorio as $linha) {
            // A existência histórica de uma geração também impede recriação se a nota não estiver mais disponível.
            if (! empty($linha['dados']) || ! empty($linha['nota_id']) || ! empty($linha['gerada'])) {
                $ids[] = (int) $linha['linha'];
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids);
        return $ids;
    }

    public function dadosReprocessamento(int $empresaId, int $importacaoId, bool $revisao = false): array
    {
        $empresa = $this->empresaHabilitada($empresaId);
        $registro = Importacao::daEmpresa($empresa)->findOrFail($importacaoId);
        $layout = LayoutImportacao::daEmpresa($empresa)->findOrFail($registro->layout_id);
        $protegidas = $this->linhasProtegidas($empresa, $registro);
        $ajustes = $manuais = [];
        $competencia = $registro->competencia->toDateString();
        foreach ($registro->relatorio as $linha) {
            if (filled($linha['dados']['competencia'] ?? null)) {
                $competencia = $linha['dados']['competencia'];
                break;
            }
        }
        foreach ($registro->relatorio as $linha) {
            $id = (int) $linha['linha'];
            if (! $revisao && in_array($id, $protegidas, true)) {
                continue;
            }
            foreach ($linha['ajustes'] ?? [] as $coluna => $ajuste) {
                $ajustes[$id][$coluna === self::AJUSTE_DESCRICAO ? $coluna : (int) $coluna] = $ajuste['ajustado'];
            }
            if (in_array($linha['endereco_revisao']['origem'] ?? '', ['ajuste manual', 'NFS-e'], true)) {
                $manuais[$id] = $linha['endereco_revisao'];
            }
        }
        return ['registro' => $registro, 'layout' => $layout, 'competencia' => $competencia,
            'protegidas' => $protegidas, 'ajustes' => $ajustes, 'manuais' => $manuais];
    }

    public function previa(int $empresaId, UploadedFile $arquivo, string $competencia, ?int $layoutId, array $config, array $ajustes = [], array $enderecos = [], ?int $reprocessamentoId = null): array
    {
        $empresa = $this->empresaHabilitada($empresaId);
        Validator::make(['competencia' => $competencia], ['competencia' => 'required|date_format:Y-m-d'])->validate();
        $config = $this->configuracao($empresaId, $layoutId, $config);
        $planilha = $this->ler($empresaId, $arquivo, $config);
        $layout = $layoutId ? LayoutImportacao::daEmpresa($empresa)->findOrFail($layoutId) : null;
        if ($layout && ($layout->assinatura !== $planilha['assinatura'] || ($config['tipo'] ?? '') !== strtolower($arquivo->getClientOriginalExtension()))) {
            $this->falhar('O arquivo mudou em relação ao layout salvo. Configure e salve uma nova versão.');
        }
        $config['tipo'] = strtolower($arquivo->getClientOriginalExtension());
        $campos = ['coluna_tomador', 'coluna_valor', 'coluna_servico', 'coluna_descricao', ...array_keys(self::CAMPOS_OPCIONAIS)];
        foreach ($campos as $campo) {
            if (isset($config[$campo]) && ! array_key_exists($config[$campo], $planilha['colunas'])) {
                $this->falhar('Uma coluna mapeada não existe no cabeçalho.');
            }
        }
        $usadas = array_values(array_filter(array_map(fn ($campo) => $config[$campo] ?? null, $campos), fn ($v) => $v !== null));
        if (count($usadas) !== count(array_unique($usadas)) || (isset($config['coluna_servico']) && filled($config['servico_fixo'] ?? null))) {
            $this->falhar('Mapeie colunas distintas e não selecione simultaneamente uma coluna de serviço e um serviço fixo.');
        }
        $alteracoes = $this->aplicarAjustes($planilha, $ajustes);
        $enderecos = $this->validarEnderecos($planilha, $enderecos);
        $inicio = CarbonImmutable::parse($competencia)->startOfMonth()->toDateString();
        $hash = hash_file('sha256', $arquivo->getRealPath());
        $protegidas = [];
        if ($reprocessamentoId !== null) {
            $registro = Importacao::daEmpresa($empresa)->findOrFail($reprocessamentoId);
            if ((int) $registro->layout_id !== $layoutId || $registro->competencia->toDateString() !== $inicio
                || ! hash_equals($registro->hash_arquivo, $hash)) {
                $this->falhar('Arquivo, layout ou competência divergem da importação original.');
            }
            $protegidas = $this->linhasProtegidas($empresa, $registro);
        } elseif (Importacao::daEmpresa($empresa)->where('competencia', $inicio)->where('hash_arquivo', $hash)->exists()) {
            $this->falhar('Este arquivo já foi importado nesta competência. Use Reprocessar pendências no histórico.');
        }
        $linhas = [];
        $novosTomadores = [];
        $conflitos = [];
        $colunasCadastro = array_values(array_filter(array_map(fn ($campo) => $config[$campo] ?? null, ['coluna_tomador', ...array_keys(self::CAMPOS_OPCIONAIS)]), fn ($v) => $v !== null));
        foreach ($planilha['linhas'] as $numero => $celulas) {
            if (in_array((int) $numero, $protegidas, true)) {
                continue;
            }
            $linha = ['linha' => $numero, 'tomador' => $celulas[$config['coluna_tomador']], 'servico' => '', 'valor' => $celulas[$config['coluna_valor']], 'descricao' => '', 'dados' => null, 'erro' => null];
            $linha['ajustes'] = $alteracoes[$numero] ?? [];
            $linha['cadastro'] = [];
            foreach (self::CAMPOS_OPCIONAIS as $campo => $atributo) {
                if (isset($config[$campo])) {
                    $linha['cadastro'][$atributo] = $celulas[$config[$campo]];
                }
            }
            if (isset($enderecos[$numero])) {
                $linha['cadastro'] = array_replace($linha['cadastro'], array_intersect_key($enderecos[$numero], array_flip(EnderecoImportacaoNfse::CAMPOS)));
                $linha['endereco_revisao'] = $enderecos[$numero];
            }
            $linha['formulas'] = count(array_intersect_key($planilha['formulas'][$numero] ?? [], array_flip($usadas)));
            if (array_intersect_key($planilha['invalidas'][$numero] ?? [], array_flip($usadas))) {
                $linha['erro'] = 'Célula mapeada com erro ou fórmula sem valor salvo. Recalcule e salve essa célula no Excel.';
            }
            $erroCadastro = array_intersect_key($planilha['invalidas'][$numero] ?? [], array_flip($colunasCadastro))
                ? 'Célula cadastral com erro ou fórmula sem valor salvo.' : null;
            $ident = $linha['tomador'];
            if ($config['identificacao'] === 'documento') {
                $ident = preg_replace('/[.\/\-\s]/', '', $ident);
                if (Validator::make(['documento' => $ident], ['documento' => ['required', 'regex:/^(\d{11}|\d{14})$/', new CnpjOuCpfValido]])->fails()) {
                    $erroCadastro = 'CPF/CNPJ inválido. Confira os dígitos na planilha.';
                }
            }
            $tomador = $ident !== '' && ! $erroCadastro ? Tomador::daEmpresa($empresa)->where($config['identificacao'], $ident)->first() : null;
            $novo = null;
            $linha['cadastro_efetivo'] = $tomador
                ? $tomador->only(['nome', 'documento', 'email', 'telefone', ...array_diff(EnderecoImportacaoNfse::CAMPOS, ['municipio'])])
                : $linha['cadastro'] + ['documento' => $ident];
            $linha['tomador_existente'] = $tomador !== null;
            $linha['chave_tomador'] = $ident !== '' ? $config['identificacao'].':'.$ident : 'linha:'.$numero;
            if ($tomador && ! $tomador->ativo) {
                $erroCadastro ??= 'Tomador cadastrado está inativo. Revise o cadastro.';
            }
            if (! $tomador && ! $erroCadastro && $config['identificacao'] === 'documento') {
                $endereco = $enderecos[$numero] ?? null;
                // Endereço incompleto não impede o cadastro; divergências em endereço completo ainda exigem revisão.
                if ($endereco && filled($endereco['aviso'] ?? null)
                    && ! array_filter(EnderecoImportacaoNfse::OBRIGATORIOS, fn ($campo) => blank($endereco[$campo] ?? null))) {
                    $erroCadastro = 'Revise o endereço: os dados completos apresentam divergência.';
                }
                $novo = $erroCadastro ? null : $this->novoTomador($ident, $linha['cadastro']);
                if ($novo === null) {
                    $erroCadastro ??= 'Dados insuficientes ou inválidos para cadastrar tomador. Confira nome e campos de endereço separados.';
                } elseif (isset($novosTomadores[$ident]) && $novosTomadores[$ident] !== $novo) {
                    $conflitos[$linha['chave_tomador']] = true;
                } else {
                    $novosTomadores[$ident] = $novo;
                }
            }
            if (! $tomador && ! $novo) {
                $erroCadastro ??= 'Tomador não encontrado. Informe CPF/CNPJ e nome válidos.';
            }
            $linha['erro_tomador'] = $erroCadastro;
            $linha['erro'] ??= $erroCadastro;
            $linha['novo_tomador'] = $novo;
            $codigoServico = isset($config['coluna_servico']) ? $celulas[$config['coluna_servico']] : ($config['servico_fixo'] ?? '');
            $servico = Servico::daEmpresa($empresa)->where('ativo', true)->where('codigo', $codigoServico)->first();
            $valor = self::normalizarValor($linha['valor'], isset($planilha['numericas'][$numero][$config['coluna_valor']]) ? 'decimal' : $config['formato_valor']);
            $descricao = $planilha['descricoes'][$numero] ?? (isset($config['coluna_descricao']) ? $celulas[$config['coluna_descricao']] : '');
            $descricao = $descricao === '' ? DescricaoNfse::renderizar($servico?->descricao ?? '', $competencia) : $descricao;
            $linha['tomador'] = $tomador ? $tomador->nome.' · '.$tomador->documento : (($linha['cadastro']['nome'] ?? '') !== '' ? $linha['cadastro']['nome'].' · '.$linha['tomador'] : $linha['tomador']);
            $linha['servico'] = $servico?->nome ?? $codigoServico;
            $linha['descricao'] = $descricao;
            $linha['valor'] = $valor ?? $linha['valor'];
            $linha['valor_formatado'] = $valor === null ? null : self::formatarValorBr($valor);
            $linha['erro'] ??= match (true) {
                ! $tomador && ! $novo => 'Tomador ativo não encontrado. Confira CPF/CNPJ e nome.',
                ! $servico => 'Serviço ativo não encontrado pelo código interno.',
                $valor === null => 'Informe um valor positivo com até duas casas decimais ou revise o formato da coluna.',
                $descricao === '' || mb_strlen($descricao) > 2000 => 'Descrição ausente ou acima de 2.000 caracteres.',
                default => null,
            };
            if (! $linha['erro']) {
                $linha['dados'] = ['tomador_id' => $tomador?->id, 'servico_id' => $servico->id, 'competencia' => $competencia, 'descricao' => $descricao, 'valor' => $valor];
            }
            $linhas[] = $linha;
        }
        $situacoesTomadores = [];
        foreach ($linhas as &$linha) {
            $chave = $linha['chave_tomador'];
            if (isset($conflitos[$chave])) {
                $linha['erro_tomador'] = 'Há dados cadastrais diferentes para o mesmo documento nesta planilha.';
                $linha['erro'] = $linha['erro_tomador'];
                $linha['novo_tomador'] = $linha['dados'] = null;
            }
            $linha['situacao_tomador'] = $linha['erro_tomador'] ? 'pendente' : ($linha['tomador_existente'] ? 'existente' : 'novo');
            // Um documento com uma linha válida e outra incompleta é contado uma única vez.
            if (! isset($situacoesTomadores[$chave]) || $situacoesTomadores[$chave] === 'pendente') {
                $situacoesTomadores[$chave] = $linha['situacao_tomador'];
            }
        }
        unset($linha);
        $contagemTomadores = array_count_values($situacoesTomadores);
        $aptas = count(array_filter($linhas, fn ($l) => $l['dados'] !== null));
        $totalCentavos = 0;
        foreach ($linhas as $linha) {
            if ($linha['dados']) {
                $totalCentavos += (int) str_replace('.', '', $linha['dados']['valor']);
            }
        }
        $total = intdiv($totalCentavos, 100).'.'.str_pad((string) ($totalCentavos % 100), 2, '0', STR_PAD_LEFT);
        $resultado = ['competencia' => $competencia, 'hash' => $hash, 'assinatura' => $planilha['assinatura'], 'config' => $config, 'linhas' => $linhas, 'aptas' => $aptas, 'pendentes' => count($linhas) - $aptas, 'total' => $total, 'ignoradas' => $planilha['ignoradas'], 'novos_tomadores' => $contagemTomadores['novo'] ?? 0, 'tomadores_existentes' => $contagemTomadores['existente'] ?? 0, 'tomadores_pendentes' => $contagemTomadores['pendente'] ?? 0, 'total_tomadores' => count($situacoesTomadores)];
        if ($reprocessamentoId !== null) {
            $resultado['ja_geradas'] = count($protegidas);
            $resultado['reprocessamento_id'] = $reprocessamentoId;
            $resultado['linhas_protegidas'] = $protegidas;
        }
        $resultado['conferencia'] = hash('sha256', json_encode($resultado, JSON_THROW_ON_ERROR));
        return $resultado;
    }

    public function cadastrarTomadores(int $empresaId, UploadedFile $arquivo, string $competencia, ?int $layoutId, array $config, string $conferencia, array $ajustes = [], array $enderecos = [], ?int $reprocessamentoId = null): int
    {
        $empresa = $this->empresaHabilitada($empresaId);
        return DB::transaction(function () use ($empresa, $arquivo, $competencia, $layoutId, $config, $conferencia, $ajustes, $enderecos, $reprocessamentoId) {
            Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            $previa = $this->previa($empresa->id, $arquivo, $competencia, $layoutId, $config, $ajustes, $enderecos, $reprocessamentoId);
            if (! hash_equals($previa['conferencia'], $conferencia)) {
                $this->falhar('A conferência mudou. Confira os dados novamente antes de cadastrar.');
            }
            return count($this->persistirTomadores($empresa, $previa['linhas']));
        });
    }

    public function reprocessar(int $empresaId, int $importacaoId, string $competencia, string $conferencia, array $ajustes = [], array $enderecos = []): Importacao
    {
        $empresa = $this->empresaHabilitada($empresaId);
        return DB::transaction(function () use ($empresa, $importacaoId, $competencia, $conferencia, $ajustes, $enderecos) {
            Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            $registro = Importacao::daEmpresa($empresa)->lockForUpdate()->findOrFail($importacaoId);
            $arquivo = $this->arquivoHistorico($empresa->id, $registro->id);
            $previa = $this->previa($empresa->id, $arquivo, $competencia, $registro->layout_id, [], $ajustes, $enderecos, $registro->id);
            if (! hash_equals($previa['conferencia'], $conferencia)) {
                $this->falhar('As pendências mudaram. Confira novamente antes de confirmar.');
            }
            $relatorio = collect($registro->relatorio)->keyBy('linha')->all();
            $criados = $this->persistirTomadores($empresa, $previa['linhas']);
            $geradas = 0;
            foreach ($previa['linhas'] as $linha) {
                if ($linha['dados']) {
                    // Segunda proteção, além da conferência e do índice único no banco.
                    if (Nota::daEmpresa($empresa)->where('importacao_id', $registro->id)->where('linha_importacao', $linha['linha'])->exists()) {
                        $this->falhar('Uma linha já foi aproveitada. Confira novamente.');
                    }
                    $dados = $linha['dados'];
                    if ($linha['novo_tomador']) {
                        $dados['tomador_id'] = $criados[$linha['novo_tomador']['documento']];
                    }
                    $nota = $this->preparo->salvarRascunho($empresa->id, (string) Str::uuid(), $dados);
                    $nota->importacao_id = $registro->id;
                    $nota->linha_importacao = $linha['linha'];
                    $nota->save();
                    $linha['nota_id'] = $nota->id;
                    $geradas++;
                }
                $relatorio[$linha['linha']] = $linha;
            }
            ksort($relatorio);
            $registro->update(['relatorio' => array_values($relatorio),
                'quantidade_gerada' => $previa['ja_geradas'] + $geradas,
                'quantidade_pendente' => $previa['pendentes']]);
            app(HistoricoNfse::class)->registrar($empresa, 'reprocessar_importacao', 'importacao', $registro->id,
                ['novas_notas' => $geradas, 'novos_tomadores' => count($criados), 'pendentes' => $registro->quantidade_pendente]);
            return $registro;
        });
    }

    public function podeExcluirImportacao(): bool
    {
        return $this->preparo->podeGerenciarPerfis();
    }

    public function excluir(int $empresaId, int $importacaoId): int
    {
        abort_unless($this->podeExcluirImportacao(), 403);
        $empresa = $this->empresaHabilitada($empresaId);

        return DB::transaction(function () use ($empresa, $importacaoId) {
            Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            $registro = Importacao::daEmpresa($empresa)->lockForUpdate()->findOrFail($importacaoId);
            $notas = Nota::daEmpresa($empresa)->withTrashed()->where('importacao_id', $registro->id)
                ->orderBy('id')->lockForUpdate()->get();
            $ids = $notas->modelKeys();

            foreach ($notas as $nota) {
                if (! in_array($nota->status, ['rascunho', 'descartada'], true)
                    || $nota->lote_id !== null || $nota->recorrencia_id !== null || ! empty($nota->portal)) {
                    $this->falhar('Não é possível excluir esta importação: há notas transmitidas, em processamento, vinculadas a lote ou com histórico no portal.');
                }
            }

            // Preserva inclusive tentativas de transmissão sem autorização confirmada.
            foreach ([\App\Models\Nfse\DpsLocal::class, \App\Models\Nfse\TransmissaoRestrita::class,
                \App\Models\Nfse\SimulacaoItem::class] as $modelo) {
                if ($modelo::daEmpresa($empresa)->whereIn('nota_id', $ids)->lockForUpdate()->first()) {
                    $this->falhar('Não é possível excluir esta importação: há registros de DPS, transmissão ou simulação vinculados.');
                }
            }

            $eventos = \App\Models\Nfse\ConferenciaEvento::daEmpresa($empresa)->whereIn('nota_id', $ids);
            $quantidadeEventos = (clone $eventos)->count();
            app(HistoricoNfse::class)->registrar($empresa, 'excluir_importacao', 'importacao', $registro->id, [
                'arquivo' => $registro->arquivo_original,
                'hash_arquivo' => $registro->hash_arquivo,
                'competencia' => $registro->competencia->toDateString(),
                'notas_excluidas' => $ids,
                'pendencias_excluidas' => $registro->quantidade_pendente,
                'eventos_conferencia_excluidos' => $quantidadeEventos,
            ]);

            $eventos->delete();
            Nota::daEmpresa($empresa)->withTrashed()->where('importacao_id', $registro->id)->whereIn('id', $ids)->forceDelete();
            $registro->delete();

            // Só remove o arquivo após a confirmação da transação, nunca em caso de rollback.
            $path = (string) $registro->storage_path;
            $prefixo = OperadoraStorage::diskPath('nfse/importacoes/'.$empresa->id, $empresa->empresa_operadora_id).'/';
            if ($path === $prefixo.basename($path) && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::TIPOS, true)) {
                DB::afterCommit(function () use ($path) {
                    try {
                        if (! Storage::disk('local')->delete(str_ends_with($path, '.pdf') ? [$path, $path.'.leitura'] : $path)) {
                            report(new \RuntimeException('Não foi possível remover o arquivo da importação NFS-e excluída.'));
                        }
                    } catch (\Throwable $e) {
                        report($e);
                    }
                });
            }

            return count($ids);
        });
    }

    private function persistirTomadores(Empresa $empresa, array $linhas): array
    {
        $criados = [];
        foreach ($linhas as $linha) {
            if ($linha['novo_tomador'] && ! $linha['erro_tomador']) {
                $novo = $linha['novo_tomador'];
                $criados[$novo['documento']] ??= $this->preparo->salvarTomador($empresa->id, null, $novo)->id;
            }
        }
        return $criados;
    }

    public function importar(int $empresaId, UploadedFile $arquivo, string $competencia, ?int $layoutId, array $config, string $nome, string $conferencia, array $ajustes = [], array $enderecos = []): Importacao
    {
        $empresa = $this->empresaHabilitada($empresaId);
        $path = null;
        try {
            return DB::transaction(function () use ($empresa, $arquivo, $competencia, $layoutId, $config, $nome, $conferencia, $ajustes, $enderecos, &$path) {
                Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
                $previa = $this->previa($empresa->id, $arquivo, $competencia, $layoutId, $config, $ajustes, $enderecos);
                if (! hash_equals($previa['conferencia'], $conferencia) || ($previa['aptas'] === 0 && $previa['novos_tomadores'] === 0)) {
                    $this->falhar('A conferência mudou ou não há notas aptas nem novos tomadores válidos. Revise antes de confirmar.');
                }
                if ($layoutId) {
                    $layout = LayoutImportacao::daEmpresa($empresa)->findOrFail($layoutId);
                } else {
                    $nome = trim($nome);
                    Validator::make(['nomeLayout' => $nome], ['nomeLayout' => 'required|string|max:120'])->validate();
                    $versao = (int) LayoutImportacao::daEmpresa($empresa)->where('nome', $nome)->max('versao') + 1;
                    $layout = new LayoutImportacao(['nome' => $nome, 'versao' => $versao, 'assinatura' => $previa['assinatura'], 'configuracao' => $previa['config']]);
                    $layout->empresa_id = $empresa->id;
                    $layout->empresa_operadora_id = $empresa->empresa_operadora_id;
                    $layout->save();
                }
                $path = OperadoraStorage::diskPath('nfse/importacoes/'.$empresa->id, $empresa->empresa_operadora_id).'/'.Str::uuid().'.'.$previa['config']['tipo'];
                $conteudo = file_get_contents($arquivo->getRealPath());
                if ($conteudo === false || hash('sha256', $conteudo) !== $previa['hash'] || ! Storage::disk('local')->put($path, $conteudo, ['visibility' => 'private'])) {
                    $this->falhar('Não foi possível preservar o arquivo de origem.');
                }
                if ($previa['config']['tipo'] === 'pdf'
                    && ! Storage::disk('local')->put($path.'.leitura', app(LeitorListaNfse::class)->exportar($empresa, $previa['hash']), ['visibility' => 'private'])) {
                    $this->falhar('Não foi possível preservar a leitura do PDF.');
                }
                $importacao = new Importacao([
                    'layout_id' => $layout->id, 'usuario_id' => auth()->id(), 'competencia' => CarbonImmutable::parse($competencia)->startOfMonth()->toDateString(),
                    'hash_arquivo' => $previa['hash'], 'arquivo_original' => mb_substr(basename($arquivo->getClientOriginalName()), 0, 255),
                    'storage_path' => $path, 'relatorio' => $previa['linhas'], 'quantidade_gerada' => $previa['aptas'], 'quantidade_pendente' => $previa['pendentes'],
                ]);
                $importacao->empresa_id = $empresa->id;
                $importacao->empresa_operadora_id = $empresa->empresa_operadora_id;
                $importacao->save();
                $criados = $this->persistirTomadores($empresa, $previa['linhas']);
                foreach ($previa['linhas'] as $linha) {
                    if (! $linha['dados']) {
                        continue;
                    }
                    $dados = $linha['dados'];
                    if ($linha['novo_tomador']) {
                        $novo = $linha['novo_tomador'];
                        $dados['tomador_id'] = $criados[$novo['documento']];
                    }
                    $nota = $this->preparo->salvarRascunho($empresa->id, (string) Str::uuid(), $dados);
                    $nota->importacao_id = $importacao->id;
                    $nota->linha_importacao = $linha['linha'];
                    $nota->save();
                }
                return $importacao;
            });
        } catch (\Throwable $e) {
            if ($path !== null) {
                Storage::disk('local')->delete([$path, $path.'.leitura']);
            }
            throw $e;
        }
    }

    /**
     * Ajustes de uma importação, nunca de um layout. Reaplica sobre o arquivo original
     * no servidor; índices e texto são validados mesmo quando vierem da interface.
     */
    public function aplicarAjustes(array &$planilha, array $ajustes): array
    {
        if (count($ajustes) > LeitorPlanilha::MAX_LINHAS) {
            $this->falhar('Quantidade de linhas ajustadas inválida.');
        }
        $historico = [];
        $bytes = 0;
        foreach ($ajustes as $linha => $celulas) {
            if (! is_int($linha) || ! isset($planilha['linhas'][$linha]) || ! is_array($celulas) || count($celulas) > LeitorPlanilha::MAX_COLUNAS + 1) {
                $this->falhar('Uma linha ajustada não pertence à planilha lida.');
            }
            foreach ($celulas as $coluna => $valor) {
                if ($coluna === self::AJUSTE_DESCRICAO) {
                    // Descrição da nota alterada só nesta linha, quando a planilha não tem coluna de descrição.
                    if (! is_string($valor) || mb_strlen($valor) > 2000 || ! mb_check_encoding($valor, 'UTF-8') || str_contains($valor, "\0")) {
                        $this->falhar('A descrição ajustada é inválida ou tem mais de 2.000 caracteres.');
                    }
                    $bytes += strlen($valor);
                    $valor = trim($valor);
                    if ($valor !== '') {
                        $historico[$linha][$coluna] = ['coluna' => 'Descrição da nota', 'original' => '', 'ajustado' => $valor];
                        $planilha['descricoes'][$linha] = $valor;
                    }
                    continue;
                }
                if (! is_int($coluna) || ! array_key_exists($coluna, $planilha['linhas'][$linha])
                    || ! is_string($valor) || strlen($valor) > 8000 || ! mb_check_encoding($valor, 'UTF-8') || str_contains($valor, "\0")) {
                    $this->falhar('Um valor ajustado é inválido ou pertence a uma coluna inexistente.');
                }
                $bytes += strlen($valor);
                if ($bytes > LeitorPlanilha::MAX_BYTES) {
                    $this->falhar('Os ajustes excedem o limite de tamanho.');
                }
                $valor = trim($valor);
                $original = $planilha['linhas'][$linha][$coluna];
                if ($valor === $original) {
                    continue;
                }
                $historico[$linha][$coluna] = ['coluna' => $planilha['colunas'][$coluna], 'original' => $original, 'ajustado' => $valor];
                $planilha['linhas'][$linha][$coluna] = $valor;
                // Valor digitado é texto, interpretado pelo formato selecionado.
                unset($planilha['numericas'][$linha][$coluna], $planilha['formulas'][$linha][$coluna], $planilha['invalidas'][$linha][$coluna]);
            }
            if (isset($historico[$linha])) {
                ksort($historico[$linha]);
            }
        }
        return $historico;
    }

    private function validarEnderecos(array $planilha, array $enderecos): array
    {
        if (count($enderecos) > LeitorPlanilha::MAX_LINHAS) {
            $this->falhar('Quantidade de endereços inválida.');
        }
        $campos = [...EnderecoImportacaoNfse::CAMPOS, 'aviso', 'origem'];
        foreach ($enderecos as $linha => $e) {
            if (! is_int($linha) || ! isset($planilha['linhas'][$linha]) || ! is_array($e) || array_diff(array_keys($e), $campos)) {
                $this->falhar('Endereço não pertence à planilha.');
            }
            foreach ($e as $campo => $v) {
                if (! is_string($v) || mb_strlen($v) > 255 || ! mb_check_encoding($v, 'UTF-8') || str_contains($v, "\0")) {
                    $this->falhar('Campo de endereço inválido.');
                }
            }
        }
        return $enderecos;
    }

    private function novoTomador(string $documento, array $cadastro): ?array
    {
        // Endereço integral permanece no relatório. Não inventar município, CEP, número ou bairro.
        unset($cadastro['endereco_integral']);
        $cadastro = array_filter($cadastro, fn ($v) => $v !== '');
        if (isset($cadastro['cep'])) {
            $cadastro['cep'] = preg_replace('/[-\s]/', '', $cadastro['cep']);
        }
        if (isset($cadastro['uf'])) {
            $cadastro['uf'] = strtoupper($cadastro['uf']);
        }
        if (isset($cadastro['telefone'])) {
            $cadastro['telefone'] = preg_replace('/\D/', '', $cadastro['telefone']) ?: null;
        }
        $v = Validator::make($cadastro, [
            'nome' => 'required|string|max:150', 'email' => 'nullable|email|max:255', 'telefone' => ['nullable', 'regex:/^\d{10,11}$/'],
            'cep' => 'nullable|digits:8', 'logradouro' => 'nullable|string|max:255', 'numero' => 'nullable|string|max:30',
            'bairro' => 'nullable|string|max:60', 'complemento' => 'nullable|string|max:156', 'codigo_municipio_ibge' => 'nullable|regex:/^[1-9]\d{6}$/D',
            'uf' => 'nullable|in:AC,AL,AP,AM,BA,CE,DF,ES,GO,MA,MT,MS,MG,PA,PB,PR,PE,PI,RJ,RN,RS,RO,RR,SC,SP,SE,TO',
        ]);
        return $v->fails() ? null : $v->validated() + ['documento' => $documento, 'ativo' => true];
    }

    public static function normalizarValor(string $valor, string $formato): ?string
    {
        if (! preg_match('/^\h*(?:(R\$|BRL)\h*)?([\d.,]+)\h*$/iuD', trim($valor), $partes)) {
            return null;
        }
        [, $moeda, $valor] = $partes;
        if ($formato === 'auto') {
            // Sem moeda ou centavos, 1.234 pode representar milhar ou três casas decimais.
            if ($moeda === '' && preg_match('/^\d{1,3}\.\d{3}$/D', $valor)) {
                return null;
            }
            $formato = preg_match('/\.\d{1,2}$/D', $valor) ? 'decimal' : 'br';
        }
        if ($formato === 'br') {
            if (! preg_match('/^(?:\d+|\d{1,3}(?:\.\d{3})+)(?:,\d{1,2})?$/D', $valor)) {
                return null;
            }
            $valor = str_replace(',', '.', str_replace('.', '', $valor));
        } elseif ($formato !== 'decimal') {
            return null;
        }
        if (! preg_match('/^\d+(?:\.\d{1,2})?$/D', $valor)) {
            return null;
        }
        [$inteiro, $decimal] = array_pad(explode('.', $valor, 2), 2, '');
        $inteiro = ltrim($inteiro, '0') ?: '0';
        $decimal = str_pad($decimal, 2, '0');
        return strlen($inteiro) > 13 || ($inteiro === '0' && $decimal === '00') ? null : $inteiro.'.'.$decimal;
    }

    /** Formata o decimal canônico sem arredondamento ou conversão para float. */
    public static function formatarValorBr(string $valor): string
    {
        if (! preg_match('/^\d{1,18}(?:\.\d{1,2})?$/D', $valor)) {
            return $valor;
        }
        [$inteiro, $decimal] = array_pad(explode('.', $valor, 2), 2, '');
        $inteiro = preg_replace('/\B(?=(\d{3})+(?!\d))/', '.', $inteiro);

        return $inteiro.','.str_pad($decimal, 2, '0');
    }

    private function empresaHabilitada(int $empresaId): Empresa
    {
        $empresa = $this->preparo->empresa($empresaId);
        if (! Configuracao::daEmpresa($empresa)->where('habilitado_preparo', true)->exists()) {
            $this->falhar('Habilite a preparação de NFS-e para esta empresa.');
        }
        return $empresa;
    }

    private function falhar(string $mensagem): never
    {
        throw ValidationException::withMessages(['arquivo' => $mensagem]);
    }
}
