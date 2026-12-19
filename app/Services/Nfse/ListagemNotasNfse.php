<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Nota;
use Carbon\CarbonImmutable;

class ListagemNotasNfse
{
    public const SITUACOES = [
        'emitidas' => 'Emitidas', 'rascunhos' => 'Rascunhos', 'pendencias' => 'Com pendências',
        'processamento' => 'Em processamento', 'lotes' => 'Prontas para emissão', 'descartadas' => 'Descartadas', 'a_emitir' => 'A emitir',
    ];

    public const ORDENS = ['id', 'competencia', 'valor', 'snapshot->tomador->nome'];

    public static function periodoValido(?string $inicio, ?string $fim): bool
    {
        foreach ([$inicio, $fim] as $data) {
            if ($data === null || ! preg_match('/^([1-9]\d{3})-(\d{2})-(\d{2})$/D', $data, $partes)
                || ! checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1])) {
                return false;
            }
        }

        return $inicio <= $fim;
    }

    public function consultar(Empresa $empresa, string $mes, string $busca, string $situacao, string $origem, string $ordem, string $direcao, int $porPagina, ?string $dataInicial = null, ?string $dataFinal = null, ?int $loteId = null, bool $agrupar = false): array
    {
        $query = Nota::daEmpresa($empresa);
        if ($dataInicial !== null || $dataFinal !== null) {
            if (self::periodoValido($dataInicial, $dataFinal)) {
                $query->whereBetween('competencia', [$dataInicial, $dataFinal]);
            } else {
                $query->whereRaw('1 = 0');
            }
        } elseif (preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $mes)) {
            $inicio = CarbonImmutable::createFromFormat('!Y-m', $mes);
            $query->whereBetween('competencia', [$inicio->toDateString(), $inicio->endOfMonth()->toDateString()]);
        } else {
            $query->whereRaw('1 = 0');
        }

        // Mesma precedência de estados do portal usada por Nota::situacaoOperacional().
        $estado = $query->getQuery()->getGrammar()->wrap('portal->estado');
        $estadoLote = "(SELECT l.status FROM nfse_lotes l WHERE l.id = nfse_notas.lote_id
            AND l.empresa_id = nfse_notas.empresa_id AND l.empresa_operadora_id = nfse_notas.empresa_operadora_id)";
        $categoria = "CASE WHEN $estado IN ('salvando', 'emitindo') THEN 'processamento'
            WHEN $estado IN ('incerta', 'erro') THEN 'pendencias'
            WHEN status = 'emitida' THEN 'emitidas'
            WHEN status = 'descartada' THEN 'descartadas'
            WHEN status = 'em_lote' AND $estadoLote = 'emitindo' THEN 'processamento'
            WHEN status = 'em_lote' AND $estadoLote = 'preparado' THEN 'lotes'
            WHEN status = 'em_lote' THEN 'pendencias'
            WHEN status = 'rascunho' THEN 'rascunhos'
            ELSE 'pendencias' END";

        $indicadores = (clone $query)->selectRaw("$categoria AS categoria_listagem, COUNT(*) AS quantidade, SUM(valor) AS valor_total")
            ->groupBy('categoria_listagem')->toBase()->get()->keyBy('categoria_listagem');
        $resumo = ['total' => (int) $indicadores->sum('quantidade'), 'valor' => round($indicadores->sum('valor_total'), 2)];
        foreach (self::SITUACOES as $codigo => $rotulo) {
            $resumo[$codigo] = (int) ($indicadores->get($codigo)?->quantidade ?? 0);
        }
        $resumo['valor_emitido'] = $indicadores->get('emitidas')?->valor_total ?? 0;
        $abertas = $indicadores->only(['rascunhos', 'lotes', 'pendencias', 'processamento']);
        $resumo['a_emitir'] = (int) $abertas->sum('quantidade');
        $resumo['valor_a_emitir'] = round($abertas->sum('valor_total'), 2);

        $busca = trim(mb_substr($busca, 0, 100));
        if ($busca !== '') {
            $query->where(function ($q) use ($busca) {
                $grammar = $q->getQuery()->getGrammar();
                foreach (['snapshot->tomador->nome', 'snapshot->servico->nome', 'descricao', 'portal->chave'] as $campo) {
                    $q->orWhereRaw('LOWER('.$grammar->wrap($campo).') LIKE LOWER(?)', ['%'.$busca.'%']);
                }
                if (preg_match('/^[\d.\/\-\s]+$/D', $busca)) {
                    $digitos = preg_replace('/\D/', '', $busca);
                    if ($digitos !== '') {
                        $q->orWhere('snapshot->tomador->documento', 'like', '%'.$digitos.'%');
                    }
                }
                if (ctype_digit($busca) && strlen($busca) <= 18) {
                    $q->orWhere('id', $busca);
                }
            });
        }
        if ($situacao === 'a_emitir') {
            $query->whereRaw("($categoria) IN ('rascunhos', 'lotes', 'pendencias', 'processamento')");
        } elseif (array_key_exists($situacao, self::SITUACOES)) {
            $query->whereRaw("($categoria) = ?", [$situacao]);
        }
        match ($origem) {
            'avulsa' => $query->whereNull('importacao_id')->whereNull('recorrencia_id'),
            'planilha' => $query->whereNotNull('importacao_id'),
            'recorrencia' => $query->whereNull('importacao_id')->whereNotNull('recorrencia_id'),
            default => null,
        };
        $ordem = in_array($ordem, self::ORDENS, true) ? $ordem : 'id';
        $direcao = $direcao === 'asc' ? 'asc' : 'desc';
        $porPagina = in_array($porPagina, [20, 50, 100], true) ? $porPagina : 20;

        $lotes = (clone $query)->whereNotNull('lote_id')->distinct()->orderBy('lote_id')->pluck('lote_id');
        if ($loteId !== null) {
            $query->where('lote_id', $loteId);
        }
        $prontas = (clone $query)->whereRaw("($categoria) = 'lotes'");
        if ($agrupar) {
            $query->orderBy('lote_id');
        }
        $query->select('nfse_notas.*')->selectRaw("$categoria AS categoria_listagem")->orderBy($ordem, $direcao);
        if ($ordem !== 'id') {
            $query->orderByDesc('id');
        }

        return ['registros' => (clone $query)->paginate($porPagina), 'resumo' => $resumo, 'consulta' => $query, 'prontas' => $prontas, 'lotes' => $lotes];
    }
}
