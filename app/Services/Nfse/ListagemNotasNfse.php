<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Nota;
use Carbon\CarbonImmutable;

class ListagemNotasNfse
{
    public const SITUACOES = [
        'emitidas' => 'Emitidas', 'rascunhos' => 'Rascunhos', 'pendencias' => 'Com pendências',
        'processamento' => 'Em processamento', 'lotes' => 'Em lote', 'descartadas' => 'Descartadas',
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

    public function consultar(Empresa $empresa, string $mes, string $busca, string $situacao, string $origem, string $ordem, string $direcao, int $porPagina, ?string $dataInicial = null, ?string $dataFinal = null): array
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
        $categoria = "CASE WHEN $estado IN ('salvando', 'emitindo') THEN 'processamento'
            WHEN $estado IN ('incerta', 'erro') THEN 'pendencias'
            WHEN $estado = 'salva' THEN 'rascunhos'
            WHEN status = 'emitida' THEN 'emitidas'
            WHEN status = 'rascunho' THEN 'rascunhos'
            WHEN status = 'em_lote' THEN 'lotes'
            WHEN status = 'descartada' THEN 'descartadas'
            ELSE 'pendencias' END";

        $indicadores = (clone $query)->selectRaw("$categoria AS categoria_listagem, COUNT(*) AS quantidade, SUM(valor) AS valor_total")
            ->groupBy('categoria_listagem')->get()->keyBy('categoria_listagem');
        $resumo = ['total' => (int) $indicadores->sum('quantidade'), 'valor' => $indicadores->sum('valor_total')];
        foreach (self::SITUACOES as $codigo => $rotulo) {
            $resumo[$codigo] = (int) ($indicadores->get($codigo)?->quantidade ?? 0);
        }
        $resumo['valor_emitido'] = $indicadores->get('emitidas')?->valor_total ?? 0;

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
        if (array_key_exists($situacao, self::SITUACOES)) {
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

        $query->select('nfse_notas.*')->selectRaw("$categoria AS categoria_listagem")->orderBy($ordem, $direcao);
        if ($ordem !== 'id') {
            $query->orderByDesc('id');
        }

        return ['registros' => (clone $query)->paginate($porPagina), 'resumo' => $resumo, 'consulta' => $query];
    }
}
