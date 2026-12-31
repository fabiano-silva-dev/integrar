<?php

namespace App\Services\EmissorVirtual;

use App\Models\Empresa;
use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\Remetente;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Servico;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Configuração assistida (seção 3.3 e 3.4 do plano): sugestões a partir do cadastro e do histórico da empresa,
 * cópia de preferências não fiscais de outra empresa e etapas calculadas por evidência.
 * Nada aqui grava a configuração: as sugestões preenchem o formulário para revisão e aceite do responsável.
 */
class AssistenteConfiguracaoEmissorVirtual
{
    /** Preferências de linguagem e interação que podem vir de outra empresa; nunca parâmetros fiscais, limites, números ou pessoas. */
    public const CAMPOS_COPIAVEIS = [
        'contexto' => 'Como a empresa costuma pedir as notas',
        'modelo_segmento' => 'Modelo de linguagem',
        'complemento_descricao' => 'Complemento da descrição',
        'aceita_audio' => 'Aceitar áudio',
        'aceita_imagem' => 'Aceitar foto de documento',
        'aceita_pdf' => 'Aceitar PDF e planilha (dados do tomador ou lista de notas)',
        'enviar_pdf_whatsapp' => 'Enviar o PDF pelo WhatsApp',
        'enviar_email_tomador' => 'Enviar a nota para o e-mail do tomador',
    ];

    public const ETAPAS = [
        'nao_configurado' => 'Não configurado',
        'em_configuracao' => 'Em configuração',
        'pronto_para_simular' => 'Pronto para simular',
        'pendente' => 'Pendências para ativar',
        'pronto_para_ativar' => 'Pronto para ativar',
        'ativo' => 'Ativo',
        'suspenso' => 'Suspenso',
    ];

    public function __construct(
        private readonly ConfiguracaoEmissorVirtual $configuracao,
        private readonly ClienteIaEmissorVirtual $ia,
        private readonly MensageiroEmissorVirtual $mensageiro,
        private readonly EventosEmissorVirtual $eventos,
    ) {}

    /**
     * Estado da empresa e passos do assistente, calculados pela prontidão (evidência), não por marcação manual.
     *
     * @return array{estado: string, rotulo: string, passos: list<array{chave: string, rotulo: string, ok: bool, ancora: string}>, proximo: ?array}
     */
    public function etapas(Empresa $empresa): array
    {
        $config = Configuracao::daEmpresa($empresa)->first();
        $prontidao = collect($this->configuracao->prontidao($empresa))->keyBy('chave');
        $ok = fn (string $chave) => (bool) ($prontidao[$chave]['ok'] ?? false);
        $passos = [
            ['chave' => 'configuracao', 'rotulo' => 'Atendimento e serviços', 'ok' => $ok('configuracao'), 'ancora' => 'ev-atendimento'],
            ['chave' => 'remetentes', 'rotulo' => 'Números autorizados', 'ok' => $ok('remetentes'), 'ancora' => 'ev-remetentes'],
            // O número é do escritório: o passo leva à tela do escritório, não a uma seção da empresa.
            ['chave' => 'canal', 'rotulo' => 'Número do escritório', 'ok' => $ok('canal'), 'ancora' => 'ev-prontidao', 'url' => route('configuracoes.emissor-virtual')],
            ['chave' => 'simulacao', 'rotulo' => 'Simulação', 'ok' => $ok('simulacao'), 'ancora' => 'ev-simulacao'],
            ['chave' => 'ativacao', 'rotulo' => 'Ativação', 'ok' => (bool) $config?->ativo, 'ancora' => 'ev-prontidao'],
        ];
        $estado = match (true) {
            $config === null => 'nao_configurado',
            (bool) $config->ativo => 'ativo',
            $config->ativado_em !== null => 'suspenso',
            ! $ok('configuracao') => 'em_configuracao',
            ! $ok('simulacao') => 'pronto_para_simular',
            $prontidao->contains('ok', false) => 'pendente',
            default => 'pronto_para_ativar',
        };
        $proximo = $estado === 'ativo' ? null : collect($passos)->first(fn ($p) => ! $p['ok']);
        if ($proximo && isset($prontidao[$proximo['chave']]['detalhe'])) {
            $proximo['detalhe'] = $prontidao[$proximo['chave']]['detalhe'];
        }

        return ['estado' => $estado, 'rotulo' => self::ETAPAS[$estado], 'passos' => $passos, 'proximo' => $proximo];
    }

    /**
     * Rascunho do contexto e dos apelidos a partir dos serviços e das descrições usadas na Central.
     * Usa IA quando houver chave e limite; senão, sugere apelidos pelo próprio cadastro.
     *
     * @return array{origem: string, contexto: ?string, aliases: list<array{alias: string, servico_id: int}>}
     */
    public function sugerir(Empresa $empresa, array $servicosPermitidos = []): array
    {
        $servicos = Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'descricao']);
        if ($servicos->isEmpty()) {
            throw ValidationException::withMessages(['sugestao' => 'Cadastre os serviços da empresa na Central antes de pedir sugestões.']);
        }
        $alvo = $servicosPermitidos ? $servicos->whereIn('id', array_map('intval', $servicosPermitidos))->values() : $servicos;
        $alvo = $alvo->isEmpty() ? $servicos : $alvo;
        $historico = $this->descricoesFrequentes($empresa);
        $resposta = null;
        if ($this->ia->disponivel()) {
            try {
                $resposta = $this->ia->sugerirConfiguracao(new Escopo((int) $empresa->empresa_operadora_id, (int) $empresa->id),
                    $this->prompt($empresa, $alvo, $historico));
            } catch (LimiteIaAtingido) {
                $resposta = null;
            }
        }
        if (is_array($resposta)) {
            $contexto = self::semDocumentos(mb_substr(trim((string) ($resposta['contexto'] ?? '')), 0, 1500));
            $aliases = $this->validarApelidos((array) ($resposta['apelidos'] ?? []), $alvo);
            if ($contexto !== '' || $aliases !== []) {
                return ['origem' => 'ia', 'contexto' => $contexto !== '' ? $contexto : null, 'aliases' => $aliases];
            }
        }

        return ['origem' => 'cadastro', 'contexto' => null, 'aliases' => $this->apelidosDoCadastro($alvo)];
    }

    /**
     * Empresas do mesmo escritório, acessíveis ao usuário, com configuração que pode servir de base.
     *
     * @return Collection<int, Configuracao>
     */
    public function origensParaCopia(Empresa $destino): Collection
    {
        // Escopos do escritório e do acesso individual às empresas se aplicam (RegistroNfse).
        return Configuracao::query()->where('empresa_id', '!=', $destino->id)->with('empresa:id,nome,razao_social')
            ->orderByDesc('ativo')->get()->filter(fn ($c) => $c->empresa !== null)->values();
    }

    /**
     * Prévia do que mudaria no formulário atual ao copiar de outra empresa; apelidos são remapeados para serviços do destino.
     *
     * @return array{origem: array{empresa_id: int, nome: string, versao: int}, campos: list<array{campo: string, rotulo: string, atual: mixed, novo: mixed}>, aliases: list<array{alias: string, servico_id: int, servico: string}>, sem_correspondencia: list<string>}
     */
    public function previaCopia(Empresa $destino, int $origemEmpresaId, array $formAtual): array
    {
        $origem = $this->origensParaCopia($destino)->firstWhere('empresa_id', $origemEmpresaId);
        if (! $origem) {
            throw ValidationException::withMessages(['copia' => 'Empresa de origem não encontrada ou sem acesso.']);
        }
        $campos = [];
        foreach (self::CAMPOS_COPIAVEIS as $campo => $rotulo) {
            $novo = $origem->{$campo};
            if ($campo === 'contexto') {
                $novo = self::semDocumentos((string) $novo);
            }
            $atual = $formAtual[$campo] ?? null;
            if ((is_bool($novo) ? (bool) $atual !== $novo : (string) $atual !== (string) $novo)) {
                $campos[] = ['campo' => $campo, 'rotulo' => $rotulo, 'atual' => $atual, 'novo' => $novo];
            }
        }
        $servicosOrigem = Servico::withoutGlobalScopes()->where('empresa_operadora_id', $origem->empresa_operadora_id)
            ->where('empresa_id', $origem->empresa_id)->get(['id', 'nome', 'codigo_tributacao_nacional'])->keyBy('id');
        $servicosDestino = Servico::daEmpresa($destino)->where('ativo', true)->get(['id', 'nome', 'codigo_tributacao_nacional']);
        $existentes = array_map(fn ($a) => mb_strtolower(trim((string) ($a['alias'] ?? ''))), (array) ($formAtual['aliases_servicos'] ?? []));
        $aliases = [];
        $semCorrespondencia = [];
        foreach ((array) $origem->aliases_servicos as $a) {
            $alias = mb_strtolower(trim((string) ($a['alias'] ?? '')));
            if ($alias === '' || in_array($alias, $existentes, true)) {
                continue;
            }
            $servicoOrigem = $servicosOrigem->get((int) ($a['servico_id'] ?? 0));
            $correspondente = $servicoOrigem ? $this->correspondente($servicoOrigem, $servicosDestino) : null;
            if ($correspondente) {
                $aliases[] = ['alias' => $alias, 'servico_id' => (int) $correspondente->id, 'servico' => $correspondente->nome];
            } else {
                $semCorrespondencia[] = $alias;
            }
        }

        return [
            'origem' => ['empresa_id' => (int) $origem->empresa_id, 'nome' => $origem->empresa->razao_social ?: $origem->empresa->nome, 'versao' => (int) $origem->versao],
            'campos' => $campos, 'aliases' => $aliases, 'sem_correspondencia' => $semCorrespondencia,
        ];
    }

    /** Mensagem de teste para um número autorizado: confirma que o atendimento alcança o celular cadastrado. */
    public function enviarTeste(Empresa $empresa, int $remetenteId): void
    {
        $remetente = Remetente::daEmpresa($empresa)->where('ativo', true)->findOrFail($remetenteId);
        $canal = Canal::withoutGlobalScopes()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->first();
        if (! $canal?->conectado()) {
            throw ValidationException::withMessages(['teste' => 'Conecte o número de atendimento do escritório antes de enviar o teste.']);
        }
        $chave = 'ev-teste-remetente:'.$remetente->id;
        if (RateLimiter::tooManyAttempts($chave, 1)) {
            throw ValidationException::withMessages(['teste' => 'Aguarde um minuto para enviar outro teste a este número.']);
        }
        RateLimiter::hit($chave, 60);
        $nome = $empresa->razao_social ?: $empresa->nome;
        $escritorio = EscritorioEmissorVirtual::nomeAtendimento((int) $empresa->empresa_operadora_id);
        $ok = $this->mensageiro->texto($canal, (string) $remetente->numero, null,
            "Teste do atendimento de notas fiscais de {$escritorio}: este número está autorizado a pedir notas de {$nome}. "
            .'Para emitir, envie o CPF/CNPJ ou o nome do seu cliente e o valor.');
        $this->eventos->registrar((int) $empresa->empresa_operadora_id, (int) $empresa->id, 'teste_enviado', ['remetente_id' => $remetente->id, 'entregue' => $ok]);
        if (! $ok) {
            throw ValidationException::withMessages(['teste' => 'Não foi possível enviar o teste. Confira a conexão do número de atendimento.']);
        }
    }

    /** @return list<string> descrições mais usadas na Central, sem números (valores, documentos, datas) */
    private function descricoesFrequentes(Empresa $empresa): array
    {
        return Nota::daEmpresa($empresa)->where('created_at', '>=', now()->subYear())->whereNotNull('descricao')
            ->latest('id')->limit(300)->pluck('descricao')
            ->map(fn ($d) => trim(preg_replace('/\s+/', ' ', preg_replace('/[\d\.\-\/,]{3,}|\d+/', '', mb_substr((string) $d, 0, 160)) ?? '') ?? ''))
            ->filter(fn ($d) => mb_strlen($d) >= 4)->countBy()->sortDesc()->keys()->take(10)->values()->all();
    }

    private function prompt(Empresa $empresa, Collection $servicos, array $historico): string
    {
        $lista = $servicos->map(fn ($s) => '- id '.$s->id.': '.$s->nome.($s->descricao && $s->descricao !== $s->nome ? ' ('.mb_substr($s->descricao, 0, 160).')' : ''))->implode("\n");

        return 'Empresa prestadora: '.mb_substr((string) ($empresa->nome ?: $empresa->razao_social), 0, 120)."\n"
            ."Serviços que podem ser pedidos pelo WhatsApp:\n{$lista}\n"
            .($historico ? "Descrições usadas nas notas recentes:\n- ".implode("\n- ", $historico)."\n" : '')
            ."\nQuem escreve no WhatsApp é a própria empresa prestadora (sócio ou funcionário autorizado), pedindo notas para os clientes dela (tomadores). "
            .'Escreva, em português, um texto curto (até 6 frases) explicando ao atendente como esta empresa costuma pedir as notas dos seus clientes '
            .'e quando usar cada serviço. Sugira também até 3 apelidos por serviço (palavras que a empresa usaria no WhatsApp ao pedir a nota). '
            .'Responda com o JSON: {"contexto": "texto", "apelidos": [{"apelido": "palavra", "servico_id": 0}]}';
    }

    /** @return list<array{alias: string, servico_id: int}> */
    private function validarApelidos(array $sugeridos, Collection $servicos): array
    {
        $ids = $servicos->pluck('id')->map(fn ($id) => (int) $id)->all();
        $vistos = [];
        $aliases = [];
        foreach ($sugeridos as $s) {
            $alias = mb_strtolower(trim((string) ($s['apelido'] ?? $s['alias'] ?? '')));
            $id = (int) ($s['servico_id'] ?? 0);
            if (mb_strlen($alias) < 2 || mb_strlen($alias) > 40 || preg_match('/\d/', $alias) || ! in_array($id, $ids, true) || isset($vistos[$alias])) {
                continue;
            }
            $vistos[$alias] = true;
            $aliases[] = ['alias' => $alias, 'servico_id' => $id];
        }

        return array_slice($aliases, 0, 30);
    }

    /** @return list<array{alias: string, servico_id: int}> */
    private function apelidosDoCadastro(Collection $servicos): array
    {
        $aliases = [];
        $vistos = [];
        foreach ($servicos as $s) {
            $nome = mb_strtolower(trim(preg_replace('/\s+/', ' ', preg_replace('/[^\pL\s]/u', ' ', (string) $s->nome) ?? '') ?? ''));
            $palavras = array_values(array_filter(explode(' ', $nome), fn ($p) => mb_strlen($p) >= 4));
            foreach (array_unique(array_filter([mb_substr($nome, 0, 40), $palavras[0] ?? null])) as $alias) {
                if (mb_strlen($alias) >= 2 && ! isset($vistos[$alias])) {
                    $vistos[$alias] = true;
                    $aliases[] = ['alias' => $alias, 'servico_id' => (int) $s->id];
                }
            }
        }

        return array_slice($aliases, 0, 30);
    }

    private function correspondente(Servico $origem, Collection $destino): ?Servico
    {
        $nome = InterpretadorMensagem::normalizar((string) $origem->nome);
        $porNome = $destino->filter(fn ($s) => InterpretadorMensagem::normalizar((string) $s->nome) === $nome);
        if ($porNome->count() === 1) {
            return $porNome->first();
        }
        $porCodigo = $origem->codigo_tributacao_nacional
            ? $destino->where('codigo_tributacao_nacional', $origem->codigo_tributacao_nacional) : collect();

        return $porCodigo->count() === 1 ? $porCodigo->first() : null;
    }

    public static function semDocumentos(string $texto): string
    {
        return trim((string) preg_replace('/\d{3}\.?\d{3}\.?\d{3}-?\d{2}|\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}/', '', $texto));
    }
}
