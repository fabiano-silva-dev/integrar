<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\PedidoCancelamento;
use App\Models\EmissorVirtual\Remetente;
use App\Models\User;
use App\Models\Nfse\Nota;
use App\Services\Nfse\CancelamentoApiNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Pedidos de cancelamento de NFS-e pelo WhatsApp. Um número com permissão específica pode
 * confirmar o envio à SEFIN. Os demais pedidos são tratados pelo escritório.
 */
class CancelamentoEmissorVirtual
{
    /** Tempo para o solicitante informar o motivo depois de pedir. */
    public const MINUTOS_MOTIVO = 30;

    private const MINUTOS_CONFIRMACAO = 10;

    public function __construct(
        private readonly MensageiroEmissorVirtual $mensageiro,
        private readonly EventosEmissorVirtual $eventos,
    ) {}

    public static function descricaoNota(Nota $nota): string
    {
        $numero = ConsultaNotasEmissorVirtual::numero($nota);

        return 'nota'.($numero ? ' nº '.$numero : '').' ('.ConsultaNotasEmissorVirtual::tomador($nota).', R$ '.ConversaEmissorVirtual::moeda($nota->valor).')';
    }

    /** Motivo que o número ficou de informar; pedidos vencidos são encerrados aqui. */
    public function aguardandoMotivo(int $operadoraId, string $numero): ?PedidoCancelamento
    {
        $pedido = PedidoCancelamento::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)
            ->where('remetente_numero', $numero)->where('estado', 'aguardando_motivo')->latest('id')->first();
        if ($pedido && $pedido->expira_em?->isPast()) {
            $pedido->forceFill(['estado' => 'expirado'])->save();

            return null;
        }

        return $pedido;
    }

    /** Pedido já em aberto para a nota (no WhatsApp ou no evento da SEFIN). */
    public function emAberto(Nota $nota): bool
    {
        return in_array(CancelamentoApiNfse::estado($nota), ['enviando', 'incerto', 'cancelada'], true)
            || PedidoCancelamento::withoutGlobalScopes()->where('empresa_operadora_id', $nota->empresa_operadora_id)
                ->where('nota_id', $nota->id)->where(function ($q) {
                    $q->whereIn('estado', PedidoCancelamento::ABERTOS)
                        ->orWhere(fn ($pendentes) => $pendentes->whereIn('estado', ['aguardando_motivo', 'aguardando_confirmacao'])
                            ->where('expira_em', '>', now()));
                })->exists();
    }

    public function abrir(int $operadoraId, Nota $nota, ?int $canalId, ?int $remetenteId, string $numero, ?string $motivo): PedidoCancelamento
    {
        $pedido = new PedidoCancelamento;
        $pedido->forceFill([
            'empresa_operadora_id' => $operadoraId, 'empresa_id' => $nota->empresa_id, 'nota_id' => $nota->id,
            'canal_id' => $canalId, 'remetente_id' => $remetenteId, 'remetente_numero' => $numero,
            'estado' => $motivo !== null ? 'aguardando_escritorio' : 'aguardando_motivo', 'motivo' => $motivo,
            'expira_em' => $motivo !== null ? null : now()->addMinutes(self::MINUTOS_MOTIVO),
        ])->save();
        if ($motivo !== null) {
            $this->eventos->registrar($operadoraId, (int) $nota->empresa_id, 'cancelamento_pedido', ['pedido_id' => $pedido->id, 'nota_id' => $nota->id], null, null);
        }

        return $pedido;
    }

    public function registrarMotivo(PedidoCancelamento $pedido, string $motivo): void
    {
        $pedido->forceFill(['estado' => 'aguardando_escritorio', 'motivo' => mb_substr(trim($motivo), 0, 255), 'expira_em' => null])->save();
        $this->eventos->registrar((int) $pedido->empresa_operadora_id, (int) $pedido->empresa_id, 'cancelamento_pedido', ['pedido_id' => $pedido->id, 'nota_id' => $pedido->nota_id], null, null);
    }

    /** Oferece confirmação somente a quem pode concluir o pedido pelo WhatsApp. */
    public function oferecerConfirmacao(ContextoConversa $ctx, PedidoCancelamento $pedido, Nota $nota): bool
    {
        if ($ctx->simulacao || ! $ctx->canal || ! CancelamentoApiNfse::podeCancelar($nota)
            || ! $this->responsavelDireto($ctx, $this->remetente($pedido))) {
            return false;
        }

        $codigo = Str::upper(Str::random(8));
        $atualizou = PedidoCancelamento::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)
            ->whereKey($pedido->id)->where('estado', 'aguardando_escritorio')->update([
                'estado' => 'aguardando_confirmacao', 'codigo_confirmacao' => $codigo,
                'expira_em' => now()->addMinutes(self::MINUTOS_CONFIRMACAO),
            ]);
        if (! $atualizou) {
            return true;
        }

        $empresa = app(AutorizacaoEmissorVirtual::class)->empresa($ctx->operadoraId, (int) $pedido->empresa_id);
        $nome = $empresa?->razao_social ?: $empresa?->nome;
        $saida = $this->mensageiro->textoRegistrado($ctx->canal, $ctx->numero, null,
            'Cancelar definitivamente a '.self::descricaoNota($nota).' de '.$nome."?\nMotivo informado: ".$pedido->motivo
            ."\n\nResponda *CONFIRMAR CANCELAMENTO {$codigo} 1* para erro na emissão. Use 2 no lugar de 1 para serviço não prestado ou 9 para outros motivos."
            ."\nPara desistir, envie *DESISTIR CANCELAMENTO {$codigo}*. O código vale por ".self::MINUTOS_CONFIRMACAO.' minutos.');
        PedidoCancelamento::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)
            ->whereKey($pedido->id)->where('estado', 'aguardando_confirmacao')->update(
                $saida->status === 'enviada' ? ['confirmacao_mensagem_id' => $saida->id]
                    : ['estado' => 'aguardando_escritorio', 'codigo_confirmacao' => null, 'expira_em' => null]
            );

        return true;
    }

    /** O comando literal é tratado antes da IA e sempre pertence ao número que recebeu o resumo. */
    public function responderConfirmacao(ContextoConversa $ctx, string $acao, string $codigo, ?string $motivo): string
    {
        $invalido = 'Confirmação inválida ou vencida. Confira o comando recebido ou solicite novamente o cancelamento.';
        if ($ctx->simulacao || ! $ctx->canal || $ctx->mensagem?->tipo !== 'texto'
            || ($acao !== 'desistir' && ! array_key_exists($motivo ?? '', CancelamentoApiNfse::MOTIVOS))) {
            return $invalido;
        }
        $pedido = PedidoCancelamento::withoutGlobalScopes()->where('empresa_operadora_id', $ctx->operadoraId)
            ->where('canal_id', $ctx->canal->id)->where('remetente_numero', $ctx->numero)
            ->where('estado', 'aguardando_confirmacao')->where('codigo_confirmacao', $codigo)->first();
        if (! $pedido) {
            return $invalido;
        }

        $responsavel = DB::transaction(function () use ($ctx, $pedido, $acao, $codigo) {
            $remetente = $this->remetente($pedido, true);
            $pedido->refresh();
            if ($pedido->estado !== 'aguardando_confirmacao' || $pedido->codigo_confirmacao !== $codigo
                || ! $pedido->expira_em?->isFuture() || ! $pedido->confirmacao_mensagem_id
                || (int) $ctx->mensagem->id <= (int) $pedido->confirmacao_mensagem_id) {
                return null;
            }
            if ($acao === 'desistir') {
                $this->desistir($pedido);

                return false;
            }

            $responsavel = $this->responsavelDireto($ctx, $remetente);
            if (! $responsavel) {
                $pedido->forceFill(['estado' => 'aguardando_escritorio', 'codigo_confirmacao' => null, 'expira_em' => null])->save();

                return null;
            }
            $pedido->forceFill([
                'estado' => 'em_confirmacao', 'codigo_confirmacao' => null, 'expira_em' => null,
                'decidido_em' => now(), 'decidido_por' => $responsavel->id,
            ])->save();

            return $responsavel;
        });

        if ($responsavel === false) {
            return 'Pedido encerrado. A nota continua válida.';
        }
        if (! $responsavel) {
            return $invalido;
        }
        $this->eventos->registrar($ctx->operadoraId, (int) $pedido->empresa_id, 'cancelamento_confirmado_whatsapp',
            ['pedido_id' => $pedido->id, 'nota_id' => $pedido->nota_id, 'remetente_id' => $pedido->remetente_id], null, $responsavel->id);
        $this->mensageiro->texto($ctx->canal, $ctx->numero, null, 'Estou processando o cancelamento. Aguarde o resultado.');
        $autorizacao = app(AutorizacaoEmissorVirtual::class);
        $justificativa = preg_replace('/[^\x{20}-\x{7E}\x{A0}-\x{FF}]/u', ' ', (string) $pedido->motivo);
        try {
            $nota = $autorizacao->comoResponsavel($responsavel, $ctx->operadoraId, (int) $pedido->empresa_id,
                fn () => app(CancelamentoApiNfse::class)->cancelar((int) $pedido->empresa_id, (int) $pedido->nota_id, $motivo,
                    mb_substr('Cancelamento solicitado pelo prestador: '.$justificativa, 0, 255)));
        } catch (ValidationException | \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            $nota = $this->nota($pedido);
        }

        $descricao = self::descricaoNota($nota);
        $estado = CancelamentoApiNfse::estado($nota);
        if ($estado === 'cancelada') {
            $pedido->forceFill(['estado' => 'cancelada', 'resposta' => 'Cancelada na SEFIN a pedido do funcionário.'])->save();
            $this->eventos->registrar($ctx->operadoraId, (int) $pedido->empresa_id, 'cancelamento_cancelada',
                ['pedido_id' => $pedido->id, 'remetente_id' => $pedido->remetente_id], null, $responsavel->id);

            return 'A '.$descricao.' foi cancelada na SEFIN.';
        }
        if (in_array($estado, ['enviando', 'incerto'], true)) {
            return 'A SEFIN ainda não confirmou o cancelamento da '.$descricao.'. O escritório pode acompanhar o resultado.';
        }

        $pedido->forceFill(['estado' => 'aguardando_escritorio', 'resposta' => $nota->portal['cancelamento']['mensagem']
            ?? 'O cancelamento pelo WhatsApp não foi concluído. Confira o acesso e o motivo.'])->save();

        return 'O cancelamento da '.$descricao.' não foi concluído. O pedido está com o escritório.';
    }

    private function remetente(PedidoCancelamento $pedido, bool $bloquear = false): ?Remetente
    {
        return Remetente::withoutGlobalScopes()->where('empresa_operadora_id', $pedido->empresa_operadora_id)
            ->where('empresa_id', $pedido->empresa_id)->when($bloquear, fn ($q) => $q->lockForUpdate())->find($pedido->remetente_id);
    }

    private function responsavelDireto(ContextoConversa $ctx, ?Remetente $remetente): ?User
    {
        if (! LiberacaoEmissorVirtual::emissaoReal($ctx->operadoraId) || ! $remetente?->pode_cancelar_nfse
            || ! in_array($remetente->numero, NumeroWhatsapp::variantes($ctx->numero), true)
            || app(AutorizacaoEmissorVirtual::class)->motivoBloqueio($remetente) !== null) {
            return null;
        }
        $responsavel = $remetente->responsavel;

        return in_array($responsavel?->role, ['admin', 'gerente'], true) ? $responsavel : null;
    }

    public function desistir(PedidoCancelamento $pedido): void
    {
        $pedido->forceFill(['estado' => 'desistiu', 'expira_em' => null, 'codigo_confirmacao' => null])->save();
    }

    /** Cancela pela API nacional com o evento oficial. Devolve a mensagem para a tela. */
    public function aprovar(int $pedidoId, string $motivo, string $justificativa): string
    {
        $pedido = $this->pedidoDoEscritorio($pedidoId, ['aguardando_escritorio']);
        $nota = app(CancelamentoApiNfse::class)->cancelar((int) $pedido->empresa_id, (int) $pedido->nota_id, $motivo, $justificativa);
        $this->eventos->registrar((int) $pedido->empresa_operadora_id, (int) $pedido->empresa_id, 'cancelamento_aprovado', ['pedido_id' => $pedido->id], null, (int) auth()->id());

        return $this->aplicarResultado($pedido, $nota);
    }

    /** Cancelamento enviado sem resposta conferida: consulta a SEFIN, sem reenviar. */
    public function consultar(int $pedidoId): string
    {
        $pedido = $this->pedidoDoEscritorio($pedidoId, ['em_confirmacao']);
        $nota = $this->nota($pedido);
        if (CancelamentoApiNfse::estado($nota) === 'cancelada') {
            return $this->aplicarResultado($pedido, $nota);
        }
        if (! CancelamentoApiNfse::podeConsultar($nota)) {
            if ($pedido->decidido_em?->lt(now()->subMinutes(2)) && CancelamentoApiNfse::podeCancelar($nota)) {
                $pedido->forceFill(['estado' => 'aguardando_escritorio'])->save();

                return 'O envio não está em andamento. Revise o pedido antes de tentar novamente.';
            }
            throw ValidationException::withMessages(['cancelamento' => 'O cancelamento ainda está sendo processado. Consulte novamente em alguns minutos.']);
        }

        return $this->aplicarResultado($pedido, app(CancelamentoApiNfse::class)->consultar((int) $pedido->empresa_id, (int) $pedido->nota_id));
    }

    /** Nota emitida fora da API: o escritório cancelou no Emissor Nacional e registra aqui. */
    public function concluirNoPortal(int $pedidoId): string
    {
        $pedido = $this->pedidoDoEscritorio($pedidoId, ['aguardando_escritorio']);
        $this->decidir($pedido, 'cancelada', 'Cancelada pelo escritório no Emissor Nacional.');
        $this->avisar($pedido, 'O escritório cancelou a '.self::descricaoNota($this->nota($pedido)).'.');

        return 'Pedido concluído e solicitante avisado.';
    }

    public function recusar(int $pedidoId, string $resposta): string
    {
        $pedido = $this->pedidoDoEscritorio($pedidoId, ['aguardando_escritorio']);
        $resposta = trim((string) preg_replace('/\s+/u', ' ', $resposta));
        if (mb_strlen($resposta) > 500) {
            throw ValidationException::withMessages(['cancelamentoResposta' => 'Use até 500 caracteres.']);
        }
        $this->decidir($pedido, 'recusado', $resposta !== '' ? $resposta : null);
        $this->avisar($pedido, 'O escritório não aprovou o cancelamento da '.self::descricaoNota($this->nota($pedido)).'. A nota continua válida.'
            .($resposta !== '' ? "\n".$resposta : ''));

        return 'Pedido recusado e solicitante avisado.';
    }

    private function aplicarResultado(PedidoCancelamento $pedido, Nota $nota): string
    {
        $mensagem = (string) ($nota->portal['cancelamento']['mensagem'] ?? '');

        return match (CancelamentoApiNfse::estado($nota)) {
            'cancelada' => (function () use ($pedido, $nota) {
                $this->decidir($pedido, 'cancelada', 'Cancelada na SEFIN pelo evento oficial.');
                $this->avisar($pedido, 'A '.self::descricaoNota($nota).' foi cancelada pelo escritório.');

                return 'NFS-e cancelada na SEFIN. O solicitante foi avisado.';
            })(),
            'enviando', 'incerto' => (function () use ($pedido, $mensagem) {
                $pedido->forceFill(['estado' => 'em_confirmacao', 'resposta' => mb_substr($mensagem, 0, 1500) ?: null])->save();

                return 'A SEFIN ainda não confirmou o cancelamento. Consulte de novo em alguns minutos; nada será reenviado.';
            })(),
            // Rejeitado: o pedido continua com o escritório, que corrige e tenta de novo ou recusa.
            default => (function () use ($pedido, $mensagem) {
                $pedido->forceFill(['estado' => 'aguardando_escritorio', 'resposta' => mb_substr($mensagem, 0, 1500) ?: null])->save();
                throw ValidationException::withMessages(['cancelamento' => $mensagem !== '' ? $mensagem : 'A SEFIN não aceitou o cancelamento.']);
            })(),
        };
    }

    /** @param list<string> $estados */
    private function pedidoDoEscritorio(int $pedidoId, array $estados): PedidoCancelamento
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurar(), 403);
        // Escopo do escritório e das empresas acessíveis (RegistroNfse).
        $pedido = PedidoCancelamento::query()->findOrFail($pedidoId);
        if (! in_array($pedido->estado, $estados, true)) {
            throw ValidationException::withMessages(['cancelamento' => 'Este pedido já foi tratado. Atualize a tela.']);
        }

        return $pedido;
    }

    private function nota(PedidoCancelamento $pedido): Nota
    {
        return Nota::withoutGlobalScopes()->where('empresa_operadora_id', $pedido->empresa_operadora_id)->where('empresa_id', $pedido->empresa_id)->withTrashed()->findOrFail($pedido->nota_id);
    }

    private function decidir(PedidoCancelamento $pedido, string $estado, ?string $resposta): void
    {
        DB::transaction(fn () => $pedido->forceFill(['estado' => $estado, 'resposta' => $resposta, 'decidido_por' => auth()->id(), 'decidido_em' => now()])->save());
        $this->eventos->registrar((int) $pedido->empresa_operadora_id, (int) $pedido->empresa_id, 'cancelamento_'.$estado, ['pedido_id' => $pedido->id], null, (int) auth()->id());
    }

    private function avisar(PedidoCancelamento $pedido, string $texto): void
    {
        $canal = $pedido->canal_id ? Canal::withoutGlobalScopes()->where('empresa_operadora_id', $pedido->empresa_operadora_id)->find($pedido->canal_id) : null;
        $remetente = $pedido->remetente_id ? \App\Models\EmissorVirtual\Remetente::withoutGlobalScopes()
            ->where('empresa_operadora_id', $pedido->empresa_operadora_id)->find($pedido->remetente_id) : null;
        // Número revogado ou módulo desligado: o escritório avisa por outro meio.
        if ($canal && $remetente && app(AutorizacaoEmissorVirtual::class)->motivoBloqueio($remetente) === null) {
            $this->mensageiro->texto($canal, (string) $pedido->remetente_numero, null, $texto);
        }
    }
}
