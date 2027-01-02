<?php

namespace App\Services\EmissorVirtual;

use App\Models\Empresa;
use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\Atendimento;
use App\Models\EmissorVirtual\Conversa;
use App\Models\EmissorVirtual\Mensagem;
use App\Models\EmissorVirtual\PedidoCancelamento;
use App\Models\EmissorVirtual\Remetente;
use App\Models\EmissorVirtual\Solicitacao;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Rules\CnpjOuCpfValido;
use App\Services\Nfse\ConsultaCepNfse;
use App\Services\Nfse\DescricaoNfse;
use App\Services\Nfse\ExigenciaEnderecoTomadorNfse;
use App\Services\Nfse\LeitorListaNfse;
use App\Services\Nfse\LeitorPlanilha;
use App\Services\Nfse\MunicipiosIbge;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Conduz a conversa: acumula os dados da solicitação, pergunta só o que falta,
 * apresenta o resumo e registra a confirmação expressa. Não transmite nada ao fisco.
 */
class ConversaEmissorVirtual
{
    /** @var list<string> respostas da simulação */
    private array $respostas = [];

    /** Apenas rótulos e estados, sem texto nem dados fiscais, para o diagnóstico da mensagem. */
    private array $diagnostico = [];

    /** Abertura definida pelo escritório, colocada no início da primeira resposta de um pedido novo. */
    private ?string $abertura = null;

    /** Contexto do número (D-28), carregado no início de cada mensagem e gravado no fim. */
    private ?Conversa $conversa = null;

    private ?string $intencaoAtual = null;

    /** Atendimento em curso (etapa 6a); novo quando a mensagem chega sem atendimento aberto. */
    private ?Atendimento $atendimento = null;

    /** Mensagem como entra no histórico do atendimento (etapa 6b); null quando não houve resposta automática. */
    private ?string $recebido = null;

    /** Rótulo da resposta no histórico, quando o estado do pedido não basta para descrevê-la. */
    private ?string $rotulo = null;

    /** Caminho escolhido pela IA para a mensagem (etapa 6c); null quando as regras decidiram sozinhas. */
    private ?string $caminhoIa = null;

    /** Dados extraídos pela IA na decisão, aplicados com as travas em incorporar(). */
    private ?array $dadosIa = null;

    private string $modoIa = 'desligada';

    /** A comparação só acontece após o atendimento normal; arquivo e prompt ficam apenas na memória. */
    private ?array $sombraPendente = null;

    private ?array $arquivoSombra = null;

    /** Texto que a IA leu: CPF/CNPJ, e-mail, número de nota e valor sugeridos por ela precisam estar nele. */
    private string $textoIa = '';

    /** O número já conversou nas últimas 2 horas: não se cumprimenta de novo. */
    private bool $conversaEmAndamento = false;

    /** O arquivo desta mensagem já foi lido como lista: não se paga nem se avisa duas vezes. */
    private bool $listaTentada = false;

    /** Pedido em andamento a lembrar na próxima resposta de uma consulta. */
    private ?Solicitacao $lembrarPedido = null;

    /** Respostas sem pedido aberto que terminam pedindo os dados da nota: a IA precisa saber para ler um nome solto. */
    private const ROTULOS_PEDIU_DADOS = ['[cumprimentou e pediu os dados da nota]', '[pediu os dados da nota]', '[não entendeu a mensagem]', '[mostrou o que o atendimento faz]'];

    /** Dados do pedido que não dependem da empresa e continuam quando o solicitante troca de empresa. */
    private const DADOS_SEM_EMPRESA = ['documento', 'nome', 'nome_busca', 'nome_ia', 'valor', 'email', 'complemento', 'referencia', 'endereco', 'lista'];

    public function __construct(
        private readonly AutorizacaoEmissorVirtual $autorizacao,
        private readonly InterpretadorMensagem $interpretador,
        private readonly ClienteIaEmissorVirtual $ia,
        private readonly TransporteWhatsapp $transporte,
        private readonly EventosEmissorVirtual $eventos,
        private readonly MensageiroEmissorVirtual $mensageiro,
    ) {}

    public function processar(int $mensagemId): void
    {
        $mensagem = Mensagem::withoutGlobalScopes()->find($mensagemId);
        if (! $mensagem || $mensagem->direcao !== 'entrada' || $mensagem->status !== 'recebida') {
            return;
        }
        $canal = Canal::withoutGlobalScopes()->find($mensagem->canal_id);
        if (! $canal) {
            $mensagem->update(['status' => 'ignorada', 'texto' => null, 'processada_em' => now()]);

            return;
        }
        Cache::lock('emissor-virtual:conversa:'.$canal->id.':'.$mensagem->remetente_numero, 180)->block(90, function () use ($mensagem, $canal) {
            // Com vários workers a fila não garante a ordem: mensagens anteriores do mesmo número são tratadas antes.
            $anteriores = Mensagem::withoutGlobalScopes()->where('empresa_operadora_id', $canal->empresa_operadora_id)
                ->where('canal_id', $canal->id)->where('remetente_numero', $mensagem->remetente_numero)
                ->where('direcao', 'entrada')->where('status', 'recebida')->where('id', '<', $mensagem->id)->orderBy('id')->limit(20)->get();
            foreach ($anteriores as $anterior) {
                try {
                    $this->processarEmOrdem($anterior, $canal);
                } catch (\Throwable $e) {
                    // Já marcada como falha; o job dela não a repetirá e a mensagem atual segue.
                    \Illuminate\Support\Facades\Log::warning('Emissor Virtual: falha ao processar mensagem anterior.', ['mensagem_id' => $anterior->id, 'tipo' => $e::class]);
                }
            }
            $this->processarEmOrdem($mensagem, $canal);
        });
    }

    private function processarEmOrdem(Mensagem $mensagem, Canal $canal): void
    {
        $mensagem->refresh();
        if ($mensagem->status !== 'recebida') {
            return;
        }
        $vinculos = $this->autorizacao->vinculos((int) $canal->empresa_operadora_id, (string) $mensagem->remetente_numero)
            ->map(fn (Remetente $r) => ['empresa_id' => (int) $r->empresa_id, 'remetente_id' => (int) $r->id, 'responsavel_id' => (int) $r->responsavel_id]);
        if ($vinculos->isEmpty()) {
            // Número sem vínculo válido: nada é respondido nem guardado.
            $mensagem->update(['status' => 'ignorada', 'texto' => null, 'midia' => null, 'processada_em' => now()]);

            return;
        }
        $ctx = new ContextoConversa((int) $canal->empresa_operadora_id, (string) $mensagem->remetente_numero, $canal, $mensagem, false);
        try {
            $solicitacao = $this->conduzir($ctx, $vinculos);
        } catch (\Throwable $e) {
            $mensagem->update(['status' => 'falha', 'erro' => mb_substr($e::class, 0, 500), 'processada_em' => now()]);

            throw $e;
        }
        $mensagem->update([
            'status' => 'processada', 'processada_em' => now(),
            'solicitacao_id' => $solicitacao?->id, 'empresa_id' => $solicitacao?->empresa_id, 'atendimento_id' => $this->atendimento?->id,
        ]);
    }

    /**
     * Simulação na tela de configuração: mesma lógica, sem WhatsApp e sem emissão.
     *
     * @return array{respostas: list<string>, solicitacao: ?Solicitacao, diagnostico: array}
     */
    public function simular(Empresa $empresa, int $usuarioId, string $texto): array
    {
        $config = Configuracao::daEmpresa($empresa)->firstOrFail();
        $this->respostas = [];
        $ctx = new ContextoConversa((int) $empresa->empresa_operadora_id, self::numeroSimulacao($empresa, $usuarioId), null, null, true, $texto);
        $vinculos = collect([['empresa_id' => (int) $empresa->id, 'remetente_id' => null, 'responsavel_id' => (int) $config->responsavel_id]]);
        $solicitacao = $this->conduzir($ctx, $vinculos);

        return ['respostas' => $this->respostas, 'solicitacao' => $solicitacao?->fresh(), 'diagnostico' => $this->diagnostico];
    }

    private static function numeroSimulacao(Empresa $empresa, int $usuarioId): string
    {
        // O campo tem 20 caracteres. A chave sintética de 96 bits separa as empresas do mesmo usuário.
        return 'sim-'.substr(strtr(base64_encode(hash('sha256', $usuarioId.':'.$empresa->id, true)), '+/', '-_'), 0, 16);
    }

    public function encerrarSimulacoes(Empresa $empresa, int $usuarioId): void
    {
        $numero = self::numeroSimulacao($empresa, $usuarioId);
        Solicitacao::daEmpresa($empresa)->where('simulacao', true)->where('remetente_numero', $numero)
            ->whereIn('estado', Solicitacao::ATIVOS)->update(['estado' => 'cancelada']);
        Conversa::withoutGlobalScopes()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('remetente_numero', $numero)->where('simulacao', true)->delete();
        Atendimento::withoutGlobalScopes()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('remetente_numero', $numero)->where('simulacao', true)->delete();
    }

    /** @param Collection<int, array{empresa_id: int, remetente_id: ?int, responsavel_id: int}> $vinculos */
    private function conduzir(ContextoConversa $ctx, Collection $vinculos): ?Solicitacao
    {
        $this->sombraPendente = null;
        $this->arquivoSombra = null;
        $this->diagnostico = [
            'intencao_regra' => null,
            'intencao' => null,
            'estado' => null,
            'pendencia' => null,
            'ia_decisao' => 'nao_avaliada',
            'ia_extracao' => 'nao_utilizada',
        ];
        $this->conversa = Conversa::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)
            ->where('remetente_numero', $ctx->numero)->where('simulacao', $ctx->simulacao)->first()
            ?? (new Conversa)->forceFill(['empresa_operadora_id' => $ctx->operadoraId, 'remetente_numero' => $ctx->numero, 'simulacao' => $ctx->simulacao]);
        $atendimentos = app(AtendimentosEmissorVirtual::class);
        if (! $ctx->simulacao && $this->conversa->emAtendimentoHumano()) {
            // Uma pessoa do escritório está atendendo este número (D-23): nenhuma resposta automática.
            // A mensagem fica no atendimento aberto, que não expira enquanto a equipe atende.
            $this->atendimento = $atendimentos->aberto($ctx->operadoraId, $ctx->numero, false, false);
            $this->atendimento?->forceFill(['mensagens' => $this->atendimento->mensagens + 1, 'ultima_mensagem_em' => now()])->save();

            return $this->ativa($ctx);
        }
        $this->atendimento = $atendimentos->aberto($ctx->operadoraId, $ctx->numero, $ctx->simulacao)
            ?? $atendimentos->abrir($ctx->operadoraId, $ctx->numero, $ctx->simulacao);
        $this->conversaEmAndamento = $this->conversa->exists && $this->conversa->vigente();
        if (! $this->conversaEmAndamento || ! $this->atendimento->exists) {
            // "Aquela nota" só vale dentro do mesmo atendimento.
            $this->conversa->ultima_nota_id = null;
        }
        $this->intencaoAtual = null;
        $this->lembrarPedido = null;
        $this->recebido = null;
        $this->rotulo = null;
        $this->modoIa = LiberacaoEmissorVirtual::iaCaminho($ctx->operadoraId);
        $this->diagnostico['modo_ia'] = $this->modoIa;
        $this->ia->retirarChamadas();
        $solicitacao = $this->conduzirMensagem($ctx, $vinculos);
        $this->finalizarSombra($ctx);
        $this->finalizarDiagnostico($ctx, $vinculos, $solicitacao);
        if ($this->recebido !== null && $this->atendimento->fim === null) {
            HistoricoAtendimento::registrar($this->atendimento, $this->recebido, $this->rotuloResposta($solicitacao));
        }
        $this->atendimento->forceFill([
            'mensagens' => $this->atendimento->mensagens + 1, 'ultima_mensagem_em' => now(),
            'empresa_id' => $solicitacao?->empresa_id ?? $this->atendimento->empresa_id ?? ($vinculos->count() === 1 ? $vinculos->first()['empresa_id'] : null),
        ])->save();
        $this->conversa->forceFill([
            'ultima_intencao' => $this->intencaoAtual,
            'ultima_solicitacao_id' => $solicitacao?->id ?? $this->conversa->ultima_solicitacao_id,
            'expira_em' => now()->addMinutes((int) config('emissor_virtual.expiracao_solicitacao_minutos')),
        ])->save();

        return $solicitacao;
    }

    private function finalizarDiagnostico(ContextoConversa $ctx, Collection $vinculos, ?Solicitacao $solicitacao): void
    {
        $atual = $solicitacao?->fresh() ?? $this->ativa($ctx);
        $this->diagnostico['intencao'] = $this->intencaoAtual;
        $this->diagnostico['estado'] = ! empty($atual?->dados['simulacao_confirmada']) ? 'simulacao_confirmada' : $atual?->estado;
        $this->diagnostico['pendencia'] = match ($atual?->estado) {
            'coletando' => self::falta($atual->dados['aguardando'] ?? null),
            'selecionando_empresa' => 'escolher a empresa',
            'aguardando_confirmacao' => 'confirmar o resumo com SIM',
            default => null,
        };
        $this->diagnostico['resposta'] = trim($this->rotuloResposta($solicitacao), '[]');
        $endereco = $atual?->dados['endereco_exigencia'] ?? null;
        $this->diagnostico['endereco'] = is_array($endereco) ? ($endereco['exigencia'] ?? null) : null;
        $this->diagnostico['endereco_motivos'] = is_array($endereco) ? array_values((array) ($endereco['motivos'] ?? [])) : [];
        $chamadas = $this->ia->retirarChamadas();
        $this->diagnostico['chamadas_ia'] = count($chamadas);
        if ($ctx->simulacao) {
            // Detalhe e uso do dia só no simulador: o evento das mensagens reais guarda apenas a contagem.
            $this->diagnostico['chamadas'] = $chamadas;
            $this->diagnostico['consumo_dia'] = \App\Models\EmissorVirtual\ConsumoIa::withoutGlobalScopes()
                ->where('empresa_operadora_id', $ctx->operadoraId)->where('created_at', '>=', now()->startOfDay())->count();
            $this->diagnostico['limite_dia'] = LiberacaoEmissorVirtual::limiteIaDiario($ctx->operadoraId);
        }
        if (! $ctx->simulacao) {
            // O diagnóstico não pode interromper a conversa depois de uma resposta já enviada.
            try {
                $empresaId = $atual?->empresa_id ?? ($vinculos->count() === 1 ? $vinculos->first()['empresa_id'] : null);
                $this->eventos->registrar($ctx->operadoraId, $empresaId, 'intencao_reconhecida',
                    $this->diagnostico + ['mensagem_id' => $ctx->mensagem?->id], $atual?->id);
                if (($this->diagnostico['comparacao_ia'] ?? null) === 'divergem') {
                    $this->eventos->registrar($ctx->operadoraId, $empresaId, 'caminho_divergente', [
                        'modo_ia' => $this->modoIa,
                        'caminho_regra' => $this->diagnostico['caminho_regra'],
                        'caminho_ia' => $this->diagnostico['caminho_ia'],
                        'confianca_ia' => $this->diagnostico['confianca_ia'],
                        'mensagem_id' => $ctx->mensagem?->id,
                    ], $atual?->id);
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Emissor Virtual: falha ao registrar diagnóstico.', ['tipo' => $e::class]);
            }
        }
    }

    private function conduzirMensagem(ContextoConversa $ctx, Collection $vinculos): ?Solicitacao
    {
        $this->abertura = null;
        $this->caminhoIa = null;
        $this->dadosIa = null;
        $this->listaTentada = false;
        $this->expirar($ctx);
        $solicitacao = $this->ativa($ctx);
        if ($solicitacao && $solicitacao->empresa_id && ! $vinculos->contains('empresa_id', (int) $solicitacao->empresa_id)) {
            $this->encerrar($solicitacao, 'cancelada', 'autorizacao_revogada');
            $this->responder($ctx, $solicitacao, 'Não foi possível continuar esta solicitação. Procure o escritório.');
            $solicitacao = null;
        }
        $empresaId = $solicitacao ? $solicitacao->empresa_id : ($vinculos->count() === 1 ? $vinculos->first() : $this->empresaDaConversa($vinculos))['empresa_id'] ?? null;
        $conteudo = $this->conteudo($ctx, $solicitacao, $empresaId ? (int) $empresaId : null, $vinculos);
        $tipo = $ctx->simulacao ? 'texto' : (string) $ctx->mensagem?->tipo;
        if ($conteudo === null) {
            $this->intencaoAtual = 'mensagem_nao_lida';
            $this->recebido = match ($tipo) { 'audio' => '[áudio não lido]', 'imagem' => '[imagem não lida]', 'pdf' => '[PDF não lido]', 'planilha' => '[planilha não lida]', default => '[mensagem não lida]' };
            $this->rotulo = '[pediu os dados por texto]';
            if ($this->arquivoSombra !== null) {
                $this->prepararSombra($ctx, $vinculos, $solicitacao, (string) $ctx->mensagem?->texto, [], null);
            }

            return $solicitacao;
        }
        [$texto, $extras] = $conteudo;
        $anexo = $conteudo[2] ?? null;
        $this->recebido = match ($tipo) {
            'audio' => '[áudio] '.$texto,
            'imagem', 'pdf', 'planilha' => trim('[documento enviado] '.$texto),
            default => $texto,
        };
        if ($tipo === 'texto' && preg_match('/^(confirmar|desistir) cancelamento(?:\s|$)/i', trim($texto))) {
            $this->intencaoAtual = 'confirmacao_cancelamento';
            $this->recebido = '[resposta à confirmação de cancelamento]';
            if ($ctx->simulacao) {
                $resposta = 'Simulação: nenhuma nota foi cancelada.';
            } elseif (preg_match('/^confirmar cancelamento ([a-z0-9]{8}) ([129])$/iD', trim($texto), $partes)
                || preg_match('/^desistir cancelamento ([a-z0-9]{8})$/iD', trim($texto), $partes)) {
                $resposta = app(CancelamentoEmissorVirtual::class)->responderConfirmacao($ctx,
                    isset($partes[2]) ? 'confirmar' : 'desistir', Str::upper($partes[1]), $partes[2] ?? null);
            } else {
                $resposta = 'Copie o comando completo da mensagem de confirmação, com o código e a opção de motivo.';
            }
            $this->responder($ctx, null, $resposta);

            return $solicitacao;
        }
        if (isset($extras['arquivo_pendente'])) {
            return $this->guardarArquivo($ctx, $vinculos, $solicitacao, $texto);
        }
        if (isset($extras['lista'])) {
            return $this->receberLista($ctx, $vinculos, $solicitacao, $extras['lista']);
        }
        $emLista = ! empty($solicitacao?->dados['lista']);
        if ($emLista && ($anexo !== null || $extras !== [])) {
            $this->intencaoAtual = 'lista';
            $this->responder($ctx, $solicitacao, 'Não encontrei uma lista de notas nesse arquivo. '.$this->lembrete($solicitacao));

            return $solicitacao;
        }
        if ($emLista && ($ajuste = app(ListaEmissorVirtual::class)->ajuste($texto)) !== null) {
            return $this->ajustarLista($ctx, $solicitacao, $ajuste);
        }
        if ($emLista && ($correcoes = $this->correcoesDaLista($solicitacao, $texto)) !== null) {
            return $this->corrigirLista($ctx, $solicitacao, $correcoes);
        }
        $intencao = $anexo === null && $extras === [] ? $this->interpretador->intencao($texto) : null;
        $this->diagnostico['intencao_regra'] = $intencao;
        $this->intencaoAtual = $intencao ?? 'emissao';
        if ($anexo === null && $extras === [] && $solicitacao?->estado === 'coletando' && ($solicitacao->dados['aguardando'] ?? null) === 'conferencia'
            && $this->responderConferencia($ctx, $solicitacao, $texto, $intencao)) {
            return $solicitacao;
        }
        if ($intencao === 'cancelar_ambiguo') {
            $this->diagnostico['ia_decisao'] = 'atalho';
            $this->responder($ctx, null, $this->textoCancelamentoAmbiguo($ctx, $vinculos, $solicitacao, $texto));

            return $solicitacao;
        }
        $cancelamento = null;
        if (! $ctx->simulacao && $anexo === null && $extras === [] && in_array($intencao, [null, 'cancelar'], true)) {
            $cancelamento = app(CancelamentoEmissorVirtual::class)->aguardandoMotivo($ctx->operadoraId, $ctx->numero);
        }
        if ($cancelamento && ! $vinculos->contains('empresa_id', (int) $cancelamento->empresa_id)) {
            $cancelamento = null;
        }
        $motivoExplicito = preg_match('/^\s*motivo\s*:\s*(.+)$/isu', $texto, $trechos) ? $trechos[1] : null;
        if ($cancelamento && $intencao === null && $motivoExplicito === null && $this->modoIa !== 'ligada'
            && ($this->interpretador->pedidoDeEmissao($texto) || ($solicitacao && $solicitacao->updated_at?->greaterThan($cancelamento->updated_at)))) {
            // Novo pedido de nota, ou resposta à última pergunta dele: não é o motivo do cancelamento que ficou em aberto.
            $cancelamento = null;
        }
        if ($cancelamento && ($intencao === 'cancelar' || $motivoExplicito !== null || $this->modoIa !== 'ligada')) {
            $this->motivoCancelamento($ctx, $cancelamento, $motivoExplicito ?? $texto, $intencao);

            return $solicitacao;
        }
        if (! $cancelamento && $intencao === null && $anexo === null && $extras === [] && $solicitacao?->estado === 'coletando'
            && in_array($solicitacao->dados['aguardando'] ?? null, ['documento', 'tomador'], true) && $this->interpretador->semDocumento($texto)) {
            // Repetir a pergunta não ajuda quem não tem o documento: explica e oferece o escritório, com o pedido aberto.
            $this->diagnostico['ia_decisao'] = 'atalho';
            $this->rotulo = '[explicou que precisa do CPF/CNPJ e ofereceu o escritório]';
            $solicitacao->update(['expira_em' => now()->addMinutes((int) config('emissor_virtual.expiracao_solicitacao_minutos'))]);
            $this->responder($ctx, $solicitacao, 'Para um cliente novo, preciso do CPF ou CNPJ para emitir a nota. Se ele já for cadastrado, envie o nome completo como está no cadastro.'
                ."\n\nSeu pedido continua aberto: quando tiver o número, envie aqui. Se preferir, escreva *falar com alguém* e eu aviso a equipe do escritório. Para desistir, responda *CANCELAR*.");

            return $solicitacao;
        }
        $conversa = ! $cancelamento && $anexo === null && $extras === [] && $solicitacao && $intencao === null && $this->modoIa !== 'ligada'
            ? $this->separarConversa($ctx, $solicitacao, $texto) : null;
        if (! $cancelamento && $anexo === null && $extras === [] && $solicitacao && in_array($conversa, [null, 'nao_sei'], true) && $this->enderecoInformado($ctx, $solicitacao, $texto, $intencao)) {
            return $solicitacao;
        }
        if ($conversa !== null) {
            if ($this->modoIa === 'sombra' && ! $emLista) {
                $this->prepararSombra($ctx, $vinculos, $solicitacao, $texto, $extras, $intencao);
            }
            $this->responderSemDado($ctx, $solicitacao, $conversa, $texto);

            return $solicitacao;
        }
        if ($emLista && ! $cancelamento && ! in_array($intencao, ['despedida', 'ajuda', 'humano', 'situacao', 'consulta_periodo', 'consulta_notas', 'pdf', 'reenviar', 'cancelar_nota', 'trocar_empresa'], true)) {
            return $this->responderLista($ctx, $solicitacao, $texto, $intencao);
        }
        $pedidoIa = null;
        if ($emLista) {
            $decisao = null; // Consultas no meio da lista: as regras bastam.
        } elseif ($this->modoIa === 'sombra') {
            $this->prepararSombra($ctx, $vinculos, $solicitacao, $texto, $extras, $intencao);
            $decisao = null;
        } else {
            $decisao = $this->decidirComIa($ctx, $vinculos, $solicitacao, $texto, $extras, $intencao, $anexo, $cancelamento !== null);
        }
        if ($decisao === null && $intencao === null && $anexo === null
            && ($this->diagnostico['caminho_ia'] ?? null) === 'cancelar_nota') {
            $this->intencaoAtual = 'cancelar_ambiguo';
            $this->responder($ctx, null, $this->textoCancelamentoAmbiguo($ctx, $vinculos, $solicitacao, ''));

            return $solicitacao;
        }
        if ($cancelamento && $decisao === null) {
            $this->intencaoAtual = 'motivo_cancelamento';
            $this->responder($ctx, null, 'O cancelamento ainda aguarda o motivo. Envie *Motivo:* seguido da razão. Exemplo: Motivo: valor errado.');

            return $solicitacao;
        }
        if ($decisao && $decisao['caminho'] === 'motivo_cancelamento' && $anexo === null) {
            if ($cancelamento && $decisao['confianca'] === 'alta') {
                $this->motivoCancelamento($ctx, $cancelamento, $texto, null);
            } elseif ($cancelamento) {
                $this->responder($ctx, null, 'Envie *Motivo:* seguido da razão do cancelamento. Exemplo: Motivo: valor errado.');
            } else {
                $this->responder($ctx, null, 'Para pedir o cancelamento, envie *cancelar nota* e o número da nota.');
            }

            return $solicitacao;
        }
        if ($anexo !== null && $decisao !== null && $decisao['midia']['legivel'] && $decisao['midia']['titulares'] > 1) {
            try {
                $lista = $this->lerLista($ctx, new Escopo($ctx->operadoraId, (int) $empresaId, $solicitacao?->id, $ctx->mensagem?->id), $solicitacao, $anexo, $texto, true);
            } catch (LimiteIaAtingido) {
                $lista = null;
            }
            if ($lista !== null) {
                return $this->receberLista($ctx, $vinculos, $solicitacao, $lista);
            }
        }
        if ($anexo !== null) {
            // Anexo alimenta apenas o rascunho: nem a legenda nem a decisão executam ações.
            $extras = $decisao === null ? null : $this->dadosDoAnexo($ctx, (int) $empresaId, $solicitacao, $texto, $decisao);
            if ($extras === null) {
                if ($decisao !== null) {
                    $this->diagnostico['ia_decisao'] = 'arquivo_recusado';
                }
                $this->intencaoAtual = 'mensagem_nao_lida';
                $this->rotulo = '[pediu os dados por texto]';
                $this->responder($ctx, $solicitacao, 'Não consegui aproveitar os dados desse arquivo com segurança. Envie o CPF/CNPJ ou nome do cliente, valor e eventuais correções por texto.');

                return $solicitacao;
            }
            $texto = '';
        } elseif ($decisao !== null) {
            [$intencao, $texto, $pedidoIa] = $this->rotaDaDecisao($decisao, $solicitacao, $texto);
            $this->intencaoAtual = $intencao ?? 'emissao';
        }
        if ($intencao === 'cancelar_ambiguo') {
            $this->responder($ctx, null, $this->textoCancelamentoAmbiguo($ctx, $vinculos, $solicitacao, '', $pedidoIa['ultima'] ?? false));

            return $solicitacao;
        }
        if ($intencao === 'fora_do_assunto') {
            $this->naoEntendi($ctx, $vinculos);

            return null;
        }
        if ($intencao === 'voltar') {
            return $this->voltarEtapa($ctx, $solicitacao, (string) $decisao['voltar_para']);
        }
        if ($intencao === 'cancelar_nota') {
            // Pedido de cancelamento fiscal: não mexe no pedido de nota em andamento.
            $this->lembrarPedido = $solicitacao;
            $this->pedirCancelamento($ctx, $vinculos, $texto, $pedidoIa);
            $this->lembrarPedido = null;

            return $solicitacao;
        }
        if ($intencao === 'continuar') {
            if (! $solicitacao) {
                $this->rotulo = '[avisou que não há pedido em andamento]';
                $this->responder($ctx, null, 'Não há pedido de nota em andamento. Para emitir, envie o CPF/CNPJ ou o nome do cliente e o valor.');

                return null;
            }
            $this->abertura = 'Vamos continuar.';
            $solicitacao->estado === 'selecionando_empresa' ? $this->perguntarEmpresa($ctx, $solicitacao, $vinculos) : $this->avaliar($ctx, $solicitacao);

            return $solicitacao;
        }
        if ($intencao === 'trocar_empresa') {
            return $this->trocarEmpresa($ctx, $vinculos, $solicitacao);
        }

        if (in_array($intencao, ['despedida', 'ajuda', 'humano', 'situacao', 'consulta_periodo'], true)) {
            // Conversa, não pedido: responde e mantém o pedido em andamento como está.
            $this->responderConversa($ctx, $vinculos, $solicitacao, $intencao, $texto);

            return $solicitacao;
        }
        if (in_array($intencao, ['consulta_notas', 'pdf'], true)) {
            // Consultas não mexem no pedido em andamento; a resposta lembra o que falta nele.
            $this->lembrarPedido = $solicitacao;
            $intencao === 'consulta_notas' ? $this->consultarNotas($ctx, $vinculos, $texto, $pedidoIa) : $this->enviarPdf($ctx, $vinculos, $texto, $pedidoIa);
            $this->lembrarPedido = null;

            return $solicitacao;
        }
        if (! $solicitacao) {
            if ($intencao === 'reenviar') {
                $this->reenviar($ctx, $vinculos);

                return null;
            }
            if ($intencao === 'cancelar' && str_starts_with(InterpretadorMensagem::normalizar($texto), 'cancel')
                && ($resposta = $this->textoCancelarSemPedido($ctx, $vinculos)) !== null) {
                $this->intencaoAtual = 'cancelar_ambiguo';
                $this->responder($ctx, null, $resposta);

                return null;
            }
            if (in_array($intencao, ['confirmar', 'confirmacao_informal', 'cancelar', 'saudacao'], true) || ($texto === '' && $extras === [])) {
                // Quem escreve já conhece o atendimento: apresentação só no início da conversa e nenhuma lista de funções.
                if ($this->conversaEmAndamento) {
                    $this->rotulo = '[pediu os dados da nota]';
                    $this->responder($ctx, null, ($intencao === 'saudacao' ? EscritorioEmissorVirtual::cumprimento($texto).'! ' : '').EscritorioEmissorVirtual::CONVITE);
                } else {
                    $this->rotulo = '[cumprimentou e pediu os dados da nota]';
                    $this->responder($ctx, null, EscritorioEmissorVirtual::saudacao($ctx->operadoraId, $this->nomeSolicitante($ctx, $vinculos), EscritorioEmissorVirtual::cumprimento($texto)));
                }

                return null;
            }
            if ($extras === [] && ! $this->pedidoPelaIa() && ! $this->pareceEmissao($ctx, $vinculos, $texto)) {
                // Sem intenção de emitir nem dado fiscal: não abre pedido.
                $this->naoEntendi($ctx, $vinculos);

                return null;
            }
            $escolhida = $this->empresaDaConversa($vinculos, $conteudo[0]);
            $solicitacao = $this->criar($ctx, $vinculos, $escolhida);
            // Pedido logo na primeira mensagem: cumprimenta com a apresentação e já trata os dados;
            // no meio da conversa, vai direto ao assunto.
            $this->abertura = $this->conversaEmAndamento ? null
                : EscritorioEmissorVirtual::apresentacao($ctx->operadoraId, $this->nomeSolicitante($ctx, $vinculos), EscritorioEmissorVirtual::cumprimento($texto), comPedido: true);
            if ($solicitacao->estado === 'selecionando_empresa') {
                // O serviço lido de um arquivo é da empresa anterior; o que a IA leu do texto vale depois da escolha.
                unset($extras['servico_id']);
                $solicitacao->update(['dados' => ['pendente' => ['texto' => $texto, 'extras' => $extras]
                    + ($this->dadosIa !== null ? ['ia' => ['caminho' => $this->caminhoIa, 'dados' => $this->dadosIa, 'texto' => $this->textoIa]] : [])]]);
                $this->perguntarEmpresa($ctx, $solicitacao, $vinculos);

                return $solicitacao;
            }
            if ($escolhida !== null) {
                $this->abertura = $this->avisoEmpresaDaConversa($ctx, $escolhida);
            }
        } elseif ($solicitacao->estado === 'selecionando_empresa') {
            if ($intencao === 'cancelar') {
                return $this->cancelar($ctx, $solicitacao);
            }
            $opcoes = array_values((array) ($solicitacao->dados['empresas'] ?? []));
            $nomes = Empresa::withoutGlobalScopes()->whereIn('id', $opcoes)->get(['id', 'nome', 'razao_social'])->keyBy('id');
            $escolhida = $this->interpretador->escolhaOpcao($texto, array_map(fn ($id) => (string) ($nomes[$id]?->razao_social ?: $nomes[$id]?->nome), $opcoes));
            $vinculo = $escolhida !== null ? $vinculos->firstWhere('empresa_id', (int) ($opcoes[$escolhida['indice'] - 1] ?? 0)) : null;
            if (! $vinculo) {
                $this->perguntarEmpresa($ctx, $solicitacao, $vinculos);

                return $solicitacao;
            }
            $pendente = $solicitacao->dados['pendente'] ?? ['texto' => '', 'extras' => []];
            $solicitacao->update([
                'empresa_id' => $vinculo['empresa_id'], 'remetente_id' => $vinculo['remetente_id'],
                'responsavel_id' => $vinculo['responsavel_id'], 'estado' => 'coletando',
                'dados' => (array) ($solicitacao->dados['herdados'] ?? []),
            ]);
            $this->atendimento?->forceFill(['empresa_escolhida_id' => $vinculo['empresa_id']]);
            if (isset($pendente['ia'])) {
                [$this->caminhoIa, $this->dadosIa, $this->textoIa] = [$pendente['ia']['caminho'], $pendente['ia']['dados'], $pendente['ia']['texto']];
            }
            $recebido = trim($texto);
            [$texto, $extras] = [(string) $pendente['texto'], (array) $pendente['extras']];
            // "2, valor 380": o que vem depois da escolha soma ao pedido guardado (a escolha pelo nome não tem resto).
            if ($escolhida['resto'] !== '' && $escolhida['resto'] !== $recebido) {
                $texto = trim($texto."\n".$escolhida['resto']);
            }
            $arquivo = empty($pendente['mensagem_id']) ? null
                : Mensagem::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->find((int) $pendente['mensagem_id']);
            if ($arquivo) {
                // O arquivo que esperava a empresa é lido agora, com a configuração dela.
                if ($texto !== '' || $extras !== []) {
                    $this->incorporar($ctx, $solicitacao, $texto, $extras);
                }

                return $this->conduzirMensagem(new ContextoConversa($ctx->operadoraId, $ctx->numero, $ctx->canal, $arquivo, false), $vinculos);
            }
        } elseif ($extras === [] && ! empty($solicitacao->dados['sugestao']) && ($solicitacao->dados['aguardando'] ?? null) === 'tomador'
            && in_array(InterpretadorMensagem::normalizar($texto), ['nao', 'n'], true)) {
            // "Não" ao nome parecido recusa a sugestão, não o pedido.
            $dados = (array) $solicitacao->dados;
            unset($dados['aguardando'], $dados['opcoes'], $dados['sugestao']);
            $solicitacao->forceFill(['dados' => ['sugestao_recusada' => true] + $dados])->save();
            $this->intencaoAtual = 'emissao';
            $this->avaliar($ctx, $solicitacao);

            return $solicitacao;
        } elseif ($extras === [] && $intencao === 'cancelar') {
            return $this->cancelar($ctx, $solicitacao);
        } elseif ($extras === [] && $intencao === 'confirmar' && $solicitacao->estado === 'aguardando_confirmacao') {
            return $this->confirmar($ctx, $solicitacao);
        } elseif ($extras === [] && $intencao === 'confirmacao_informal' && $solicitacao->estado === 'aguardando_confirmacao') {
            $this->rotulo = '[pediu SIM para emitir]';
            $this->responder($ctx, $solicitacao, 'Para emitir a nota, responda *SIM*. Para corrigir, envie o dado certo; para desistir, *CANCELAR*.');

            return $solicitacao;
        } elseif ($extras === [] && $intencao === 'reenviar') {
            $this->lembrarPedido = $solicitacao;
            $this->reenviar($ctx, $vinculos);
            $this->lembrarPedido = null;

            return $solicitacao;
        }

        if ($extras === [] && in_array($intencao, ['confirmar', 'confirmacao_informal'], true)) {
            // "Sim" sem resumo válido não autoriza nada: segue pedindo o que falta. Com um só nome parecido, aceita o cliente.
            $texto = ! empty($solicitacao->dados['sugestao']) && ($solicitacao->dados['aguardando'] ?? null) === 'tomador'
                && count((array) ($solicitacao->dados['opcoes'] ?? [])) === 1 ? '1' : '';
        }
        if (! empty($solicitacao->dados['lista'])) {
            // Empresa escolhida para uma lista já lida.
            $this->intencaoAtual = 'lista';
            $this->avaliarLista($ctx, $solicitacao);

            return $solicitacao;
        }
        $this->incorporar($ctx, $solicitacao, $texto, $extras);
        $this->avaliar($ctx, $solicitacao);

        return $solicitacao;
    }

    /**
     * Empresa que o solicitante escolheu neste atendimento, quando o número atende mais de uma. Uma conversa nova começa
     * sem escolha, e o texto que cita outra empresa do número volta a perguntar.
     */
    private function empresaDaConversa(Collection $vinculos, string $texto = ''): ?array
    {
        $id = (int) ($this->atendimento?->empresa_escolhida_id ?? 0);
        $vinculo = $id > 0 && $vinculos->count() > 1 ? $vinculos->firstWhere('empresa_id', $id) : null;
        if ($vinculo === null || trim($texto) === '') {
            return $vinculo;
        }
        $palavras = fn (string $t) => array_filter(explode(' ', (string) preg_replace('/[^a-z0-9]+/', ' ', InterpretadorMensagem::normalizar($t))), fn ($p) => strlen($p) >= 4);
        $nomes = Empresa::withoutGlobalScopes()->whereIn('id', $vinculos->pluck('empresa_id'))->get(['id', 'nome', 'razao_social'])
            ->mapWithKeys(fn ($e) => [(int) $e->id => $palavras($e->razao_social.' '.$e->nome)]);
        $outras = array_diff($nomes->except([$id])->flatten()->all(), $nomes[$id] ?? [], ['ltda', 'eireli', 'empresa']);

        return array_intersect($palavras($texto), $outras) === [] ? $vinculo : null;
    }

    private function avisoEmpresaDaConversa(ContextoConversa $ctx, array $vinculo): string
    {
        $empresa = $this->autorizacao->empresa($ctx->operadoraId, (int) $vinculo['empresa_id']);

        return 'Vou usar *'.($empresa?->razao_social ?: $empresa?->nome).'*, a empresa desta conversa. Para usar outra, envie *trocar empresa*.';
    }

    /** Foto ou PDF de um cliente antes da escolha da empresa: guarda a mensagem, pergunta e lê o arquivo depois. */
    private function guardarArquivo(ContextoConversa $ctx, Collection $vinculos, ?Solicitacao $solicitacao, string $legenda): Solicitacao
    {
        $this->intencaoAtual = 'emissao';
        if (! $solicitacao) {
            $solicitacao = $this->criar($ctx, $vinculos);
            $this->abertura = $this->conversaEmAndamento ? null
                : EscritorioEmissorVirtual::apresentacao($ctx->operadoraId, $this->nomeSolicitante($ctx, $vinculos), EscritorioEmissorVirtual::cumprimento($legenda), comPedido: true);
        }
        $dados = (array) $solicitacao->dados;
        if (empty($dados['herdados']['lista'])) {
            $dados['pendente'] = ['mensagem_id' => (int) $ctx->mensagem->id] + (array) ($dados['pendente'] ?? []) + ['texto' => '', 'extras' => []];
            $solicitacao->forceFill(['dados' => $dados])->save();
        }
        $this->perguntarEmpresa($ctx, $solicitacao, $vinculos);

        return $solicitacao;
    }

    /** Vínculos das empresas que aceitam arquivo pelo WhatsApp. */
    private function comArquivoLiberado(int $operadoraId, Collection $vinculos, string $recurso = 'aceita_pdf'): Collection
    {
        $empresas = Configuracao::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)
            ->whereIn('empresa_id', $vinculos->pluck('empresa_id'))->where($recurso, true)->pluck('empresa_id')->map(fn ($id) => (int) $id)->all();

        return $vinculos->whereIn('empresa_id', $empresas)->values();
    }

    /** @return array{0: string, 1: array<string, mixed>, 2?: array{base64: string, mime: string}}|null */
    private function conteudo(ContextoConversa $ctx, ?Solicitacao $solicitacao, ?int $empresaId, Collection $vinculos): ?array
    {
        if ($ctx->simulacao) {
            return [(string) $ctx->textoSimulado, []];
        }
        $mensagem = $ctx->mensagem;
        if ($mensagem->tipo === 'texto') {
            return [(string) $mensagem->texto, []];
        }
        $config = $empresaId ? Configuracao::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->where('empresa_id', $empresaId)->first() : null;
        $permitido = match ($mensagem->tipo) {
            'audio' => (bool) $config?->aceita_audio, 'imagem' => (bool) $config?->aceita_imagem, 'pdf', 'planilha' => (bool) $config?->aceita_pdf, default => false,
        };
        if ($empresaId === null) {
            // Várias empresas e nenhuma escolhida: basta uma delas aceitar o arquivo; a escolha vem em seguida.
            $recurso = match ($mensagem->tipo) { 'audio' => 'aceita_audio', 'imagem' => 'aceita_imagem', 'pdf', 'planilha' => 'aceita_pdf', default => null };
            $permitido = $recurso !== null && $this->comArquivoLiberado($ctx->operadoraId, $vinculos, $recurso)->isNotEmpty();
        }
        if (! $permitido) {
            $this->responder($ctx, $solicitacao, 'Por aqui eu leio apenas mensagens de texto. Envie o CPF/CNPJ ou o nome do cliente e o valor da nota.');

            return null;
        }
        if ($empresaId === null && $mensagem->tipo === 'imagem') {
            return [(string) $mensagem->texto, ['arquivo_pendente' => true]];
        }
        $escopo = new Escopo($ctx->operadoraId, $empresaId, $solicitacao?->id, $mensagem->id);
        try {
            $arquivo = $this->baixar($ctx, $mensagem);
            if ($arquivo === null) {
                $this->responder($ctx, $solicitacao, 'Não consegui abrir o arquivo. Envie os dados por texto: CPF/CNPJ ou nome do cliente e valor.');

                return null;
            }
            if ($mensagem->tipo === 'audio') {
                $transcricao = $this->ia->transcricaoDisponivel() ? $this->ia->transcrever($escopo, $arquivo['base64'], $arquivo['mime']) : null;
                if ($transcricao === null) {
                    $this->responder($ctx, $solicitacao, 'Não consegui entender o áudio. Pode enviar o pedido por texto?');

                    return null;
                }
                $mensagem->update(['texto' => mb_substr($transcricao, 0, 4000)]);

                return [$transcricao, []];
            }
            $legenda = (string) $mensagem->texto;
            if ($mensagem->tipo === 'planilha') {
                return $this->conteudoPlanilha($ctx, $solicitacao, $arquivo, $legenda);
            }
            if ($mensagem->tipo === 'pdf' && ($lista = $this->lerLista($ctx, $escopo, $solicitacao, $arquivo, $legenda)) !== null) {
                return [$legenda, ['lista' => $lista]];
            }
            if ($empresaId === null && $mensagem->tipo === 'pdf') {
                return [$legenda, ['arquivo_pendente' => true]];
            }
            if ($this->modoIa === 'ligada') {
                return [$legenda, [], $arquivo];
            }
            if ($this->modoIa === 'sombra') {
                // A extração cadastral anterior ainda conduz a conversa. Reutiliza o download na comparação.
                $this->arquivoSombra = $arquivo;
            }
            $dados = $this->ia->extrairDocumento($escopo, $arquivo['base64'], $arquivo['mime'], $legenda);
            if ((int) ($dados['titulares'] ?? 1) > 1 && ($lista = $this->lerLista($ctx, $escopo, $solicitacao, $arquivo, $legenda, true)) !== null) {
                return [$legenda, ['lista' => $lista]];
            }
            $extras = $this->validarExtracao($dados);
            if ($extras === null) {
                $this->responder($ctx, $solicitacao, 'Não consegui ler com segurança os dados do cliente nesse arquivo. Envie o nome e o CPF/CNPJ por texto.');

                return null;
            }

            return [$legenda, $extras];
        } catch (LimiteIaAtingido) {
            $this->responder($ctx, $solicitacao, 'Agora não consigo ler áudios nem documentos. Envie os dados por texto: CPF/CNPJ ou nome do cliente e valor.');

            return null;
        }
    }

    /** Planilha: mesmo leitor da importação da plataforma, sem IA para ler nomes, CPFs e valores. */
    private function conteudoPlanilha(ContextoConversa $ctx, ?Solicitacao $solicitacao, array $arquivo, string $legenda): ?array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'evplan');
        try {
            file_put_contents($tmp, base64_decode($arquivo['base64'], true));

            return [$legenda, ['lista' => app(LeitorListaNfse::class)->planilha($tmp, (string) ($ctx->mensagem->midia['extensao'] ?? ''), $ctx->operadoraId)]];
        } catch (\Illuminate\Validation\ValidationException) {
            $this->responder($ctx, $solicitacao, 'Não consegui reconhecer essa planilha. Ela precisa ter uma linha de títulos com as colunas de nome, CPF/CNPJ e valor, um cliente por linha e até '.LeitorPlanilha::MAX_LINHAS.' linhas. Se preferir, envie a lista em PDF.');

            return null;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * Lista de recebimentos: só tenta quando o PDF tem cara de lista ou, na foto, quando a IA já viu mais de um cliente.
     * Devolve null quando não é lista: o arquivo segue o caminho normal, de um cliente só.
     */
    private function lerLista(ContextoConversa $ctx, Escopo $escopo, ?Solicitacao $solicitacao, array $arquivo, string $legenda, bool $variosClientes = false): ?array
    {
        if ($this->listaTentada) {
            return null;
        }
        $listas = app(LeitorListaNfse::class);
        $texto = $arquivo['mime'] === 'application/pdf'
            ? app(\App\Services\Documentos\ExtratorTextoPdfService::class)->extrair(null, (string) base64_decode($arquivo['base64'], true)) : '';
        if ($arquivo['mime'] === 'application/pdf' && trim($texto) !== '') {
            $prestador = $escopo->empresaId ? $this->autorizacao->empresa($ctx->operadoraId, $escopo->empresaId)?->cnpj : null;
            if (! $listas->pareceLista($texto, $prestador)) {
                return null;
            }
        } elseif (! $variosClientes) {
            return null;
        }
        $this->listaTentada = true;
        $this->responder($ctx, $solicitacao, 'Recebi o arquivo. Estou lendo e já respondo.');

        return $listas->conferir($this->ia->extrairLista($escopo, $arquivo['base64'], $arquivo['mime'], $legenda), $texto);
    }

    /** @return array{base64: string, mime: string}|null */
    private function baixar(ContextoConversa $ctx, Mensagem $mensagem): ?array
    {
        $midia = (array) $mensagem->midia;
        $limites = (array) config('emissor_virtual.midia');
        // Sem tamanho informado não se baixa: o arquivo inteiro iria para a memória do worker.
        $bytes = (int) ($midia['bytes'] ?? 0);
        if ($bytes <= 0 || $bytes > ($mensagem->tipo === 'planilha' ? LeitorPlanilha::MAX_BYTES : (int) $limites['max_bytes'])
            || ($mensagem->tipo === 'pdf' && (int) ($midia['paginas'] ?? 0) > (int) $limites['max_paginas_pdf'])) {
            return null;
        }
        $baixado = $this->transporte->baixarMidia($ctx->canal, ['key' => (array) ($midia['key'] ?? []), 'message' => []]);
        $binario = $baixado ? base64_decode((string) $baixado['base64'], true) : false;
        if ($binario === false || $binario === '' || strlen($binario) > (int) $limites['max_bytes']) {
            return null;
        }
        // O tipo real do arquivo prevalece sobre o informado na mensagem.
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($binario) ?: '';
        $aceitos = match ($mensagem->tipo) {
            'audio' => $limites['mimes_audio'], 'imagem' => $limites['mimes_imagem'], 'pdf' => $limites['mimes_pdf'],
            // O conteúdo é validado pelo leitor de planilha; aqui basta não ser imagem, PDF nem programa.
            'planilha' => $limites['mimes_planilha'] ?? [], default => [],
        };
        if ($mensagem->tipo === 'audio' && str_starts_with($mime, 'audio/') === false && $mime !== 'video/webm' && $mime !== 'application/ogg') {
            return null;
        }
        if ($mensagem->tipo !== 'audio' && ! in_array($mime, $aceitos, true)) {
            return null;
        }
        if ($mime === 'application/pdf' && preg_match_all('/\/Type\s*\/Page[^s]/', $binario) > (int) $limites['max_paginas_pdf']) {
            return null;
        }

        return ['base64' => base64_encode($binario), 'mime' => $mime === 'application/ogg' ? 'audio/ogg' : $mime];
    }

    /** @return array<string, mixed>|null */
    private function dadosDoAnexo(ContextoConversa $ctx, int $empresaId, ?Solicitacao $solicitacao, string $legenda, array $decisao): ?array
    {
        $m = $decisao['midia'];
        $d = $decisao['dados'];
        $atuais = (array) ($solicitacao?->dados ?? []);
        if (! in_array($decisao['caminho'], ['nova_nota', 'continuar', 'corrigir'], true)
            || $decisao['parece_confirmacao'] || ! $m['legivel'] || $m['tipo'] === 'outro'
            || $m['titulares'] > 1 || ($m['tipo'] === 'cadastro' && $m['titulares'] !== 1)
            || in_array($atuais['aguardando'] ?? null, ['tomador', 'servico', 'referencia'], true)) {
            return null;
        }
        // Os trechos são evidências propostas pela IA, não uma segunda leitura independente.
        // Nunca guardar os trechos nem confiar neles para emitir; o resumo continua obrigatório.
        $evidencia = $m['trechos']."\n".$legenda;
        $normal = InterpretadorMensagem::normalizar($evidencia);
        $contido = fn (string $v) => InterpretadorMensagem::normalizar($v) !== '' && str_contains($normal, InterpretadorMensagem::normalizar($v));
        $leg = $this->interpretador->extrair($legenda);
        $lidos = $this->interpretador->extrair($evidencia);
        if (count($lidos['documentos']) > 1 || $leg['documentos_invalidos'] !== [] || count($leg['valores']) > 1
            || ($m['tipo'] === 'pedido' && count($lidos['valores']) > 1)) {
            return null;
        }
        $extras = [];
        $documento = preg_replace('/\D/', '', (string) $d['documento']);
        if ($d['documento'] !== null) {
            if ($m['titulares'] !== 1 || ! self::documentoValido($documento) || ! in_array($documento, $lidos['documentos'], true)
                || ($leg['documentos'] !== [] && $leg['documentos'][0] !== $documento)
                || (! empty($atuais['documento']) && $atuais['documento'] !== $documento)) {
                return null;
            }
            $extras['documento'] = $documento;
        } elseif ($leg['documentos'] !== [] || array_intersect((array) ($atuais['alertas'] ?? []), ['documentos', 'documento_invalido'])) {
            return null;
        }
        if ($d['nome_cliente'] !== null) {
            $nome = mb_substr(trim($d['nome_cliente']), 0, 255);
            if ($m['titulares'] !== 1 || mb_strlen($nome) < 2 || ! $contido($nome)
                || ($leg['nome'] !== null && InterpretadorMensagem::normalizar($leg['nome']) !== InterpretadorMensagem::normalizar($nome))
                || ((! empty($atuais['nome']) || ! empty($atuais['nome_busca']) || ! empty($atuais['tomador_id'])) && ! $this->mesmoCliente($atuais, $nome))) {
                return null;
            }
            if (empty($atuais['tomador_id'])) {
                $extras[isset($extras['documento']) || ! empty($atuais['documento']) ? 'nome' : 'nome_busca'] = $nome;
            }
        }
        if ($d['valor'] !== null) {
            $valor = $this->interpretador->canonico($d['valor']);
            $literal = $m['valor_literal'];
            if ($valor === null || $literal === null || $this->interpretador->canonico($literal) !== $valor
                || ! preg_match('/(?<![\d.,])'.preg_quote($literal, '/').'(?![\d.,])/', $m['tipo'] === 'cadastro' ? $legenda : $evidencia)
                || ($leg['valores'] !== [] && $leg['valores'][0] !== $valor)) {
                return null;
            }
            $extras['valor'] = $valor;
        } elseif ($leg['valores'] !== [] || in_array('valores', (array) ($atuais['alertas'] ?? []), true)) {
            return null;
        }
        $config = Configuracao::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->where('empresa_id', $empresaId)->first();
        if ($d['servico'] !== null) {
            $servicos = $config ? $this->servicosDaEmpresa($ctx->operadoraId, $empresaId, $config) : collect();
            $citados = $config ? $this->interpretador->servicosCitados($m['tipo'] === 'cadastro' ? $legenda : $evidencia, $servicos->pluck('nome', 'id')->all(), (array) $config->aliases_servicos) : [];
            $servico = $servicos->first(fn ($s) => InterpretadorMensagem::normalizar($s->nome) === InterpretadorMensagem::normalizar($d['servico']));
            if (! $servico || count($citados) !== 1 || (int) $citados[0] !== (int) $servico->id) {
                return null;
            }
            $extras['servico_id'] = (int) $servico->id;
        }
        if ($d['email'] !== null) {
            if (! filter_var($d['email'], FILTER_VALIDATE_EMAIL) || ! str_contains(Str::lower($evidencia), Str::lower($d['email']))) {
                return null;
            }
            $extras['email'] = Str::lower($d['email']);
        }
        if ($d['complemento'] !== null) {
            if ($config && $config->complemento_descricao !== 'nao') {
                if ($m['tipo'] !== 'pedido' || ! $contido($d['complemento'])) {
                    return null;
                }
                $extras['complemento'] = $d['complemento'];
            }
        }
        $endereco = array_intersect_key($d['endereco'], array_flip(['cep', 'logradouro', 'numero', 'complemento', 'bairro', 'cidade', 'uf']));
        foreach (array_filter($endereco) as $campo => $v) {
            if ($campo === 'cep') {
                $cep = preg_replace('/\D/', '', $v);
                if (strlen($cep) !== 8 || ! preg_match('/(?<!\d)'.substr($cep, 0, 5).'-?'.substr($cep, 5).'(?!\d)/', $evidencia)) {
                    return null;
                }
            } elseif (! $contido($v)) {
                return null;
            }
        }
        if ($endereco = self::endereco($endereco)) {
            foreach ($endereco as $campo => $v) {
                if (! empty($atuais['endereco'][$campo]) && (string) $atuais['endereco'][$campo] !== (string) $v) {
                    return null;
                }
            }
            $extras['endereco'] = $endereco;
        }
        foreach (['valor', 'servico_id', 'email', 'complemento'] as $campo) {
            if (isset($extras[$campo], $atuais[$campo]) && (string) $extras[$campo] !== (string) $atuais[$campo]) {
                return null;
            }
        }
        if ($m['tipo'] === 'cadastro' && ! isset($extras['documento']) && ! isset($extras['nome_busca']) && ! isset($extras['nome'])) {
            return null;
        }

        return $extras !== [] ? $extras : null;
    }

    /** @return array<string, mixed>|null */
    private function validarExtracao(?array $dados): ?array
    {
        if (! is_array($dados) || ($dados['legivel'] ?? true) === false || (int) ($dados['titulares'] ?? 1) !== 1) {
            return null;
        }
        $extras = [];
        $documento = preg_replace('/\D/', '', (string) ($dados['documento'] ?? ''));
        if ($documento !== '' && self::documentoValido($documento)) {
            $extras['documento'] = $documento;
        }
        if (is_string($dados['nome'] ?? null) && trim($dados['nome']) !== '') {
            $extras['nome'] = mb_substr(trim($dados['nome']), 0, 255);
        }
        if (is_string($dados['email'] ?? null) && filter_var($dados['email'], FILTER_VALIDATE_EMAIL)) {
            $extras['email'] = Str::lower($dados['email']);
        }
        $endereco = self::endereco((array) ($dados['endereco'] ?? []));
        if ($endereco) {
            $extras['endereco'] = $endereco;
        }

        return isset($extras['documento']) || isset($extras['nome']) ? $extras : null;
    }

    /**
     * Rua ou bairro que o CEP não trouxe, ou a correção deles no resumo. Lido antes das demais regras: em
     * "Rua 7 de Setembro, 120" não há valor nem mês. Devolve false quando a mensagem é outra coisa.
     */
    private function enderecoInformado(ContextoConversa $ctx, Solicitacao $solicitacao, string $texto, ?string $intencao): bool
    {
        $dados = (array) ($solicitacao->dados ?? []);
        $campo = $solicitacao->estado === 'coletando' ? ($dados['aguardando'] ?? null) : null;
        if (in_array($campo, ['logradouro', 'bairro'], true) && ($correcao = $this->interpretador->correcaoEndereco($texto)) !== null) {
            $endereco = $correcao; // "O bairro é Camobi" em resposta à rua corrige o bairro.
        } elseif (in_array($campo, ['logradouro', 'bairro'], true)) {
            $rua = $campo === 'logradouro' && $this->interpretador->comecaComLogradouro($texto);
            if (! $rua && preg_match('/^(?:(?:eu|ainda) )*nao (?:sei|tenho|lembro)\b/', InterpretadorMensagem::normalizar($texto))) {
                $this->diagnostico['ia_decisao'] = 'atalho';
                $this->rotulo = '[explicou que precisa do endereço e ofereceu o escritório]';
                $solicitacao->update(['expira_em' => now()->addMinutes((int) config('emissor_virtual.expiracao_solicitacao_minutos'))]);
                $this->responder($ctx, $solicitacao, 'Para este serviço, a nota exige o endereço completo do cliente, e falta '.self::falta($campo).'.'
                    ."\n\nSeu pedido continua aberto: quando tiver a informação, envie aqui. Se preferir, escreva *falar com alguém*. Para desistir, responda *CANCELAR*.");

                return true;
            }
            $config = $this->config($solicitacao);
            if (! $rua && ($intencao !== null || $this->interpretador->servicosCitados($texto,
                $this->servicosPermitidos($solicitacao, $config)->pluck('nome', 'id')->all(), (array) $config->aliases_servicos) !== [])) {
                return false; // Comando ou troca de serviço, que pode até dispensar o endereço.
            }
            $endereco = $this->interpretador->enderecoDigitado($texto, $campo);
        } elseif ($solicitacao->estado === 'aguardando_confirmacao' && ! empty($dados['endereco']['cep'])) {
            $endereco = $this->interpretador->correcaoEndereco($texto);
        } else {
            return false;
        }
        if ($endereco === null) {
            return false;
        }
        $this->diagnostico['ia_decisao'] = 'atalho';
        unset($dados['aguardando'], $dados['alertas']);
        $dados['endereco'] = array_merge((array) ($dados['endereco'] ?? []), $endereco);
        $this->origem($dados, 'endereco', 'mensagem');
        $solicitacao->forceFill(['dados' => $dados, 'estado' => 'coletando', 'versao' => (int) $solicitacao->versao + 1, 'resumo_hash' => null, 'resumo_expira_em' => null,
            'expira_em' => now()->addMinutes((int) config('emissor_virtual.expiracao_solicitacao_minutos'))])->save();
        $this->avaliar($ctx, $solicitacao);

        return true;
    }

    /**
     * Conversa no meio do pedido ("já passei isso", "não sei", "te mando em 10 minutos") nunca vira dado da nota. Tira do texto
     * os trechos de conversa; se não sobrar nada, devolve o tipo dela para responder sem alterar o pedido.
     */
    private function separarConversa(ContextoConversa $ctx, Solicitacao $solicitacao, string &$texto): ?string
    {
        $dados = (array) ($solicitacao->dados ?? []);
        $campo = $solicitacao->estado === 'coletando' ? ($dados['aguardando'] ?? null) : null;
        if ($solicitacao->estado === 'selecionando_empresa'
            || ($campo === 'numero_endereco' && $this->interpretador->numeroEndereco($texto) !== null)
            || (in_array($campo, ['tomador', 'servico'], true) && $this->interpretador->escolhaOpcao($texto, $this->rotulosOpcoes($solicitacao, $campo, (array) ($dados['opcoes'] ?? []))) !== null)) {
            return null;
        }
        $config = $this->config($solicitacao);
        $citaServico = ! in_array($campo, ['complemento', 'nome'], true) && $this->interpretador->servicosCitados($texto,
            $this->servicosPermitidos($solicitacao, $config)->pluck('nome', 'id')->all(), (array) $config->aliases_servicos) !== [];
        $lido = $this->interpretador->semConversa($texto, soInicio: $campo === 'complemento');
        if ($citaServico && in_array('', [$lido['texto'], (string) $lido['tipo']], true)) {
            return null; // "Consulta", "pode ser consulta": troca o serviço, em qualquer ponto do pedido.
        }
        if ($lido['tipo'] === null) {
            return match (true) {
                $campo === 'complemento' => $this->complementoRespondido($texto) === null,
                in_array($campo, ['logradouro', 'bairro'], true) => $this->interpretador->enderecoDigitado($texto, $campo) === null && $this->interpretador->semDado($texto),
                $campo === 'numero_endereco' => $this->interpretador->semDado($texto),
                default => false,
            } || $this->conversaPelaIa($ctx, $solicitacao, $campo, $texto) ? 'frase' : null;
        }
        if ($lido['texto'] !== '') {
            $texto = $lido['texto'];

            return $this->conversaPelaIa($ctx, $solicitacao, $campo, $texto) ? 'frase' : null;
        }

        // Para o nome, a IA ainda procura um nome dentro da frase.
        return $campo === 'nome' && $this->ia->disponivel() ? null : $lido['tipo'];
    }

    /**
     * Nome, rua, bairro e descrição são texto livre, e nenhuma lista de frases cobre tudo: o que passou pelas regras sem um sinal
     * claro do dado é conferido pela IA. Sem ela, vale a leitura das regras, e o resumo mostra tudo antes do SIM.
     */
    private function conversaPelaIa(ContextoConversa $ctx, Solicitacao $solicitacao, ?string $campo, string $texto): bool
    {
        $i = $this->interpretador;
        $e = $i->extrair($texto);
        if ($e['documentos'] || $e['cep'] || $e['email'] || preg_match('/^\s*(?:nome|raz[aã]o social|bairro|rua|descri[cç][aã]o)\b[^:]{0,20}:/iu', $texto)) {
            return false;
        }
        if (in_array($campo, ['documento', 'tomador'], true)) {
            $nome = $i->nomeSolto($texto);
            $empresa = $nome !== null ? $this->autorizacao->empresa($ctx->operadoraId, (int) $solicitacao->empresa_id) : null;
            if (! $empresa || $this->buscarPorNome($empresa, $nome)->isNotEmpty()) {
                return false;
            }
        }
        $pedido = match ($campo) {
            'documento', 'tomador', 'nome' => $campo === 'nome' && $i->nomeRespondido($texto) === null ? null : 'nome completo ou razão social do cliente',
            'logradouro' => $i->comecaComLogradouro($texto) || $i->enderecoDigitado($texto, $campo) === null ? null : 'rua ou logradouro do endereço do cliente',
            'bairro' => $i->enderecoDigitado($texto, $campo) === null ? null : 'bairro ou localidade do endereço do cliente',
            'complemento' => 'descrição complementar do serviço, que sai impressa na nota',
            default => null,
        };

        return $pedido !== null && $this->ia->ehConversa(new Escopo($ctx->operadoraId, (int) $solicitacao->empresa_id, $solicitacao->id, $ctx->mensagem?->id), $pedido, $texto) === true;
    }

    /** Descrição complementar respondida; "Descrição: ..." vale sempre, e conversa não vale. */
    private function complementoRespondido(string $texto): ?string
    {
        $expresso = preg_match('/^\s*descri[cç][aã]o(?:\s+complementar)?\s*:\s*(.+)$/isu', $texto, $m);
        $texto = trim($expresso ? $m[1] : $texto);

        return $texto !== '' && ($expresso || $this->interpretador->pareceDescricao($texto)) ? mb_substr($texto, 0, 300) : null;
    }

    /** Responde à conversa e repete o que falta, sem mexer nos dados nem no resumo que aguarda o SIM. */
    private function responderSemDado(ContextoConversa $ctx, Solicitacao $solicitacao, string $tipo, string $texto): void
    {
        $this->diagnostico['ia_decisao'] = 'atalho';
        $this->rotulo = '[respondeu à conversa e repetiu o que falta no pedido]';
        $dados = (array) $solicitacao->dados;
        $campo = $solicitacao->estado === 'coletando' ? ($dados['aguardando'] ?? null) : null;
        $solicitacao->update(['expira_em' => now()->addMinutes((int) config('emissor_virtual.expiracao_solicitacao_minutos'))]);
        $porque = $tipo === 'pergunta' && preg_match('/^(?:por ?que|(?:pra|para) que)\b|\bprecisa\b/', InterpretadorMensagem::normalizar($texto));
        $escritorio = ' Se preferir, escreva *falar com alguém*.';
        $abertura = match (true) {
            $tipo === 'espera' => 'Sem problema, eu aguardo.',
            $campo === 'complemento' && ($porque || $tipo === 'sem_dado') => 'O escritório exige essa descrição em todas as notas.',
            in_array($campo, ['cep', 'logradouro', 'bairro', 'numero_endereco'], true) && ($porque || $tipo === 'sem_dado') => 'Para este serviço, a nota exige o endereço completo do cliente.',
            in_array($campo, ['documento', 'nome'], true) && $porque => 'A nota precisa identificar o cliente.',
            $solicitacao->estado === 'aguardando_confirmacao' => in_array($tipo, ['reclamacao', 'irritacao', 'nao_sei', 'ja_informado', 'frase'], true)
                ? 'Não mudei nada na nota. Se algo estiver errado, envie o dado certo, por exemplo: *valor 350,00*.'.$escritorio : 'Não mudei nada na nota.',
            $tipo === 'ja_informado' => 'Desculpe, não consegui identificar essa informação no que você já enviou.'.$escritorio,
            in_array($tipo, ['nao_sei', 'reclamacao', 'irritacao'], true) => 'Tudo bem, não registrei nada dessa mensagem.'.$escritorio,
            $campo === 'complemento' => 'Não registrei essa mensagem como descrição. Se for ela mesma, escreva *Descrição:* antes do texto.',
            default => 'Não encontrei a resposta nessa mensagem.',
        };
        if ($campo === null || ! empty($dados['lista'])) {
            $this->responder($ctx, $solicitacao, $abertura."\n\n".$this->lembrete($solicitacao));

            return;
        }
        $this->abertura = $abertura;
        $this->avaliar($ctx, $solicitacao);
    }

    private function incorporar(ContextoConversa $ctx, Solicitacao $solicitacao, string $texto, array $extras): void
    {
        $dados = (array) ($solicitacao->dados ?? []);
        $antes = $dados;
        $config = $this->config($solicitacao);
        $aguardando = $dados['aguardando'] ?? null;
        unset($dados['aguardando'], $dados['alertas']);
        $e = $this->interpretador->extrair($texto);
        $escolha = $this->interpretador->escolhaNumerica($texto);

        $escolhida = in_array($aguardando, ['tomador', 'servico'], true)
            ? $this->interpretador->escolhaOpcao($texto, $this->rotulosOpcoes($solicitacao, $aguardando, (array) ($dados['opcoes'] ?? []))) : null;
        if ($escolhida !== null && ! empty($dados['sugestao']) && $escolhida['resto'] === trim($texto)
            && ! $this->mesmoCliente(['tomador_id' => $dados['opcoes'][$escolhida['indice'] - 1] ?? null], (string) $this->interpretador->nomeSolto($texto))) {
            // "Valdecir Souza" não aceita a sugestão "Valdecir Dal Ongaro" só por ter uma palavra igual.
            $escolhida = null;
        }
        unset($dados['sugestao']);
        if ($escolhida !== null) {
            $campo = $aguardando === 'tomador' ? 'tomador_id' : 'servico_id';
            $dados[$campo] = (int) $dados['opcoes'][$escolhida['indice'] - 1];
            $this->origem($dados, $campo, 'escolha');
            // O resto da mensagem pode corrigir outro dado ("a segunda, o valor é 380"); o número da opção não entra.
            $e = $this->interpretador->extrair($escolhida['resto']);
            $texto = $escolhida['resto'];
            if ($aguardando === 'tomador') {
                $e['nome'] = null;
            }
        } elseif (in_array($aguardando, ['tomador', 'servico'], true) && $escolha !== null) {
            // Opção inexistente ("5" com duas opções): não é valor da nota; a lista é apresentada de novo.
            $e['valores'] = [];
        } elseif ($aguardando === 'complemento' && ($complemento = $this->complementoRespondido($texto)) !== null) {
            $dados['complemento'] = $complemento;
            $this->origem($dados, 'complemento', 'mensagem');
        } elseif ($aguardando === 'nome' && $e['documentos'] === [] && trim($texto) !== '') {
            // "Eu já passei o nome" não é o nome do cliente: a IA procura um nome na frase; sem ele, pergunta de novo.
            $nome = $this->interpretador->nomeRespondido($texto) ?? $this->nomeNaFrase($ctx, $solicitacao, $config, $texto);
            if ($nome !== null) {
                $dados['nome'] = $nome;
                $this->origem($dados, 'nome', 'mensagem');
            } else {
                $dados['alertas'][] = 'nome';
            }
        } elseif ($aguardando === null && ! empty($dados['nome']) && empty($dados['tomador_id']) && ($nome = $this->interpretador->correcaoNome($texto)) !== null) {
            $dados['nome'] = $nome;
            $this->origem($dados, 'nome', 'mensagem');
        } elseif ($aguardando === 'numero_endereco' && $e['cep'] === null && ($numero = $this->interpretador->numeroEndereco($texto)) !== null) {
            $dados['endereco']['numero'] = $numero;
            $e['valores'] = []; // O número da casa não substitui o valor da nota.
            $this->origem($dados, 'endereco', 'mensagem');
        } elseif ($aguardando === 'cep' && $e['cep'] === null && preg_match('/^\D*(\d{5})-?(\d{3})\D*$/', trim($texto), $m)) {
            $e['cep'] = $m[1].$m[2];
        } elseif ($aguardando === 'valor' && $e['valores'] === [] && ($v = $this->interpretador->canonico(trim(str_ireplace(['r$', 'reais'], '', $texto)))) !== null) {
            $e['valores'] = [$v];
        }
        if ($aguardando === 'referencia') {
            $dados['referencia'] = ReferenciaDescricao::escolher($texto, (array) ($dados['opcoes'] ?? []), $escolha);
            $this->origem($dados, 'referencia', 'escolha');
            // Mesmo uma opção inválida não pode substituir o valor já coletado.
            $e['valores'] = [];
        } elseif (ReferenciaDescricao::mencoes($texto) !== [] && ! in_array($aguardando, ['nome', 'cep', 'numero_endereco', 'complemento'], true)) {
            $dados['referencia'] = ReferenciaDescricao::escolher($texto, ReferenciaDescricao::opcoes(now()), null);
            $this->origem($dados, 'referencia', 'mensagem');
        }
        if (in_array($aguardando, ['tomador', 'servico', 'referencia'], true)) {
            unset($dados['opcoes']);
        }

        if (count($e['documentos']) === 1) {
            if (($dados['documento'] ?? null) !== $e['documentos'][0]) {
                unset($dados['tomador_id']);
            }
            $dados['documento'] = $e['documentos'][0];
            $this->origem($dados, 'documento', 'mensagem');
        } elseif (count($e['documentos']) > 1) {
            $dados['alertas'][] = 'documentos';
        } elseif ($e['documentos_invalidos']) {
            $dados['alertas'][] = 'documento_invalido';
        }
        if (count($e['valores']) === 1) {
            $dados['valor'] = $e['valores'][0];
            $this->origem($dados, 'valor', 'mensagem');
        } elseif (count($e['valores']) > 1) {
            $dados['alertas'][] = 'valores';
            $dados['valores_encontrados'] = $e['valores'];
        }
        if ($e['email']) {
            $dados['email'] = $e['email'];
        }
        if ($e['cep']) {
            if (! empty($dados['endereco']['cep']) && $dados['endereco']['cep'] !== $e['cep']) {
                // CEP corrigido: rua, bairro e cidade do anterior não valem para o novo.
                unset($dados['endereco']['logradouro'], $dados['endereco']['bairro'], $dados['endereco']['codigo_municipio_ibge'], $dados['endereco']['uf']);
            }
            $dados['endereco']['cep'] = $e['cep'];
        }
        if ($e['nome'] && empty($dados['documento']) && empty($dados['tomador_id'])) {
            $dados['nome_busca'] = $e['nome'];
            unset($dados['nome'], $dados['nome_ia'], $dados['sugestao_recusada']);
        }
        if ($e['complemento'] && $config->complemento_descricao !== 'nao') {
            $dados['complemento'] = $e['complemento'];
            $this->origem($dados, 'complemento', 'mensagem');
        }
        $servicos = $this->servicosPermitidos($solicitacao, $config);
        $citados = $this->interpretador->servicosCitados($texto, $servicos->pluck('nome', 'id')->all(), (array) $config->aliases_servicos);
        $citados = array_values(array_intersect($citados, $servicos->pluck('id')->all()));
        if (count($citados) === 1) {
            $dados['servico_id'] = $citados[0];
            $this->origem($dados, 'servico_id', 'mensagem');
        }
        $solto = $this->caminhoIa === null && $extras === [] && $escolhida === null && ! $e['nome'] && empty($dados['tomador_id'])
            ? $this->interpretador->nomeSolto($texto, [...$servicos->pluck('nome')->all(), ...array_column((array) $config->aliases_servicos, 'alias')]) : null;
        if ($solto !== null && in_array($aguardando, ['documento', 'tomador'], true)) {
            // Resposta à pergunta sobre o cliente: o nome vale mesmo junto do CPF/CNPJ.
            $this->nomeInformado($dados, $solto);
        }
        if ($this->dadosIa !== null) {
            $this->aplicarDadosIa($dados, $config, $servicos, $escolhida !== null, count($e['documentos']) === 1, $citados !== []);
        }
        foreach ($extras as $campo => $valor) {
            if ($campo === 'endereco') {
                $dados['endereco'] = array_merge($valor, array_filter((array) ($dados['endereco'] ?? [])));
            } elseif ($campo !== 'documento' || empty($dados['documento'])) {
                if ($campo === 'documento') {
                    unset($dados['tomador_id']);
                }
                $dados[$campo] = $valor;
            }
            $this->origem($dados, $campo, 'documento_enviado');
        }

        $faltaTomador = empty($dados['documento']) && empty($dados['tomador_id']) && empty($dados['nome_busca']) && empty($dados['nome']);
        if ((empty($dados['valor']) || $faltaTomador) && ! in_array('valores', $dados['alertas'] ?? [], true)
            && $this->caminhoIa === null && $this->interpretador->temTextoLivre($texto) && $this->ia->disponivel()
            // Com a IA decidindo o caminho, os anexos também usam a decisão única (6d).
            && ($extras !== [] || $this->modoIa !== 'ligada')) {
            try {
                $this->complementarComIa($ctx, $solicitacao, $config, $servicos, $texto, $dados);
            } catch (LimiteIaAtingido) {
                $this->diagnostico['ia_extracao'] = 'limite';
                $dados['alertas'][] = 'ia_limite';
            }
        }
        if ($solto !== null && empty($dados['documento']) && empty($dados['nome'])
            && (empty($dados['nome_busca']) ? $this->diagnostico['ia_extracao'] !== 'retornou_dados' : $dados['nome_busca'] === $solto)) {
            // Sem a leitura da IA, o nome escrito sem "para" não se perde.
            $this->nomeInformado($dados, $solto);
            if (! empty($dados['valor'])) {
                $dados['alertas'] = array_values(array_diff((array) ($dados['alertas'] ?? []), ['ia_limite']));
            }
        }

        if ($this->relevantes($dados) != $this->relevantes($antes)) {
            $solicitacao->versao = (int) $solicitacao->versao + 1;
            $solicitacao->resumo_hash = null;
            $solicitacao->resumo_expira_em = null;
            $solicitacao->estado = 'coletando';
        }
        $solicitacao->dados = $dados;
        $solicitacao->expira_em = now()->addMinutes((int) config('emissor_virtual.expiracao_solicitacao_minutos'));
        $solicitacao->save();
    }

    private function nomeNaFrase(ContextoConversa $ctx, Solicitacao $solicitacao, Configuracao $config, string $texto): ?string
    {
        // Com a IA decidindo o caminho, ela já leu esta mensagem.
        if ($this->caminhoIa !== null || ! $this->ia->disponivel()) {
            return null;
        }
        try {
            $r = $this->ia->interpretar(new Escopo($ctx->operadoraId, (int) $solicitacao->empresa_id, $solicitacao->id, $ctx->mensagem?->id),
                $texto, (string) $config->contexto, []);
        } catch (LimiteIaAtingido) {
            return null;
        }
        $nome = is_string($r['nome_tomador'] ?? null) ? mb_substr(trim($r['nome_tomador']), 0, 255) : '';

        return InterpretadorMensagem::nomeCompleto($nome) && $this->interpretador->nomeRespondido($nome) !== null
            && str_contains(InterpretadorMensagem::normalizar($texto), InterpretadorMensagem::normalizar($nome)) ? $nome : null;
    }

    /**
     * Nome completo já dito no pedido ("nota para o Luiz Augusto Ferro"), para cadastrar sem perguntar de novo.
     * Sai o serviço citado junto; se sobrar palavra de conversa, null e o nome é perguntado.
     */
    private function nomeDoPedido(Solicitacao $solicitacao, Configuracao $config, array $dados): ?string
    {
        $nome = $this->interpretador->nomeSolto((string) ($dados['nome_busca'] ?? ''), [...$this->servicosPermitidos($solicitacao, $config)->pluck('nome')->all(),
            ...array_column((array) $config->aliases_servicos, 'alias')]);

        return $nome !== null && InterpretadorMensagem::nomeCompleto($nome) ? $nome : null;
    }

    /** Nome escrito pelo solicitante: serve para a busca e, se completo, para o cadastro de um cliente novo. */
    private function nomeInformado(array &$dados, string $nome): void
    {
        unset($dados['nome'], $dados['nome_ia'], $dados['sugestao_recusada']);
        $dados['nome_busca'] = $nome;
        $this->origem($dados, 'nome_busca', 'mensagem');
        if (InterpretadorMensagem::nomeCompleto($nome)) {
            $dados['nome'] = $nome;
            $this->origem($dados, 'nome', 'mensagem');
        }
    }

    /**
     * Textos das opções apresentadas, na mesma ordem, para reconhecer a escolha pelo nome.
     *
     * @param  list<int>  $ids
     * @return list<string>
     */
    private function rotulosOpcoes(Solicitacao $solicitacao, string $tipo, array $ids): array
    {
        $modelo = $tipo === 'tomador' ? Tomador::class : \App\Models\Nfse\Servico::class;
        $nomes = $modelo::withoutGlobalScopes()->where('empresa_operadora_id', $solicitacao->empresa_operadora_id)
            ->where('empresa_id', $solicitacao->empresa_id)->whereIn('id', $ids)->pluck('nome', 'id');

        return array_map(fn ($id) => (string) ($nomes[$id] ?? ''), array_values($ids));
    }

    /**
     * Etapa 6c: a IA escolhe o caminho quando os atalhos (D-34) não resolvem a mensagem. Volta null, e as regras
     * respondem como antes, sem IA ligada para o escritório, com arquivo (parte 6d), na escolha da empresa (trava),
     * acima do tamanho ou do limite do atendimento, em falha, demora ou limite diário, e na divergência (3.3):
     * com confiança baixa, ou média quando a regra também tem um caminho, vale a regra.
     *
     * @param  array<string, mixed>  $extras
     */
    private function decidirComIa(ContextoConversa $ctx, Collection $vinculos, ?Solicitacao $solicitacao, string $texto, array $extras, ?string $intencao, ?array $anexo = null, bool $aguardandoMotivo = false): ?array
    {
        $motivo = match (true) {
            $this->modoIa === 'desligada' => 'desligada',
            $extras !== [] && $anexo === null => 'arquivo',
            $anexo === null && trim($texto) === '' => 'sem_texto',
            $solicitacao?->estado === 'selecionando_empresa' => 'escolha_empresa',
            $this->atendimento === null => 'sem_atendimento',
            ! ($anexo === null ? $this->ia->disponivel() : $this->ia->disponivelParaAnexo()) => 'indisponivel',
            default => null,
        };
        if ($motivo !== null) {
            $this->diagnostico['ia_decisao'] = $motivo;

            return null;
        }
        $aguardando = $solicitacao?->dados['aguardando'] ?? null;
        $rotulos = in_array($aguardando, ['tomador', 'servico'], true)
            ? $this->rotulosOpcoes($solicitacao, $aguardando, (array) ($solicitacao->dados['opcoes'] ?? [])) : [];
        $motivo = match (true) {
            $anexo === null && ! $aguardandoMotivo && $this->interpretador->atalho($texto, $intencao, $aguardando, $rotulos) => 'atalho',
            mb_strlen($texto) > (int) config('emissor_virtual.ia.tamanho_mensagem_decisao') => 'mensagem_longa',
            (int) $this->atendimento->chamadas_ia >= (int) config('emissor_virtual.ia.decisoes_por_atendimento') => 'limite_atendimento',
            default => null,
        };
        if ($motivo !== null) {
            $this->diagnostico['ia_decisao'] = $motivo;

            return null;
        }
        $empresaId = $solicitacao ? $solicitacao->empresa_id : ($vinculos->count() === 1 ? $vinculos->first() : $this->empresaDaConversa($vinculos, $texto))['empresa_id'] ?? null;
        $config = $empresaId ? Configuracao::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->where('empresa_id', $empresaId)->first() : null;
        $servicos = $config ? $this->servicosDaEmpresa($ctx->operadoraId, (int) $empresaId, $config)->pluck('nome')->all() : [];
        $pedido = [
            'escopo' => new Escopo($ctx->operadoraId, $empresaId ? (int) $empresaId : null, $solicitacao?->id, $ctx->mensagem?->id),
            'texto' => $texto,
            'dados' => [
                'hoje' => now()->format('Y-m-d').' ('.now()->locale('pt_BR')->dayName.')',
                'contexto' => (string) ($config?->contexto ?? ''),
                'servicos' => $servicos,
                'estado' => $this->estadoParaIa($solicitacao, $vinculos)
                    .($aguardandoMotivo ? "\nHá um cancelamento de NFS-e aguardando o motivo." : ''),
                'historico' => HistoricoAtendimento::paraIa($this->atendimento),
            ],
            'anexo' => $anexo,
        ];
        if ($this->modoIa === 'sombra') {
            // Captura o contexto anterior à resposta, mas não disputa a cota com a leitura normal desta mensagem.
            $this->sombraPendente = $pedido;

            return null;
        }

        $decisao = $this->executarDecisao($pedido);
        if ($decisao === null) {
            return null;
        }
        if ($anexo === null) {
            try {
                $regra = $intencao ?? ($solicitacao || $this->pareceEmissao($ctx, $vinculos, $texto) ? 'emissao' : 'fora_do_assunto');
                $this->compararCaminhos($regra, $decisao);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Emissor Virtual: falha ao comparar caminhos.', ['tipo' => $e::class]);
            }
        }
        if ($decisao['confianca'] === 'baixa' || ($decisao['confianca'] === 'media' && ($intencao !== null || $anexo !== null))) {
            $this->diagnostico['ia_decisao'] = 'regras_prevaleceram';

            return null;
        }
        $this->diagnostico['ia_decisao'] = 'aplicada';
        $this->caminhoIa = $decisao['caminho'];
        $this->textoIa = $texto;

        return $decisao;
    }

    private function prepararSombra(ContextoConversa $ctx, Collection $vinculos, ?Solicitacao $solicitacao, string $texto, array $extras, ?string $intencao): void
    {
        try {
            $this->decidirComIa($ctx, $vinculos, $solicitacao, $texto, $extras, $intencao, $this->arquivoSombra);
        } catch (\Throwable $e) {
            $this->diagnostico['ia_decisao'] = 'falha_ou_sem_resposta';
            \Illuminate\Support\Facades\Log::warning('Emissor Virtual: falha ao preparar comparação.', ['tipo' => $e::class]);
        }
    }

    private function finalizarSombra(ContextoConversa $ctx): void
    {
        $pedido = $this->sombraPendente;
        $this->sombraPendente = null;
        $this->arquivoSombra = null;
        if ($pedido === null) {
            return;
        }
        try {
            if (LiberacaoEmissorVirtual::iaCaminho($ctx->operadoraId) !== 'sombra') {
                $this->diagnostico['ia_decisao'] = 'desligada';

                return;
            }
            $decisao = $this->executarDecisao($pedido);
            if ($decisao !== null) {
                $this->diagnostico['ia_decisao'] = 'sombra';
                $this->compararCaminhos($this->intencaoAtual ?? 'fora_do_assunto', $decisao);
            }
        } catch (\Throwable $e) {
            // O diagnóstico é opcional; falha dele nunca falha a mensagem já tratada.
            $this->diagnostico['ia_decisao'] = 'falha_ou_sem_resposta';
            \Illuminate\Support\Facades\Log::warning('Emissor Virtual: falha na comparação em sombra.', ['tipo' => $e::class]);
        }
    }

    private function executarDecisao(array $pedido): ?array
    {
        $this->atendimento->chamadas_ia = (int) $this->atendimento->chamadas_ia + 1;
        try {
            $decisao = $this->ia->decidir($pedido['escopo'], $pedido['texto'], $pedido['dados'], $pedido['anexo']);
        } catch (LimiteIaAtingido) {
            $this->diagnostico['ia_decisao'] = 'limite';

            return null;
        }
        if ($decisao === null) {
            $this->diagnostico['ia_decisao'] = 'falha_ou_sem_resposta';

            return null;
        }
        $this->diagnostico['caminho_ia'] = $decisao['caminho'];
        $this->diagnostico['confianca_ia'] = $decisao['confianca'];

        return $decisao;
    }

    /** Compara famílias de intenções: as regras não distinguem novo pedido, correção e complemento. */
    private function compararCaminhos(string $regra, array $decisao): void
    {
        $familia = fn (string $caminho) => match ($caminho) {
            'nova_nota', 'continuar', 'corrigir', 'emissao' => 'emissao',
            'consulta_periodo', 'consultar_notas', 'consulta_notas' => 'consulta_notas',
            'reenviar', 'pdf' => 'pdf',
            'desistir', 'cancelar' => 'cancelar',
            'cumprimento', 'saudacao' => 'saudacao',
            'encerrar', 'agradecimento', 'despedida' => 'despedida',
            default => $caminho,
        };
        $caminho = $decisao['caminho'];
        $semDados = array_filter(array_intersect_key($decisao['dados'], array_flip(['documento', 'nome_cliente', 'valor', 'servico', 'complemento', 'email']))) === [];
        if (in_array($caminho, ['continuar', 'corrigir'], true) && $semDados && $decisao['parece_confirmacao']) {
            $caminho = 'confirmacao_informal';
        } elseif ($caminho === 'corrigir' && $semDados && $decisao['voltar_para'] !== null) {
            $caminho = 'voltar';
        }
        if (isset($decisao['midia']) && (! $decisao['midia']['legivel'] || $decisao['midia']['titulares'] > 1 || $decisao['midia']['tipo'] === 'outro')) {
            $caminho = 'mensagem_nao_lida';
        }
        $this->diagnostico['caminho_regra'] = $familia($regra);
        $this->diagnostico['comparacao_ia'] = $familia($regra) === $familia($caminho) ? 'concordam' : 'divergem';
    }

    /**
     * Leva o caminho da IA aos tratamentos que já existem (fluxo fixo). Nenhum caminho emite nota:
     * "parece confirmação" só repete o pedido de SIM, e a escolha da empresa continua por regra.
     *
     * @return array{0: ?string, 1: string, 2: ?array}
     */
    private function rotaDaDecisao(array $d, ?Solicitacao $solicitacao, string $texto): array
    {
        $dados = $d['dados'];
        $semDados = array_filter([$dados['documento'], $dados['nome_cliente'], $dados['valor'], $dados['servico'], $dados['complemento'], $dados['email']]) === [];
        $noTexto = fn (?string $valor) => $valor !== null && ($digitos = preg_replace('/\D/', '', $valor)) !== ''
            && str_contains((string) preg_replace('/\D/', '', $texto), $digitos) ? $digitos : null;
        $documento = ($doc = $noTexto($dados['documento'])) !== null && self::documentoValido($doc) ? $doc : null;
        $caminho = $d['caminho'];
        if ($caminho === 'corrigir' && $semDados && $d['voltar_para'] !== null) {
            $caminho = 'voltar';
        }
        if (in_array($caminho, ['continuar', 'corrigir'], true) && $d['parece_confirmacao'] && $semDados) {
            // "Pode mandar", "fechado": nunca emite. Com o resumo na tela, repete o pedido de SIM; sem ele, segue o pedido.
            return match (true) {
                $solicitacao?->estado === 'aguardando_confirmacao' => ['confirmacao_informal', $texto, null],
                // "É esse mesmo" ao nome parecido: aceita o cliente sugerido, nunca a emissão.
                $solicitacao?->estado === 'coletando' && ! empty($solicitacao->dados['sugestao']) && $d['confianca'] === 'alta' => ['confirmar', $texto, null],
                $solicitacao !== null => [null, '', null],
                default => ['continuar', $texto, null],
            };
        }
        $this->dadosIa = in_array($caminho, ['continuar', 'corrigir', 'nova_nota'], true) ? $dados : null;
        if ($caminho === 'cancelar_nota') {
            $numero = $dados['numero_nota'] !== null && preg_match('/^\d{1,13}$/D', $dados['numero_nota'])
                && preg_match('/(?<!\d)'.preg_quote($dados['numero_nota'], '/').'(?!\d)/', $texto)
                ? $dados['numero_nota'] : null;
            $nome = $dados['nome_cliente'];
            if ($nome !== null && (mb_strlen($nome) < 3
                || ! str_contains(InterpretadorMensagem::normalizar($texto), InterpretadorMensagem::normalizar($nome)))) {
                $nome = null;
            }
            if ($numero === null && $documento === null && $nome === null) {
                return ['cancelar_ambiguo', $texto, ['ultima' => $d['ultima_nota'] ?? false]];
            }

            return ['cancelar_nota', $texto, [
                'numero' => $numero, 'documento' => $numero === null ? $documento : null,
                'nome' => $numero === null && $documento === null ? $nome : null,
                'motivo' => $this->interpretador->pedidoCancelamento($texto)['motivo'] ?? null,
            ]];
        }

        return match ($caminho) {
            'continuar', 'corrigir', 'nova_nota' => [null, $texto, null],
            'voltar' => $solicitacao && in_array($solicitacao->estado, ['coletando', 'aguardando_confirmacao'], true) && $d['voltar_para'] !== null
                ? ['voltar', $texto, null] : [null, $texto, null],
            'consultar_notas' => ['consulta_notas', $texto, $this->interpretador->consultaPorPeriodo($dados['periodo']['inicio'], $dados['periodo']['fim'], $texto)
                ?? $this->interpretador->consultaNotas($texto)
                ?? $this->interpretador->consultaPorPeriodo(now()->startOfMonth()->format('Y-m-d'), now()->format('Y-m-d'), $texto)],
            'pdf' => ($numero = $noTexto($dados['numero_nota'])) !== null || $documento !== null || $dados['nome_cliente'] !== null
                ? ['pdf', $texto, ['numero' => $numero, 'documento' => $numero === null ? $documento : null,
                    'nome' => $numero === null && $documento === null ? $dados['nome_cliente'] : null, 'ultima' => (bool) preg_match('/\bultima\b/', InterpretadorMensagem::normalizar($texto))]]
                : ['reenviar', $texto, null],
            'situacao', 'ajuda', 'humano', 'trocar_empresa' => [$caminho, $texto, null],
            'encerrar', 'agradecimento' => ['despedida', $texto, null],
            // Sem pedido aberto, "desistir" avisa que não há pedido em andamento.
            'desistir' => [$solicitacao ? 'cancelar' : 'continuar', $texto, null],
            // Com pedido aberto, cumprimento e assunto alheio repetem a pergunta pendente, sem mexer nos dados.
            'cumprimento' => $solicitacao ? [null, '', null] : ['saudacao', $texto, null],
            default => $solicitacao ? [null, '', null] : ['fora_do_assunto', $texto, null],
        };
    }

    /** A IA leu a mensagem como pedido de nota; "continuar" sem pedido aberto só vale se trouxe cliente ou valor. */
    private function pedidoPelaIa(): bool
    {
        return $this->caminhoIa === 'nova_nota' || (in_array($this->caminhoIa, ['continuar', 'corrigir'], true)
            && array_filter(array_intersect_key((array) $this->dadosIa, array_flip(['documento', 'nome_cliente', 'valor']))) !== []);
    }

    /** Dados que a IA trouxe na decisão, com as mesmas travas da leitura por IA de antes (3.2). */
    private function aplicarDadosIa(array &$dados, Configuracao $config, Collection $servicos, bool $escolheuOpcao, bool $documentoNaMensagem, bool $servicoNaMensagem): void
    {
        $ia = (array) $this->dadosIa;
        $texto = $this->textoIa;
        $digitos = (string) preg_replace('/\D/', '', $texto);
        $documento = (string) preg_replace('/\D/', '', (string) $ia['documento']);
        if (! $documentoNaMensagem && $documento !== '' && self::documentoValido($documento) && str_contains($digitos, $documento)) {
            // Documento só vale se os dígitos estiverem de fato na mensagem.
            if (($dados['documento'] ?? null) !== $documento) {
                unset($dados['tomador_id']);
            }
            $dados['documento'] = $documento;
            $documentoNaMensagem = true;
            $this->origem($dados, 'documento', 'ia');
            $dados['alertas'] = array_values(array_diff((array) ($dados['alertas'] ?? []), ['documentos', 'documento_invalido']));
        }
        $nome = $ia['nome_cliente'] !== null ? mb_substr(trim($ia['nome_cliente']), 0, 80) : '';
        if (! $documentoNaMensagem && ! $escolheuOpcao && mb_strlen($nome) >= 2) {
            $semCliente = empty($dados['documento']) && empty($dados['tomador_id']);
            // Com cliente já definido, só a correção ou um pedido novo trocam o cliente, e só se o nome for outro.
            if ($semCliente || (in_array($this->caminhoIa, ['corrigir', 'nova_nota'], true) && ! $this->mesmoCliente($dados, $nome))) {
                unset($dados['documento'], $dados['tomador_id'], $dados['nome'], $dados['nome_ia'], $dados['email'], $dados['endereco'], $dados['sugestao_recusada']);
                $dados['nome_busca'] = $nome;
                $this->origem($dados, 'nome_busca', 'ia');
            }
        }
        if (! $escolheuOpcao && empty($dados['tomador_id']) && InterpretadorMensagem::nomeCompleto($nome)
            && str_contains(InterpretadorMensagem::normalizar($texto), InterpretadorMensagem::normalizar($nome))) {
            // Nome completo escrito na mensagem: serve ao cadastro do cliente novo, sem perguntar de novo.
            $dados['nome'] = $nome;
            $this->origem($dados, 'nome', 'ia');
        }
        $valor = $ia['valor'] !== null ? $this->interpretador->canonico((string) $ia['valor']) : null;
        // O valor também precisa vir da mensagem: em algarismos que aparecem nela ou por extenso.
        if ($valor !== null && ! in_array('valores', $dados['alertas'] ?? [], true)
            && (in_array($valor, $this->interpretador->extrair($texto)['valores'], true)
                || preg_match('/\b(cem|cento|duzent\w*|trezent\w*|quatrocent\w*|quinhent\w*|seiscent\w*|setecent\w*|oitocent\w*|novecent\w*|mil|dez|vinte|trinta|quarenta|cinquenta|sessenta|setenta|oitenta|noventa)\b/', InterpretadorMensagem::normalizar($texto)))) {
            $dados['valor'] = $valor;
            $this->origem($dados, 'valor', 'ia');
        }
        // Se há mais de uma modalidade, só uma escolha, nome ou apelido explícito resolve a dúvida.
        if (! $servicoNaMensagem && $ia['servico'] !== null && $servicos->count() === 1) {
            $alvo = InterpretadorMensagem::normalizar($ia['servico']);
            $servico = $servicos->first(fn ($s) => InterpretadorMensagem::normalizar($s->nome) === $alvo);
            if ($servico) {
                $dados['servico_id'] = (int) $servico->id;
                $this->origem($dados, 'servico_id', 'ia');
            }
        }
        if ($config->complemento_descricao !== 'nao' && $ia['complemento'] !== null && (empty($dados['complemento']) || $this->caminhoIa === 'corrigir')) {
            $dados['complemento'] = mb_substr($ia['complemento'], 0, 300);
            $this->origem($dados, 'complemento', 'ia');
        }
        // Como o CPF/CNPJ, o e-mail só vale se estiver escrito na mensagem.
        if (is_string($ia['email']) && filter_var($ia['email'], FILTER_VALIDATE_EMAIL) && str_contains(Str::lower($texto), Str::lower($ia['email']))) {
            $dados['email'] = Str::lower($ia['email']);
        }
        $endereco = self::endereco((array) ($ia['endereco'] ?? []));
        if (isset($endereco['cep']) && ! str_contains($digitos, (string) $endereco['cep'])) {
            unset($endereco['cep']);
        }
        if ($endereco) {
            $dados['endereco'] = array_merge(array_filter((array) ($dados['endereco'] ?? [])), $endereco);
        }
        if (($dados['alertas'] ?? null) === []) {
            unset($dados['alertas']);
        }
    }

    /** O nome citado é o do cliente já escolhido ("corrige o valor da Maria"): não troca o cliente. */
    private function mesmoCliente(array $dados, string $nome): bool
    {
        $atual = (string) ($dados['nome'] ?? $dados['nome_busca'] ?? '');
        if (! empty($dados['tomador_id'])) {
            $atual = (string) Tomador::withoutGlobalScopes()->whereKey((int) $dados['tomador_id'])->value('nome');
        }
        $a = InterpretadorMensagem::normalizar($atual);
        $b = InterpretadorMensagem::normalizar($nome);

        return $a !== '' && $b !== '' && (str_contains($a, $b) || str_contains($b, $a));
    }

    /** "Quero trocar o serviço": limpa o dado e pergunta de novo, sem desfazer o resto do pedido. */
    private function voltarEtapa(ContextoConversa $ctx, Solicitacao $solicitacao, string $campo): Solicitacao
    {
        $dados = (array) ($solicitacao->dados ?? []);
        $remover = match ($campo) {
            'cliente' => ['documento', 'tomador_id', 'nome', 'nome_busca', 'nome_ia', 'email', 'endereco', 'sugestao', 'sugestao_recusada', 'clientes_ia'],
            'valor' => ['valor', 'valores_encontrados'],
            'servico' => ['servico_id'],
            'complemento' => ['complemento'],
            'rua', 'numero', 'bairro' => [],
            default => ['referencia'],
        };
        foreach ($remover as $chave) {
            unset($dados[$chave], $dados['origens'][$chave]);
        }
        if (in_array($campo, ['rua', 'numero', 'bairro'], true)) {
            unset($dados['endereco'][$campo === 'rua' ? 'logradouro' : $campo]);
        }
        if ($campo === 'referencia') {
            $dados['referencia'] = null;
        }
        unset($dados['aguardando'], $dados['alertas'], $dados['opcoes']);
        $solicitacao->forceFill([
            'dados' => $dados, 'estado' => 'coletando', 'versao' => (int) $solicitacao->versao + 1,
            'resumo_hash' => null, 'resumo_expira_em' => null,
        ])->save();
        $this->avaliar($ctx, $solicitacao);

        return $solicitacao;
    }

    /** Estado do pedido para a IA: etapa, a última pergunta e os dados já informados (CPF/CNPJ só como marcação). */
    private function estadoParaIa(?Solicitacao $solicitacao, Collection $vinculos): string
    {
        $linhas = $vinculos->count() > 1 ? ['O solicitante pede notas por '.$vinculos->count().' empresas.'] : [];
        if (! $solicitacao) {
            $linhas[] = 'Nenhum pedido de nota em andamento.';
            $historico = (array) ($this->atendimento?->historico ?? []);
            if (in_array(end($historico)['atendimento'] ?? null, self::ROTULOS_PEDIU_DADOS, true)) {
                $linhas[] = 'Última pergunta do atendimento: os dados da nota (nome ou CPF/CNPJ do cliente e valor).';
            }

            return implode("\n", $linhas);
        }
        $dados = (array) ($solicitacao->dados ?? []);
        $linhas[] = 'Pedido de nota em andamento: '.match ($solicitacao->estado) {
            'selecionando_empresa' => 'escolhendo a empresa',
            'aguardando_confirmacao' => 'resumo mostrado, aguardando SIM para emitir',
            default => 'coletando os dados',
        }.'.';
        if ($solicitacao->estado === 'coletando' && ($falta = self::falta($dados['aguardando'] ?? null)) !== null) {
            $linhas[] = 'Última pergunta do atendimento: '.(empty($dados['sugestao']) ? $falta : 'se o cliente é o de nome parecido que foi sugerido').'.';
        }
        $conhecidos = [];
        if (! empty($dados['tomador_id'])) {
            $conhecidos[] = 'cliente: '.Tomador::withoutGlobalScopes()->whereKey((int) $dados['tomador_id'])->value('nome');
        } elseif (! empty($dados['documento'])) {
            $conhecidos[] = 'cliente: '.(strlen((string) $dados['documento']) === 14 ? '[CNPJ informado]' : '[CPF informado]');
        } elseif (! empty($dados['nome']) || ! empty($dados['nome_busca'])) {
            $conhecidos[] = 'cliente: '.($dados['nome'] ?? $dados['nome_busca']);
        }
        if (! empty($dados['valor'])) {
            $conhecidos[] = 'valor: R$ '.self::moeda($dados['valor']);
        }
        if (! empty($dados['servico_id'])) {
            $conhecidos[] = 'serviço: '.Servico::withoutGlobalScopes()->whereKey((int) $dados['servico_id'])->value('nome');
        }
        if (! empty($dados['complemento'])) {
            $conhecidos[] = 'complemento: '.mb_substr((string) $dados['complemento'], 0, 100);
        }
        $linhas[] = 'Dados já informados: '.($conhecidos !== [] ? implode('; ', $conhecidos) : 'nenhum').'.';

        return implode("\n", $linhas);
    }

    private function complementarComIa(ContextoConversa $ctx, Solicitacao $solicitacao, Configuracao $config, Collection $servicos, string $texto, array &$dados): void
    {
        $escopo = new Escopo($ctx->operadoraId, (int) $solicitacao->empresa_id, $solicitacao->id, $ctx->mensagem?->id);
        $r = $this->ia->interpretar($escopo, $texto, (string) $config->contexto, $servicos->pluck('nome')->all());
        $this->diagnostico['ia_extracao'] = is_array($r) ? 'retornou_dados' : 'falha_ou_sem_resposta';
        if (! is_array($r)) {
            return;
        }
        $documento = preg_replace('/\D/', '', (string) ($r['documento'] ?? ''));
        if (empty($dados['documento']) && $documento !== '' && self::documentoValido($documento) && str_contains(preg_replace('/\D/', '', $texto), $documento)) {
            // Documento só vale se os dígitos estiverem de fato na mensagem.
            $dados['documento'] = $documento;
            $this->origem($dados, 'documento', 'ia');
        }
        $valor = is_scalar($r['valor'] ?? null) ? $this->interpretador->canonico((string) $r['valor']) : null;
        if (empty($dados['valor']) && $valor !== null) {
            $dados['valor'] = $valor;
            $this->origem($dados, 'valor', 'ia');
        }
        if (empty($dados['documento']) && empty($dados['tomador_id']) && is_string($r['nome_tomador'] ?? null) && trim($r['nome_tomador']) !== '') {
            if (empty($dados['nome_busca'])) {
                $dados['nome_busca'] = mb_substr(trim($r['nome_tomador']), 0, 80);
                $this->origem($dados, 'nome_busca', 'ia');
            } else {
                // Alternativa usada se a leitura determinística do nome não encontrar ninguém.
                $dados['nome_ia'] = mb_substr(trim($r['nome_tomador']), 0, 80);
            }
        }
        if (empty($dados['servico_id']) && is_string($r['servico'] ?? null)) {
            $alvo = InterpretadorMensagem::normalizar($r['servico']);
            $servico = $servicos->first(fn ($s) => InterpretadorMensagem::normalizar($s->nome) === $alvo);
            if ($servico) {
                $dados['servico_id'] = (int) $servico->id;
                $this->origem($dados, 'servico_id', 'ia');
            }
        }
        if (empty($dados['complemento']) && $config->complemento_descricao !== 'nao' && is_string($r['complemento'] ?? null) && trim($r['complemento']) !== '') {
            $dados['complemento'] = mb_substr(trim($r['complemento']), 0, 300);
            $this->origem($dados, 'complemento', 'ia');
        }
        // Como o CPF/CNPJ, o e-mail sugerido pela IA só vale se estiver escrito na mensagem.
        if (empty($dados['email']) && is_string($r['email'] ?? null) && filter_var($r['email'], FILTER_VALIDATE_EMAIL)
            && str_contains(Str::lower($texto), Str::lower($r['email']))) {
            $dados['email'] = Str::lower($r['email']);
        }
        $endereco = self::endereco((array) ($r['endereco'] ?? []));
        if ($endereco) {
            $dados['endereco'] = array_merge($endereco, array_filter((array) ($dados['endereco'] ?? [])));
        }
    }

    private function avaliar(ContextoConversa $ctx, Solicitacao $solicitacao): void
    {
        $dados = (array) $solicitacao->dados;
        $empresa = $this->autorizacao->empresa($ctx->operadoraId, (int) $solicitacao->empresa_id);
        if (! $empresa) {
            $this->encerrar($solicitacao, 'cancelada', 'empresa_indisponivel');
            $this->responder($ctx, $solicitacao, 'Não foi possível continuar esta solicitação. Procure o escritório.');

            return;
        }
        $config = $this->config($solicitacao);
        $alertas = (array) ($dados['alertas'] ?? []);
        if (in_array('valores', $alertas, true)) {
            $lista = implode(' ou ', array_map(fn ($v) => 'R$ '.self::moeda($v), (array) ($dados['valores_encontrados'] ?? [])));
            $this->perguntar($ctx, $solicitacao, 'valor', "Encontrei mais de um valor ({$lista}). Qual é o valor da nota?", null, $dados);

            return;
        }
        if (in_array('documentos', $alertas, true)) {
            $this->perguntar($ctx, $solicitacao, 'documento', 'Recebi mais de um CPF/CNPJ. Qual deles é o do cliente desta nota?', null, $dados);

            return;
        }
        if (in_array('documento_invalido', $alertas, true) && empty($dados['documento'])) {
            $this->perguntar($ctx, $solicitacao, 'documento', 'O CPF/CNPJ informado não é válido. Confira e envie novamente.', null, $dados);

            return;
        }
        if (in_array('ia_limite', $alertas, true) && empty($dados['valor'])) {
            $this->perguntar($ctx, $solicitacao, 'valor', 'Não consegui interpretar a mensagem. Envie no formato: CPF/CNPJ ou nome do cliente, e o valor. Exemplo: 123.456.789-09, 350,00.', null, $dados);

            return;
        }

        // Tomador
        $tomador = ! empty($dados['tomador_id']) ? Tomador::daEmpresa($empresa)->where('ativo', true)->find($dados['tomador_id']) : null;
        if (! $tomador && ! empty($dados['documento'])) {
            $tomador = Tomador::daEmpresa($empresa)->where('ativo', true)->where('documento', $dados['documento'])->first();
        }
        if (! $tomador && empty($dados['documento']) && ! empty($dados['nome_busca'])) {
            $encontrados = $this->buscarPorNome($empresa, (string) $dados['nome_busca']);
            if ($encontrados->isEmpty() && ! empty($dados['nome_ia'])) {
                $encontrados = $this->buscarPorNome($empresa, (string) $dados['nome_ia']);
            }
            if ($encontrados->count() === 1) {
                $tomador = $encontrados->first();
            } elseif ($encontrados->count() > 1) {
                $opcoes = $encontrados->take(5)->values();
                $linhas = $opcoes->map(fn ($t, $i) => ($i + 1).' - '.$t->nome.' ('.self::mascararDocumento($t->documento).')')->implode("\n");
                $this->perguntar($ctx, $solicitacao, 'tomador', "Encontrei mais de um cliente com esse nome:\n{$linhas}\nResponda com o número ou envie o CPF/CNPJ.", $opcoes->pluck('id')->all(), $dados);

                return;
            } else {
                $nome = (string) $dados['nome_busca'];
                $parecidos = empty($dados['sugestao_recusada']) ? $this->clientesPossiveis($ctx, $solicitacao, $empresa, $nome, $dados) : collect();
                if ($parecidos->isNotEmpty()) {
                    // O cadastro apontado é só sugestão: o cliente só entra no pedido quando o solicitante escolhe.
                    // Não repete o nome recebido: a transcrição do áudio pode soar estranha ("ser lei Terezinha").
                    $um = $parecidos->count() === 1;
                    $linhas = $parecidos->map(fn ($t, $i) => ($um ? '' : ($i + 1).' - ').$t->nome.' ('.self::mascararDocumento($t->documento).')')->implode("\n");
                    $this->perguntar($ctx, $solicitacao, 'tomador', ($um
                        ? "Seria este cliente?\n{$linhas}\nResponda *SIM* ou *NÃO*."
                        : "Qual destes clientes?\n{$linhas}\nResponda com o número. Se não for nenhum deles, responda *NÃO*."),
                        $parecidos->pluck('id')->all(), ['sugestao' => true] + $dados);

                    return;
                }
                $this->perguntar($ctx, $solicitacao, 'documento', (empty($dados['sugestao_recusada']) ? "Não encontrei \"{$nome}\" no cadastro. " : 'Certo. ').(InterpretadorMensagem::nomeCompleto($nome)
                    ? 'Qual é o CPF ou CNPJ do cliente?' : 'Envie o nome completo e o CPF ou CNPJ do cliente.'), null, $dados);

                return;
            }
        }
        // O endereço do cliente é decidido depois do serviço: só é pedido quando a nota o exige.
        if ($tomador) {
            $dados['tomador_id'] = (int) $tomador->id;
        } elseif (! empty($dados['documento'])) {
            if (! $config->permite_cadastro_tomador) {
                $this->pendente($ctx, $solicitacao, 'tomador_nao_cadastrado', 'Este cliente não está cadastrado. O escritório vai cadastrá-lo e emitir a nota.', $dados);

                return;
            }
            if (empty($dados['nome']) && ($nome = $this->nomeDoPedido($solicitacao, $config, $dados)) !== null) {
                $dados['nome'] = $nome;
                $this->origem($dados, 'nome', 'mensagem');
            }
            if (empty($dados['nome'])) {
                $busca = (string) ($dados['nome_busca'] ?? '');
                $this->perguntar($ctx, $solicitacao, 'nome', match (true) {
                    ! in_array('nome', $alertas, true) => 'Cliente novo. Qual é o nome completo ou a razão social?',
                    $busca !== '' && ! InterpretadorMensagem::nomeCompleto($busca) => "Até agora recebi só \"{$busca}\". Envie o nome completo ou a razão social do cliente.",
                    default => 'Não identifiquei o nome nessa mensagem. Envie só o nome completo ou a razão social do cliente, por exemplo: *Nome: Maria de Souza*.',
                }, null, $dados);

                return;
            }
            $dados['nome'] = InterpretadorMensagem::nomeParaCadastro((string) $dados['nome']);
        } else {
            $this->perguntar($ctx, $solicitacao, 'documento', 'Para quem é a nota? Envie o CPF/CNPJ ou o nome do cliente.', null, $dados);

            return;
        }

        // Valor e teto
        $dados['tomador_nome'] = $tomador?->nome ?? ($dados['nome'] ?? null);
        if (empty($dados['valor'])) {
            $this->perguntar($ctx, $solicitacao, 'valor', 'Qual é o valor da nota?', null, $dados);

            return;
        }
        if ($config->teto_valor !== null && (float) $dados['valor'] > (float) $config->teto_valor) {
            $this->pendente($ctx, $solicitacao, 'acima_do_teto', 'O valor de R$ '.self::moeda($dados['valor']).' passa do limite para emissão pelo WhatsApp. O escritório vai cuidar desta nota.', $dados);

            return;
        }

        $servico = $this->servicoDoPedido($ctx, $solicitacao, $config, $dados);
        if (! $servico) {
            return;
        }

        if (! $this->percentuaisDisponiveis($ctx, $solicitacao, $empresa, (int) $servico->id)) {
            $this->semPercentuais($ctx, $solicitacao, $dados);

            return;
        }

        // Endereço do cliente (docs/INVESTIGACAO_ENDERECO_TOMADOR_NFSE.md): regra fiscal do serviço na competência,
        // reavaliada a cada mensagem (troca de serviço ou de empresa). Dispensável: nada é perguntado nem inventado.
        $novoTomador = $this->enderecoDoCliente($ctx, $solicitacao, $dados, $config, $empresa, $tomador, (int) $servico->id);
        if ($novoTomador === false) {
            return;
        }

        // A competência é a data do pedido; {mes}/{ano} da descrição seguem o mês de referência (ReferenciaDescricao).
        $competencia = now()->toDateString();
        $descricao = $this->descricaoDoPedido($ctx, $solicitacao, $config, $servico, $dados);
        if ($descricao === null) {
            return;
        }

        $resumo = [
            'prestador' => $empresa->razao_social ?: $empresa->nome,
            'tomador' => $tomador ? $tomador->nome : (string) $dados['nome'],
            'documento' => $tomador ? $tomador->documento : (string) $dados['documento'],
            'tomador_id' => $tomador?->id,
            'novo_tomador' => $novoTomador,
            'servico' => $servico->nome,
            'servico_id' => (int) $servico->id,
            'descricao' => mb_substr($descricao, 0, 2000),
            'competencia' => $competencia,
            'valor' => $dados['valor'],
            'email' => $config->enviar_email_tomador ? ($tomador?->email ?: ($dados['email'] ?? null)) : null,
            'versao_config' => (int) $config->versao,
        ];
        if ($this->pontoAConferir($ctx, $solicitacao, $config, $resumo, $dados)) {
            return;
        }
        if ($igual = app(NotaIgualEmissorVirtual::class)->procurar($empresa, $resumo)) {
            $resumo['nota_igual'] = $igual; // Entra no hash: o SIM vale como decisão sobre estas notas.
        }
        $hash = hash('sha256', json_encode([$solicitacao->uuid, $solicitacao->versao, $resumo], JSON_THROW_ON_ERROR));
        $solicitacao->forceFill([
            'dados' => $dados, 'resumo' => $resumo, 'resumo_hash' => $hash, 'resumo_versao' => $solicitacao->versao,
            'resumo_expira_em' => now()->addMinutes((int) config('emissor_virtual.validade_resumo_minutos')),
            'estado' => 'aguardando_confirmacao', 'versao_config' => (int) $config->versao,
        ])->save();
        $this->eventos->registrar($ctx->operadoraId, (int) $empresa->id, 'resumo_apresentado', ['versao' => $solicitacao->versao], $solicitacao->id, null);
        if ($ctx->simulacao) {
            $this->responder($ctx, $solicitacao, $this->textoResumo($resumo, $solicitacao->resumo_expira_em));

            return;
        }
        // O SIM só vale para o resumo efetivamente entregue e respondido depois dele.
        $saida = $this->mensageiro->textoRegistrado($ctx->canal, $ctx->numero, $solicitacao, $this->comAbertura($this->textoResumo($resumo, $solicitacao->resumo_expira_em)));
        $solicitacao->forceFill(['dados' => [...(array) $solicitacao->dados, 'resumo_mensagem_id' => $saida->status === 'enviada' ? (int) $saida->id : null]])->save();
    }

    /**
     * Última conferência antes do SIM: a IA compara o resumo com a conversa. Se algo destoar, pergunta só aquele ponto e
     * devolve true. Ela não muda dado nem confirma nada; sem IA, o resumo segue, e é ele que o solicitante confere.
     */
    private function pontoAConferir(ContextoConversa $ctx, Solicitacao $solicitacao, Configuracao $config, array $resumo, array &$dados): bool
    {
        $pontos = $this->pontosDoResumo($solicitacao, $config, $resumo, $dados);
        $assinatura = hash('sha256', json_encode($pontos));
        if (($dados['conferencia']['assinatura'] ?? null) !== $assinatura) {
            $problemas = $this->ia->conferirResumo(new Escopo($ctx->operadoraId, (int) $solicitacao->empresa_id, $solicitacao->id, $ctx->mensagem?->id),
                $this->conversaDoPedido($ctx, $solicitacao), $pontos);
            if ($problemas === null) {
                unset($dados['conferencia']);

                return false;
            }
            $dados['conferencia'] = ['assinatura' => $assinatura, 'problemas' => $problemas];
        }
        foreach ($dados['conferencia']['problemas'] as $campo) {
            if (($dados['conferidos'][$campo] ?? null) === $pontos[$campo]) {
                continue; // O solicitante já disse que está certo.
            }
            $dados['conferir'] = ['campo' => $campo, 'valor' => $pontos[$campo]];
            $this->rotulo = '[pediu para confirmar um dado antes do resumo]';
            $this->perguntar($ctx, $solicitacao, 'conferencia', 'Antes de mostrar o resumo, confira um ponto. Registrei '.match ($campo) {
                'cliente' => 'o cliente como',
                'valor' => 'o valor como',
                'servico' => 'o serviço como',
                'descricao' => 'a descrição complementar como',
                'referencia' => 'o mês de referência como',
                'rua' => 'a rua do cliente como',
                'numero' => 'o número do endereço como',
                'bairro' => 'o bairro do cliente como',
            }." *{$pontos[$campo]}*. Está certo?\n\nResponda *SIM* ou envie o dado correto.", null, $dados);

            return true;
        }
        unset($dados['conferir']);

        return false;
    }

    /** @return array<string, string> só os dados que o solicitante pode ter informado */
    private function pontosDoResumo(Solicitacao $solicitacao, Configuracao $config, array $resumo, array $dados): array
    {
        $endereco = (array) ($resumo['novo_tomador']['endereco'] ?? []);

        return array_filter([
            'cliente' => (string) $resumo['tomador'],
            'valor' => 'R$ '.self::moeda($resumo['valor']),
            // Com um só serviço liberado não há o que trocar.
            'servico' => $this->servicosPermitidos($solicitacao, $config)->count() > 1 ? (string) $resumo['servico'] : '',
            'descricao' => $config->complemento_descricao !== 'nao' ? (string) ($dados['complemento'] ?? '') : '',
            'referencia' => ! empty($dados['referencia']) ? ReferenciaDescricao::rotulo($dados['referencia']) : '',
            'rua' => (string) ($endereco['logradouro'] ?? ''),
            'numero' => (string) ($endereco['numero'] ?? ''),
            'bairro' => (string) ($endereco['bairro'] ?? ''),
        ], fn ($v) => trim($v) !== '');
    }

    /** Mensagens deste pedido, com CPF/CNPJ mascarados. Conversas e pedidos anteriores ficam de fora. */
    private function conversaDoPedido(ContextoConversa $ctx, Solicitacao $solicitacao): string
    {
        $linhas = [];
        if ($ctx->simulacao) {
            foreach ((array) ($this->atendimento?->historico ?? []) as $troca) {
                array_push($linhas, 'Solicitante: '.$troca['solicitante'], 'Atendimento: '.$troca['atendimento']);
            }
        } else {
            $mensagens = Mensagem::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->where('solicitacao_id', $solicitacao->id)
                ->where('id', '<', (int) $ctx->mensagem?->id)->whereNotNull('texto')->latest('id')->limit(20)->get(['id', 'direcao', 'texto'])->reverse();
            foreach ($mensagens as $m) {
                $linhas[] = ($m->direcao === 'entrada' ? 'Solicitante: ' : 'Atendimento: ').HistoricoAtendimento::textoSolicitante((string) $m->texto);
            }
        }
        $linhas[] = 'Solicitante: '.HistoricoAtendimento::textoSolicitante((string) $this->recebido);

        return implode("\n", $linhas);
    }

    /**
     * Resposta à pergunta da conferência. SIM vale só para aquele dado, nunca como confirmação da nota; "não" apaga o dado e
     * pergunta de novo; um texto é lido como resposta ao campo. Devolve true quando a mensagem já foi tratada.
     */
    private function responderConferencia(ContextoConversa $ctx, Solicitacao $solicitacao, string $texto, ?string $intencao): bool
    {
        $dados = (array) $solicitacao->dados;
        ['campo' => $campo, 'valor' => $valor] = $dados['conferir'];
        if (in_array($intencao, ['confirmar', 'confirmacao_informal'], true)) {
            $dados['conferidos'][$campo] = $valor;
            unset($dados['aguardando'], $dados['conferir']);
            $solicitacao->forceFill(['dados' => $dados])->save();
            $this->intencaoAtual = 'emissao';
            $this->avaliar($ctx, $solicitacao);

            return true;
        }
        if (in_array(InterpretadorMensagem::normalizar($texto), ['nao', 'n', 'errado', 'ta errado', 'esta errado', 'nao esta', 'nao ta', 'nao esta certo', 'nao ta certo'], true)) {
            unset($dados['conferir']);
            $solicitacao->dados = $dados;
            $this->intencaoAtual = 'emissao';
            if ($campo === 'servico') {
                // O serviço padrão voltaria sozinho: mostra as opções.
                $opcoes = $this->servicosPermitidos($solicitacao, $this->config($solicitacao))->values();
                $this->perguntar($ctx, $solicitacao, 'servico', "Qual serviço?\n".$opcoes->map(fn ($o, $i) => ($i + 1).' - '.$o->nome)->implode("\n"), $opcoes->pluck('id')->all(), $dados);

                return true;
            }
            $this->voltarEtapa($ctx, $solicitacao, $campo === 'descricao' ? 'complemento' : $campo);

            return true;
        }
        if ($intencao !== null) {
            return false; // Cancelar, ajuda, consulta: seguem o caminho normal.
        }
        $dados['aguardando'] = match ($campo) {
            'cliente' => empty($dados['tomador_id']) ? 'nome' : 'documento',
            'descricao' => 'complemento',
            'rua' => 'logradouro',
            'numero' => 'numero_endereco',
            default => $campo,
        };
        if ($campo === 'servico') {
            $dados['opcoes'] = $this->servicosPermitidos($solicitacao, $this->config($solicitacao))->pluck('id')->values()->all();
        } elseif ($campo === 'referencia') {
            $dados['opcoes'] = ReferenciaDescricao::opcoes(now());
        } elseif ($campo === 'cliente' && ! empty($dados['tomador_id']) && ($this->interpretador->nomeSolto($texto) !== null || $this->interpretador->extrair($texto)['nome'] !== null)) {
            // Outro cliente: nada do anterior serve.
            unset($dados['tomador_id'], $dados['documento'], $dados['nome'], $dados['nome_busca'], $dados['nome_ia'], $dados['clientes_ia'], $dados['sugestao'], $dados['sugestao_recusada']);
        }
        $solicitacao->dados = $dados;

        return false;
    }

    /** Sem os percentuais do IBPT vigentes a nota é recusada na transmissão: melhor saber antes de pedir o resto e o SIM. */
    private function percentuaisDisponiveis(ContextoConversa $ctx, Solicitacao $solicitacao, Empresa $empresa, int $servicoId): bool
    {
        $responsavel = LiberacaoEmissorVirtual::emissaoReal($ctx->operadoraId) ? \App\Models\User::query()->find((int) $solicitacao->responsavel_id) : null;
        if (! $responsavel) {
            return true;
        }
        try {
            $padroes = $this->autorizacao->comoResponsavel($responsavel, $ctx->operadoraId, (int) $empresa->id,
                fn () => app(\App\Services\Nfse\PerfisTributariosNfse::class)->dadosParaNota($empresa, $servicoId, now()->toDateString()));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Emissor Virtual: falha ao conferir os percentuais do IBPT.', ['tipo' => $e::class]);

            return true; // A emissão confere de novo.
        }

        // Sem perfil tributário completo, a pendência é outra e a emissão a aponta.
        return ! isset($padroes['ibscbs']) || isset($padroes['percentual_federal']);
    }

    private function semPercentuais(ContextoConversa $ctx, Solicitacao $solicitacao, array $dados): void
    {
        $this->pendente($ctx, $solicitacao, 'Sem tabela do IBPT vigente para os percentuais aproximados de tributos.',
            'Não consigo emitir a nota agora: falta a tabela atual do IBPT, com os percentuais de impostos que a nota precisa informar. Nenhuma nota foi emitida. Quando a tabela for atualizada, envie o pedido de novo.', $dados);
    }

    /**
     * Dados do cliente a cadastrar ou completar após o SIM; null quando o cadastro atual basta; false quando a conversa
     * parou para pedir dado ou foi para o escritório. Obrigatório ou indeterminado (E-2): exige endereço completo.
     */
    private function enderecoDoCliente(ContextoConversa $ctx, Solicitacao $solicitacao, array &$dados, Configuracao $config, Empresa $empresa, ?Tomador $tomador, int $servicoId): array|false|null
    {
        $exigencia = app(ExigenciaEnderecoTomadorNfse::class)->doServico($empresa, $servicoId, now()->toDateString());
        $anterior = $dados['endereco_exigencia']['exigencia'] ?? null;
        $dados['endereco_exigencia'] = $exigencia;
        if ($exigencia['exigencia'] === ExigenciaEnderecoTomadorNfse::INDETERMINADO && $anterior !== ExigenciaEnderecoTomadorNfse::INDETERMINADO) {
            // O escritório vê por que o endereço foi pedido e pode completar o perfil tributário do serviço.
            $this->eventos->registrar($ctx->operadoraId, (int) $empresa->id, 'endereco_exigencia_indeterminada',
                ['servico_id' => $servicoId, 'motivos' => $exigencia['motivos']], $solicitacao->id, null);
        }
        if (! ExigenciaEnderecoTomadorNfse::exige($exigencia)) {
            if ($tomador) {
                return null;
            }
            // Cliente novo: cadastrado sem endereço; um endereço completo enviado na conversa é aproveitado (E-1).
            $endereco = array_filter((array) ($dados['endereco'] ?? []));

            return ['nome' => $dados['nome'], 'documento' => $dados['documento'], 'email' => $dados['email'] ?? null,
                'endereco' => ExigenciaEnderecoTomadorNfse::faltantes($endereco) === [] ? $endereco : [], 'atualizar_id' => null];
        }
        if ($tomador && ! $tomador->enderecoIncompleto()) {
            return null;
        }
        if ($tomador && ! $config->permite_cadastro_tomador) {
            $this->pendente($ctx, $solicitacao, 'endereco_tomador_incompleto', 'O cadastro deste cliente está sem endereço completo. O escritório vai completar e emitir a nota.', $dados);

            return false;
        }

        return $this->enderecoNecessario($ctx, $solicitacao, $dados, $tomador);
    }

    private function enderecoNecessario(ContextoConversa $ctx, Solicitacao $solicitacao, array &$dados, ?Tomador $tomador): array|false
    {
        $endereco = array_filter((array) ($dados['endereco'] ?? []));
        if ($tomador) {
            $endereco = array_merge(array_filter($tomador->only(['cep', 'logradouro', 'numero', 'complemento', 'bairro', 'codigo_municipio_ibge', 'uf'])), $endereco);
        }
        if (empty($endereco['cep'])) {
            $this->perguntar($ctx, $solicitacao, 'cep', 'Qual é o CEP do endereço do cliente?', null, $dados);

            return false;
        }
        if (empty($endereco['codigo_municipio_ibge']) || empty($endereco['logradouro'])) {
            $cep = app(ConsultaCepNfse::class)->consultar((string) $endereco['cep']);
            if ($cep) {
                $endereco += array_filter(['logradouro' => $cep['logradouro'] ?? null, 'bairro' => $cep['bairro'] ?? null,
                    'codigo_municipio_ibge' => $cep['ibge'] ?? null, 'uf' => $cep['uf'] ?? null]);
            }
        }
        if (empty($endereco['codigo_municipio_ibge']) || empty($endereco['uf'])) {
            unset($endereco['cep']);
            $dados['endereco'] = $endereco;
            $this->perguntar($ctx, $solicitacao, 'cep', 'Não encontrei esse CEP. Pode conferir e enviar novamente?', null, $dados);

            return false;
        }
        // CEP único da cidade não traz rua nem bairro: quem pediu informa, sem passar pelo escritório.
        foreach (['logradouro' => 'Esse CEP não informa a rua. Qual é a rua do endereço do cliente? Pode enviar com o número e o bairro.',
            'bairro' => 'Qual é o bairro ou a localidade do endereço do cliente?'] as $campo => $pergunta) {
            if (empty($endereco[$campo])) {
                $dados['endereco'] = $endereco;
                $this->perguntar($ctx, $solicitacao, $campo, $pergunta, null, $dados);

                return false;
            }
        }
        if (empty($endereco['numero'])) {
            $dados['endereco'] = $endereco;
            $this->perguntar($ctx, $solicitacao, 'numero_endereco', 'Qual é o número do endereço do cliente? Se não houver, responda S/N.', null, $dados);

            return false;
        }
        $dados['endereco'] = $endereco;

        return ['nome' => $tomador?->nome ?? $dados['nome'], 'documento' => $tomador?->documento ?? $dados['documento'],
            'email' => $dados['email'] ?? $tomador?->email, 'endereco' => $endereco, 'atualizar_id' => $tomador?->id];
    }

    /** Serviço da nota: o informado, o padrão ou o único permitido; null quando perguntou ou foi para o escritório. */
    private function servicoDoPedido(ContextoConversa $ctx, Solicitacao $solicitacao, Configuracao $config, array &$dados): ?Servico
    {
        $servicos = $this->servicosPermitidos($solicitacao, $config);
        $servico = ! empty($dados['servico_id']) ? $servicos->firstWhere('id', (int) $dados['servico_id']) : null;
        if (! $servico && $config->servico_padrao_id) {
            $servico = $servicos->firstWhere('id', (int) $config->servico_padrao_id);
            if ($servico) {
                $this->origem($dados, 'servico_id', 'padrao');
            }
        }
        if (! $servico && $servicos->count() === 1) {
            $servico = $servicos->first();
            $this->origem($dados, 'servico_id', 'padrao');
        }
        if (! $servico) {
            if ($servicos->isEmpty()) {
                $this->pendente($ctx, $solicitacao, 'sem_servico', 'Os serviços desta empresa precisam ser revisados pelo escritório antes da emissão.');

                return null;
            }
            $opcoes = $servicos->take(9)->values();
            $linhas = $opcoes->map(fn ($s, $i) => ($i + 1).' - '.$s->nome)->implode("\n");
            $this->perguntar($ctx, $solicitacao, 'servico', "Qual serviço?\n{$linhas}\nSe nenhum corresponder, escreva *falar com alguém*.", $opcoes->pluck('id')->all(), $dados);

            return null;
        }
        $dados['servico_id'] = (int) $servico->id;

        return $servico;
    }

    /** Descrição da nota com o mês de referência e o complemento; null quando perguntou ou foi para o escritório. */
    private function descricaoDoPedido(ContextoConversa $ctx, Solicitacao $solicitacao, Configuracao $config, Servico $servico, array &$dados): ?string
    {
        if ($config->complemento_descricao === 'obrigatorio' && empty($dados['complemento'])) {
            $this->perguntar($ctx, $solicitacao, 'complemento', 'Qual a descrição complementar da nota?', null, $dados);

            return null;
        }
        $modelo = trim((string) ($config->descricao_padrao ?: ($servico->descricao ?: $servico->nome)));
        if (! DescricaoNfse::temConteudo($modelo)) {
            $this->pendente($ctx, $solicitacao, 'descricao_invalida', 'O escritório precisa revisar a descrição deste serviço antes da emissão.', $dados);

            return null;
        }
        if (ReferenciaDescricao::usaReferencia($modelo)) {
            $opcoes = ReferenciaDescricao::opcoes(now());
            $referencia = array_key_exists('referencia', $dados) ? $dados['referencia'] : ReferenciaDescricao::sugerida(now());
            if (! in_array($referencia, $opcoes, true)) {
                $dados['referencia'] = null;
                $linhas = collect($opcoes)->map(fn ($o, $i) => ($i + 1).' - '.ReferenciaDescricao::rotulo($o))->implode("\n");
                $this->perguntar($ctx, $solicitacao, 'referencia', "A nota é referente a qual mês?\n{$linhas}", $opcoes, $dados);

                return null;
            }
            $modelo = DescricaoNfse::renderizar($modelo, $referencia.'-01');
        }
        $descricao = $modelo;
        if (! empty($dados['complemento']) && $config->complemento_descricao !== 'nao') {
            $complemento = InterpretadorMensagem::normalizar($dados['complemento']);
            $jaDescrito = ($dados['origens']['complemento'] ?? null) === 'ia'
                && str_contains(' '.InterpretadorMensagem::normalizar($modelo).' ', ' '.$complemento.' ');
            if (! $jaDescrito) {
                $descricao .= ' - '.$dados['complemento'];
            }
        }

        return mb_substr($descricao, 0, 2000);
    }

    /** @param array{itens: list<array>, avisos: list<string>} $lista já conferida */
    private function receberLista(ContextoConversa $ctx, Collection $vinculos, ?Solicitacao $solicitacao, array $lista): Solicitacao
    {
        $this->intencaoAtual = 'lista';
        $this->recebido = '[lista com '.count($lista['itens']).' notas]';
        $atuais = (array) ($solicitacao?->dados ?? []);
        if ($solicitacao && empty($atuais['lista']) && empty($atuais['herdados']['lista'])
            && ($solicitacao->estado === 'selecionando_empresa' || $this->relevantes($atuais) !== [])) {
            $this->responder($ctx, $solicitacao, 'Li a lista, mas você já tem um pedido aberto. '.$this->lembrete($solicitacao)."\n\nDepois, envie a lista de novo.");

            return $solicitacao;
        }
        // A leitura do PDF e da foto depende da IA; a planilha segue o limite da importação da plataforma.
        $maximo = $ctx->mensagem?->tipo === 'planilha' ? LeitorPlanilha::MAX_LINHAS : LeitorListaNfse::MAXIMO_ITENS;
        if (count($lista['itens']) > $maximo) {
            $solicitacao ??= $this->criar($ctx, $vinculos);
            $this->encerrar($solicitacao, 'cancelada', 'lista_grande');
            $this->responder($ctx, $solicitacao, 'A lista tem '.count($lista['itens'])." linhas e eu consigo tratar até {$maximo} por vez. Divida em arquivos menores e envie um de cada vez.");

            return $solicitacao;
        }
        $sugerida = $vinculos->count() > 1 ? $this->empresaDaLista($ctx->operadoraId, $vinculos, $lista) : null;
        if (! $solicitacao) {
            $escolhida = $this->empresaDaConversa($vinculos, (string) $ctx->mensagem?->texto);
            if ($sugerida !== null && $escolhida !== null && $sugerida['empresa_id'] !== $escolhida['empresa_id']) {
                $escolhida = null; // Os clientes são de outra empresa do número: pergunta de novo.
            }
            $solicitacao = $this->criar($ctx, $vinculos, $escolhida);
            if ($escolhida !== null) {
                $this->abertura = $this->avisoEmpresaDaConversa($ctx, $escolhida);
            }
        }
        if ($solicitacao->estado === 'selecionando_empresa') {
            // O cadastro dos clientes só ajuda na escolha: quem decide a empresa é o solicitante.
            $solicitacao->forceFill(['dados' => ['pendente' => ['texto' => '', 'extras' => []], 'herdados' => ['lista' => $lista]]])->save();
            $empresa = $sugerida ? $this->autorizacao->empresa($ctx->operadoraId, (int) $sugerida['empresa_id']) : null;
            $this->abertura = 'Li a lista.'.($empresa ? ' Encontrei clientes dela no cadastro de *'.($empresa->razao_social ?: $empresa->nome).'*.' : '');
            $this->perguntarEmpresa($ctx, $solicitacao, $vinculos);

            return $solicitacao;
        }
        // Uma lista nova substitui a anterior ainda não confirmada.
        $solicitacao->forceFill(['dados' => ['lista' => $lista], 'versao' => (int) $solicitacao->versao + 1, 'resumo' => null, 'resumo_hash' => null, 'estado' => 'coletando'])->save();
        $this->avaliarLista($ctx, $solicitacao);

        return $solicitacao;
    }

    /** A única empresa do número que tem ao menos metade dos clientes da lista no cadastro: ajuda na pergunta, não decide. */
    private function empresaDaLista(int $operadoraId, Collection $vinculos, array $lista): ?array
    {
        $documentos = array_values(array_unique(array_filter(array_column($lista['itens'], 'documento'))));
        $liberados = $this->comArquivoLiberado($operadoraId, $vinculos);
        $contagem = Tomador::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->whereIn('empresa_id', $liberados->pluck('empresa_id'))
            ->whereIn('documento', $documentos)->selectRaw('empresa_id, count(*) as total')->groupBy('empresa_id')->orderByDesc('total')->pluck('total', 'empresa_id');
        $melhor = (int) $contagem->first();
        if ($melhor === 0 || $melhor * 2 < count($documentos) || $contagem->filter(fn ($n) => (int) $n === $melhor)->count() > 1) {
            return null;
        }

        return $liberados->firstWhere('empresa_id', (int) $contagem->keys()->first());
    }

    /** "2 valor 350"; sem o número da linha, só quando uma única linha espera correção. */
    private function correcoesDaLista(Solicitacao $solicitacao, string $texto): ?array
    {
        $dados = (array) $solicitacao->dados;
        if (! empty($dados['aguardando'])) {
            return null; // Está escolhendo o serviço, o mês ou informando o complemento.
        }
        $listas = app(ListaEmissorVirtual::class);
        $pendentes = (array) ($dados['lista']['corrigir'] ?? []);

        return $listas->correcoes($texto) ?? (count($pendentes) === 1 ? $listas->correcoes($pendentes[0].' '.$texto) : null);
    }

    /** @param list<array{numero: int, campo: string, valor: mixed}> $correcoes */
    private function corrigirLista(ContextoConversa $ctx, Solicitacao $solicitacao, array $correcoes): Solicitacao
    {
        $this->intencaoAtual = 'lista';
        $this->recebido = '[correção de '.count($correcoes).(count($correcoes) === 1 ? ' linha' : ' linhas').' da lista]';
        $empresa = $this->autorizacao->empresa($ctx->operadoraId, (int) $solicitacao->empresa_id);
        $dados = (array) $solicitacao->dados;
        $recusas = [];
        foreach ($empresa ? $correcoes : [] as $c) {
            $recusas[] = app(ListaEmissorVirtual::class)->corrigir($empresa, $dados['lista'], $c);
        }
        $recusas = array_values(array_filter($recusas));
        if ($empresa && count($recusas) === count($correcoes)) {
            // Nada mudou: o resumo anterior, se houver, continua valendo.
            $this->rotulo = '[explicou por que não aceitou a correção da lista]';
            $this->responder($ctx, $solicitacao, implode("\n", $recusas));

            return $solicitacao;
        }
        $this->abertura = $recusas !== [] ? implode("\n", $recusas) : null;
        $solicitacao->forceFill(['dados' => $dados, 'estado' => 'coletando', 'versao' => (int) $solicitacao->versao + 1, 'resumo_hash' => null,
            'expira_em' => now()->addMinutes((int) config('emissor_virtual.expiracao_solicitacao_minutos'))])->save();
        $this->avaliarLista($ctx, $solicitacao);

        return $solicitacao;
    }

    /** Resposta a uma lista em aberto: SIM, CANCELAR ou o dado comum que falta (serviço, mês ou complemento). */
    private function responderLista(ContextoConversa $ctx, Solicitacao $solicitacao, string $texto, ?string $intencao): Solicitacao
    {
        $this->intencaoAtual = 'lista';
        if ($intencao === 'cancelar') {
            return $this->cancelar($ctx, $solicitacao);
        }
        if ($solicitacao->estado === 'aguardando_confirmacao') {
            if ($intencao === 'confirmar') {
                return $this->confirmarLista($ctx, $solicitacao);
            }
            if ($intencao !== 'continuar') {
                $this->rotulo = '[pediu SIM para emitir a lista]';
                $this->responder($ctx, $solicitacao, $this->lembrete($solicitacao));

                return $solicitacao;
            }
        }
        $dados = (array) $solicitacao->dados;
        $opcoes = (array) ($dados['opcoes'] ?? []);
        $valor = null;
        $campo = $dados['aguardando'] ?? null;
        if ($intencao === null) {
            $valor = match ($campo) {
                'servico' => ($e = $this->interpretador->escolhaOpcao($texto, $this->rotulosOpcoes($solicitacao, 'servico', $opcoes))) ? (int) ($opcoes[$e['indice'] - 1] ?? 0) ?: null : null,
                'referencia' => ReferenciaDescricao::escolher($texto, $opcoes, $this->interpretador->escolhaNumerica($texto)),
                'complemento' => $this->complementoRespondido($texto),
                default => null,
            };
        }
        if ($valor !== null) {
            $dados[$campo === 'servico' ? 'servico_id' : $campo] = $valor;
            unset($dados['aguardando'], $dados['opcoes']);
            $solicitacao->forceFill(['dados' => $dados, 'versao' => (int) $solicitacao->versao + 1])->save();
        } elseif ($intencao !== 'continuar' && $campo === null && ! empty($dados['lista']['corrigir'])) {
            $this->rotulo = '[explicou como corrigir as linhas da lista]';
            $this->responder($ctx, $solicitacao, $this->lembrete($solicitacao));

            return $solicitacao;
        }
        $this->avaliarLista($ctx, $solicitacao);

        return $solicitacao;
    }

    /** @param array{acao: string, numeros: list<int>} $ajuste */
    private function ajustarLista(ContextoConversa $ctx, Solicitacao $solicitacao, array $ajuste): Solicitacao
    {
        $this->intencaoAtual = 'lista';
        $dados = (array) $solicitacao->dados;
        $lista = $dados['lista'];
        if ($fora = array_diff($ajuste['numeros'], array_column($lista['itens'], 'numero'))) {
            $this->rotulo = '[avisou que a linha não existe na lista]';
            $this->responder($ctx, $solicitacao, 'A lista não tem a linha '.implode(', ', $fora).'. Confira o número e envie de novo.');

            return $solicitacao;
        }
        $tiradas = (array) ($lista['tiradas'] ?? []);
        $incluidas = (array) ($lista['incluidas'] ?? []);
        if ($ajuste['acao'] === 'tirar') {
            $tiradas = array_merge($tiradas, $ajuste['numeros']);
            $incluidas = array_diff($incluidas, $ajuste['numeros']);
        } else {
            $tiradas = array_diff($tiradas, $ajuste['numeros']);
            $incluidas = array_merge($incluidas, $ajuste['numeros']);
        }
        $dados['lista'] = ['tiradas' => array_values(array_unique($tiradas)), 'incluidas' => array_values(array_unique($incluidas))] + $lista;
        $solicitacao->forceFill(['dados' => $dados, 'versao' => (int) $solicitacao->versao + 1, 'resumo_hash' => null])->save();
        $this->avaliarLista($ctx, $solicitacao);

        return $solicitacao;
    }

    /** Como avaliar(), para a lista: pergunta o que é comum a todas e mostra um resumo só. */
    private function avaliarLista(ContextoConversa $ctx, Solicitacao $solicitacao): void
    {
        $dados = (array) $solicitacao->dados;
        $empresa = $this->autorizacao->empresa($ctx->operadoraId, (int) $solicitacao->empresa_id);
        if (! $empresa) {
            $this->encerrar($solicitacao, 'cancelada', 'empresa_indisponivel');
            $this->responder($ctx, $solicitacao, 'Não foi possível continuar esta solicitação. Procure o escritório.');

            return;
        }
        $config = $this->config($solicitacao);
        $servico = $this->servicoDoPedido($ctx, $solicitacao, $config, $dados);
        if ($servico && ! $this->percentuaisDisponiveis($ctx, $solicitacao, $empresa, (int) $servico->id)) {
            $this->semPercentuais($ctx, $solicitacao, $dados);

            return;
        }
        $descricao = $servico ? $this->descricaoDoPedido($ctx, $solicitacao, $config, $servico, $dados) : null;
        if ($descricao === null) {
            return;
        }
        $listas = app(ListaEmissorVirtual::class);
        $comum = ['prestador' => $empresa->razao_social ?: $empresa->nome, 'servico' => $servico->nome, 'servico_id' => (int) $servico->id,
            'descricao' => $descricao, 'competencia' => now()->toDateString()];
        try {
            $dados['lista'] = $listas->completarEnderecos($empresa, $config, $dados['lista'], $comum);
            $linhas = $listas->montar($empresa, $config, $dados['lista'], $comum);
        } catch (\Illuminate\Validation\ValidationException) {
            $this->pendente($ctx, $solicitacao, 'preparo_nfse', 'O escritório precisa revisar a configuração de NFS-e desta empresa antes da emissão.', $dados);

            return;
        }
        $dados['lista']['corrigir'] = array_column(array_filter($linhas, fn ($l) => $l['situacao'] === 'falta' && $l['corrigir'] !== null), 'numero');
        $avisos = (array) $dados['lista']['avisos'];
        if (count($linhas) > 1 && array_filter($linhas, fn ($l) => $l['cadastrado']) === []) {
            // Sinal de lista enviada para a empresa errada.
            $avisos[] = 'nenhum destes clientes está no cadastro de '.$comum['prestador'].'. Se a lista é de outra empresa, '
                .($this->autorizacao->vinculos($ctx->operadoraId, $ctx->numero)->count() > 1 ? 'envie *trocar empresa*.' : 'o escritório precisa autorizar este número nela.');
        }
        $expira = now()->addMinutes((int) config('emissor_virtual.validade_resumo_lista_minutos', 30));
        $texto = $listas->textoResumo($comum, $linhas, $avisos, $expira->format('H:i'));
        $prontas = array_values(array_filter($linhas, fn ($l) => $l['situacao'] === 'pronta'));
        unset($dados['aguardando'], $dados['opcoes']);
        if ($prontas === []) {
            $ajustavel = $dados['lista']['corrigir'] !== [] || array_filter($linhas, fn ($l) => in_array($l['situacao'], ['igual', 'tirada'], true)) !== [];
            $solicitacao->forceFill(['dados' => $dados, 'estado' => 'coletando', 'resumo' => null, 'resumo_hash' => null])->save();
            if (! $ajustavel) {
                $this->encerrar($solicitacao, 'cancelada', 'lista_sem_notas');
            }
            $this->rotulo = '[mostrou a lista sem nenhuma nota pronta]';
            $this->responder($ctx, $solicitacao, $texto);

            return;
        }
        $resumo = $comum + [
            'tomador' => 'Lista com '.ListaEmissorVirtual::notas(count($prontas)), 'documento' => '', 'valor' => ListaEmissorVirtual::soma($prontas),
            'itens' => array_map(fn ($l) => ['numero' => $l['numero'], 'resumo' => $l['resumo']], $prontas), 'versao_config' => (int) $config->versao,
        ];
        $solicitacao->forceFill([
            'dados' => $dados, 'resumo' => $resumo, 'resumo_versao' => $solicitacao->versao, 'resumo_expira_em' => $expira,
            'resumo_hash' => hash('sha256', json_encode([$solicitacao->uuid, $solicitacao->versao, $resumo], JSON_THROW_ON_ERROR)),
            'estado' => 'aguardando_confirmacao', 'versao_config' => (int) $config->versao,
        ])->save();
        $this->eventos->registrar($ctx->operadoraId, (int) $empresa->id, 'resumo_apresentado', ['versao' => $solicitacao->versao, 'notas' => count($prontas)], $solicitacao->id, null);
        $saida = $this->mensageiro->textoRegistrado($ctx->canal, $ctx->numero, $solicitacao, $this->comAbertura($texto));
        $solicitacao->forceFill(['dados' => [...$dados, 'resumo_mensagem_id' => $saida->status === 'enviada' ? (int) $saida->id : null]])->save();
    }

    /** O SIM só vale para o resumo entregue, dentro da validade e com a mesma configuração. */
    private function resumoValido(ContextoConversa $ctx, Solicitacao $solicitacao, Configuracao $config): bool
    {
        $resumoEntregue = (int) ($solicitacao->dados['resumo_mensagem_id'] ?? 0);

        return $solicitacao->resumo_hash && (int) $solicitacao->resumo_versao === (int) $solicitacao->versao
            && $solicitacao->resumo_expira_em?->isFuture() && (int) $solicitacao->versao_config === (int) $config->versao
            && ($ctx->simulacao || ($resumoEntregue > 0 && (int) $ctx->mensagem->id > $resumoEntregue));
    }

    private function confirmarLista(ContextoConversa $ctx, Solicitacao $solicitacao): Solicitacao
    {
        $config = $this->config($solicitacao);
        $empresa = $this->autorizacao->empresa($ctx->operadoraId, (int) $solicitacao->empresa_id);
        $itens = (array) ($solicitacao->resumo['itens'] ?? []);
        $motivo = match (true) {
            ! $this->resumoValido($ctx, $solicitacao, $config) => 'O resumo anterior não vale mais. Confira os dados atualizados:',
            $empresa && array_filter($itens, fn ($i) => app(NotaIgualEmissorVirtual::class)->novas($empresa, $i['resumo'])) !== [] => 'Depois do resumo, surgiu nota igual a uma destas. Confira antes de decidir:',
            default => null,
        };
        if ($motivo !== null) {
            $this->responder($ctx, $solicitacao, $motivo);
            $this->avaliarLista($ctx, $solicitacao);

            return $solicitacao;
        }
        $responsavel = (int) $config->responsavel_id;
        DB::transaction(function () use ($ctx, $solicitacao, $responsavel, $itens) {
            $solicitacao->forceFill([
                'estado' => 'lista_emitindo', 'confirmada_em' => now(), 'confirmada_hash' => $solicitacao->resumo_hash,
                'responsavel_id' => $responsavel, 'versao_acesso' => $this->autorizacao->versaoAcesso($responsavel),
            ])->save();
            app(ListaEmissorVirtual::class)->criarSolicitacoes($solicitacao);
            $this->eventos->registrar($ctx->operadoraId, (int) $solicitacao->empresa_id, 'lista_confirmada',
                ['hash' => $solicitacao->confirmada_hash, 'notas' => count($itens)], $solicitacao->id, null);
        });
        $this->conversa?->forceFill(['ultima_nota_id' => null]);
        $quantas = ListaEmissorVirtual::notas(count($itens));
        $this->rotulo = '[lista confirmada; notas em emissão]';
        $this->responder($ctx, $solicitacao, LiberacaoEmissorVirtual::emissaoReal($ctx->operadoraId)
            ? "Confirmado: {$quantas}. Vou emitir uma por vez e aviso aqui quando terminar."
            : "Confirmado: {$quantas}. O pedido foi encaminhado ao escritório para emissão.");
        app(ListaEmissorVirtual::class)->avancar((int) $solicitacao->id);

        return $solicitacao;
    }

    private function confirmar(ContextoConversa $ctx, Solicitacao $solicitacao): Solicitacao
    {
        $config = $this->config($solicitacao);
        if (! $this->resumoValido($ctx, $solicitacao, $config)) {
            $this->responder($ctx, $solicitacao, 'O resumo anterior não vale mais. Confira os dados atualizados:');
            $this->avaliar($ctx, $solicitacao);

            return $solicitacao;
        }
        $empresa = $this->autorizacao->empresa($ctx->operadoraId, (int) $solicitacao->empresa_id);
        if ($empresa && app(NotaIgualEmissorVirtual::class)->novas($empresa, (array) $solicitacao->resumo)) {
            $this->responder($ctx, $solicitacao, 'Depois do resumo, surgiu uma nota igual a esta. Confira antes de decidir:');
            $this->avaliar($ctx, $solicitacao);

            return $solicitacao;
        }
        if ($ctx->simulacao) {
            $solicitacao->forceFill(['estado' => 'cancelada', 'dados' => [...(array) $solicitacao->dados, 'simulacao_confirmada' => true]])->save();
            $this->responder($ctx, $solicitacao, 'Simulação: com esta confirmação, a nota seria emitida. Nada foi transmitido.');

            return $solicitacao;
        }
        $responsavel = (int) $config->responsavel_id;
        $solicitacao->forceFill([
            'estado' => 'confirmada', 'confirmada_em' => now(), 'confirmada_hash' => $solicitacao->resumo_hash,
            'responsavel_id' => $responsavel, 'versao_acesso' => $this->autorizacao->versaoAcesso($responsavel),
            'intencao' => $solicitacao->intencao ?: (string) Str::uuid(),
        ])->save();
        // A nota que será emitida passa a ser o assunto: "aquela nota" deixa de apontar para a citada antes.
        $this->conversa?->forceFill(['ultima_nota_id' => null]);
        $this->eventos->registrar($ctx->operadoraId, (int) $solicitacao->empresa_id, 'confirmada', [
            'versao' => $solicitacao->versao, 'hash' => $solicitacao->confirmada_hash,
            ...(empty($solicitacao->resumo['nota_igual']) ? [] : ['notas_iguais' => $solicitacao->resumo['nota_igual']['ids']]),
        ], $solicitacao->id, null);
        $this->responder($ctx, $solicitacao, LiberacaoEmissorVirtual::emissaoReal($ctx->operadoraId)
            ? 'Confirmado. Estou emitindo a nota e aviso aqui quando terminar.'
            : 'Confirmado. O pedido foi encaminhado ao escritório para emissão.');
        $this->aoConfirmar($solicitacao);

        return $solicitacao;
    }

    private function aoConfirmar(Solicitacao $solicitacao): void
    {
        \App\Jobs\EmissorVirtual\EmitirSolicitacaoEmissorVirtualJob::dispatch((int) $solicitacao->id)->afterCommit();
    }

    private function cancelar(ContextoConversa $ctx, Solicitacao $solicitacao): Solicitacao
    {
        $this->encerrar($solicitacao, 'cancelada', null);
        $this->responder($ctx, $solicitacao, 'Solicitação cancelada. Nenhuma nota foi emitida.');

        return $solicitacao;
    }

    /** @param Collection<int, array{empresa_id: int}> $vinculos */
    private function reenviar(ContextoConversa $ctx, Collection $vinculos): void
    {
        if ($nota = $this->notaCitada($ctx, $vinculos)) {
            // "Manda o PDF dela": a nota de que se falou por último nesta conversa.
            $this->despacharPdf($ctx, $vinculos, $nota);

            return;
        }
        $alvo = $ctx->simulacao ? null : app(EntregaEmissorVirtual::class)
            ->solicitacaoParaReenvio($ctx->operadoraId, $ctx->numero, $vinculos->pluck('empresa_id')->all());
        if (! $alvo) {
            $this->responder($ctx, null, 'Não encontrei nota emitida por este número nos últimos 30 dias. Para notas anteriores, fale com o escritório.');

            return;
        }
        $this->responder($ctx, $alvo, 'Vou enviar novamente a última nota emitida ('.($alvo->resumo['tomador'] ?? 'cliente').', R$ '.self::moeda($alvo->resumo['valor'] ?? 0).').');
        \App\Jobs\EmissorVirtual\EntregarNotaEmissorVirtualJob::dispatch((int) $alvo->id, true);
    }

    public static function textoAjuda(): string
    {
        return "Posso ajudar com:\n"
            ."• *Emitir nota*: envie o CPF/CNPJ ou o nome do cliente e o valor. Exemplo: CPF 123.456.789-09, 350,00\n"
            ."• *Consultar notas*: notas de hoje, notas de ontem, notas da semana, quanto faturei este mês, última nota da Maria\n"
            ."• *PDF de uma nota*: PDF 123 ou PDF da Maria\n"
            ."• *Situação do pedido*: a nota saiu?\n"
            ."• *Cancelar uma nota emitida*: cancelar nota 123 (o escritório aprova)";
    }

    /** Pedido de nota: termo de emissão, dado fiscal, nome solto, serviço citado ou cliente cadastrado com esse nome. */
    private function pareceEmissao(ContextoConversa $ctx, Collection $vinculos, string $texto): bool
    {
        if ($this->interpretador->pareceEmissao($texto) || $this->interpretador->nomeSolto($texto) !== null) {
            return true;
        }
        $nome = trim((string) preg_replace('/[^\pL\s]/u', ' ', $texto));
        if ($vinculos->count() !== 1 || mb_strlen($nome) < 3 || str_word_count(InterpretadorMensagem::normalizar($nome)) > 6) {
            return false;
        }
        $empresaId = (int) $vinculos->first()['empresa_id'];
        $empresa = $this->autorizacao->empresa($ctx->operadoraId, $empresaId);
        $config = Configuracao::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->where('empresa_id', $empresaId)->first();
        if (! $empresa || ! $config) {
            return false;
        }
        $servicos = \App\Models\Nfse\Servico::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->where('empresa_id', $empresaId)
            ->whereIn('id', $config->idsServicosPermitidos())->pluck('nome', 'id')->all();
        if ($this->interpretador->servicosCitados($texto, $servicos, (array) $config->aliases_servicos) !== []) {
            return true;
        }

        return $this->buscarPorNome($empresa, $nome)->isNotEmpty();
    }

    /** Diz o que enviar em vez de só recusar; na segunda vez seguida, oferece uma pessoa do escritório. */
    private function naoEntendi(ContextoConversa $ctx, Collection $vinculos): void
    {
        $repetida = $this->conversaEmAndamento && $this->conversa->ultima_intencao === 'fora_do_assunto';
        $this->intencaoAtual = 'fora_do_assunto';
        $this->rotulo = '[não entendeu a mensagem]';
        $this->responder($ctx, null, EscritorioEmissorVirtual::texto($ctx->operadoraId, 'nao_entendi', $this->nomeSolicitante($ctx, $vinculos))
            ."\n\n".EscritorioEmissorVirtual::DICA_AJUDA.($repetida
                ? ' Se preferir, escreva *falar com alguém* e eu aviso a equipe do escritório.'
                : ' Para emitir uma nota, envie o nome completo ou o CPF/CNPJ do cliente e o valor.'));
    }

    /** @param Collection<int, array{empresa_id: int, remetente_id: ?int}> $vinculos */
    private function responderConversa(ContextoConversa $ctx, Collection $vinculos, ?Solicitacao $solicitacao, string $intencao, string $recebido = ''): void
    {
        $lembrete = $solicitacao ? "\n\n".$this->lembrete($solicitacao) : '';
        if ($intencao === 'humano') {
            $this->pedirAtendimentoHumano($ctx, $vinculos, $solicitacao, $recebido);

            return;
        }
        if ($intencao === 'despedida') {
            $this->despedir($ctx, $vinculos, $solicitacao);

            return;
        }
        $texto = match ($intencao) {
            'ajuda' => self::textoAjuda(),
            'situacao' => $this->situacao($ctx, $vinculos, $solicitacao),
            'consulta_periodo' => 'Não entendi o período. Exemplos: *notas de ontem*, *notas da semana*, *quanto faturei em novembro*, *notas de 01/12 a 15/12*. Consigo consultar até '.InterpretadorMensagem::MESES_CONSULTA.' meses.',
        };
        if ($intencao === 'situacao') {
            $lembrete = '';
        }
        $this->responder($ctx, null, $texto.$lembrete);
    }

    /**
     * "Obrigado, seria isso" (etapa 6a): encerra o atendimento com o texto do escritório. Com pedido de nota
     * aberto, não encerra: lembra o que falta e como desistir. Nota já em emissão não impede: o resultado chega igual.
     */
    private function despedir(ContextoConversa $ctx, Collection $vinculos, ?Solicitacao $solicitacao): void
    {
        if ($solicitacao) {
            $this->rotulo = '[lembrou o pedido aberto e como desistir]';
            $this->responder($ctx, null, 'Ainda não encerrei o atendimento. '.$this->lembrete($solicitacao));

            return;
        }
        $this->responder($ctx, null, EscritorioEmissorVirtual::texto($ctx->operadoraId, 'encerramento', $this->nomeSolicitante($ctx, $vinculos)));
        app(AtendimentosEmissorVirtual::class)->encerrar($this->atendimento, 'despedida');
        $this->conversa->ultima_nota_id = null;
    }

    /** "Quero falar com alguém" (D-23): avisa o escritório e pausa as respostas automáticas deste número. */
    private function pedirAtendimentoHumano(ContextoConversa $ctx, Collection $vinculos, ?Solicitacao $solicitacao, string $recebido): void
    {
        // O texto é do escritório; o prazo da pausa é sempre acrescentado pelo sistema.
        $texto = EscritorioEmissorVirtual::texto($ctx->operadoraId, 'humano', $this->nomeSolicitante($ctx, $vinculos));
        if ($ctx->simulacao) {
            $this->responder($ctx, null, $texto."\n\n(Simulação: ninguém foi avisado e as respostas automáticas não foram pausadas.)");

            return;
        }
        $empresaId = $solicitacao?->empresa_id ? (int) $solicitacao->empresa_id : ($vinculos->count() === 1 ? (int) $vinculos->first()['empresa_id'] : null);
        app(AtendimentoHumanoEmissorVirtual::class)->pedir($this->conversa, $vinculos, $empresaId, $recebido, $solicitacao?->id);
        $this->responder($ctx, null, $texto."\n\nAté lá, não respondo automaticamente neste número (no máximo até ".$this->conversa->humano_ate->format('d/m \à\s H:i').').');
    }

    /** Sugere uma identificação para o cancelamento sem abrir um pedido. */
    private function textoCancelamentoAmbiguo(ContextoConversa $ctx, Collection $vinculos, ?Solicitacao $solicitacao, string $texto, bool $ultima = false): string
    {
        $mensagem = InterpretadorMensagem::normalizar($texto);
        $nota = match (true) {
            $ultima || preg_match('/\bultima (?:nota|nfs-?e)(?: emitida)?(?:,? por favor)?$/', $mensagem) => app(ConsultaNotasEmissorVirtual::class)
                ->ultima($ctx->operadoraId, $vinculos->pluck('empresa_id')->all()),
            // Um alvo incompleto ou uma última nota com qualificadores exige identificação.
            $mensagem === '' || preg_match('/\bultima (?:nota|nfs-?e)\b|\b(?:nota|nfs-?e)\s+(?:d[aoe]s?|para|pra)$/', $mensagem) => null,
            default => $this->notaCitada($ctx, $vinculos) ?? $this->ultimaEmitida($ctx, $vinculos),
        };
        $referencia = 'Para cancelar uma nota já emitida, envie *cancelar nota* e o número (exemplo: cancelar nota 123) ou o nome do cliente (exemplo: cancelar nota da Maria).';
        if ($nota) {
            $numero = ConsultaNotasEmissorVirtual::numero($nota);
            $cliente = ConsultaNotasEmissorVirtual::tomador($nota);
            $referencia = $numero
                ? 'Se for a nota nº '.$numero.' ('.$cliente.', R$ '.self::moeda($nota->valor).'), envie *cancelar nota '.$numero.'*.'
                : 'Se for a nota de '.$cliente.' (R$ '.self::moeda($nota->valor).'), envie *cancelar nota da '.$cliente.'*.';
        }

        return ($solicitacao ? "Você quer desistir do pedido em andamento? Responda *CANCELAR*.\n" : '')
            .$referencia.' Depois eu informo como concluir o pedido.';
    }

    /** "Cancelar" sem pedido aberto, logo depois de uma nota: explica como cancelar a nota. Null se não há nota recente. */
    private function textoCancelarSemPedido(ContextoConversa $ctx, Collection $vinculos): ?string
    {
        if (! $this->conversaEmAndamento) {
            return null;
        }
        $nota = $this->notaCitada($ctx, $vinculos);
        if (! $nota) {
            $s = Solicitacao::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->where('remetente_numero', $ctx->numero)
                ->where('simulacao', $ctx->simulacao)->whereIn('empresa_id', $vinculos->pluck('empresa_id'))->latest('id')->first();
            if (! $s || $s->updated_at->lt(now()->subMinutes((int) config('emissor_virtual.expiracao_solicitacao_minutos')))) {
                return null;
            }
            if (in_array($s->estado, ['confirmada', 'emitindo', 'incerta'], true)) {
                return 'A nota já foi confirmada e está sendo emitida, então não consigo mais interromper. Quando ela sair, envie *cancelar nota* e o número.';
            }
            if ($s->estado === 'rascunho_criado') {
                return 'O pedido já foi encaminhado ao escritório para emissão. Para desistir dele, escreva *falar com alguém* e eu aviso a equipe.';
            }
            $nota = $s->estado === 'emitida' && $s->nota_id ? app(ConsultaNotasEmissorVirtual::class)
                ->emitida($ctx->operadoraId, $vinculos->pluck('empresa_id')->all(), (int) $s->nota_id) : null;
        }
        if (! $nota || \App\Services\Nfse\CancelamentoApiNfse::estado($nota) === 'cancelada') {
            return null;
        }
        $numero = ConsultaNotasEmissorVirtual::numero($nota);
        $cliente = ConsultaNotasEmissorVirtual::tomador($nota);

        return 'Não há pedido em andamento. A nota'.($numero ? ' nº '.$numero : '').' ('.$cliente.', R$ '.self::moeda($nota->valor).') já foi emitida. '
            .'Se quer cancelar essa nota, envie *cancelar nota '.($numero ?: 'da '.$cliente).'*.';
    }

    private function citarNota(\App\Models\Nfse\Nota $nota): void
    {
        $this->conversa?->forceFill(['ultima_nota_id' => (int) $nota->id]);
    }

    /** Nota de que se falou por último nesta conversa, se ainda estiver emitida e for de uma empresa do número. */
    private function notaCitada(ContextoConversa $ctx, Collection $vinculos): ?\App\Models\Nfse\Nota
    {
        $id = (int) ($this->conversa?->ultima_nota_id ?? 0);

        return $id > 0 ? app(ConsultaNotasEmissorVirtual::class)->emitida($ctx->operadoraId, $vinculos->pluck('empresa_id')->all(), $id) : null;
    }

    private function ultimaEmitida(ContextoConversa $ctx, Collection $vinculos): ?\App\Models\Nfse\Nota
    {
        $empresas = $vinculos->pluck('empresa_id')->all();
        $s = $ctx->simulacao ? null : app(EntregaEmissorVirtual::class)->solicitacaoParaReenvio($ctx->operadoraId, $ctx->numero, $empresas);

        return $s?->nota_id ? app(ConsultaNotasEmissorVirtual::class)->emitida($ctx->operadoraId, $empresas, (int) $s->nota_id) : null;
    }

    /** "É pela outra empresa": o pedido volta à escolha da empresa, com os dados que não dependem dela. */
    private function trocarEmpresa(ContextoConversa $ctx, Collection $vinculos, ?Solicitacao $solicitacao): ?Solicitacao
    {
        if ($vinculos->count() < 2) {
            $empresa = $this->autorizacao->empresa($ctx->operadoraId, (int) $vinculos->first()['empresa_id']);
            $this->responder($ctx, null, 'Este número emite notas só pela '.($empresa?->razao_social ?: $empresa?->nome ?: 'empresa cadastrada')
                .'. Para usar outra empresa, o escritório precisa autorizar este número nela.'.($solicitacao ? "\n\n".$this->lembrete($solicitacao) : ''));

            return $solicitacao;
        }
        if ($this->atendimento?->empresa_escolhida_id) {
            $this->atendimento->empresa_escolhida_id = null;
        }
        if (! $solicitacao) {
            $this->responder($ctx, null, 'Não há pedido de nota em andamento. No próximo pedido, eu pergunto para qual empresa é a nota.');

            return null;
        }
        if ($solicitacao->estado !== 'selecionando_empresa') {
            $dados = (array) $solicitacao->dados;
            $herdados = array_intersect_key($dados, array_flip(self::DADOS_SEM_EMPRESA));
            if (isset($dados['origens'])) {
                $herdados['origens'] = array_intersect_key((array) $dados['origens'], $herdados);
            }
            $anterior = $solicitacao->empresa_id;
            $solicitacao->forceFill([
                'empresa_id' => null, 'remetente_id' => null, 'responsavel_id' => null, 'estado' => 'selecionando_empresa',
                'resumo' => null, 'resumo_hash' => null, 'dados' => ['pendente' => ['texto' => '', 'extras' => []], 'herdados' => $herdados],
            ])->save();
            if (! $ctx->simulacao) {
                $this->eventos->registrar($ctx->operadoraId, $anterior ? (int) $anterior : null, 'empresa_trocada', [], $solicitacao->id, null);
            }
            $this->abertura = 'Tudo bem, vamos trocar a empresa. Os dados que você já enviou continuam no pedido.';
        }
        $this->perguntarEmpresa($ctx, $solicitacao, $vinculos);

        return $solicitacao;
    }

    /** O que falta no pedido em andamento, para retomar depois de uma conversa paralela. */
    private function lembrete(Solicitacao $solicitacao): string
    {
        if ($solicitacao->estado === 'selecionando_empresa') {
            return 'Seu pedido continua aberto: falta escolher a empresa.';
        }
        if (! empty($solicitacao->dados['lista'])) {
            return $solicitacao->estado === 'aguardando_confirmacao'
                ? 'A lista com '.ListaEmissorVirtual::notas(count((array) ($solicitacao->resumo['itens'] ?? []))).', total de R$ '.self::moeda($solicitacao->resumo['valor'] ?? 0)
                    .', continua aguardando: responda *SIM* para emitir, *TIRAR* e o número da linha para deixar alguma de fora, ou *CANCELAR* para desistir.'
                : 'Sua lista de notas continua aberta'.(($falta = self::falta($solicitacao->dados['aguardando'] ?? null)) ? ': falta '.$falta : '')
                    .(($n = (array) ($solicitacao->dados['lista']['corrigir'] ?? [])) !== [] && ! $falta ? ': '.(count($n) === 1 ? 'falta corrigir a linha ' : 'falta corrigir as linhas ').implode(', ', $n)
                        .'. Envie o número da linha e o dado, por exemplo *'.$n[0].' valor 350,00* ou *'.$n[0].'* e o endereço com CEP' : '').'. Para desistir, responda *CANCELAR*.';
        }
        if ($solicitacao->estado === 'aguardando_confirmacao') {
            return 'O resumo da nota'.(isset($solicitacao->resumo['tomador']) ? ' de '.$solicitacao->resumo['tomador'] : '')
                .(isset($solicitacao->resumo['valor']) ? ', R$ '.self::moeda($solicitacao->resumo['valor']) : '')
                .' continua aguardando: responda *SIM* para emitir ou *CANCELAR* para desistir.';
        }
        $falta = self::falta($solicitacao->dados['aguardando'] ?? null);

        return 'Seu pedido de nota continua aberto'.($falta ? ': falta '.$falta : '').'. Para desistir, responda *CANCELAR*.';
    }

    private static function falta(?string $aguardando): ?string
    {
        return match ($aguardando) {
            'documento', 'nome' => 'o CPF/CNPJ ou o nome do cliente',
            'valor' => 'o valor',
            'tomador' => 'escolher o cliente na lista',
            'servico' => 'escolher o serviço',
            'complemento' => 'a descrição complementar',
            'referencia' => 'o mês de referência',
            'cep' => 'o CEP do cliente',
            'numero_endereco' => 'o número do endereço do cliente',
            'logradouro' => 'a rua do endereço do cliente',
            'bairro' => 'o bairro do endereço do cliente',
            'conferencia' => 'confirmar um dado da nota',
            default => null,
        };
    }

    /**
     * Rótulo da resposta no histórico (etapa 6b): a IA vê em que etapa o atendimento parou, sem o texto
     * inteiro da resposta (que repetiria listas de clientes e gastaria mais).
     */
    private function rotuloResposta(?Solicitacao $solicitacao): string
    {
        if ($this->rotulo !== null) {
            return $this->rotulo;
        }
        // Consultas e conversa não mexem no pedido: o rótulo vem do que foi pedido.
        $porIntencao = match ($this->intencaoAtual) {
            'ajuda' => '[mostrou o que o atendimento faz]',
            'humano' => '[avisou a equipe do escritório]',
            'situacao' => '[informou a situação do pedido]',
            'cancelar_ambiguo' => '[perguntou se desiste do pedido ou qual nota cancelar]',
            'consulta_periodo' => '[não entendeu o período da consulta]',
            'consulta_notas' => '[mostrou a consulta de notas]',
            'pdf' => '[respondeu o pedido de PDF]',
            'reenviar' => '[reenviou a última nota]',
            'cancelar_nota' => '[registrou o pedido de cancelamento de nota]',
            'trocar_empresa' => $solicitacao ? null : '[avisou que não há pedido em andamento]',
            default => null,
        };
        if ($porIntencao !== null) {
            return $porIntencao;
        }
        if (! $solicitacao) {
            return '[respondeu]';
        }
        $atual = $solicitacao->fresh() ?? $solicitacao;
        $falta = self::falta($atual->dados['aguardando'] ?? null);

        return match ($atual->estado) {
            'selecionando_empresa' => '[pediu: escolher a empresa]',
            'coletando' => '[pediu: '.($falta ?? 'o que falta').']',
            'aguardando_confirmacao' => '[mostrou o resumo e pediu SIM]',
            'confirmada', 'emitindo', 'rascunho_criado' => '[pedido confirmado; nota em emissão]',
            'emitida' => '[nota emitida]',
            'cancelada' => '[pedido cancelado]',
            'pendente' => '[pedido encaminhado ao escritório]',
            default => '[pedido encerrado]',
        };
    }

    /** Situação do pedido em andamento ou do último pedido do número (7 dias). */
    private function situacao(ContextoConversa $ctx, Collection $vinculos, ?Solicitacao $ativa): string
    {
        if ($ativa) {
            return $this->lembrete($ativa);
        }
        $s = Solicitacao::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->where('remetente_numero', $ctx->numero)
            ->where('simulacao', $ctx->simulacao)->whereIn('empresa_id', $vinculos->pluck('empresa_id'))
            ->where('created_at', '>=', now()->subDays(7))->latest('id')->first();
        if (! $s) {
            return 'Não encontrei pedido de nota deste número nos últimos 7 dias. Para emitir, envie o CPF/CNPJ ou o nome do cliente e o valor.';
        }
        $lista = in_array($s->estado, ListaEmissorVirtual::ESTADOS, true) ? $s
            : (($id = (int) ($s->dados['lista_id'] ?? 0)) ? Solicitacao::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->find($id) : null);
        if ($lista) {
            return app(ListaEmissorVirtual::class)->textoResultado($lista);
        }
        $nota = 'A nota'.(isset($s->resumo['tomador']) ? ' de '.$s->resumo['tomador'] : '').(isset($s->resumo['valor']) ? ', R$ '.self::moeda($s->resumo['valor']) : '');

        return match ($s->estado) {
            'confirmada', 'emitindo' => $nota.', está sendo emitida. Aviso aqui assim que sair.',
            'emitida' => $nota.', foi emitida em '.$s->updated_at->format('d/m \à\s H:i').'. Para receber o PDF de novo, envie *PDF*.',
            'rascunho_criado' => $nota.', foi encaminhada ao escritório para emissão.',
            'pendente' => $nota.', está com o escritório para conferência. O escritório vai cuidar dela.',
            'incerta' => $nota.', está em confirmação com o sistema da nota fiscal. Não envie o pedido de novo; aviso aqui o resultado.',
            'rejeitada', 'falha' => $nota.', não foi emitida. O escritório foi avisado e vai verificar.',
            'cancelada' => 'O último pedido foi cancelado antes da emissão. Para emitir, envie o CPF/CNPJ ou o nome do cliente e o valor.',
            'expirada' => 'O último pedido expirou sem confirmação. Para emitir, envie o CPF/CNPJ ou o nome do cliente e o valor.',
            default => 'Seu último pedido está em andamento.',
        };
    }

    /** @param Collection<int, array{empresa_id: int, remetente_id: ?int}> $vinculos */
    /** Notas emitidas no período, total ou última nota (D-27: até 12 meses), só das empresas do número. */
    private function consultarNotas(ContextoConversa $ctx, Collection $vinculos, string $texto, ?array $pedido = null): void
    {
        $pedido ??= $this->interpretador->consultaNotas($texto);
        $consulta = app(ConsultaNotasEmissorVirtual::class);
        $empresas = $vinculos->pluck('empresa_id')->all();
        $nomes = $vinculos->count() > 1
            ? Empresa::withoutGlobalScopes()->whereIn('id', $empresas)->get(['id', 'nome', 'razao_social'])->mapWithKeys(fn ($e) => [$e->id => $e->razao_social ?: $e->nome]) : collect();
        $linha = fn ($n, bool $comData) => '• '.(($num = ConsultaNotasEmissorVirtual::numero($n)) ? 'nº '.$num : 'sem número')
            .($comData ? ' - '.$n->updated_at->format('d/m') : '').' - '.ConsultaNotasEmissorVirtual::tomador($n).' - R$ '.self::moeda($n->valor)
            .(\App\Services\Nfse\CancelamentoApiNfse::estado($n) === 'cancelada' ? ' (cancelada)' : '');

        if ($pedido['tipo'] === 'ultima') {
            $nota = $pedido['cliente'] !== null
                ? $this->notasDoCliente($ctx, $empresas, null, $pedido['cliente'])[0]->first()
                : $consulta->ultima($ctx->operadoraId, $empresas);
            if (! $nota) {
                $this->responder($ctx, null, $pedido['cliente'] !== null
                    ? 'Não encontrei nota emitida para esse cliente nos últimos '.ConsultaNotasEmissorVirtual::DIAS_CLIENTE.' dias. Confira o nome ou envie o CPF/CNPJ.'
                    : 'Não encontrei nota emitida nos últimos '.InterpretadorMensagem::MESES_CONSULTA.' meses.');

                return;
            }
            $this->citarNota($nota);
            $numero = ConsultaNotasEmissorVirtual::numero($nota);
            $this->responder($ctx, null, 'A última nota'.($pedido['cliente'] !== null ? ' de '.ConsultaNotasEmissorVirtual::tomador($nota) : '')
                .' foi '.($numero ? 'a nº '.$numero : 'emitida').' em '.$nota->updated_at->format('d/m/Y')
                .($nomes->isNotEmpty() ? ', pela '.$nomes[$nota->empresa_id] : '').': '.ConsultaNotasEmissorVirtual::tomador($nota).', R$ '.self::moeda($nota->valor)
                .(\App\Services\Nfse\CancelamentoApiNfse::estado($nota) === 'cancelada' ? ' (cancelada)' : '')
                .".\n\nPara receber o PDF, responda *PDF*.");

            return;
        }
        if ($pedido['fora_limite']) {
            $this->responder($ctx, null, 'Por aqui consigo consultar as notas dos últimos '.InterpretadorMensagem::MESES_CONSULTA.' meses. Para períodos anteriores, fale com o escritório.');

            return;
        }
        $tomadores = null;
        $para = '';
        if (($pedido['documento'] ?? null) !== null || ($pedido['cliente'] ?? null) !== null) {
            $clientes = $consulta->clientes($ctx->operadoraId, $empresas, $pedido['documento'], $pedido['cliente']);
            $proprias = $clientes->isEmpty() && $pedido['cliente'] !== null
                ? Empresa::withoutGlobalScopes()->whereIn('id', $empresas)->get(['id', 'nome', 'razao_social'])
                    ->filter(fn ($e) => InterpretadorMensagem::nomeParecido($pedido['cliente'], (string) $e->razao_social) || InterpretadorMensagem::nomeParecido($pedido['cliente'], (string) $e->nome)) : collect();
            $pelaIa = $clientes->isEmpty() && $proprias->isEmpty() && $pedido['cliente_certo'] && $pedido['cliente'] !== null
                ? $this->identificarPelaIa($ctx, $empresas, $pedido['cliente'], false) : null;
            if ($pelaIa !== null && $pelaIa['certeza'] === 'alta' && $pelaIa['clientes']->pluck('nome')->unique()->count() === 1) {
                $clientes = $pelaIa['clientes']; // Só consulta: a resposta traz o nome do cadastro.
            }
            if ($clientes->isNotEmpty()) {
                $tomadores = $clientes->pluck('id')->all();
                $distintos = $clientes->pluck('nome')->map(fn ($n) => trim((string) $n))->unique();
                $para = $distintos->count() === 1 ? ' para '.$distintos->first() : ' para clientes com "'.$pedido['cliente'].'" no nome';
            } elseif ($proprias->isNotEmpty()) {
                $empresas = $proprias->pluck('id')->all(); // "Notas da empresa X" fala de quem emite, não do cliente.
            } elseif ($pedido['cliente_certo']) {
                $parecidos = $pelaIa !== null ? $pelaIa['clientes']->pluck('nome')->unique()->take(3) : ($pedido['cliente'] === null ? collect() : Empresa::withoutGlobalScopes()->whereIn('id', $empresas)->get()
                    ->flatMap(fn ($e) => $this->nomesParecidos($e, $pedido['cliente']))->pluck('nome')->unique()->take(3));
                $this->responder($ctx, null, ($pedido['cliente'] === null ? 'Não encontrei cliente com esse CPF/CNPJ no cadastro.' : 'Não encontrei o cliente "'.$pedido['cliente'].'" no cadastro.')
                    .($parecidos->isNotEmpty() ? "\n\nParecidos:\n".$parecidos->map(fn ($n) => '• '.$n)->implode("\n")."\n\nEnvie *notas do cliente* e o nome certo."
                        : ' Confira o nome ou envie *notas do mês* para ver todas.'));

                return;
            }
        }
        $r = $consulta->periodo($ctx->operadoraId, $empresas, $pedido['inicio'], $pedido['fim'], $filtro = $pedido['canceladas'] ?? 'validas', $tomadores);
        $totalCanceladas = array_sum(array_column($r['resumo'], 'canceladas'));
        if ($filtro === 'so' && $totalCanceladas === 0) {
            $this->responder($ctx, null, 'Nenhuma das notas emitidas'.$para.' '.$pedido['rotulo'].' foi cancelada.');

            return;
        }
        if (in_array($filtro, ['validas', 'sem'], true) && $totalCanceladas > 0 && array_sum(array_column($r['resumo'], 'quantidade')) === 0) {
            $this->responder($ctx, null, 'Nenhuma nota válida emitida'.$para.' '.$pedido['rotulo'].': '
                .($totalCanceladas === 1 ? 'a única emitida foi cancelada.' : 'as '.$totalCanceladas.' emitidas foram canceladas.'));

            return;
        }
        if ($r['resumo'] === []) {
            $this->responder($ctx, null, $para !== '' ? 'Nenhuma nota emitida'.$para.' '.$pedido['rotulo'].'.' : (str_starts_with($pedido['rotulo'], 'hoje') ? 'Nenhuma nota emitida hoje até agora.' : 'Nenhuma nota emitida '.$pedido['rotulo'].'.'));

            return;
        }
        $quantidade = array_sum(array_column($r['resumo'], 'quantidade'));
        $canceladas = array_sum(array_column($r['resumo'], 'canceladas'));
        $plural = fn (int $q, string $um, string $varios) => $q.' '.($q === 1 ? $um : $varios);
        $cabecalho = $filtro === 'so'
            ? 'Notas canceladas, entre as emitidas'.$para.' '.$pedido['rotulo'].': '.$plural($canceladas, 'nota', 'notas')
                .', soma R$ '.self::moeda(array_sum(array_column($r['resumo'], 'total_canceladas')))
            : 'Notas emitidas'.$para.' '.$pedido['rotulo'].($filtro === 'sem' ? ', sem as canceladas' : '').': '.$plural($quantidade, 'nota', 'notas')
                .', total R$ '.self::moeda(array_sum(array_column($r['resumo'], 'total')))
                .($canceladas && $filtro === 'todas' ? ' ('.$plural($canceladas, 'cancelada', 'canceladas').', fora do total)' : '');
        $linhas = [];
        foreach ($r['resumo'] as $empresaId => $resumo) {
            [$qtd, $soma] = $filtro === 'so' ? [$resumo['canceladas'], $resumo['total_canceladas']] : [$resumo['quantidade'], $resumo['total']];
            if ($filtro !== 'todas' && $qtd === 0) {
                continue;
            }
            $grupo = $r['notas']->where('empresa_id', $empresaId);
            if ($nomes->isNotEmpty()) {
                $linhas[] = ($linhas ? "\n" : '').'*'.($nomes[$empresaId] ?? 'Empresa').'*'
                    .($pedido['total'] ? ': '.$plural($qtd, 'nota', 'notas').', R$ '.self::moeda($soma) : '');
            }
            if ($pedido['total']) {
                continue;
            }
            // Um dia: em ordem de emissão; períodos maiores: as mais recentes primeiro.
            foreach ($pedido['um_dia'] ? $grupo->sortBy([['updated_at', 'asc'], ['id', 'asc']]) : $grupo as $nota) {
                $linhas[] = $linha($nota, ! $pedido['um_dia']);
            }
            $faltam = $qtd + ($filtro === 'todas' ? $resumo['canceladas'] : 0) - $grupo->count();
            if ($faltam > 0) {
                $linhas[] = '… e mais '.$plural($faltam, 'nota', 'notas').'. A lista completa está com o escritório.';
            }
        }
        if (! $pedido['total'] && $r['notas']->count() === 1) {
            $this->citarNota($r['notas']->first());
        }
        $exemplo = $r['notas']->map(fn ($n) => ConsultaNotasEmissorVirtual::numero($n))->filter()->first() ?? '123';
        $this->responder($ctx, null, $cabecalho.($linhas ? "\n".implode("\n", $linhas) : '')
            .($pedido['total'] ? '' : "\n\nPara receber o PDF, envie *PDF* e o número. Exemplo: PDF ".$exemplo.'.'));
    }

    /** @param Collection<int, array{empresa_id: int, remetente_id: ?int}> $vinculos */
    private function enviarPdf(ContextoConversa $ctx, Collection $vinculos, string $texto, ?array $pedido = null): void
    {
        $pedido ??= $this->interpretador->pedidoPdf($texto);
        $consulta = app(ConsultaNotasEmissorVirtual::class);
        $empresas = $vinculos->pluck('empresa_id')->all();
        if ($pedido['numero'] !== null) {
            $nota = $consulta->porNumero($ctx->operadoraId, $empresas, $pedido['numero']);
            if (! $nota) {
                $this->responder($ctx, null, 'Não encontrei nota emitida com o número '.$pedido['numero'].'. Confira o número ou envie o nome do cliente. Exemplo: PDF da Maria.');

                return;
            }
            $this->despacharPdf($ctx, $vinculos, $nota);

            return;
        }
        [$notas, $deduzido] = $this->notasDoCliente($ctx, $empresas, $pedido['documento'], $pedido['nome']);
        if ($notas->isEmpty()) {
            $this->responder($ctx, null, 'Não encontrei nota emitida para esse cliente nos últimos '.ConsultaNotasEmissorVirtual::DIAS_CLIENTE.' dias. Confira o nome ou envie o CPF/CNPJ.');

            return;
        }
        // Cliente deduzido pela IA: mostra as notas para o solicitante escolher, sem mandar o PDF de outra pessoa.
        if (! $deduzido && ($notas->count() === 1 || $pedido['ultima'])) {
            $this->despacharPdf($ctx, $vinculos, $notas->first());

            return;
        }
        $linhas = $notas->map(fn ($n) => '• '.(($num = ConsultaNotasEmissorVirtual::numero($n)) ? 'nº '.$num : 'sem número').' - '.$n->updated_at->format('d/m/Y')
            .' - '.ConsultaNotasEmissorVirtual::tomador($n).' - R$ '.self::moeda($n->valor))->implode("\n");
        $exemplo = ConsultaNotasEmissorVirtual::numero($notas->first()) ?? '123';
        $this->responder($ctx, null, "Encontrei estas notas recentes:\n{$linhas}\n\nQual delas? Envie *PDF* e o número. Exemplo: PDF {$exemplo}.");
    }

    /** @param Collection<int, array{empresa_id: int, remetente_id: ?int}> $vinculos */
    private function pedirCancelamento(ContextoConversa $ctx, Collection $vinculos, string $texto, ?array $pedido = null): void
    {
        $pedido ??= $this->interpretador->pedidoCancelamento($texto);
        $consulta = app(ConsultaNotasEmissorVirtual::class);
        $empresas = $vinculos->pluck('empresa_id')->all();
        if ($pedido['numero'] === null) {
            [$notas] = $this->notasDoCliente($ctx, $empresas, $pedido['documento'], $pedido['nome']);
            if ($notas->isEmpty()) {
                $this->responder($ctx, null, 'Não encontrei nota emitida para esse cliente nos últimos '.ConsultaNotasEmissorVirtual::DIAS_CLIENTE.' dias. Para cancelar, envie o número da nota. Exemplo: cancelar nota 123.');

                return;
            }
            $linhas = $notas->map(fn ($n) => '• '.(($num = ConsultaNotasEmissorVirtual::numero($n)) ? 'nº '.$num : 'sem número').' - '.$n->updated_at->format('d/m/Y')
                .' - '.ConsultaNotasEmissorVirtual::tomador($n).' - R$ '.self::moeda($n->valor))->implode("\n");
            $exemplo = ConsultaNotasEmissorVirtual::numero($notas->first()) ?? '123';
            $this->responder($ctx, null, "Qual nota você quer cancelar?\n{$linhas}\n\nEnvie *cancelar nota* e o número. Exemplo: cancelar nota {$exemplo}.");

            return;
        }
        $nota = $consulta->porNumero($ctx->operadoraId, $empresas, $pedido['numero']);
        if (! $nota) {
            $this->responder($ctx, null, 'Não encontrei nota emitida com o número '.$pedido['numero'].'. Confira o número.');

            return;
        }
        $this->citarNota($nota);
        $cancelamentos = app(CancelamentoEmissorVirtual::class);
        $descricao = CancelamentoEmissorVirtual::descricaoNota($nota);
        if (\App\Services\Nfse\CancelamentoApiNfse::estado($nota) === 'cancelada') {
            $this->responder($ctx, null, 'A '.$descricao.' já está cancelada.');

            return;
        }
        if ($cancelamentos->emAberto($nota)) {
            $this->responder($ctx, null, 'Já existe um pedido de cancelamento da '.$descricao.' com o escritório. Você será avisado aqui do resultado.');

            return;
        }
        if ($ctx->simulacao) {
            $this->responder($ctx, null, 'Simulação: o pedido de cancelamento da '.$descricao.' seria enviado ao escritório'.($pedido['motivo'] ? '.' : ', depois de perguntar o motivo.'));

            return;
        }
        $remetenteId = $vinculos->firstWhere('empresa_id', (int) $nota->empresa_id)['remetente_id'] ?? null;
        $novo = $cancelamentos->abrir($ctx->operadoraId, $nota, $ctx->canal?->id, $remetenteId ? (int) $remetenteId : null, $ctx->numero, $pedido['motivo']);
        if ($novo->estado === 'aguardando_motivo') {
            $this->responder($ctx, null, 'Para pedir o cancelamento da '.$descricao.', me diga o motivo em poucas palavras. Exemplo: valor errado. Para desistir, responda *NÃO*.');

            return;
        }
        if (! $cancelamentos->oferecerConfirmacao($ctx, $novo, $nota)) {
            $this->responder($ctx, null, self::textoPedidoEnviado($descricao));
        }
    }

    private static function textoPedidoEnviado(string $descricao): string
    {
        return 'Pedido de cancelamento da '.$descricao.' enviado ao escritório. A nota continua válida até o escritório cancelar; você será avisado aqui.';
    }

    private function motivoCancelamento(ContextoConversa $ctx, PedidoCancelamento $pedido, string $texto, ?string $intencao): void
    {
        $this->intencaoAtual = 'motivo_cancelamento';
        $this->rotulo = '[tratou o motivo do cancelamento de nota]';
        $cancelamentos = app(CancelamentoEmissorVirtual::class);
        $nota = \App\Models\Nfse\Nota::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->find($pedido->nota_id);
        $descricao = $nota ? CancelamentoEmissorVirtual::descricaoNota($nota) : 'nota';
        if ($intencao === 'cancelar') {
            $cancelamentos->desistir($pedido);
            $this->responder($ctx, null, 'Tudo bem, não vou pedir o cancelamento. A '.$descricao.' continua válida.');

            return;
        }
        if (mb_strlen(trim($texto)) < 4) {
            $this->responder($ctx, null, 'Me diga o motivo do cancelamento em poucas palavras. Exemplo: valor errado. Para desistir, responda *NÃO*.');

            return;
        }
        if (! preg_match('/^\s*motivo\s*:/iu', $this->recebido) && (! $this->interpretador->pareceMotivo($texto)
            || ($this->modoIa !== 'ligada' && $this->ia->ehConversa(new Escopo($ctx->operadoraId, (int) $pedido->empresa_id, null, $ctx->mensagem?->id), 'motivo do cancelamento da nota fiscal', $texto) === true))) {
            $this->responder($ctx, null, ($this->interpretador->conversa($texto) === 'espera' ? 'Sem problema, eu aguardo. ' : '').'O cancelamento da '.$descricao
                .' ainda precisa do motivo, e nada foi cancelado. Envie, por exemplo: *Motivo: valor errado*. Para desistir, responda *NÃO*.');

            return;
        }
        $cancelamentos->registrarMotivo($pedido, $texto);
        if (! $nota || ! $cancelamentos->oferecerConfirmacao($ctx, $pedido, $nota)) {
            $this->responder($ctx, null, self::textoPedidoEnviado($descricao));
        }
    }

    private function despacharPdf(ContextoConversa $ctx, Collection $vinculos, \App\Models\Nfse\Nota $nota): void
    {
        $this->citarNota($nota);
        $numero = ConsultaNotasEmissorVirtual::numero($nota);
        $descricao = 'nota'.($numero ? ' nº '.$numero : '').' ('.ConsultaNotasEmissorVirtual::tomador($nota).', R$ '.self::moeda($nota->valor).')';
        $remetenteId = $vinculos->firstWhere('empresa_id', (int) $nota->empresa_id)['remetente_id'] ?? null;
        if ($ctx->simulacao || ! $ctx->canal || ! $remetenteId) {
            $this->responder($ctx, null, 'Simulação: o PDF da '.$descricao.' seria enviado agora.');

            return;
        }
        $this->responder($ctx, null, 'Vou enviar o PDF da '.$descricao.'.');
        \App\Jobs\EmissorVirtual\EnviarPdfNotaEmissorVirtualJob::dispatch($ctx->operadoraId, (int) $ctx->canal->id, (int) $remetenteId, (int) $nota->id);
    }

    private function pendente(ContextoConversa $ctx, Solicitacao $solicitacao, string $motivo, string $resposta, ?array $dados = null): void
    {
        $dados ??= (array) $solicitacao->dados;
        unset($dados['aguardando'], $dados['opcoes'], $dados['alertas']);
        $solicitacao->forceFill(['estado' => $ctx->simulacao ? 'cancelada' : 'pendente', 'erro' => $motivo, 'dados' => $dados])->save();
        $this->eventos->registrar($ctx->operadoraId, (int) $solicitacao->empresa_id, 'pendente', ['motivo' => $motivo], $solicitacao->id, null);
        $this->responder($ctx, $solicitacao, $resposta);
    }

    private function perguntar(ContextoConversa $ctx, Solicitacao $solicitacao, string $campo, string $pergunta, ?array $opcoes = null, ?array $dados = null): void
    {
        $dados ??= (array) $solicitacao->dados;
        unset($dados['alertas'], $dados['valores_encontrados']);
        $dados['aguardando'] = $campo;
        if ($opcoes !== null) {
            $dados['opcoes'] = $opcoes;
        }
        $solicitacao->forceFill(['dados' => $dados, 'estado' => 'coletando', 'perguntas' => (int) $solicitacao->perguntas + 1])->save();
        $this->responder($ctx, $solicitacao, $pergunta);
    }

    /** @param Collection<int, array{empresa_id: int}> $vinculos */
    private function perguntarEmpresa(ContextoConversa $ctx, Solicitacao $solicitacao, Collection $vinculos): void
    {
        $dados = (array) $solicitacao->dados;
        if (! empty($dados['herdados']['lista'])) {
            $liberados = $this->comArquivoLiberado($ctx->operadoraId, $vinculos);
            $vinculos = $liberados->isNotEmpty() ? $liberados : $vinculos;
        }
        $empresas = Empresa::withoutGlobalScopes()->whereIn('id', $vinculos->pluck('empresa_id'))->orderBy('nome')->get(['id', 'nome', 'razao_social']);
        $dados['empresas'] = $empresas->pluck('id')->all();
        $solicitacao->forceFill(['dados' => $dados])->save();
        $linhas = $empresas->values()->map(fn ($e, $i) => ($i + 1).' - '.($e->razao_social ?: $e->nome))->implode("\n");
        // Sem vínculo com a solicitação: quem vê a empresa escolhida não precisa ver as demais empresas do número.
        $this->responder($ctx, null, "Para qual empresa é a nota?\n{$linhas}\nResponda com o número.");
    }

    /** @param Collection<int, array{empresa_id: int, remetente_id: ?int, responsavel_id: int}> $vinculos */
    private function criar(ContextoConversa $ctx, Collection $vinculos, ?array $escolhida = null): Solicitacao
    {
        $unico = $vinculos->count() === 1 ? $vinculos->first() : $escolhida;
        $solicitacao = new Solicitacao([
            'uuid' => (string) Str::uuid(),
            'canal_id' => $ctx->canal?->id,
            'remetente_numero' => $ctx->numero,
            'empresa_id' => $unico['empresa_id'] ?? null,
            'remetente_id' => $unico['remetente_id'] ?? null,
            'responsavel_id' => $unico['responsavel_id'] ?? null,
            'estado' => $unico ? 'coletando' : 'selecionando_empresa',
            'dados' => [],
            'simulacao' => $ctx->simulacao,
            'expira_em' => now()->addMinutes((int) config('emissor_virtual.expiracao_solicitacao_minutos')),
        ]);
        $solicitacao->empresa_operadora_id = $ctx->operadoraId;
        $solicitacao->save();
        if (! $ctx->simulacao) {
            $this->eventos->registrar($ctx->operadoraId, $solicitacao->empresa_id, 'solicitacao_iniciada', [
                'tipo' => $ctx->mensagem?->tipo,
            ], $solicitacao->id, null);
        }

        return $solicitacao;
    }

    private function ativa(ContextoConversa $ctx): ?Solicitacao
    {
        return Solicitacao::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)
            ->where('remetente_numero', $ctx->numero)->where('simulacao', $ctx->simulacao)
            ->whereIn('estado', Solicitacao::ATIVOS)->latest('id')->first();
    }

    private function expirar(ContextoConversa $ctx): void
    {
        Solicitacao::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)
            ->where('remetente_numero', $ctx->numero)->where('simulacao', $ctx->simulacao)->whereIn('estado', Solicitacao::ATIVOS)
            ->where('expira_em', '<', now())->update(['estado' => 'expirada', 'updated_at' => now()]);
    }

    private function encerrar(Solicitacao $solicitacao, string $estado, ?string $motivo): void
    {
        $solicitacao->forceFill(['estado' => $estado, 'erro' => $motivo])->save();
        if (! $solicitacao->simulacao) {
            $this->eventos->registrar((int) $solicitacao->empresa_operadora_id, $solicitacao->empresa_id, $estado, array_filter(['motivo' => $motivo]), $solicitacao->id, null);
        }
    }

    private function config(Solicitacao $solicitacao): Configuracao
    {
        return Configuracao::withoutGlobalScopes()->where('empresa_operadora_id', $solicitacao->empresa_operadora_id)
            ->where('empresa_id', $solicitacao->empresa_id)->firstOrFail();
    }

    /** @return Collection<int, Servico> */
    private function servicosPermitidos(Solicitacao $solicitacao, Configuracao $config): Collection
    {
        return $this->servicosDaEmpresa((int) $solicitacao->empresa_operadora_id, (int) $solicitacao->empresa_id, $config);
    }

    private function servicosDaEmpresa(int $operadoraId, int $empresaId, Configuracao $config): Collection
    {
        return Servico::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)
            ->where('empresa_id', $empresaId)->where('ativo', true)
            ->whereIn('id', $config->idsServicosPermitidos())->orderBy('nome')->get();
    }

    /** @return Collection<int, Tomador> */
    private function buscarPorNome(Empresa $empresa, string $nome): Collection
    {
        $alvo = InterpretadorMensagem::normalizar($nome);
        $palavras = array_filter(explode(' ', $alvo), fn ($p) => strlen($p) >= 2);
        if ($palavras === []) {
            return collect();
        }
        $primeira = reset($palavras);

        return Tomador::withoutGlobalScopes()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('empresa_id', $empresa->id)->where('ativo', true)
            ->where('nome', 'like', '%'.str_replace(['%', '_'], '', $primeira).'%')->limit(200)->get()
            ->filter(function (Tomador $t) use ($palavras) {
                $n = ' '.InterpretadorMensagem::normalizar($t->nome).' ';
                foreach ($palavras as $p) {
                    if (! str_contains($n, ' '.$p)) {
                        return false;
                    }
                }

                return true;
            })->values();
    }

    /**
     * Clientes que podem ser o nome citado, segundo a IA; sem ela, os de escrita parecida. A resposta fica no
     * pedido, para não consultar de novo a cada mensagem sobre o mesmo nome.
     */
    private function clientesPossiveis(ContextoConversa $ctx, Solicitacao $solicitacao, Empresa $empresa, string $nome, array &$dados): Collection
    {
        $ids = ($dados['clientes_ia']['nome'] ?? null) === $nome ? (array) $dados['clientes_ia']['ids'] : null;
        if ($ids === null) {
            $r = $this->identificarPelaIa($ctx, [(int) $empresa->id], $nome, true, $solicitacao);
            if ($r === null) {
                return $this->nomesParecidos($empresa, $nome);
            }
            $ids = $r['clientes']->pluck('id')->all();
            $dados['clientes_ia'] = ['nome' => $nome, 'ids' => $ids];
        }

        return Tomador::daEmpresa($empresa)->where('ativo', true)->whereIn('id', $ids)->get(['id', 'nome', 'documento'])
            ->sortBy(fn (Tomador $t) => array_search($t->id, $ids, true))->values();
    }

    /**
     * @param  list<int>  $empresas
     * @return array{clientes: Collection<int, Tomador>, certeza: string}|null null quando a IA não pôde responder
     */
    private function identificarPelaIa(ContextoConversa $ctx, array $empresas, string $nome, bool $soAtivos, ?Solicitacao $solicitacao = null): ?array
    {
        if ($empresas === [] || mb_strlen(trim($nome)) < 2 || ! $this->ia->disponivel()) {
            return null;
        }
        $clientes = Tomador::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->whereIn('empresa_id', $empresas)
            ->when($soAtivos, fn ($q) => $q->where('ativo', true))->orderBy('nome')->orderBy('id')->get(['id', 'nome']);
        if ($clientes->isEmpty()) {
            return ['clientes' => collect(), 'certeza' => 'alta'];
        }
        $limite = (int) config('emissor_virtual.ia.clientes_identificacao');
        if ($clientes->count() > $limite) {
            $alvo = InterpretadorMensagem::normalizar($nome);
            $clientes = $clientes->sortByDesc(function (Tomador $t) use ($alvo) {
                similar_text($alvo, InterpretadorMensagem::normalizar((string) $t->nome), $semelhanca);

                return $semelhanca;
            })->take($limite)->values();
        }
        try {
            $r = $this->ia->identificarCliente(new Escopo($ctx->operadoraId, count($empresas) === 1 ? $empresas[0] : null, $solicitacao?->id, $ctx->mensagem?->id),
                $nome, $clientes->pluck('nome')->map(fn ($n) => (string) $n)->all());
        } catch (LimiteIaAtingido) {
            return null;
        }

        return $r === null ? null : ['clientes' => collect($r['posicoes'])->map(fn (int $p) => $clientes[$p]), 'certeza' => $r['certeza']];
    }

    /**
     * Notas recentes do cliente citado. Se o nome não está no cadastro como foi escrito, a IA diz quem pode ser.
     *
     * @param  list<int>  $empresas
     * @return array{0: Collection, 1: bool} as notas e se o cliente foi deduzido pela IA
     */
    private function notasDoCliente(ContextoConversa $ctx, array $empresas, ?string $documento, ?string $nome): array
    {
        $consulta = app(ConsultaNotasEmissorVirtual::class);
        $notas = $consulta->porCliente($ctx->operadoraId, $empresas, $documento, $nome);
        if ($notas->isNotEmpty() || $documento !== null || $nome === null
            || $consulta->clientes($ctx->operadoraId, $empresas, null, $nome)->isNotEmpty()) {
            return [$notas, false];
        }
        $r = $this->identificarPelaIa($ctx, $empresas, $nome, false);

        return [$r === null ? $notas : $r['clientes']->pluck('nome')->unique()
            ->flatMap(fn ($n) => $consulta->porCliente($ctx->operadoraId, $empresas, null, (string) $n))
            ->unique('id')->sortByDesc('updated_at')->take(ConsultaNotasEmissorVirtual::LIMITE_CLIENTE)->values(), true];
    }

    /** Clientes ativos da empresa com nome parecido, para sugerir quando a busca não encontra ninguém. */
    private function nomesParecidos(Empresa $empresa, string $nome): Collection
    {
        return Tomador::withoutGlobalScopes()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('empresa_id', $empresa->id)->where('ativo', true)->orderBy('nome')->limit(5000)->get(['id', 'nome', 'documento'])
            ->filter(fn (Tomador $t) => InterpretadorMensagem::nomeParecido($nome, (string) $t->nome))->take(5)->values();
    }

    private function origem(array &$dados, string $campo, string $origem): void
    {
        $dados['origens'][$campo] = $origem;
    }

    private function relevantes(array $dados): array
    {
        return array_intersect_key($dados, array_flip(['documento', 'tomador_id', 'nome', 'nome_busca', 'nome_ia', 'valor', 'servico_id', 'complemento', 'referencia', 'email', 'endereco']));
    }

    public static function documentoValido(string $documento): bool
    {
        $erro = false;
        (new CnpjOuCpfValido)->validate('documento', $documento, function () use (&$erro) {
            $erro = true;
        });

        return ! $erro && in_array(strlen($documento), [11, 14], true);
    }

    /** @return array<string, string> */
    public static function endereco(array $bruto): array
    {
        $e = [];
        $cep = preg_replace('/\D/', '', (string) ($bruto['cep'] ?? ''));
        if (strlen($cep) === 8) {
            $e['cep'] = $cep;
        }
        foreach (['logradouro' => 255, 'numero' => 30, 'complemento' => 255, 'bairro' => 255] as $campo => $max) {
            if (is_string($bruto[$campo] ?? null) && trim($bruto[$campo]) !== '') {
                $e[$campo] = mb_substr(trim($bruto[$campo]), 0, $max);
            }
        }
        $uf = strtoupper(trim((string) ($bruto['uf'] ?? '')));
        if (preg_match('/^[A-Z]{2}$/', $uf)) {
            $e['uf'] = $uf;
            if (is_string($bruto['cidade'] ?? null) && ($ibge = app(MunicipiosIbge::class)->porNome($bruto['cidade'], $uf))) {
                $e['codigo_municipio_ibge'] = $ibge;
            }
        }

        return $e;
    }

    private function textoResumo(array $resumo, $expira): string
    {
        $linhas = [
            '*Confira a nota:*',
            'Prestador: '.$resumo['prestador'],
            'Tomador: '.$resumo['tomador'].' ('.self::mascararDocumento($resumo['documento']).')'.($resumo['novo_tomador'] && ! $resumo['tomador_id'] ? ' · cadastro novo' : ''),
            'Serviço: '.$resumo['servico'],
            'Descrição: '.$resumo['descricao'],
            'Data: '.\Illuminate\Support\Carbon::parse($resumo['competencia'])->format('d/m/Y'),
            '*Valor: R$ '.self::moeda($resumo['valor']).'*',
        ];
        // Cliente novo com endereço dispensável vai sem endereço: não há linha a mostrar.
        if ($resumo['novo_tomador'] && array_filter((array) $resumo['novo_tomador']['endereco'])) {
            $e = $resumo['novo_tomador']['endereco'];
            $linhas[] = 'Endereço: '.trim(($e['logradouro'] ?? '').', '.($e['numero'] ?? '').' - '.($e['bairro'] ?? '').' - '.($e['uf'] ?? '').' - CEP '.($e['cep'] ?? ''));
        }
        if ($resumo['email']) {
            $linhas[] = 'Enviar para: '.$resumo['email'];
        }
        $linhas[] = '';
        if (! empty($resumo['nota_igual'])) {
            $linhas[] = NotaIgualEmissorVirtual::aviso($resumo['nota_igual']);
            $linhas[] = '';
        }
        $linhas[] = 'Responda *SIM* para emitir'.(empty($resumo['nota_igual']) ? '' : ' mesmo assim').', envie a correção, ou *CANCELAR*. Este resumo vale até '.$expira->format('H:i').'.';

        return implode("\n", $linhas);
    }

    public static function moeda(string|float|null $valor): string
    {
        return number_format((float) $valor, 2, ',', '.');
    }

    public static function mascararDocumento(?string $documento): string
    {
        $d = preg_replace('/\D/', '', (string) $documento);

        return strlen($d) === 11 ? '•••.'.substr($d, 3, 3).'.'.substr($d, 6, 3).'-••' : (string) CnpjOuCpfValido::format($d);
    }

    /** Para exibir a conversa no painel: CPFs (e sequências de 11 dígitos) aparecem mascarados como no resumo. */
    public static function mascararCpfsNoTexto(?string $texto): string
    {
        return (string) preg_replace_callback('/(?<!\d)\d{3}\.?\d{3}\.?\d{3}-?\d{2}(?!\d)/',
            fn ($m) => self::mascararDocumento($m[0]), (string) $texto);
    }

    /** Nome cadastrado do número autorizado (na simulação, o usuário que testa). */
    private function nomeSolicitante(ContextoConversa $ctx, Collection $vinculos): string
    {
        if ($ctx->simulacao) {
            return (string) auth()->user()?->name;
        }
        $id = $vinculos->pluck('remetente_id')->filter()->first();

        return $id ? (string) Remetente::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)->whereKey($id)->value('nome') : '';
    }

    /** A primeira resposta da mensagem leva a abertura pendente (mensagem do escritório, "Vamos continuar."). */
    private function comAbertura(string $texto): string
    {
        if ($this->abertura !== null) {
            $texto = $this->abertura !== '' ? $this->abertura."\n\n".$texto : $texto;
            $this->abertura = null;
        }

        return $texto;
    }

    protected function responder(ContextoConversa $ctx, ?Solicitacao $solicitacao, string $texto): void
    {
        $texto = $this->comAbertura($texto);
        if ($this->lembrarPedido !== null) {
            $texto .= "\n\n".$this->lembrete($this->lembrarPedido->refresh());
            $this->lembrarPedido = null;
        }
        if ($ctx->simulacao) {
            $this->respostas[] = $texto;

            return;
        }
        $this->mensageiro->texto($ctx->canal, $ctx->numero, $solicitacao, $texto);
    }
}
