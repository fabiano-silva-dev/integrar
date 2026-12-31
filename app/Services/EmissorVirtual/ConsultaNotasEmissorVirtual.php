<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\Remetente;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Tomador;
use App\Models\User;
use App\Services\Nfse\DanfseNotaNfse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Consultas do solicitante pelo WhatsApp: notas emitidas hoje e PDF de uma nota pelo número ou pelo cliente.
 * Só alcança notas emitidas das empresas ligadas ao número que pergunta; nada é emitido ou alterado.
 */
class ConsultaNotasEmissorVirtual
{
    public const LIMITE_LISTA = 15;

    public const LIMITE_CLIENTE = 5;

    /** Busca por cliente olha as notas emitidas nestes dias. */
    public const DIAS_CLIENTE = 180;

    public function __construct(
        private readonly AutorizacaoEmissorVirtual $autorizacao,
        private readonly MensageiroEmissorVirtual $mensageiro,
        private readonly EventosEmissorVirtual $eventos,
    ) {}

    /** Número da NFS-e: guardado na emissão pela API ou lido da chave de acesso (posições 24 a 36). */
    public static function numero(Nota $nota): ?string
    {
        $numero = (string) ($nota->portal['numero_nfse'] ?? '');
        if ($numero === '' && preg_match('/^[A-Za-z0-9]{50}$/D', (string) ($nota->portal['chave'] ?? ''))) {
            $numero = ltrim(substr((string) $nota->portal['chave'], 23, 13), '0');
        }

        return preg_match('/^\d{1,15}$/D', $numero) ? $numero : null;
    }

    public static function tomador(Nota $nota): string
    {
        return (string) (data_get($nota->snapshot, 'tomador.nome') ?: 'Cliente');
    }

    /** @param list<int> $empresas */
    private function emitidas(int $operadoraId, array $empresas): Builder
    {
        return Nota::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->whereIn('empresa_id', $empresas)
            ->whereNull('deleted_at')->where('status', 'emitida');
    }

    /**
     * Notas que chegaram a "emitida" hoje.
     *
     * @param  list<int>  $empresas
     * @return Collection<int, Nota>
     */
    public function deHoje(int $operadoraId, array $empresas): Collection
    {
        return $this->emitidas($operadoraId, $empresas)->where('updated_at', '>=', now()->startOfDay())
            ->orderBy('updated_at')->orderBy('id')->get();
    }

    private const CANCELADA = "COALESCE(JSON_UNQUOTE(JSON_EXTRACT(portal, '$.cancelamento.estado')), '') = 'cancelada'";

    /**
     * Notas que chegaram a "emitida" no período: totais por empresa (canceladas fora do total) e as mais recentes de cada uma.
     *
     * @param  list<int>  $empresas
     * @param  string  $canceladas  filtro da lista: validas ou sem, so (canceladas) ou todas; os totais trazem sempre os dois grupos
     * @param  list<int>|null  $tomadores  só notas destes clientes
     * @return array{resumo: array<int, array{quantidade: int, total: float, canceladas: int, total_canceladas: float}>, notas: Collection<int, Nota>}
     */
    public function periodo(int $operadoraId, array $empresas, \Illuminate\Support\Carbon $inicio, \Illuminate\Support\Carbon $fim, string $canceladas = 'todas', ?array $tomadores = null): array
    {
        $resumo = [];
        $linhas = $this->emitidas($operadoraId, $empresas)->whereBetween('updated_at', [$inicio, $fim])
            ->when($tomadores !== null, fn ($q) => $q->whereIn('tomador_id', $tomadores))
            ->selectRaw('empresa_id, COUNT(*) AS quantidade, SUM(CASE WHEN '.self::CANCELADA.' THEN 0 ELSE valor END) AS total, SUM(CASE WHEN '.self::CANCELADA.' THEN 1 ELSE 0 END) AS canceladas, SUM(CASE WHEN '.self::CANCELADA.' THEN valor ELSE 0 END) AS total_canceladas')
            ->groupBy('empresa_id')->get();
        foreach ($linhas as $l) {
            $resumo[(int) $l->empresa_id] = ['quantidade' => (int) $l->quantidade - (int) $l->canceladas, 'total' => (float) $l->total, 'canceladas' => (int) $l->canceladas,
                'total_canceladas' => (float) $l->total_canceladas];
        }
        $notas = collect();
        foreach (array_keys($resumo) as $empresaId) {
            $notas = $notas->concat($this->emitidas($operadoraId, [$empresaId])->whereBetween('updated_at', [$inicio, $fim])
                ->when($tomadores !== null, fn ($q) => $q->whereIn('tomador_id', $tomadores))
                ->when($canceladas !== 'todas', fn ($q) => $q->whereRaw(($canceladas === 'so' ? '' : 'NOT ').'('.self::CANCELADA.')'))
                ->latest('updated_at')->latest('id')->limit(self::LIMITE_LISTA)->get());
        }

        return ['resumo' => $resumo, 'notas' => $notas];
    }

    /**
     * Clientes das empresas pelo documento ou por todas as palavras do nome, inclusive inativos.
     *
     * @param  list<int>  $empresas
     * @return Collection<int, Tomador>
     */
    public function clientes(int $operadoraId, array $empresas, ?string $documento, ?string $nome): Collection
    {
        $palavras = array_filter(explode(' ', (string) $nome), fn ($p) => strlen($p) >= 2 && ! in_array($p, ['da', 'de', 'do', 'das', 'dos'], true));
        if ($documento === null && $palavras === []) {
            return collect();
        }
        $q = Tomador::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->whereIn('empresa_id', $empresas);
        if ($documento !== null) {
            return $q->where('documento', $documento)->get(['id', 'nome']);
        }
        foreach ($palavras as $p) {
            $q->where('nome', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $p).'%');
        }

        return $q->orderBy('nome')->limit(500)->get(['id', 'nome']);
    }

    /** Nota emitida mais recente das empresas, dentro do limite de consulta (D-27). @param list<int> $empresas */
    public function ultima(int $operadoraId, array $empresas): ?Nota
    {
        return $this->emitidas($operadoraId, $empresas)
            ->where('updated_at', '>=', now()->subMonthsNoOverflow(InterpretadorMensagem::MESES_CONSULTA)->startOfMonth())
            ->latest('updated_at')->latest('id')->first();
    }

    /** @param list<int> $empresas */
    public function emitida(int $operadoraId, array $empresas, int $id): ?Nota
    {
        return $this->emitidas($operadoraId, $empresas)->find($id);
    }

    /** @param list<int> $empresas */
    public function porNumero(int $operadoraId, array $empresas, string $numero): ?Nota
    {
        $numero = ltrim($numero, '0');
        if ($numero === '' || strlen($numero) > 13) {
            return null;
        }

        return $this->emitidas($operadoraId, $empresas)->where(fn (Builder $q) => $q
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(portal, '$.numero_nfse')) = ?", [$numero])
            ->orWhereRaw("SUBSTRING(JSON_UNQUOTE(JSON_EXTRACT(portal, '$.chave')), 24, 13) = ?", [str_pad($numero, 13, '0', STR_PAD_LEFT)]))
            ->latest('id')->first();
    }

    /**
     * Notas recentes do cliente, pelo CPF/CNPJ ou por parte do nome.
     *
     * @param  list<int>  $empresas
     * @return Collection<int, Nota>
     */
    public function porCliente(int $operadoraId, array $empresas, ?string $documento, ?string $nome): Collection
    {
        $nome = trim((string) $nome);
        if ($documento === null && mb_strlen($nome) < 3) {
            return collect();
        }
        $tomadores = Tomador::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->whereIn('empresa_id', $empresas)
            ->when($documento !== null, fn ($q) => $q->where('documento', $documento),
                fn ($q) => $q->where('nome', 'like', '%'.str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $nome).'%'))
            ->limit(20)->pluck('id');
        if ($tomadores->isEmpty()) {
            return collect();
        }

        return $this->emitidas($operadoraId, $empresas)->whereIn('tomador_id', $tomadores)
            ->where('updated_at', '>=', now()->subDays(self::DIAS_CLIENTE))->latest('updated_at')->latest('id')
            ->limit(self::LIMITE_CLIENTE)->get();
    }

    /**
     * Envia o PDF de uma nota emitida ao número autorizado, gerado em nome do responsável da empresa.
     * Falhas na geração (XML indisponível) sobem para a fila tentar de novo.
     */
    public function enviarPdf(int $operadoraId, int $canalId, int $remetenteId, int $notaId): string
    {
        $remetente = Remetente::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->find($remetenteId);
        $empresa = $remetente ? $this->autorizacao->empresa($operadoraId, (int) $remetente->empresa_id) : null;
        $canal = Canal::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->find($canalId);
        if (! $remetente || ! $empresa || ! $canal || $this->autorizacao->motivoBloqueio($remetente) !== null) {
            return 'bloqueado';
        }
        $nota = Nota::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->where('empresa_id', $empresa->id)
            ->where('status', 'emitida')->find($notaId);
        $config = Configuracao::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)->where('empresa_id', $empresa->id)->first();
        $responsavel = User::query()->find((int) ($config?->responsavel_id ?: $remetente->responsavel_id));
        if (! $nota || ! $responsavel || ! $this->autorizacao->responsavelValido((int) $responsavel->id, $empresa)) {
            $this->mensageiro->texto($canal, (string) $remetente->numero, null, 'Não consegui localizar essa nota agora. Fale com o escritório.');

            return 'indisponivel';
        }
        $pdf = $this->autorizacao->comoResponsavel($responsavel, $operadoraId, (int) $empresa->id,
            fn () => app(DanfseNotaNfse::class)->gerar($empresa, $nota, (int) $responsavel->id));
        $numero = self::numero($nota);
        $ok = $this->mensageiro->documento($canal, (string) $remetente->numero, null, $pdf,
            'NFS-e '.($numero ?? substr((string) ($nota->portal['chave'] ?? $nota->id), -15)).'.pdf',
            'NFS-e'.($numero ? ' nº '.$numero : '').' - '.self::tomador($nota).' - R$ '.ConversaEmissorVirtual::moeda($nota->valor), (int) $empresa->id);
        $this->eventos->registrar($operadoraId, (int) $empresa->id, 'pdf_consultado', ['nota_id' => $nota->id, 'situacao' => $ok ? 'enviado' : 'falha'], null, null);

        return $ok ? 'enviado' : 'falha';
    }
}
