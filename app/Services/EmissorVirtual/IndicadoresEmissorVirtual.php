<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\ConsumoIa;
use App\Models\EmissorVirtual\Evento;
use App\Models\EmissorVirtual\Solicitacao;
use App\Services\AcessoEmpresas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Indicadores de produtividade e consumo (seção 3.7). A coorte é a das solicitações recebidas no período,
 * já filtrada pelo escritório e pelo acesso individual às empresas; simulações ficam de fora.
 * Sem denominador válido, o indicador vem nulo ("não disponível"), nunca zero.
 */
class IndicadoresEmissorVirtual
{
    public const CONCLUIDAS = ['emitida', 'rascunho_criado'];

    public const ANDAMENTO = ['coletando', 'selecionando_empresa', 'aguardando_confirmacao', 'confirmada', 'emitindo'];

    private const LIMITE_COORTE = 20000;

    /**
     * @param  Builder<Solicitacao>  $coorte  solicitações do período, com escopos de escritório e acesso aplicados
     */
    public function calcular(Builder $coorte, Carbon $desde, ?int $empresaId = null): array
    {
        // A lista confirmada não é um pedido de nota: contam as solicitações de cada linha dela.
        $linhas = (clone $coorte)->whereNotIn('estado', ListaEmissorVirtual::ESTADOS)->reorder()->limit(self::LIMITE_COORTE)
            ->get(['id', 'estado', 'perguntas', 'entrega', 'created_at']);
        $porEstado = $linhas->countBy('estado');
        $total = $linhas->count();
        $concluidas = $porEstado->only(self::CONCLUIDAS)->sum();
        $ids = $linhas->pluck('id')->all();

        $eventos = $ids === [] ? collect() : Evento::query()->whereIn('solicitacao_id', $ids)
            ->whereIn('tipo', ['resumo_apresentado', 'confirmada', 'emitida', 'rascunho_criado', 'entrega'])
            ->orderBy('id')->get(['solicitacao_id', 'tipo', 'dados', 'created_at'])->groupBy('solicitacao_id');

        $comResumo = $linhas->filter(fn ($s) => $eventos->get($s->id)?->contains('tipo', 'resumo_apresentado'));
        $tempos = ['ate_resumo' => [], 'confirmacao_ate_nota' => [], 'nota_ate_entrega' => []];
        foreach ($linhas as $s) {
            $lista = $eventos->get($s->id, collect());
            $resumo = $lista->firstWhere('tipo', 'resumo_apresentado')?->created_at;
            $confirmada = $lista->firstWhere('tipo', 'confirmada')?->created_at;
            $nota = $lista->first(fn ($e) => in_array($e->tipo, self::CONCLUIDAS, true))?->created_at;
            $entrega = $nota ? $lista->first(fn ($e) => $e->tipo === 'entrega' && $e->created_at >= $nota
                && in_array('enviado', [(string) ($e->dados['whatsapp'] ?? ''), (string) ($e->dados['email'] ?? '')], true))?->created_at : null;
            $this->par($tempos['ate_resumo'], $s->created_at, $resumo);
            $this->par($tempos['confirmacao_ate_nota'], $confirmada, $nota);
            $this->par($tempos['nota_ate_entrega'], $nota, $entrega);
        }

        $emitidas = $linhas->where('estado', 'emitida');
        $falhasEntrega = $emitidas->filter(fn ($s) => in_array('falha', [(string) ($s->entrega['whatsapp'] ?? ''), (string) ($s->entrega['email'] ?? '')], true)
            || ($s->entrega['situacao'] ?? null) === 'indisponivel')->count();

        return [
            'truncado' => $total >= self::LIMITE_COORTE,
            'recebidas' => $total,
            'concluidas' => $concluidas,
            'emitidas' => (int) $porEstado->get('emitida', 0),
            'rascunhos' => (int) $porEstado->get('rascunho_criado', 0),
            'andamento' => $porEstado->only(self::ANDAMENTO)->sum(),
            'pendentes' => (int) $porEstado->get('pendente', 0),
            'rejeitadas' => (int) $porEstado->get('rejeitada', 0),
            'incertas' => (int) $porEstado->get('incerta', 0),
            'falhas' => (int) $porEstado->get('falha', 0),
            'canceladas' => (int) $porEstado->get('cancelada', 0),
            'expiradas' => (int) $porEstado->get('expirada', 0),
            'falhas_entrega' => $falhasEntrega,
            'conversao' => $total > 0 ? $concluidas / $total : null,
            'sem_perguntas' => $comResumo->isNotEmpty() ? $comResumo->where('perguntas', 0)->count() / $comResumo->count() : null,
            'com_resumo' => $comResumo->count(),
            'perguntas_media' => $total > 0 ? $linhas->avg('perguntas') : null,
            'tempos' => array_map(fn (array $v) => $this->distribuicao($v), $tempos),
            'ia' => $this->consumoIa($desde, $empresaId),
            'sombra' => $this->comparacoesSombra($desde, $empresaId),
        ];
    }

    /** Consumo registrado (chamadas e unidades); custo só com a tabela de preços do piloto. */
    private function consumoIa(Carbon $desde, ?int $empresaId): array
    {
        $consulta = ConsumoIa::query()->where('created_at', '>=', $desde);
        if ($empresaId !== null) {
            $consulta->where('empresa_id', $empresaId);
        }
        // Usuário com acesso restrito vê só as empresas permitidas; consumo sem empresa fica com o acesso integral.
        AcessoEmpresas::filtrar($consulta, 'empresa_id');
        $linhas = $consulta->selectRaw('modalidade, provedor, status, count(*) as chamadas, sum(coalesce(unidades_entrada, 0)) as entrada, sum(coalesce(unidades_saida, 0)) as saida')
            ->groupBy('modalidade', 'provedor', 'status')->get();

        return [
            'chamadas' => (int) $linhas->sum('chamadas'),
            'concluidas' => (int) $linhas->where('status', 'sucesso')->sum('chamadas'),
            'falhas' => (int) $linhas->where('status', 'falha')->sum('chamadas'),
            'unidades_entrada' => (int) $linhas->sum('entrada'),
            'unidades_saida' => (int) $linhas->sum('saida'),
            'por_modalidade' => $linhas->groupBy('modalidade')->map(fn ($g) => (int) $g->sum('chamadas'))->sortDesc()->all(),
            'por_provedor' => $linhas->groupBy(fn ($l) => $l->provedor ?: 'sem provedor')->map(fn ($g) => (int) $g->sum('chamadas'))->sortDesc()->all(),
        ];
    }

    /** Inclui mensagens sem solicitação: uma consulta também pode divergir. */
    private function comparacoesSombra(Carbon $desde, ?int $empresaId): array
    {
        $consulta = Evento::query()->where('created_at', '>=', $desde)
            ->where('tipo', 'intencao_reconhecida')->where('dados->modo_ia', 'sombra');
        if ($empresaId !== null) {
            $consulta->where('empresa_id', $empresaId);
        }
        AcessoEmpresas::filtrar($consulta, 'empresa_id');
        $concordam = (clone $consulta)->where('dados->comparacao_ia', 'concordam')->count();
        $divergem = (clone $consulta)->where('dados->comparacao_ia', 'divergem')->count();
        $total = $concordam + $divergem;

        return ['comparadas' => $total, 'concordam' => $concordam, 'divergem' => $divergem,
            'concordancia' => $total > 0 ? $concordam / $total : null];
    }

    private function par(array &$lista, ?Carbon $inicio, ?Carbon $fim): void
    {
        if ($inicio !== null && $fim !== null && $fim >= $inicio) {
            $lista[] = $inicio->diffInSeconds($fim, true);
        }
    }

    /** @return array{n: int, mediana: ?float, p90: ?float} */
    private function distribuicao(array $segundos): array
    {
        sort($segundos);
        $n = count($segundos);
        if ($n === 0) {
            return ['n' => 0, 'mediana' => null, 'p90' => null];
        }
        $meio = intdiv($n, 2);
        $mediana = $n % 2 ? $segundos[$meio] : ($segundos[$meio - 1] + $segundos[$meio]) / 2;

        return ['n' => $n, 'mediana' => (float) $mediana, 'p90' => (float) $segundos[(int) ceil(0.9 * $n) - 1]];
    }

    public static function duracao(?float $segundos): string
    {
        if ($segundos === null) {
            return 'não disponível';
        }
        $s = (int) round($segundos);

        return match (true) {
            $s < 60 => $s.' s',
            $s < 3600 => intdiv($s, 60).' min'.($s % 60 ? ' '.($s % 60).' s' : ''),
            $s < 86400 => intdiv($s, 3600).' h'.(intdiv($s % 3600, 60) ? ' '.intdiv($s % 3600, 60).' min' : ''),
            default => intdiv($s, 86400).' d'.(intdiv($s % 86400, 3600) ? ' '.intdiv($s % 86400, 3600).' h' : ''),
        };
    }
}
