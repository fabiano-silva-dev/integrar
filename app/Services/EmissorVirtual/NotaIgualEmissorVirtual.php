<?php

namespace App\Services\EmissorVirtual;

use App\Models\Empresa;
use App\Models\Nfse\Nota;
use App\Services\Nfse\ConferenciaNfse;

/**
 * Nota igual no mês (mesmo tomador, serviço, valor e descrição): o resumo avisa e quem pediu decide com o SIM,
 * sem passar pelo escritório. Notas canceladas não contam.
 */
class NotaIgualEmissorVirtual
{
    public function __construct(private readonly ConferenciaNfse $conferencia) {}

    /** @return array{ids: list<int>, numero: ?string, data: string, situacao: string}|null a nota mais relevante e todas as iguais */
    public function procurar(Empresa $empresa, array $resumo, ?int $ignorarId = null): ?array
    {
        if (empty($resumo['tomador_id'])) {
            return null; // Cliente ainda não cadastrado: não há nota dele.
        }
        $notas = $this->conferencia->iguais($empresa, (int) $resumo['tomador_id'], (int) $resumo['servico_id'], (string) $resumo['valor'],
            (string) $resumo['descricao'], (string) $resumo['competencia'])
            ->when($ignorarId, fn ($q) => $q->where('id', '!=', $ignorarId))->orderByDesc('id')->get(['id', 'status', 'competencia', 'portal'])
            ->reject(fn (Nota $n) => ($n->portal['cancelamento']['estado'] ?? null) === 'cancelada');
        if ($notas->isEmpty()) {
            return null;
        }
        $ordem = ['emitida' => 0, 'incerta' => 1, 'preparo' => 2, 'rascunho' => 3];
        $nota = $notas->sortBy(fn (Nota $n) => $ordem[self::situacao($n)])->first();

        return ['ids' => $notas->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all(), 'numero' => $nota->portal['numero_nfse'] ?? null,
            'data' => $nota->competencia->toDateString(), 'situacao' => self::situacao($nota)];
    }

    /** Notas iguais que não estavam no resumo confirmado. */
    public function novas(Empresa $empresa, array $resumo, ?int $ignorarId = null): bool
    {
        return array_diff($this->procurar($empresa, $resumo, $ignorarId)['ids'] ?? [], $resumo['nota_igual']['ids'] ?? []) !== [];
    }

    public static function aviso(array $igual): string
    {
        $data = \Illuminate\Support\Carbon::parse($igual['data'])->format('d/m/Y');
        $numero = $igual['numero'] ? ' nº '.$igual['numero'] : '';
        $texto = match ($igual['situacao']) {
            'emitida' => "já existe a nota{$numero}, igual a esta, emitida para este cliente em {$data}",
            'incerta' => "há uma nota igual a esta, de {$data}, com a emissão ainda não confirmada: ela pode já ter sido emitida",
            'preparo' => "há uma nota igual a esta, de {$data}, em preparo para emissão",
            default => "há um rascunho igual a esta nota, de {$data}, ainda não emitido",
        };
        $outras = count($igual['ids']) - 1;

        return '*Atenção:* '.$texto.($outras > 0 ? ' (e mais '.$outras.($outras === 1 ? ' igual' : ' iguais').' neste mês)' : '').'.';
    }

    private static function situacao(Nota $nota): string
    {
        return match (true) {
            $nota->status === 'emitida' => 'emitida',
            in_array($nota->portal['estado'] ?? '', ['incerta', 'emitindo', 'salvando', 'emitida'], true) || ! empty($nota->portal['tentativa_emissao']) => 'incerta',
            $nota->status === 'em_lote' => 'preparo',
            default => 'rascunho',
        };
    }
}
