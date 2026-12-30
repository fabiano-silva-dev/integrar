<?php

namespace App\Services\EmissorVirtual;

use App\Models\Empresa;
use App\Models\EmissorVirtual\ConsumoIa;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\Escritorio;
use App\Models\EmissorVirtual\Remetente;
use App\Models\EmpresasOperadora;
use App\Services\OperadoraContext;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Visão do escritório (organização cliente da plataforma): ele é dono do número de atendimento e atende,
 * por esse número, as empresas clientes dele. Quem escreve é a empresa emissora (sócio ou funcionário
 * autorizado), pedindo notas para os clientes dela (tomadores).
 */
class EscritorioEmissorVirtual
{
    public function __construct(
        private readonly CanalEmissorVirtual $canais,
        private readonly ConfiguracaoEmissorVirtual $configuracao,
        private readonly AssistenteConfiguracaoEmissorVirtual $assistente,
        private readonly EventosEmissorVirtual $eventos,
    ) {}

    /**
     * Apresentação do atendimento, editável pelo escritório: é a resposta inteira a "oi" (o sistema não acrescenta
     * nada) e cumprimenta quando o pedido chega direto. {cumprimento} segue o horário.
     */
    public const APRESENTACAO_PADRAO = self::APRESENTACAO_CURTA."\n".self::CONVITE;

    /** Apresentação padrão sem o convite, para o pedido que chega já na primeira mensagem. */
    private const APRESENTACAO_CURTA = '{cumprimento}! Aqui é o Emissor Virtual de {escritorio}.';

    /** Parte do texto padrão; sozinho, responde a "oi" ou "sim" sem pedido no meio da conversa. */
    public const CONVITE = 'Aguardo as informações do seu cliente para emitirmos a nota fiscal.';

    /** Acrescentado à mensagem não entendida no lugar da lista de funções, que só aparece quando pedem ajuda. */
    public const DICA_AJUDA = 'Para ver o que posso fazer, envie *ajuda*.';

    /** Resposta a "quero falar com alguém"; o sistema acrescenta até quando as respostas automáticas ficam pausadas. */
    public const HUMANO_PADRAO = 'Pronto, avisei a equipe de {escritorio}. Uma pessoa vai continuar a conversa por aqui. Se for urgente, ligue para {telefone}.';

    /** Resposta a uma mensagem fora do assunto; o sistema acrescenta a lista do que o atendimento faz. */
    public const NAO_ENTENDI_PADRAO = 'Não entendi a mensagem. Se precisar de ajuda, ligue para {telefone} e fale com a equipe de {escritorio}.';

    /** Resposta à despedida ("obrigado, seria isso"), que encerra o atendimento. */
    public const ENCERRAMENTO_PADRAO = 'Por nada! Quando precisar, é só mandar uma mensagem.';

    public const TAMANHO_MENSAGEM = 600;

    private const COLUNAS = ['saudacao' => 'mensagem_saudacao', 'humano' => 'mensagem_humano', 'nao_entendi' => 'mensagem_nao_entendi', 'encerramento' => 'mensagem_encerramento'];

    private const PADROES = ['saudacao' => self::APRESENTACAO_PADRAO, 'humano' => self::HUMANO_PADRAO, 'nao_entendi' => self::NAO_ENTENDI_PADRAO, 'encerramento' => self::ENCERRAMENTO_PADRAO];

    /** Apresentação com {cumprimento}, {escritorio} e {nome} (quem escreveu) preenchidos. */
    /** Com o pedido já na mensagem, a apresentação sai sem o convite a enviar os dados; o resto do texto vai como escrito. */
    public static function apresentacao(int $operadoraId, string $nome = '', ?string $cumprimento = null, bool $comPedido = false): string
    {
        $proprio = trim((string) Escritorio::query()->where('empresa_operadora_id', $operadoraId)->value(self::COLUNAS['saudacao']));
        if ($comPedido && $proprio === '') {
            return self::preencher(self::APRESENTACAO_CURTA, self::nomeAtendimento($operadoraId), $nome, self::telefoneContato($operadoraId), $cumprimento);
        }

        $texto = self::texto($operadoraId, 'saudacao', $nome, $cumprimento);

        return $comPedido ? self::semConvite($texto) : $texto;
    }

    /** "Aqui é o Emissor, aguardo as informações para emitir a nota." vira "Aqui é o Emissor.": os dados já chegaram. */
    private static function semConvite(string $texto): string
    {
        $convite = '(?:e\s+)?(?:já\s+)?(?:eu\s+)?(?:aguardo|aguardamos|aguardando|fic(?:o|amos)\s+(?:no\s+aguardo|aguardando)|(?:me\s+)?(?:envie|mande|informe)|pode\s+(?:me\s+)?(?:enviar|mandar|informar))\b(?![^.!?\n]*\bajuda\b)[^.!?\n]*';
        $limpo = preg_replace(['/\s*[,;]\s*'.$convite.'[.!?]?/iu', '/(^|[.!?\n])\s*'.$convite.'[.!?]?/iu'], ['.', '$1'], $texto) ?? $texto;

        return trim($limpo, " \t\n.") !== '' ? trim($limpo) : $texto;
    }

    /** Texto do escritório (saudacao, humano, nao_entendi ou encerramento) com as variáveis preenchidas; vazio usa o padrão. */
    public static function texto(int $operadoraId, string $tipo, string $nome = '', ?string $cumprimento = null): string
    {
        $modelo = trim((string) Escritorio::query()->where('empresa_operadora_id', $operadoraId)->value(self::COLUNAS[$tipo]));

        return self::preencher($modelo !== '' ? $modelo : self::PADROES[$tipo], self::nomeAtendimento($operadoraId), $nome, self::telefoneContato($operadoraId), $cumprimento);
    }

    /**
     * "Bom dia", "Boa tarde" ou "Boa noite": o que a pessoa usou ao cumprimentar ou, sem isso, o do horário
     * (das 5 h ao meio-dia, bom dia; até as 18 h, boa tarde; depois, boa noite).
     */
    public static function cumprimento(string $texto = '', ?\Carbon\CarbonInterface $agora = null): string
    {
        if (preg_match('/\b(bom dia|boa tarde|boa noite)\b/', InterpretadorMensagem::normalizar($texto), $m)) {
            return ucfirst($m[1]);
        }
        $hora = (int) ($agora ?? now())->copy()->setTimezone(config('app.timezone'))->format('G');

        return match (true) {
            $hora >= 5 && $hora < 12 => 'Bom dia',
            $hora >= 12 && $hora < 18 => 'Boa tarde',
            default => 'Boa noite',
        };
    }

    /** Telefone para o solicitante ligar; sem o do Emissor Virtual, o do cadastro do escritório. */
    public static function telefoneContato(int $operadoraId): string
    {
        $telefone = trim((string) Escritorio::query()->where('empresa_operadora_id', $operadoraId)->value('telefone_contato'));

        return $telefone !== '' ? $telefone : trim((string) EmpresasOperadora::query()->whereKey($operadoraId)->value('telefone'));
    }

    /** Resposta a um cumprimento no início da conversa: só a apresentação do escritório, sem lista de funções. */
    public static function saudacao(int $operadoraId, string $nome = '', ?string $cumprimento = null): string
    {
        return self::apresentacao($operadoraId, $nome, $cumprimento);
    }

    public static function preencher(string $modelo, string $escritorio, string $nome, string $telefone = '', ?string $cumprimento = null): string
    {
        if (trim($telefone) === '') {
            // Sem telefone cadastrado, sai a frase que o cita, em vez de "ligue para ." no WhatsApp.
            $modelo = (string) preg_replace('/[^.!?\n]*\{telefone\}[^.!?\n]*[.!?]?/u', '', $modelo);
        }
        $texto = strtr($modelo, ['{escritorio}' => $escritorio, '{nome}' => trim($nome), '{telefone}' => trim($telefone),
            '{cumprimento}' => $cumprimento ?? (str_contains($modelo, '{cumprimento}') ? self::cumprimento() : '')]);

        // Sem nome conhecido, "Olá, {nome}!" vira "Olá!".
        return trim((string) preg_replace(['/[ \t]*,[ \t]*([!.?])/u', '/[ \t]{2,}/u'], ['$1', ' '], $texto));
    }

    /** Nome que assina as mensagens do atendimento; sem preferência, o nome do escritório. */
    public static function nomeAtendimento(int $operadoraId): string
    {
        $nome = trim((string) Escritorio::query()->where('empresa_operadora_id', $operadoraId)->value('nome_atendimento'));
        if ($nome !== '') {
            return $nome;
        }
        $operadora = EmpresasOperadora::query()->find($operadoraId, ['nome_fantasia', 'razao_social']);

        return trim((string) ($operadora?->nome_fantasia ?: $operadora?->razao_social)) ?: 'escritório';
    }

    public function preferencias(): array
    {
        $operadora = OperadoraContext::requireId();

        $preferencia = Escritorio::query()->where('empresa_operadora_id', $operadora)->first();

        // Os textos vêm preenchidos com o que o atendimento usa hoje, para editar a partir dele.
        return [
            'nome_atendimento' => (string) $preferencia?->nome_atendimento,
            'mensagem_saudacao' => (string) ($preferencia?->mensagem_saudacao ?: self::APRESENTACAO_PADRAO),
            'mensagem_humano' => (string) ($preferencia?->mensagem_humano ?: self::HUMANO_PADRAO),
            'mensagem_nao_entendi' => (string) ($preferencia?->mensagem_nao_entendi ?: self::NAO_ENTENDI_PADRAO),
            'mensagem_encerramento' => (string) ($preferencia?->mensagem_encerramento ?: self::ENCERRAMENTO_PADRAO),
            'telefone_contato' => (string) ($preferencia?->telefone_contato ?: EmpresasOperadora::query()->whereKey($operadora)->value('telefone')),
        ];
    }

    /** @param array{saudacao?: ?string, humano?: ?string, nao_entendi?: ?string, encerramento?: ?string} $textos */
    public function salvarMensagens(array $textos, ?string $telefone = null): void
    {
        abort_unless($this->canais->podeAdministrar(), 403);
        $operadora = OperadoraContext::requireId();
        $campos = ['saudacao' => 'mensagemSaudacao', 'humano' => 'mensagemHumano', 'nao_entendi' => 'mensagemNaoEntendi', 'encerramento' => 'mensagemEncerramento'];
        $valores = [];
        $erros = [];
        foreach (self::COLUNAS as $tipo => $coluna) {
            $texto = trim(str_replace("\r\n", "\n", (string) ($textos[$tipo] ?? '')));
            if (mb_strlen($texto) > self::TAMANHO_MENSAGEM) {
                $erros[$campos[$tipo]] = 'Use até '.self::TAMANHO_MENSAGEM.' caracteres.';
            }
            // Igual ao padrão ou vazio: guarda-se nada, e uma melhoria futura do texto padrão chega ao escritório.
            $valores[$coluna] = $texto === '' || $texto === self::PADROES[$tipo] ? null : $texto;
        }
        $telefone = trim(preg_replace('/\s+/', ' ', (string) $telefone) ?? '');
        $digitos = strlen((string) preg_replace('/\D+/', '', $telefone));
        if ($telefone !== '' && ($digitos < 10 || $digitos > 13 || mb_strlen($telefone) > 30 || preg_match('/[^\d\s()+.-]/', $telefone))) {
            $erros['telefoneContato'] = 'Informe o telefone com DDD. Exemplo: (55) 3222-1234.';
        }
        if ($erros) {
            throw ValidationException::withMessages($erros);
        }
        Escritorio::query()->updateOrCreate(['empresa_operadora_id' => $operadora], $valores + [
            // A antiga "abertura" deixou de existir: o cumprimento é a própria apresentação, só no início da conversa.
            'mensagem_abertura' => null,
            'telefone_contato' => $telefone !== '' ? $telefone : null,
            'atualizado_por' => auth()->id(),
        ]);
        $this->eventos->registrar($operadora, null, 'escritorio_atualizado', ['campo' => 'mensagens']);
    }

    public function salvarNome(?string $nome): void
    {
        abort_unless($this->canais->podeAdministrar(), 403);
        $operadora = OperadoraContext::requireId();
        $nome = trim(preg_replace('/\s+/', ' ', (string) $nome) ?? '');
        if (mb_strlen($nome) > 80) {
            throw ValidationException::withMessages(['nomeAtendimento' => 'Use até 80 caracteres.']);
        }
        if (preg_match('/\d{3}\.?\d{3}\.?\d{3}-?\d{2}|\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}/', $nome)) {
            throw ValidationException::withMessages(['nomeAtendimento' => 'Não coloque CPF ou CNPJ no nome do atendimento.']);
        }
        Escritorio::query()->updateOrCreate(['empresa_operadora_id' => $operadora], ['nome_atendimento' => $nome !== '' ? $nome : null, 'atualizado_por' => auth()->id()]);
        $this->eventos->registrar($operadora, null, 'escritorio_atualizado', ['campo' => 'nome_atendimento']);
    }

    /** Modo liberado pela plataforma e uso de IA de hoje: só leitura para o escritório. */
    public function situacaoPlataforma(): array
    {
        $operadora = OperadoraContext::requireId();
        $modo = LiberacaoEmissorVirtual::modo($operadora);

        return [
            'modo' => $modo, 'rotulo' => LiberacaoEmissorVirtual::MODOS[$modo],
            'limite_ia' => LiberacaoEmissorVirtual::limiteIaDiario($operadora),
            'uso_ia_hoje' => ConsumoIa::withoutGlobalScopes()->where('empresa_operadora_id', $operadora)->where('created_at', '>=', now()->startOfDay())->count(),
        ];
    }

    /**
     * Empresas clientes que usam (ou começaram a configurar) o Emissor Virtual, com o estado do passo a passo.
     *
     * @return Collection<int, array{empresa: Empresa, etapas: array, numeros: int, ativo: bool}>
     */
    public function empresas(): Collection
    {
        // Escopos do escritório e do acesso às empresas se aplicam (RegistroNfse); a tela exige acesso integral.
        $configs = Configuracao::query()->with('empresa')->get()->filter(fn ($c) => $c->empresa !== null);
        $numeros = Remetente::query()->where('ativo', true)->selectRaw('empresa_id, COUNT(*) as total')->groupBy('empresa_id')->pluck('total', 'empresa_id');
        $semConfig = Remetente::query()->where('ativo', true)->whereNotIn('empresa_id', $configs->pluck('empresa_id'))->pluck('empresa_id')->unique();
        $empresas = $configs->map(fn ($c) => $c->empresa)
            ->merge(Empresa::query()->whereIn('id', $semConfig)->where('empresa_operadora_id', OperadoraContext::requireId())->get());

        return $empresas->unique('id')->map(fn (Empresa $empresa) => [
            'empresa' => $empresa, 'etapas' => $this->assistente->etapas($empresa),
            'numeros' => (int) ($numeros[$empresa->id] ?? 0),
            'ativo' => (bool) $configs->firstWhere('empresa_id', $empresa->id)?->ativo,
        ])->sortBy(fn ($e) => mb_strtolower((string) ($e['empresa']->razao_social ?: $e['empresa']->nome)))->values();
    }

    /** Empresas emissoras do escritório que ainda não começaram a configuração. */
    public function empresasDisponiveis(Collection $configuradas): Collection
    {
        return Empresa::query()->emissorasNfse()->where('empresa_operadora_id', OperadoraContext::requireId())
            ->whereNotIn('empresas.id', $configuradas->map(fn ($e) => $e['empresa']->id))
            ->orderBy('razao_social')->get(['empresas.id', 'nome', 'razao_social']);
    }

    /**
     * Números autorizados de todas as empresas, agrupados por celular: mostra quem pede por mais de uma empresa.
     *
     * @return Collection<int, array{numero: string, nomes: list<string>, empresas: list<array{id: int, remetente_id: int, nome: string}>}>
     */
    public function numerosAutorizados(string $busca = ''): Collection
    {
        $consulta = Remetente::query()->where('ativo', true)->with(['empresa:id,nome,razao_social', 'responsavel:id,name'])->orderBy('nome');
        $digitos = preg_replace('/\D+/', '', $busca);
        if ($digitos !== '' && strlen($digitos) >= 4) {
            $consulta->where('numero', 'like', '%'.$digitos.'%');
        } elseif (trim($busca) !== '') {
            $consulta->where('nome', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], trim($busca)).'%');
        }

        return $consulta->limit(500)->get()->groupBy(fn (Remetente $r) => NumeroWhatsapp::chave((string) $r->numero))
            ->map(fn (Collection $grupo) => [
                'numero' => (string) $grupo->first()->numero,
                'nomes' => $grupo->pluck('nome')->unique()->values()->all(),
                'empresas' => $grupo->filter(fn ($r) => $r->empresa)->map(fn (Remetente $r) => [
                    'id' => (int) $r->empresa_id, 'remetente_id' => (int) $r->id,
                    'nome' => (string) ($r->empresa->razao_social ?: $r->empresa->nome), 'responsavel' => (string) $r->responsavel?->name,
                ])->values()->all(),
            ])->values();
    }

    /** Bloqueia o celular em todas as empresas do escritório (por exemplo, quando a pessoa deixa a empresa). */
    public function revogarEmTodas(int $remetenteId): int
    {
        abort_unless($this->canais->podeAdministrar(), 403);
        $base = Remetente::query()->where('ativo', true)->findOrFail($remetenteId);
        $variantes = NumeroWhatsapp::variantes((string) $base->numero);
        $remetentes = Remetente::query()->where('ativo', true)->whereIn('numero', $variantes)->get();
        foreach ($remetentes as $remetente) {
            $this->configuracao->revogarRemetente((int) $remetente->empresa_id, (int) $remetente->id);
        }

        return $remetentes->count();
    }
}
