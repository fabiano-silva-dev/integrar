<?php

namespace App\Services\EmissorVirtual;

use App\Mail\NotaEmitidaEmissorVirtual;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\Remetente;
use App\Models\EmissorVirtual\Solicitacao;
use App\Models\Nfse\Nota;
use App\Models\User;
use App\Services\Nfse\DanfseNotaNfse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Entrega a nota já emitida: PDF pelo WhatsApp e, se configurado, e-mail ao tomador.
 * Reenviar nunca emite de novo; apenas repete a entrega do documento existente.
 */
class EntregaEmissorVirtual
{
    public function __construct(
        private readonly AutorizacaoEmissorVirtual $autorizacao,
        private readonly MensageiroEmissorVirtual $mensageiro,
        private readonly EventosEmissorVirtual $eventos,
    ) {}

    /** @param bool $reenvio repete o PDF pelo WhatsApp mesmo que já entregue */
    public function entregar(int $solicitacaoId, bool $reenvio = false): void
    {
        $solicitacao = Solicitacao::withoutGlobalScopes()->find($solicitacaoId);
        if (! $solicitacao || $solicitacao->estado !== 'emitida' || ! $solicitacao->nota_id) {
            return;
        }
        $operadoraId = (int) $solicitacao->empresa_operadora_id;
        $empresa = $this->autorizacao->empresa($operadoraId, (int) $solicitacao->empresa_id);
        $nota = $empresa ? Nota::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)
            ->where('empresa_id', $empresa->id)->find($solicitacao->nota_id) : null;
        $config = $empresa ? Configuracao::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->where('empresa_id', $empresa->id)->first() : null;
        $responsavel = User::query()->find((int) ($config?->responsavel_id ?: $solicitacao->responsavel_id));
        if (! $nota || $nota->status !== 'emitida' || ! $config || ! $responsavel || ! $this->autorizacao->responsavelValido((int) $responsavel->id, $empresa)) {
            $this->registrar($solicitacao, ['situacao' => 'indisponivel']);

            return;
        }
        $entrega = (array) ($solicitacao->entrega ?? []);
        $querWhatsapp = $reenvio || ($config->enviar_pdf_whatsapp && ($entrega['whatsapp'] ?? null) !== 'enviado');
        $email = $solicitacao->resumo['email'] ?? null;
        $querEmail = ! $reenvio && $config->enviar_email_tomador && is_string($email) && ($entrega['email'] ?? null) !== 'enviado';
        $novo = [];
        // Número revogado ou emissor suspenso: o PDF não vai mais para o WhatsApp do solicitante, nem em reenvio.
        $remetente = $querWhatsapp ? Remetente::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->find($solicitacao->remetente_id) : null;
        if ($querWhatsapp && (! $remetente || $this->autorizacao->motivoBloqueio($remetente) !== null)) {
            $querWhatsapp = false;
            $novo['whatsapp'] = 'bloqueado';
        }
        if (! $querWhatsapp && ! $querEmail) {
            if ($novo !== []) {
                $this->registrar($solicitacao, $novo);
            }

            return;
        }
        // Erros na geração (XML ainda indisponível) sobem para a fila tentar mais tarde.
        $pdf = $this->autorizacao->comoResponsavel($responsavel, $operadoraId, (int) $empresa->id,
            fn () => app(DanfseNotaNfse::class)->gerar($empresa, $nota, (int) $responsavel->id));
        $arquivo = 'NFS-e '.substr((string) ($nota->portal['chave'] ?? $nota->id), -15).'.pdf';
        if ($querWhatsapp) {
            $canal = $this->mensageiro->canal($solicitacao);
            $ok = $canal && $this->mensageiro->documento($canal, (string) $solicitacao->remetente_numero, $solicitacao, $pdf, $arquivo,
                'NFS-e emitida para '.($solicitacao->resumo['tomador'] ?? 'o cliente').' - R$ '.ConversaEmissorVirtual::moeda($nota->valor));
            $novo['whatsapp'] = $ok ? 'enviado' : 'falha';
        }
        if ($querEmail) {
            try {
                Mail::to($email)->send(new NotaEmitidaEmissorVirtual($empresa->razao_social ?: $empresa->nome, (string) $nota->valor, $pdf, $arquivo));
                $novo['email'] = 'enviado';
            } catch (\Throwable) {
                $novo['email'] = 'falha';
            }
        }
        $this->registrar($solicitacao, $novo + ($reenvio ? ['reenvios' => (int) ($entrega['reenvios'] ?? 0) + 1] : []));
    }

    /**
     * Pedido de reenvio pelo WhatsApp: só a nota mais recente das empresas do número, emitida nos últimos 30 dias.
     *
     * @param  list<int>  $empresas
     */
    public function solicitacaoParaReenvio(int $operadoraId, string $numero, array $empresas): ?Solicitacao
    {
        return Solicitacao::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)
            ->where('remetente_numero', $numero)->whereIn('empresa_id', $empresas)->where('estado', 'emitida')
            ->where('simulacao', false)->where('updated_at', '>=', now()->subDays(30))->latest('id')->first();
    }

    private function registrar(Solicitacao $solicitacao, array $dados): void
    {
        DB::transaction(function () use ($solicitacao, $dados) {
            $s = Solicitacao::withoutGlobalScopes()->lockForUpdate()->find($solicitacao->id);
            $s->forceFill(['entrega' => array_merge((array) ($s->entrega ?? []), $dados, ['atualizada_em' => now()->toDateTimeString()])])->save();
        });
        $this->eventos->registrar((int) $solicitacao->empresa_operadora_id, $solicitacao->empresa_id, 'entrega', $dados, $solicitacao->id, null);
    }
}
