<?php

namespace App\Services\EmissorVirtual;

use App\Mail\AtendimentoHumanoEmissorVirtual as AvisoAtendimento;
use App\Models\Empresa;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\Conversa;
use App\Models\EmissorVirtual\Remetente;
use App\Models\User;
use App\Services\AcessoEmpresas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Atendimento humano (D-23): quem escreve pede para falar com uma pessoa. O pedido aparece no painel,
 * o responsável da empresa recebe e-mail e as respostas automáticas daquele número ficam pausadas por até
 * 4 horas, ou até o escritório devolver ao atendimento automático. A pessoa responde pelo próprio WhatsApp
 * do escritório; cada resposta dela prorroga a pausa.
 */
class AtendimentoHumanoEmissorVirtual
{
    public const HORAS = 4;

    public function __construct(private readonly EventosEmissorVirtual $eventos) {}

    /**
     * Marca a pausa na conversa (gravada por quem chamou) e avisa os responsáveis.
     *
     * @param  Collection<int, array{empresa_id: int, remetente_id: ?int, responsavel_id: int}>  $vinculos
     */
    public function pedir(Conversa $conversa, Collection $vinculos, ?int $empresaId, string $texto, ?int $solicitacaoId): void
    {
        $operadoraId = (int) $conversa->empresa_operadora_id;
        $conversa->forceFill([
            'humano_desde' => now(), 'humano_ate' => now()->addHours(self::HORAS),
            'humano_empresa_id' => $empresaId, 'humano_mensagem' => mb_substr(trim($texto), 0, 300) ?: null,
        ]);
        $this->eventos->registrar($operadoraId, $empresaId, 'atendimento_humano_pedido', ['ate' => $conversa->humano_ate->toDateTimeString()], $solicitacaoId, null);

        $empresas = $empresaId ? [$empresaId] : $vinculos->pluck('empresa_id')->all();
        $responsaveis = Configuracao::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->whereIn('empresa_id', $empresas)
            ->pluck('responsavel_id')->filter()->unique();
        $emails = User::query()->whereIn('id', $responsaveis)->where('empresa_operadora_id', $operadoraId)->whereNotNull('email')->pluck('email')->unique();
        if ($emails->isEmpty()) {
            return;
        }
        $nomes = Empresa::withoutGlobalScopes()->whereIn('id', $empresas)->get(['nome', 'razao_social'])->map(fn ($e) => $e->razao_social ?: $e->nome)->implode(', ');
        $remetente = Remetente::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->whereIn('empresa_id', $empresas)
            ->whereIn('numero', NumeroWhatsapp::variantes($conversa->remetente_numero))->value('nome');
        foreach ($emails as $email) {
            Mail::to($email)->queue(new AvisoAtendimento(
                NumeroWhatsapp::formatar($conversa->remetente_numero), (string) $remetente, $nomes,
                (string) $conversa->humano_mensagem, $conversa->humano_ate->format('d/m/Y H:i'), route('nfse.emissor-virtual'),
            ));
        }
    }

    /** Resposta enviada pelo próprio WhatsApp do escritório: a pessoa está atendendo, a pausa continua. */
    public function prorrogar(int $operadoraId, string $numero): void
    {
        Conversa::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->where('remetente_numero', $numero)
            ->where('simulacao', false)->where('humano_ate', '>', now())
            ->update(['humano_ate' => now()->addHours(self::HORAS), 'updated_at' => now()]);
    }

    /** Pedidos em andamento no escritório atual, respeitando o acesso às empresas. @return Collection<int, Conversa> */
    public function pendentes(?int $empresaId = null): Collection
    {
        $consulta = Conversa::query()->where('simulacao', false)->where('humano_ate', '>', now())
            ->when($empresaId !== null, fn ($q) => $q->where('humano_empresa_id', $empresaId));
        if (AcessoEmpresas::restrito()) {
            $consulta->whereIn('humano_empresa_id', AcessoEmpresas::idsPermitidos(auth()->user()));
        }

        return $consulta->with('empresaHumano:id,nome,razao_social')->oldest('humano_desde')->limit(50)->get();
    }

    /** O escritório encerrou o atendimento: o número volta às respostas automáticas. */
    public function devolver(int $conversaId): void
    {
        $conversa = $this->pendentes()->firstWhere('id', $conversaId);
        abort_unless($conversa !== null, 404);
        $conversa->forceFill(['humano_ate' => null])->save();
        // Volta ao automático: a próxima mensagem do número começa outro atendimento.
        app(AtendimentosEmissorVirtual::class)->encerrarDoNumero((int) $conversa->empresa_operadora_id, (string) $conversa->remetente_numero, 'humano_devolvido');
        $this->eventos->registrar((int) $conversa->empresa_operadora_id, $conversa->humano_empresa_id, 'atendimento_humano_devolvido', [], null, (int) auth()->id());
    }
}
