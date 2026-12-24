<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\PedidoCancelamento;
use App\Models\Nfse\Nota;
use App\Services\Nfse\CancelamentoApiNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pedido de cancelamento de NFS-e feito pelo WhatsApp. O solicitante só pede; o escritório aprova e cancela
 * (pela API nacional, com o evento oficial, ou no Emissor Nacional) ou recusa. O solicitante é avisado do resultado.
 */
class CancelamentoEmissorVirtual
{
    /** Tempo para o solicitante informar o motivo depois de pedir. */
    public const MINUTOS_MOTIVO = 30;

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
                ->where('nota_id', $nota->id)->whereIn('estado', [...PedidoCancelamento::ABERTOS, 'aguardando_motivo'])
                ->where(fn ($q) => $q->where('estado', '!=', 'aguardando_motivo')->orWhere('expira_em', '>', now()))->exists();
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

    public function desistir(PedidoCancelamento $pedido): void
    {
        $pedido->forceFill(['estado' => 'desistiu', 'expira_em' => null])->save();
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
        $nota = app(CancelamentoApiNfse::class)->consultar((int) $pedido->empresa_id, (int) $pedido->nota_id);

        return $this->aplicarResultado($pedido, $nota);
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
        $pedido = $this->pedidoDoEscritorio($pedidoId, PedidoCancelamento::ABERTOS);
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
        return Nota::withoutGlobalScopes()->where('empresa_operadora_id', $pedido->empresa_operadora_id)->withTrashed()->findOrFail($pedido->nota_id);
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
