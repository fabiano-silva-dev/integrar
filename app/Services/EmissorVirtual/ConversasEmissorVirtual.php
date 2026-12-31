<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Evento;
use App\Models\EmissorVirtual\Mensagem;
use App\Models\EmissorVirtual\Remetente;
use App\Models\EmissorVirtual\Solicitacao;
use App\Services\AcessoEmpresas;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Conversas do WhatsApp do escritório, por número, inclusive as que não geraram pedido de nota.
 * Quem tem acesso restrito só vê mensagens de empresas permitidas: as que não têm empresa
 * identificada podem citar dados de qualquer cliente e ficam para quem tem acesso integral.
 */
class ConversasEmissorVirtual
{
    public const FILTROS = ['sem_pedido' => 'Sem pedido de nota', 'nao_entendidas' => 'Com mensagem não entendida', 'falha' => 'Com falha de envio ou leitura'];

    private const NAO_ENTENDIDAS = ['fora_do_assunto', 'mensagem_nao_lida', 'consulta_periodo'];

    /** Mensagens visíveis ao usuário; as de números sem autorização ("ignorada") não têm conteúdo guardado. */
    private function visiveis(): Builder
    {
        $consulta = Mensagem::query()->where('status', '!=', 'ignorada');
        AcessoEmpresas::filtrar($consulta, 'empresa_id');

        return $consulta;
    }

    /** Uma linha por número: ultima_id, total, falhas e nao_entendidas no período. */
    public function listar(Carbon $desde, ?int $empresaId, string $solicitante, string $filtro): LengthAwarePaginator
    {
        $periodo = fn () => $this->visiveis()->where('created_at', '>=', $desde);
        $naoEntendidas = $this->idsNaoEntendidas($desde);
        $consulta = $periodo();
        if ($empresaId !== null) {
            $numeros = $this->numeros(Remetente::query()->where('empresa_id', $empresaId));
            $consulta->where(fn ($q) => $q->whereIn('remetente_numero', $numeros)
                ->orWhereIn('remetente_numero', $periodo()->where('empresa_id', $empresaId)->select('remetente_numero')));
        }
        $this->filtrarSolicitante($consulta, trim($solicitante));
        match ($filtro) {
            'sem_pedido' => $consulta->whereNotIn('remetente_numero', $periodo()->whereNotNull('solicitacao_id')->select('remetente_numero')),
            'nao_entendidas' => $consulta->whereIn('remetente_numero', $periodo()->whereIn('id', $naoEntendidas)->select('remetente_numero')),
            'falha' => $consulta->whereIn('remetente_numero', $periodo()->where('status', 'falha')->select('remetente_numero')),
            default => null,
        };
        $pagina = $consulta->selectRaw("remetente_numero, MAX(id) as ultima_id, COUNT(*) as total, SUM(CASE WHEN status = 'falha' THEN 1 ELSE 0 END) as falhas")
            ->groupBy('remetente_numero')->orderByDesc('ultima_id')->paginate(20);

        $ultimas = $this->visiveis()->whereIn('id', $pagina->pluck('ultima_id'))->get()->keyBy('id');
        $contagem = $periodo()->whereIn('remetente_numero', $pagina->pluck('remetente_numero'))->whereIn('id', $naoEntendidas)
            ->selectRaw('remetente_numero, COUNT(*) as total')->groupBy('remetente_numero')->pluck('total', 'remetente_numero');
        $pagina->getCollection()->each(function (Mensagem $linha) use ($ultimas, $contagem) {
            $linha->setRelation('ultima', $ultimas->get($linha->ultima_id));
            $linha->setAttribute('nao_entendidas', (int) ($contagem[$linha->remetente_numero] ?? 0));
        });

        return $pagina;
    }

    /** Pelo nome cadastrado ou pelo final do número, como ele aparece mascarado: a busca não revela o número completo. */
    private function filtrarSolicitante(Builder $consulta, string $termo): void
    {
        $digitos = preg_replace('/\D+/', '', $termo);
        if (preg_match('/\p{L}/u', $termo)) {
            $consulta->whereIn('remetente_numero', $this->numeros(Remetente::query()->where('nome', 'like', '%'.addcslashes($termo, '%_\\').'%')));
        } elseif (strlen($digitos) >= 4) {
            $consulta->where('remetente_numero', 'like', '%'.substr($digitos, -4));
        }
    }

    /** @return list<string> */
    private function numeros(Builder $remetentes): array
    {
        return $remetentes->pluck('numero')->flatMap(fn ($n) => NumeroWhatsapp::variantes($n))->unique()->values()->all();
    }

    /** @return Collection<int, int> */
    private function idsNaoEntendidas(Carbon $desde): Collection
    {
        return Evento::query()->where('tipo', 'intencao_reconhecida')->where('created_at', '>=', $desde)
            ->whereIn('dados->intencao', self::NAO_ENTENDIDAS)->select('dados->mensagem_id as mensagem_id')->pluck('mensagem_id')
            ->map(fn ($id) => (int) $id)->filter()->values();
    }

    /**
     * Conversa do número a que pertence a mensagem informada, com as últimas mensagens em ordem de chegada.
     * O número não trafega para a tela: ela conhece só o id de uma mensagem.
     *
     * @return array{numero: string, mensagens: Collection<int, Mensagem>, ha_anteriores: bool, nao_entendidas: Collection<int, int>, solicitacoes: Collection<int, Solicitacao>}|null
     */
    public function conversa(int $mensagemId, int $limite): ?array
    {
        $numero = $this->visiveis()->whereKey($mensagemId)->value('remetente_numero');
        if ($numero === null) {
            return null;
        }
        $mensagens = $this->visiveis()->where('remetente_numero', $numero)->orderByDesc('id')->limit($limite + 1)->get();
        $haAnteriores = $mensagens->count() > $limite;
        $mensagens = $mensagens->take($limite)->reverse()->values();

        return [
            'numero' => $numero,
            'mensagens' => $mensagens,
            'ha_anteriores' => $haAnteriores,
            'nao_entendidas' => $this->idsNaoEntendidas($mensagens->first()->created_at),
            'solicitacoes' => Solicitacao::query()->where('simulacao', false)->whereNotNull('empresa_id')
                ->whereIn('id', $mensagens->pluck('solicitacao_id')->filter()->unique())->get()->keyBy('id'),
        ];
    }

    /**
     * Nome e empresas de cada número, pelos cadastros a que o usuário tem acesso.
     *
     * @param  iterable<string>  $numeros
     * @return array<string, array{nome: ?string, empresas: list<string>}>
     */
    public function identificacao(iterable $numeros): array
    {
        $numeros = collect($numeros);
        $remetentes = Remetente::query()->with('empresa:id,nome,razao_social')
            ->whereIn('numero', $numeros->flatMap(fn ($n) => NumeroWhatsapp::variantes($n))->unique()->values())
            ->orderByDesc('ativo')->orderBy('id')->get();

        return $numeros->mapWithKeys(function ($numero) use ($remetentes) {
            $doNumero = $remetentes->whereIn('numero', NumeroWhatsapp::variantes($numero));

            return [$numero => [
                'nome' => $doNumero->pluck('nome')->filter()->first(),
                'empresas' => $doNumero->map(fn ($r) => $r->empresa?->razao_social ?: $r->empresa?->nome)->filter()->unique()->values()->all(),
            ]];
        })->all();
    }

    /** Conteúdo para exibição, com CPFs mascarados. */
    public static function texto(Mensagem $mensagem): string
    {
        $tipo = ['audio' => 'Áudio', 'imagem' => 'Imagem', 'pdf' => 'PDF', 'planilha' => 'Planilha', 'outro' => 'Mensagem de tipo não atendido'][$mensagem->tipo] ?? null;
        $texto = trim(ConversaEmissorVirtual::mascararCpfsNoTexto($mensagem->texto));
        if ($texto === '') {
            return $tipo ?? 'Texto removido pela política de retenção.';
        }

        return $tipo !== null ? $tipo.': '.$texto : $texto;
    }
}
