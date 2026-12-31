<?php

namespace App\Services\EmissorVirtual;

use App\Jobs\EmissorVirtual\EmitirSolicitacaoEmissorVirtualJob;
use App\Models\Empresa;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\Solicitacao;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Tomador;
use App\Services\Nfse\ConsultaCepNfse;
use App\Services\Nfse\ExigenciaEnderecoTomadorNfse;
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
    ) {}

    /**
     * Situação de cada linha: pronta (entra no SIM), igual (já existe nota igual; só entra se pedirem), tirada ou falta.
     *
     * @param  array{prestador: string, servico: string, servico_id: int, descricao: string, competencia: string}  $comum
     * @return list<array{numero: int, situacao: string, motivo: ?string, nome: string, valor: ?string, resumo: ?array}>
     */
    public function montar(Empresa $empresa, Configuracao $config, array $lista, array $comum): array
    {
        $documentos = array_values(array_filter(array_column($lista['itens'], 'documento')));
        $cadastro = Tomador::daEmpresa($empresa)->where('ativo', true)->whereIn('documento', $documentos)->get()->keyBy('documento');
        $exige = ExigenciaEnderecoTomadorNfse::exige(app(ExigenciaEnderecoTomadorNfse::class)->doServico($empresa, $comum['servico_id'], $comum['competencia']));
        $vistos = [];
        $linhas = [];
        foreach ($lista['itens'] as $item) {
            $linha = ['numero' => $item['numero'], 'situacao' => 'falta', 'motivo' => $item['problema'], 'nome' => $item['nome'] ?: 'Sem nome', 'valor' => $item['valor'], 'resumo' => null];
            if ($linha['motivo'] === null) {
                $tomador = $item['documento'] !== '' ? $cadastro->get($item['documento']) : $this->peloNome($empresa, $item['nome']);
                [$novo, $linha['motivo']] = $this->tomador($config, $item, $tomador, $exige);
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
            }
            $linhas[] = $linha;
        }

        return $linhas;
    }

    /** @return array{0: ?array, 1: ?string} cliente a cadastrar ou completar, e o motivo quando a linha não pode ser emitida */
    private function tomador(Configuracao $config, array $item, ?Tomador $tomador, bool $exige): array
    {
        $nomes = array_filter([$item['nome'], $item['outro_nome']]);
        if ($tomador) {
            $parecido = fn (string $n) => InterpretadorMensagem::nomeParecido($n, (string) $tomador->nome) || InterpretadorMensagem::nomeParecido((string) $tomador->nome, $n);
            if ($nomes !== [] && array_filter($nomes, $parecido) === []) {
                return [null, 'esse CPF/CNPJ está no cadastro com outro nome: '.$tomador->nome];
            }
            if (! $exige || ! $tomador->enderecoIncompleto()) {
                return [null, null];
            }
        } elseif ($item['documento'] === '') {
            return [null, 'falta o CPF/CNPJ'];
        } elseif ($item['outro_nome'] !== '' && InterpretadorMensagem::normalizar($item['outro_nome']) !== InterpretadorMensagem::normalizar($item['nome'])) {
            return [null, 'cliente novo com pagador diferente: preciso saber em nome de quem sai a nota'];
        } elseif (! InterpretadorMensagem::nomeCompleto($item['nome'])) {
            return [null, 'cliente novo: falta o nome completo'];
        }
        if (! $config->permite_cadastro_tomador) {
            return [null, $tomador ? 'o cadastro está sem endereço completo; o escritório precisa completar' : 'cliente não cadastrado; o escritório precisa cadastrar'];
        }
        $endereco = array_filter(array_intersect_key($item['endereco'], ['codigo_municipio_ibge' => true])) + ConversaEmissorVirtual::endereco($item['endereco']);
        if ($tomador) {
            $endereco = array_merge(array_filter($tomador->only(['cep', 'logradouro', 'numero', 'complemento', 'bairro', 'codigo_municipio_ibge', 'uf'])), $endereco);
        }
        if (! empty($endereco['cep']) && ExigenciaEnderecoTomadorNfse::faltantes($endereco) !== [] && ($cep = app(ConsultaCepNfse::class)->consultar((string) $endereco['cep']))) {
            $endereco += array_filter(['logradouro' => $cep['logradouro'] ?? null, 'bairro' => $cep['bairro'] ?? null,
                'codigo_municipio_ibge' => $cep['ibge'] ?? null, 'uf' => $cep['uf'] ?? null]);
        }
        $faltantes = ExigenciaEnderecoTomadorNfse::faltantes($endereco);
        if ($exige && $faltantes !== []) {
            return [null, 'falta o endereço completo do cliente'];
        }

        return [['nome' => $tomador?->nome ?? InterpretadorMensagem::nomeParaCadastro($item['nome']), 'documento' => $tomador?->documento ?? $item['documento'],
            'email' => $tomador?->email, 'endereco' => $faltantes === [] ? $endereco : [], 'atualizar_id' => $tomador?->id], null];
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
        $de = fn (string $s) => array_values(array_filter($linhas, fn ($l) => $l['situacao'] === $s));
        [$prontas, $iguais, $tiradas, $faltas] = [$de('pronta'), $de('igual'), $de('tirada'), $de('falta')];
        $valor = fn (array $l) => $l['valor'] !== null ? ' - R$ '.ConversaEmissorVirtual::moeda($l['valor']) : '';
        $t = [];
        if ($prontas !== []) {
            $t[] = '*Confira as notas da lista:*';
            array_push($t, 'Prestador: '.$comum['prestador'], 'Serviço: '.$comum['servico'], 'Descrição: '.$comum['descricao'],
                'Data: '.\Illuminate\Support\Carbon::parse($comum['competencia'])->format('d/m/Y'), '');
            foreach ($prontas as $l) {
                $t[] = $l['numero'].' - '.$l['nome'].' ('.ConversaEmissorVirtual::mascararDocumento($l['resumo']['documento']).')'.$valor($l)
                    .($l['resumo']['tomador_id'] ? '' : ' · cadastro novo').(empty($l['resumo']['nota_igual']) ? '' : ' · repete nota já existente');
            }
            array_push($t, '', '*'.self::notas(count($prontas)).' · Total: R$ '.ConversaEmissorVirtual::moeda(self::soma($prontas)).'*');
        } else {
            $t[] = 'Li a lista, mas nenhuma nota está pronta para emitir.';
        }
        foreach ($avisos as $aviso) {
            array_push($t, '', '*Atenção:* '.$aviso);
        }
        if ($iguais !== []) {
            array_push($t, '', '*Já têm nota igual neste mês e não entram:*');
            foreach ($iguais as $l) {
                $igual = $l['resumo']['nota_igual'];
                $t[] = $l['numero'].' - '.$l['nome'].$valor($l).' ('.($igual['numero'] ? 'nota nº '.$igual['numero'].', ' : '').\Illuminate\Support\Carbon::parse($igual['data'])->format('d/m/Y').')';
            }
            $t[] = 'Para emitir mesmo assim, responda *INCLUIR* e o número da linha.';
        }
        if ($faltas !== []) {
            array_push($t, '', '*Não entram agora:*');
            foreach ($faltas as $l) {
                $t[] = $l['numero'].' - '.$l['nome'].$valor($l).': '.$l['motivo'];
            }
            $t[] = 'Essas você pode pedir depois, uma por vez.';
        }
        if ($tiradas !== []) {
            array_push($t, '', 'Tiradas por você: '.implode(', ', array_column($tiradas, 'numero')).'.');
        }
        if ($prontas !== []) {
            array_push($t, '', 'Responda *SIM* para emitir '.(count($prontas) === 1 ? 'esta nota' : 'estas '.count($prontas).' notas')
                .', *TIRAR* e o número da linha para deixar alguma de fora, ou *CANCELAR*. Este resumo vale até '.$validade.'.');
        } elseif ($iguais !== [] || $tiradas !== []) {
            array_push($t, '', 'Para desistir, responda *CANCELAR*.');
        }

        return implode("\n", $t);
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
