<?php

namespace App\Services\EmissorVirtual;

use App\Jobs\EmissorVirtual\EmitirSolicitacaoEmissorVirtualJob;
use App\Models\Empresa;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\Solicitacao;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Models\User;
use App\Services\Nfse\ConsultaCepNfse;
use App\Services\Nfse\EnderecoImportacaoNfse;
use App\Services\Nfse\ExigenciaEnderecoTomadorNfse;
use App\Services\Nfse\ImportacaoPlanilha;
use App\Services\Nfse\LeitorListaNfse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lista de recebimentos (planilha, PDF ou foto, lida pelo LeitorListaNfse) que vira uma nota por linha. Um só SIM vale para as linhas mostradas como prontas.
 * Cada linha confirmada é uma solicitação própria: usa as mesmas travas da emissão individual e gera no máximo uma nota.
 */
class ListaEmissorVirtual
{
    /** Estados da solicitação que representa a lista inteira. */
    public const ESTADOS = ['lista_emitindo', 'lista_concluida'];

    public function __construct(
        private readonly NotaIgualEmissorVirtual $iguais,
        private readonly EventosEmissorVirtual $eventos,
        private readonly MensageiroEmissorVirtual $mensageiro,
        private readonly AutorizacaoEmissorVirtual $autorizacao,
    ) {}

    /**
     * Situação de cada linha: pronta (entra no SIM), igual (já existe nota igual; só entra se pedirem), tirada ou falta.
     * Cliente, cadastro e valor passam pela mesma conferência da importação da plataforma (ImportacaoPlanilha::previa).
     * "corrigir" diz qual dado o solicitante pode mandar pela conversa; null quando a linha não depende dele.
     *
     * @param  array{prestador: string, servico: string, servico_id: int, descricao: string, competencia: string}  $comum
     * @return list<array{numero: int, situacao: string, motivo: ?string, corrigir: ?string, observacao: ?string, cadastrado: bool, nome: string, valor: ?string, resumo: ?array}>
     */
    public function montar(Empresa $empresa, Configuracao $config, array $lista, array $comum): array
    {
        $itens = array_map(function (array $item) use ($empresa) {
            $item['documento'] = $item['documento'] !== '' ? $item['documento'] : (string) $this->peloNome($empresa, $item['nome'])?->documento;

            return $item;
        }, $lista['itens']);
        $cadastro = $this->cadastrados($empresa, $itens);
        $conferidas = $this->conferencia($empresa, $config, $itens, $comum);
        $exige = $this->exigeEndereco($empresa, $comum);
        $vistos = [];
        $linhas = [];
        foreach ($itens as $i => $item) {
            $tomador = $cadastro->get($item['documento']);
            $linha = ['numero' => $item['numero'], 'situacao' => 'falta', 'motivo' => $item['problema'], 'corrigir' => null, 'observacao' => null,
                'cadastrado' => $tomador !== null, 'nome' => $item['nome'] ?: 'Sem nome', 'valor' => $item['valor'], 'resumo' => null];
            $novo = null;
            if ($linha['motivo'] !== null) {
                $linha['corrigir'] = $item['problema'] === LeitorListaNfse::DOCUMENTO_INVALIDO ? 'documento' : 'valor';
            } else {
                [$novo, $linha['motivo'], $linha['corrigir'], $linha['observacao']] = $this->tomador($config, $item, $tomador, $exige, $conferidas[$i] ?? null);
            }
            if ($linha['motivo'] === null && $config->teto_valor !== null && (float) $item['valor'] > (float) $config->teto_valor) {
                $linha['motivo'] = 'o valor passa do limite para emissão pelo WhatsApp';
            }
            if ($linha['motivo'] === null) {
                $resumo = [
                    'prestador' => $comum['prestador'], 'tomador' => $tomador?->nome ?? $novo['nome'], 'documento' => $tomador?->documento ?? $novo['documento'],
                    'tomador_id' => $tomador?->id, 'novo_tomador' => $novo, 'servico' => $comum['servico'], 'servico_id' => $comum['servico_id'],
                    'descricao' => $comum['descricao'], 'competencia' => $comum['competencia'], 'valor' => $item['valor'],
                    'email' => $config->enviar_email_tomador ? $tomador?->email : null, 'versao_config' => (int) $config->versao,
                ];
                $linha['nome'] = $resumo['tomador'];
                $chave = $resumo['documento'].'|'.$resumo['valor'];
                if (in_array($item['numero'], (array) ($lista['tiradas'] ?? []), true)) {
                    $linha['situacao'] = 'tirada';
                } elseif (isset($vistos[$chave])) {
                    $linha['motivo'] = 'repete a linha '.$vistos[$chave].' (mesmo cliente e valor)';
                } else {
                    $vistos[$chave] = $item['numero'];
                    $linha['situacao'] = 'pronta';
                    if ($igual = $this->iguais->procurar($empresa, $resumo)) {
                        $resumo['nota_igual'] = $igual;
                        if (! in_array($item['numero'], (array) ($lista['incluidas'] ?? []), true)) {
                            $linha['situacao'] = 'igual';
                        }
                    }
                }
                $linha['resumo'] = $resumo;
            } elseif (in_array($item['numero'], (array) ($lista['tiradas'] ?? []), true)) {
                $linha['situacao'] = 'tirada';
            }
            $linhas[] = $linha;
        }

        return $linhas;
    }

    /** @return Collection<string, Tomador> pelo documento, inclusive inativos: a conferência diz o que fazer com eles */
    private function cadastrados(Empresa $empresa, array $itens): Collection
    {
        return Tomador::daEmpresa($empresa)->whereIn('documento', array_values(array_filter(array_column($itens, 'documento'))))->get()->keyBy('documento');
    }

    private function exigeEndereco(Empresa $empresa, array $comum): bool
    {
        return ExigenciaEnderecoTomadorNfse::exige(app(ExigenciaEnderecoTomadorNfse::class)->doServico($empresa, $comum['servico_id'], $comum['competencia']));
    }

    /**
     * A lista conferida pelo motor da importação da plataforma, sem gravar nada.
     *
     * @return array<int, array> linha da conferência pela posição do item
     */
    private function conferencia(Empresa $empresa, Configuracao $config, array $itens, array $comum): array
    {
        $enderecos = [];
        foreach ($itens as $i => $item) {
            $e = $this->enderecoDoArquivo($item);
            if ($e !== []) {
                $enderecos[$i + 2] = array_map('strval', $e) + ['aviso' => (string) ($item['endereco']['aviso'] ?? ''), 'origem' => 'planilha'];
            }
        }
        $csv = app(LeitorListaNfse::class)->csv(['itens' => array_map(fn ($i) => ['outro_nome' => '', 'endereco' => []] + $i, $itens)]);
        $tmp = tempnam(sys_get_temp_dir(), 'evlista');
        try {
            file_put_contents($tmp, $csv);
            $previa = $this->autorizacao->comoResponsavel(User::query()->findOrFail((int) $config->responsavel_id), (int) $empresa->empresa_operadora_id, (int) $empresa->id,
                fn () => app(ImportacaoPlanilha::class)->previa((int) $empresa->id, new UploadedFile($tmp, 'lista.csv', null, null, true), $comum['competencia'], null, [
                    'cabecalho' => 1, 'aba' => 0, 'delimitador' => 'ponto_virgula', 'identificacao' => 'documento', 'formato_valor' => 'br',
                    'coluna_nome' => 0, 'coluna_tomador' => 1, 'coluna_valor' => 2,
                    'servico_fixo' => (string) Servico::daEmpresa($empresa)->whereKey($comum['servico_id'])->value('codigo'),
                ], [], $enderecos));
        } finally {
            @unlink($tmp);
        }
        $linhas = [];
        foreach ($previa['linhas'] as $l) {
            $linhas[(int) $l['linha'] - 2] = $l;
        }

        return $linhas;
    }

    /** @return array{0: ?array, 1: ?string, 2: ?string, 3: ?string} cliente a cadastrar ou completar, motivo, dado a corrigir e observação */
    private function tomador(Configuracao $config, array $item, ?Tomador $tomador, bool $exige, ?array $conferida): array
    {
        if ($item['documento'] === '') {
            return [null, 'falta o CPF/CNPJ', 'documento', null];
        }
        if (! $tomador && ! InterpretadorMensagem::nomeCompleto($item['nome'])) {
            return [null, 'cliente novo: falta o nome completo', 'nome', null];
        }
        if ($conferida === null || ($conferida['erro_tomador'] ?? null) !== null) {
            $divergente = ($item['endereco']['aviso'] ?? '') !== '';

            return [null, $divergente ? 'o CEP não é da cidade informada no endereço' : Str::lcfirst(rtrim((string) ($conferida['erro_tomador'] ?? 'não consegui conferir esta linha'), '.')),
                $divergente ? 'endereco' : null, null];
        }
        $observacao = null;
        if ($tomador) {
            // Como na plataforma, vale o cadastro do CPF/CNPJ; o nome diferente aparece para quem confere.
            $nomes = array_filter([$item['nome'], $item['outro_nome']]);
            $parecido = fn (string $n) => InterpretadorMensagem::nomeParecido($n, (string) $tomador->nome) || InterpretadorMensagem::nomeParecido((string) $tomador->nome, $n);
            if ($nomes !== [] && array_filter($nomes, $parecido) === []) {
                $observacao = 'no arquivo: '.$item['nome'];
            }
            if (! $exige || ! $tomador->enderecoIncompleto()) {
                return [null, null, null, $observacao];
            }
        } elseif ($item['outro_nome'] !== '' && InterpretadorMensagem::normalizar($item['outro_nome']) !== InterpretadorMensagem::normalizar($item['nome'])) {
            $observacao = 'pagador no arquivo: '.$item['outro_nome'];
        }
        if (! $config->permite_cadastro_tomador) {
            return [null, $tomador ? 'o cadastro está sem endereço completo; o escritório precisa completar' : 'cliente não cadastrado; o escritório precisa cadastrar', null, null];
        }
        $endereco = $this->enderecoDoArquivo($item);
        if ($tomador) {
            $atual = array_filter($tomador->only(['cep', 'logradouro', 'numero', 'complemento', 'bairro', 'codigo_municipio_ibge', 'uf']));
            // O arquivo só completa o cadastro; quem corrige pela conversa decide o que vale.
            $endereco = empty($item['endereco_corrigido']) ? $atual + $endereco : array_merge($atual, $endereco);
        }
        if (! empty($endereco['cep']) && ExigenciaEnderecoTomadorNfse::faltantes($endereco) !== [] && ($cep = app(ConsultaCepNfse::class)->consultar((string) $endereco['cep']))) {
            $endereco += array_filter(['logradouro' => $cep['logradouro'] ?? null, 'bairro' => $cep['bairro'] ?? null,
                'codigo_municipio_ibge' => $cep['ibge'] ?? null, 'uf' => $cep['uf'] ?? null]);
        }
        $faltantes = ExigenciaEnderecoTomadorNfse::faltantes($endereco);
        if ($exige && $faltantes !== []) {
            return [null, count($faltantes) >= 5 ? 'falta o endereço completo do cliente' : 'falta no endereço: '.implode(', ', $faltantes), 'endereco', null];
        }

        return [['nome' => $tomador?->nome ?? InterpretadorMensagem::nomeParaCadastro($item['nome']), 'documento' => $tomador?->documento ?? $item['documento'],
            'email' => $tomador?->email, 'endereco' => $faltantes === [] ? $endereco : [], 'atualizar_id' => $tomador?->id], null, null, $observacao];
    }

    /** @return array<string, string> */
    private function enderecoDoArquivo(array $item): array
    {
        return array_filter(array_intersect_key($item['endereco'], ['codigo_municipio_ibge' => true])) + ConversaEmissorVirtual::endereco($item['endereco']);
    }

    /**
     * Endereços do arquivo completados uma vez pelo motor da importação (CEP e, no texto que ele não separa, IA).
     * Só para quem precisa: cliente novo ou com cadastro incompleto, em serviço que exige endereço.
     */
    public function completarEnderecos(Empresa $empresa, Configuracao $config, array $lista, array $comum): array
    {
        if (! empty($lista['enderecos_lidos']) || ! $config->permite_cadastro_tomador || ! $this->exigeEndereco($empresa, $comum)) {
            return $lista;
        }
        $cadastro = $this->cadastrados($empresa, $lista['itens']);
        $ler = [];
        foreach ($lista['itens'] as $i => $item) {
            $tomador = $cadastro->get($item['documento']);
            if ((! $tomador || $tomador->enderecoIncompleto()) && array_filter($item['endereco'], 'filled') !== []) {
                $ler[] = $i;
            }
        }
        $limite = microtime(true) + 45; // O que não couber no tempo aparece no resumo para o solicitante completar.
        foreach (array_chunk($ler, EnderecoImportacaoNfse::LOTE) as $lote) {
            if (microtime(true) > $limite) {
                break;
            }
            foreach ($this->lerEnderecos($empresa, array_map(fn ($i) => $lista['itens'][$i], array_combine($lote, $lote))) as $i => $endereco) {
                $lista['itens'][$i]['endereco'] = $endereco;
            }
        }

        return ['enderecos_lidos' => true] + $lista;
    }

    /** @param array<int, array> $itens no máximo EnderecoImportacaoNfse::LOTE */
    private function lerEnderecos(Empresa $empresa, array $itens): array
    {
        $motor = app(EnderecoImportacaoNfse::class);
        $linhas = array_map(function (array $item) use ($motor) {
            $texto = (string) ($item['endereco']['texto'] ?? '');

            return ['texto' => $texto, 'documento' => $item['documento'], 'campos' => $motor->local($texto,
                array_intersect_key($item['endereco'], array_flip(EnderecoImportacaoNfse::CAMPOS)) + ['municipio' => (string) ($item['endereco']['cidade'] ?? '')])];
        }, $itens);

        return array_map(fn (array $e) => array_filter(array_intersect_key($e, array_flip(EnderecoImportacaoNfse::CAMPOS)) + ['cidade' => $e['municipio'],
            // Consulta de CEP fora do ar não reprova a linha; CEP de outra cidade, sim.
            'aviso' => str_starts_with($e['aviso'], 'CEP diverge') ? $e['aviso'] : ''], 'filled'), $motor->completar((int) $empresa->empresa_operadora_id, $linhas));
    }

    /**
     * Aplica uma correção enviada pela conversa.
     *
     * @param  array{numero: int, campo: string, valor: mixed}  $c
     * @return ?string motivo quando a correção não foi aceita
     */
    public function corrigir(Empresa $empresa, array &$lista, array $c): ?string
    {
        $i = array_search($c['numero'], array_column($lista['itens'], 'numero'), true);
        if ($i === false) {
            return 'A lista não tem a linha '.$c['numero'].'.';
        }
        $item = $lista['itens'][$i];
        if ($c['campo'] === 'documento') {
            if (! LeitorListaNfse::documentoValido($c['valor'])) {
                return 'O CPF/CNPJ enviado para a linha '.$c['numero'].' não é válido. Confira os números.';
            }
            $item['documento'] = $c['valor'];
            $item['problema'] = $item['problema'] === LeitorListaNfse::NAO_CONFERIDA ? $item['problema'] : LeitorListaNfse::problema($item['documento'], $item['valor']);
        } elseif ($c['campo'] === 'valor') {
            $item['valor'] = $c['valor'];
            $item['problema'] = LeitorListaNfse::problema($item['documento'], $item['valor']);
        } elseif ($c['campo'] === 'nome') {
            [$item['nome'], $item['outro_nome']] = [$c['valor'], ''];
        } else {
            $tomador = $item['documento'] !== '' ? $this->cadastrados($empresa, [$item])->get($item['documento']) : null;
            if ($tomador && ! $tomador->enderecoIncompleto()) {
                return $tomador->nome.' já tem endereço completo no cadastro, e a nota usa esse endereço. Para mudar o cadastro, fale com o escritório.';
            }
            $novo = $this->lerEnderecos($empresa, [['documento' => $item['documento'], 'endereco' => $c['valor']]])[0];
            if (array_diff(array_keys($novo), ['aviso']) === []) {
                return 'Não consegui entender o endereço da linha '.$c['numero'].'. Envie rua, número, bairro, cidade, UF e CEP.';
            }
            // Um endereço inteiro substitui o do arquivo; um dado solto só completa ou troca aquele campo.
            $anterior = isset($c['valor']['texto']) ? [] : array_diff_key($item['endereco'], ['texto' => 1, 'aviso' => 1]);
            $item['endereco'] = array_merge($anterior, $novo);
            $item['endereco_corrigido'] = true;
        }
        $lista['itens'][$i] = $item;

        return null;
    }

    /**
     * "2 valor 350", "3 CPF 529...", "1 Rua das Flores, 120, Centro, Santa Maria - RS, 97010-000", uma ou várias por mensagem.
     *
     * @return list<array{numero: int, campo: string, valor: mixed}>|null null quando a mensagem é outra coisa
     */
    public function correcoes(string $texto): ?array
    {
        $partes = [];
        foreach (preg_split('/\R+/u', trim($texto)) ?: [] as $linha) {
            $linha = trim(preg_replace('/\s+/u', ' ', $linha) ?? $linha);
            // "o valor da 2 é 350" vira "2 valor 350".
            $linha = preg_replace('/^(?:o |a )?(valor|cpf|cnpj|nome|endere[cç]o|cep|bairro|n[uú]mero|cidade) d[ao] (?:linha |nota )?(\d{1,3})(?:\s*[:=]|\s+(?:é|eh|para))?\s+/iu', '$2 $1 ', $linha) ?? $linha;
            if (preg_match('/^(?:(?:corrig\w*|n?a|o) )*(?:(?:linha|nota) )?(\d{1,3})(?:\s*[-–:)]\s*|\s+)(\S.*)$/iu', $linha, $m)) {
                $partes[] = [(int) $m[1], $m[2]];
            } elseif ($partes !== [] && $linha !== '') {
                $partes[count($partes) - 1][1] .= ', '.$linha; // Endereço enviado em mais de uma linha.
            } else {
                return null;
            }
        }
        $correcoes = [];
        foreach ($partes as [$numero, $dado]) {
            $lido = $this->dadoCorrigido($dado);
            if ($lido === null) {
                return null;
            }
            $correcoes[] = ['numero' => $numero] + $lido;
        }

        return $correcoes === [] ? null : $correcoes;
    }

    /** @return array{campo: string, valor: mixed}|null */
    private function dadoCorrigido(string $dado): ?array
    {
        $dado = trim((string) preg_replace('/^(?:(?:é|eh|coloc\w*|mud\w*|troc\w*|alter\w*|corrig\w*|para|o|a)\s+)+/iu', '', $dado), " .,;");
        $endereco = fn (array $campos) => ['campo' => 'endereco', 'valor' => $campos];
        $de = '\s*(?::|=|é\s|eh\s|para\s|de\s)?\s*';
        if (preg_match('/^(valor'.$de.')?(r\$\s*)?(\d[\d.,]*)(\s*reais)?$/iu', $dado, $m)
            && (($m[1] ?? '') !== '' || ($m[2] ?? '') !== '' || ($m[4] ?? '') !== '' || preg_match('/,\d{2}$/D', $m[3]))) {
            $valor = ImportacaoPlanilha::normalizarValor($m[3], 'br') ?? ImportacaoPlanilha::normalizarValor($m[3], 'auto');

            return $valor === null ? null : ['campo' => 'valor', 'valor' => $valor];
        }
        if (preg_match('/^(?:(?:cpf\/cnpj|cpf|cnpj|documento)'.$de.')?([\d.\/\s-]+)$/iu', $dado, $m)) {
            $digitos = (string) preg_replace('/\D/', '', $m[1]);
            if (in_array(strlen($digitos), [11, 14], true)) {
                return ['campo' => 'documento', 'valor' => $digitos];
            }
        }
        if (preg_match('/^nome(?: completo)?'.$de.'(\pL[^\d?]{2,149})$/iu', $dado, $m)) {
            return ['campo' => 'nome', 'valor' => trim($m[1])];
        }
        if (preg_match('/^(?:cep'.$de.')?(\d{2}\.?\d{3}-?\d{3})$/iu', $dado, $m)) {
            return $endereco(['cep' => (string) preg_replace('/\D/', '', $m[1])]);
        }
        if (preg_match('/^(?:n[uú]mero|n[º°o.])'.$de.'(\d{1,6}\s?[a-z]?|s\/?n)$/iu', $dado, $m)) {
            return $endereco(['numero' => mb_strtoupper($m[1])]);
        }
        if (preg_match('/^bairro'.$de.'(\pL[^,?]{1,59})$/iu', $dado, $m)) {
            return $endereco(['bairro' => trim($m[1])]);
        }
        if (preg_match('/^cidade'.$de.'(\pL[^,?\/]*?)\s*[,\/-]\s*([a-z]{2})$/iu', $dado, $m)) {
            return $endereco(['municipio' => trim($m[1]), 'uf' => mb_strtoupper($m[2])]);
        }
        $texto = trim((string) preg_replace('/^endere[cç]o'.$de.'/iu', '', $dado));
        if (! str_contains($texto, '?') && mb_strlen($texto) <= 400 && preg_match('/\pL{3}/u', $texto)
            && ($texto !== $dado || app(InterpretadorMensagem::class)->comecaComLogradouro($texto) || preg_match('/\d{5}-?\d{3}\s*$/', $texto))) {
            return $endereco(['texto' => $texto]);
        }

        return null;
    }

    /** Linha sem CPF/CNPJ: só vale o nome idêntico ao de um único cliente. */
    private function peloNome(Empresa $empresa, string $nome): ?Tomador
    {
        if ($nome === '') {
            return null;
        }
        $iguais = Tomador::daEmpresa($empresa)->where('ativo', true)->orderBy('id')->limit(5000)->get(['id', 'nome'])
            ->filter(fn (Tomador $t) => InterpretadorMensagem::normalizar((string) $t->nome) === InterpretadorMensagem::normalizar($nome));

        return $iguais->count() === 1 ? Tomador::daEmpresa($empresa)->find($iguais->first()->id) : null;
    }

    /** @param list<array> $linhas */
    public function textoResumo(array $comum, array $linhas, array $avisos, string $validade): string
    {
        $de = fn (callable $filtro) => array_values(array_filter($linhas, $filtro));
        [$prontas, $iguais, $tiradas] = array_map(fn ($s) => $de(fn ($l) => $l['situacao'] === $s), ['pronta', 'igual', 'tirada']);
        $corrigir = $de(fn ($l) => $l['situacao'] === 'falta' && $l['corrigir'] !== null);
        $fora = $de(fn ($l) => $l['situacao'] === 'falta' && $l['corrigir'] === null);
        $valor = fn (array $l) => $l['valor'] !== null ? ' - R$ '.ConversaEmissorVirtual::moeda($l['valor']) : '';
        $t = [];
        if ($prontas !== []) {
            $t[] = '*Confira as notas da lista:*';
            array_push($t, 'Prestador: '.$comum['prestador'], 'Serviço: '.$comum['servico'], 'Descrição: '.$comum['descricao'],
                'Data: '.\Illuminate\Support\Carbon::parse($comum['competencia'])->format('d/m/Y'), '');
            foreach ($prontas as $l) {
                $t[] = $l['numero'].' - '.$l['nome'].' ('.ConversaEmissorVirtual::mascararDocumento($l['resumo']['documento']).')'.$valor($l)
                    .($l['resumo']['tomador_id'] ? '' : ' · cadastro novo').(empty($l['resumo']['nota_igual']) ? '' : ' · repete nota já existente')
                    .($l['observacao'] !== null ? ' · '.$l['observacao'] : '');
            }
            array_push($t, '', '*'.self::notas(count($prontas)).' · Total: R$ '.ConversaEmissorVirtual::moeda(self::soma($prontas)).'*');
        } else {
            array_push($t, 'Li a lista, mas nenhuma nota está pronta para emitir.', 'Prestador: '.$comum['prestador']);
        }
        foreach ($avisos as $aviso) {
            array_push($t, '', '*Atenção:* '.$aviso);
        }
        if ($corrigir !== []) {
            array_push($t, '', '*Precisam de correção:*');
            foreach ($corrigir as $l) {
                $t[] = $l['numero'].' - '.$l['nome'].$valor($l).': '.$l['motivo'];
            }
            array_push($t, 'Envie o número da linha e o dado. Exemplo:', ...self::exemplos($corrigir));
        }
        if ($iguais !== []) {
            array_push($t, '', '*Já têm nota igual neste mês e não entram:*');
            foreach ($iguais as $l) {
                $igual = $l['resumo']['nota_igual'];
                $t[] = $l['numero'].' - '.$l['nome'].$valor($l).' ('.($igual['numero'] ? 'nota nº '.$igual['numero'].', ' : '').\Illuminate\Support\Carbon::parse($igual['data'])->format('d/m/Y').')';
            }
            $t[] = 'Para emitir mesmo assim, responda *INCLUIR* e o número da linha.';
        }
        if ($fora !== []) {
            array_push($t, '', '*Não entram:*');
            foreach ($fora as $l) {
                $t[] = $l['numero'].' - '.$l['nome'].$valor($l).': '.$l['motivo'];
            }
        }
        if ($tiradas !== []) {
            array_push($t, '', 'Tiradas por você: '.implode(', ', array_column($tiradas, 'numero')).'.');
        }
        if ($prontas !== []) {
            array_push($t, '', 'Responda *SIM* para emitir '.(count($prontas) === 1 ? 'esta nota' : 'estas '.count($prontas).' notas')
                .', *TIRAR* e o número da linha para deixar alguma de fora, ou *CANCELAR*.'
                .($corrigir === [] ? ' Para mudar um valor, envie, por exemplo, *'.$prontas[0]['numero'].' valor 350,00*.' : '').' Este resumo vale até '.$validade.'.');
        } elseif ($corrigir !== [] || $iguais !== [] || $tiradas !== []) {
            array_push($t, '', 'Para desistir, responda *CANCELAR*.');
        }

        return implode("\n", $t);
    }

    /** Um exemplo para cada tipo de correção que a lista pede. @return list<string> */
    private static function exemplos(array $corrigir): array
    {
        $modelos = ['endereco' => 'Rua das Flores, 120, Centro, Santa Maria - RS, 97010-000', 'documento' => 'CPF 000.000.000-00', 'valor' => 'valor 350,00', 'nome' => 'nome Maria da Silva Souza'];

        return array_values(array_map(fn ($l) => '*'.$l['numero'].' '.$modelos[$l['corrigir']].'*', collect($corrigir)->unique('corrigir')->all()));
    }

    /** "tirar 3 e 5", "incluir a 2": devolve a ação e os números das linhas. */
    public function ajuste(string $texto): ?array
    {
        $n = InterpretadorMensagem::normalizar($texto);
        if (! preg_match('/^(?:pode )?(tir\w*|retir\w*|remov\w*|exclu\w*|sem|inclu\w*)\s+(?:(?:as?|os?|linhas?|notas?|numeros?|n)\s+)*(\d{1,3}(?:\s*(?:,|e|, e)\s*(?:as?\s+|os?\s+)?\d{1,3})*)$/', $n, $m)) {
            return null;
        }
        preg_match_all('/\d+/', $m[2], $numeros);

        return ['acao' => str_starts_with($m[1], 'inclu') ? 'incluir' : 'tirar', 'numeros' => array_values(array_unique(array_map('intval', $numeros[0])))];
    }

    /** Cria uma solicitação confirmada por linha pronta. Chamar dentro da transação que muda o estado da lista. */
    public function criarSolicitacoes(Solicitacao $lista): void
    {
        foreach ((array) $lista->resumo['itens'] as $item) {
            $uuid = (string) Str::uuid();
            $hash = hash('sha256', json_encode([$uuid, 1, $item['resumo']], JSON_THROW_ON_ERROR));
            $s = (new Solicitacao)->forceFill([
                ...$lista->only(['empresa_operadora_id', 'empresa_id', 'canal_id', 'remetente_numero', 'remetente_id', 'responsavel_id', 'versao_acesso', 'versao_config', 'expira_em', 'confirmada_em']),
                'uuid' => $uuid, 'estado' => 'confirmada', 'versao' => 1, 'simulacao' => false, 'intencao' => (string) Str::uuid(),
                'dados' => ['lista_id' => (int) $lista->id, 'lista_numero' => (int) $item['numero']],
                'resumo' => $item['resumo'], 'resumo_hash' => $hash, 'resumo_versao' => 1, 'confirmada_hash' => $hash,
            ]);
            $s->save();
            $this->eventos->registrar((int) $s->empresa_operadora_id, (int) $s->empresa_id, 'confirmada', ['lista_id' => (int) $lista->id, 'hash' => $hash,
                ...(empty($item['resumo']['nota_igual']) ? [] : ['notas_iguais' => $item['resumo']['nota_igual']['ids']])], $s->id, null);
        }
    }

    /** Uma nota por vez: começa a próxima linha ou, quando não há mais, avisa o resultado da lista. */
    public function avancar(int $listaId): void
    {
        $proxima = null;
        $concluida = DB::transaction(function () use ($listaId, &$proxima) {
            $lista = Solicitacao::withoutGlobalScopes()->lockForUpdate()->find($listaId);
            if (! $lista || $lista->estado !== 'lista_emitindo') {
                return null;
            }
            $itens = $this->itens($lista);
            if ($itens->contains('estado', 'emitindo')) {
                return null;
            }
            $proxima = $itens->firstWhere('estado', 'confirmada');
            if ($proxima) {
                return null;
            }
            $lista->forceFill(['estado' => 'lista_concluida'])->save();
            $this->eventos->registrar((int) $lista->empresa_operadora_id, (int) $lista->empresa_id, 'lista_concluida', $itens->countBy('estado')->all(), $lista->id, null);

            return $lista;
        });
        if ($proxima) {
            EmitirSolicitacaoEmissorVirtualJob::dispatch((int) $proxima->id)->afterCommit();
        } elseif ($concluida && $this->itens($concluida)->contains(fn ($s) => $s->estado !== 'rascunho_criado')) {
            // Só rascunhos: o "encaminhado ao escritório" da confirmação já disse tudo.
            $this->mensageiro->avisar($concluida, $this->textoResultado($concluida));
        }
    }

    /** @return Collection<int, Solicitacao> */
    private function itens(Solicitacao $lista): Collection
    {
        return Solicitacao::withoutGlobalScopes()->where('empresa_operadora_id', $lista->empresa_operadora_id)
            ->where('empresa_id', $lista->empresa_id)->where('remetente_numero', $lista->remetente_numero)
            ->where('id', '>', $lista->id)->where('dados->lista_id', (int) $lista->id)->orderBy('id')->get();
    }

    /** Resultado final ou andamento, para o aviso e para quem pergunta a situação. */
    public function textoResultado(Solicitacao $lista): string
    {
        $itens = $this->itens($lista);
        $emitidas = $itens->where('estado', 'emitida');
        $notas = Nota::withoutGlobalScopes()->where('empresa_operadora_id', $lista->empresa_operadora_id)->where('empresa_id', $lista->empresa_id)
            ->whereIn('id', $emitidas->pluck('nota_id')->filter())->get()->keyBy('id');
        $linha = fn (Solicitacao $s) => $s->dados['lista_numero'].' - '.($s->resumo['tomador'] ?? 'cliente').' - R$ '.ConversaEmissorVirtual::moeda($s->resumo['valor'] ?? 0);
        $soma = $emitidas->sum(fn ($s) => (int) round((float) ($s->resumo['valor'] ?? 0) * 100)) / 100;
        $t = ['*Lista '.($lista->estado === 'lista_concluida' ? 'concluída' : 'em andamento').':* '.$emitidas->count().' de '.self::notas($itens->count())
            .($emitidas->count() === 1 ? ' emitida' : ' emitidas').', R$ '.ConversaEmissorVirtual::moeda($soma).'.'];
        foreach ($emitidas as $s) {
            $numero = $notas->has($s->nota_id) ? ConsultaNotasEmissorVirtual::numero($notas[$s->nota_id]) : null;
            $t[] = $linha($s).($numero ? ' - nº '.$numero : '');
        }
        foreach ([
            '*Encaminhadas ao escritório para emissão:*' => ['rascunho_criado'],
            '*Em emissão:*' => ['confirmada', 'emitindo'],
            '*Sem confirmação do sistema da nota.* O escritório vai conferir; não peça de novo:' => ['incerta'],
            '*Não emitidas.* O escritório vai verificar:' => ['pendente', 'rejeitada', 'falha'],
        ] as $titulo => $estados) {
            $grupo = $itens->whereIn('estado', $estados);
            if ($grupo->isNotEmpty()) {
                array_push($t, '', $titulo, ...$grupo->map(fn ($s) => $linha($s).($s->erro === 'nota_igual_posterior' ? ' (surgiu outra nota igual)' : ''))->values()->all());
            }
        }

        return implode("\n", $t);
    }

    /** @param list<array> $linhas */
    public static function soma(array $linhas): string
    {
        return number_format(array_sum(array_map(fn ($l) => (int) round((float) $l['valor'] * 100), $linhas)) / 100, 2, '.', '');
    }

    public static function notas(int $n): string
    {
        return $n.($n === 1 ? ' nota' : ' notas');
    }
}
