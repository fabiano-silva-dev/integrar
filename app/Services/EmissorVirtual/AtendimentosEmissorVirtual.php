<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Atendimento;
use Illuminate\Support\Carbon;

/**
 * Início e fim de cada atendimento de um número (etapa 6a). Um atendimento começa na primeira mensagem
 * sem atendimento aberto e termina na despedida, depois de 2 horas sem mensagem ou quando a equipe
 * devolve o atendimento humano ao automático. Tudo filtrado pelo escritório, sem depender de sessão.
 */
class AtendimentosEmissorVirtual
{
    /** Atendimento aberto do número; fecha por inatividade o que passou do prazo. */
    public function aberto(int $operadoraId, string $numero, bool $simulacao, bool $fecharInativo = true): ?Atendimento
    {
        $atendimento = Atendimento::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)
            ->where('remetente_numero', $numero)->where('simulacao', $simulacao)->whereNull('fim')->latest('id')->first();
        if ($atendimento && $fecharInativo && $atendimento->ultima_mensagem_em->lt(now()->subMinutes(self::minutosInatividade()))) {
            $this->encerrar($atendimento, 'inatividade', $atendimento->ultima_mensagem_em);

            return null;
        }

        return $atendimento;
    }

    public function abrir(int $operadoraId, string $numero, bool $simulacao): Atendimento
    {
        return (new Atendimento)->forceFill([
            'empresa_operadora_id' => $operadoraId, 'remetente_numero' => $numero, 'simulacao' => $simulacao,
            'inicio' => now(), 'ultima_mensagem_em' => now(), 'mensagens' => 0, 'chamadas_ia' => 0,
        ]);
    }

    public function encerrar(Atendimento $atendimento, string $motivo, ?Carbon $quando = null): void
    {
        if ($atendimento->fim !== null) {
            return;
        }
        // O histórico só serve ao atendimento aberto: termina junto com ele.
        $atendimento->forceFill(['fim' => $quando ?? now(), 'motivo_fim' => $motivo, 'historico' => null])->save();
    }

    /** A equipe devolveu o número ao automático: a próxima mensagem começa outro atendimento. */
    public function encerrarDoNumero(int $operadoraId, string $numero, string $motivo): void
    {
        $atendimento = $this->aberto($operadoraId, $numero, false, false);
        if ($atendimento) {
            $this->encerrar($atendimento, $motivo);
        }
    }

    public static function minutosInatividade(): int
    {
        return (int) config('emissor_virtual.expiracao_solicitacao_minutos');
    }
}
