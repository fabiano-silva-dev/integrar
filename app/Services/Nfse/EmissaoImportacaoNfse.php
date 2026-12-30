<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\Importacao;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Emissão das notas geradas por uma planilha, sem passar por Conferência e lotes: o lote é interno e a
 * transmissão começa na mesma confirmação. Tudo é refeito sob lock antes de emitir.
 */
class EmissaoImportacaoNfse
{
    public function __construct(private PreparacaoNfse $preparo) {}

    /**
     * Contagem das notas de cada importação para a listagem, sem carregar as notas.
     *
     * @return array<int, array{notas: int, emitidas: int, rascunhos: int, em_lote: int}>
     */
    public function resumos(Empresa $empresa, Collection $importacoes): array
    {
        $resumos = $importacoes->mapWithKeys(fn ($i) => [$i->id => ['notas' => 0, 'emitidas' => 0, 'rascunhos' => 0, 'em_lote' => 0]])->all();
        if ($resumos === []) {
            return [];
        }
        $contagens = Nota::daEmpresa($empresa)->whereIn('importacao_id', array_keys($resumos))->where('status', '!=', 'descartada')
            ->selectRaw('importacao_id, status, count(*) as total')->groupBy('importacao_id', 'status')->get();
        foreach ($contagens as $c) {
            $r = &$resumos[$c->importacao_id];
            $r['notas'] += (int) $c->total;
            match ($c->status) {
                'emitida' => $r['emitidas'] += (int) $c->total,
                'rascunho' => $r['rascunhos'] += (int) $c->total,
                'em_lote' => $r['em_lote'] += (int) $c->total,
                default => null,
            };
            unset($r);
        }

        return $resumos;
    }

    /**
     * Resumo para a confirmação: notas que serão emitidas e as que ficam de fora, com o motivo.
     *
     * @return array{importacao_id: int, arquivo: string, mes: string, itens: list<array>, pendencias: list<array>, linhas_pendentes: int, total: string}
     */
    public function preparar(int $empresaId, int $importacaoId): array
    {
        abort_unless($this->preparo->podeEmitir(), 403);
        $empresa = $this->preparo->empresaEmissora($empresaId);
        $importacao = Importacao::daEmpresa($empresa)->findOrFail($importacaoId);
        ['itens' => $itens, 'pendencias' => $pendencias] = $this->separar($empresa, $importacao, false);

        return ['importacao_id' => $importacao->id, 'arquivo' => (string) $importacao->arquivo_original,
            'mes' => $importacao->competencia->format('Y-m'), 'itens' => $itens, 'pendencias' => $pendencias,
            'linhas_pendentes' => (int) $importacao->quantidade_pendente,
            'total' => ConferenciaNfse::total(array_map(fn ($i) => (object) $i, $itens))];
    }

    /**
     * Emite exatamente as notas confirmadas. Qualquer mudança desde a confirmação cancela a operação inteira.
     *
     * @param  array<int, array{nota_id: int, versao: int, preparada: bool}>  $itens
     */
    public function emitir(int $empresaId, int $importacaoId, array $itens): int
    {
        abort_unless($this->preparo->podeEmitir(), 403);
        $empresa = $this->preparo->empresaEmissora($empresaId);
        Validator::make(['itens' => $itens], [
            'itens' => 'required|array|min:1|max:'.ConferenciaNfse::LIMITE, 'itens.*.nota_id' => 'required|integer|min:1',
            'itens.*.versao' => 'required|integer|min:1', 'itens.*.preparada' => 'required|boolean',
        ])->validate();
        $confirmadas = collect($itens)->mapWithKeys(fn ($i) => [(int) $i['nota_id'] => [(int) $i['versao'], (bool) $i['preparada']]])->all();

        return DB::transaction(function () use ($empresa, $importacaoId, $confirmadas) {
            $empresa = Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            if (! Configuracao::daEmpresa($empresa)->where('habilitado_preparo', true)->lockForUpdate()->first(['id'])) {
                $this->falhar('Habilite a preparação de NFS-e para esta empresa.');
            }
            if (Lote::daEmpresa($empresa)->where('status', 'emitindo')->lockForUpdate()->exists()) {
                $this->falhar('Já existe uma emissão em andamento nesta empresa. Aguarde a conclusão para emitir novas notas.');
            }
            $importacao = Importacao::daEmpresa($empresa)->lockForUpdate()->findOrFail($importacaoId);
            $aptas = collect($this->separar($empresa, $importacao, true)['itens'])->keyBy('nota_id');
            foreach ($confirmadas as $id => [$versao, $preparada]) {
                $apta = $aptas->get($id);
                if (! $apta || $apta['versao'] !== $versao || $apta['preparada'] !== $preparada) {
                    $this->falhar('As notas da planilha mudaram desde a confirmação. Abra a emissão novamente para conferir.');
                }
            }
            $versoes = fn (bool $preparada) => collect($confirmadas)->filter(fn ($c) => $c[1] === $preparada)->map(fn ($c) => $c[0])->all();
            $rascunhos = $versoes(false);
            $preparadas = $versoes(true);
            $conferencia = app(ConferenciaNfse::class);
            $lote = $rascunhos === [] ? null : $conferencia->prepararLote($empresa->id, $importacao->competencia->format('Y-m'), $rascunhos, '');
            if ($preparadas !== []) {
                $todas = $preparadas;
                if ($lote) {
                    foreach (Nota::daEmpresa($empresa)->where('lote_id', $lote->id)->get(['id', 'versao']) as $nota) {
                        $todas[$nota->id] = (int) $nota->versao;
                    }
                }
                $lote = $conferencia->reunirPreparadas($empresa->id, $todas);
            }
            app(EmissaoLoteNfse::class)->iniciar($empresa->id, $lote->id);

            return $lote->id;
        });
    }

    /**
     * Situação atual das notas acompanhadas no modal de emissão.
     *
     * @return array<int, array{situacao: string, grupo: string, detalhe: ?string, tomador: ?string, valor: string, chave: ?string}>
     */
    public function situacaoNotas(int $empresaId, int $importacaoId, array $ids): array
    {
        $empresa = $this->preparo->empresaEmissora($empresaId);
        $notas = Nota::daEmpresa($empresa)->where('importacao_id', $importacaoId)->whereIn('id', $ids)->orderBy('linha_importacao')->orderBy('id')->get();

        return $this->comSituacao($empresa, $notas)->mapWithKeys(fn ($n) => [$n['nota']->id => [
            'situacao' => $n['situacao'], 'grupo' => SituacaoEmissaoNfse::GRUPOS[$n['situacao']], 'detalhe' => $n['detalhe'],
            'tomador' => data_get($n['nota']->snapshot, 'tomador.nome'), 'valor' => (string) $n['nota']->valor,
            'chave' => is_string($n['nota']->portal['chave'] ?? null) ? $n['nota']->portal['chave'] : null,
        ]])->all();
    }

    /**
     * Linhas da planilha com a situação atual da nota gerada (ou o motivo de não ter gerado nota).
     *
     * @return list<array{linha: int, tomador: string, valor: string, nota_id: ?int, situacao: string, grupo: string, detalhe: ?string, chave: ?string}>
     */
    public function linhas(int $empresaId, int $importacaoId): array
    {
        $empresa = $this->preparo->empresaEmissora($empresaId);
        $importacao = Importacao::daEmpresa($empresa)->findOrFail($importacaoId);
        $notas = $this->comSituacao($empresa, Nota::daEmpresa($empresa)->where('importacao_id', $importacao->id)->orderBy('id')->get())
            ->groupBy(fn ($n) => (int) $n['nota']->linha_importacao);
        $linhas = [];
        foreach ($importacao->relatorio ?? [] as $r) {
            $numero = (int) ($r['linha'] ?? 0);
            $valor = $r['valor_formatado'] ?? (isset($r['dados']['valor']) ? ImportacaoPlanilha::formatarValorBr($r['dados']['valor']) : (string) ($r['valor'] ?? ''));
            $daLinha = $notas->get($numero, collect());
            // A nota mais recente da linha representa a situação atual (reprocessamentos geram nova nota).
            $atual = $daLinha->last();
            if (! $atual) {
                $linhas[$numero] = ['linha' => $numero, 'tomador' => (string) ($r['tomador'] ?? ''), 'valor' => $valor, 'nota_id' => null,
                    'situacao' => 'pendencia', 'grupo' => 'atencao', 'detalhe' => (string) ($r['erro'] ?? 'Linha sem nota gerada.'), 'chave' => null];
                continue;
            }
            $nota = $atual['nota'];
            $linhas[$numero] = ['linha' => $numero, 'tomador' => (string) (data_get($nota->snapshot, 'tomador.nome') ?: ($r['tomador'] ?? '')),
                'valor' => ConferenciaNfse::formatarValor((string) $nota->valor), 'nota_id' => $nota->id,
                'situacao' => $atual['situacao'], 'grupo' => SituacaoEmissaoNfse::GRUPOS[$atual['situacao']],
                'detalhe' => $atual['detalhe'] ?? ($atual['situacao'] === 'preparada' || $atual['situacao'] === 'rascunho' ? 'Pronta para emitir' : null),
                'chave' => is_string($nota->portal['chave'] ?? null) ? $nota->portal['chave'] : null];
        }
        ksort($linhas);

        return array_values($linhas);
    }

    /** @return array{itens: list<array>, pendencias: list<array>} */
    private function separar(Empresa $empresa, Importacao $importacao, bool $bloquear): array
    {
        $query = Nota::daEmpresa($empresa)->where('importacao_id', $importacao->id)->whereIn('status', ['rascunho', 'em_lote'])
            ->orderBy('linha_importacao')->orderBy('id');
        $notas = ($bloquear ? $query->lockForUpdate() : $query)->get();
        $mes = $importacao->competencia->format('Y-m');
        $conferencia = app(ConferenciaNfse::class);
        $itens = $pendencias = [];
        foreach ($this->comSituacao($empresa, $notas) as ['nota' => $nota, 'situacao' => $situacao]) {
            if (! in_array($situacao, ['rascunho', 'preparada'], true)) {
                continue;
            }
            $resumo = ['nota_id' => $nota->id, 'linha' => (int) $nota->linha_importacao, 'tomador' => (string) data_get($nota->snapshot, 'tomador.nome'),
                'servico' => (string) data_get($nota->snapshot, 'servico.nome'), 'valor' => (string) $nota->valor];
            if ($nota->competencia->format('Y-m') !== $mes) {
                $pendencias[] = $resumo + ['motivo' => 'A competência da nota foi alterada para '.$nota->competencia->format('m/Y').'. Emita pela tela de notas.'];
                continue;
            }
            $alertas = $situacao === 'rascunho' ? $conferencia->alertas($empresa, $nota, $bloquear) : [];
            if ($alertas !== []) {
                $pendencias[] = $resumo + ['motivo' => implode('; ', $alertas).'. Revise a nota antes de emitir.'];
                continue;
            }
            $itens[] = $resumo + ['versao' => (int) $nota->versao, 'preparada' => $situacao === 'preparada'];
        }

        return ['itens' => $itens, 'pendencias' => $pendencias];
    }

    /** @return Collection<int, array{nota: Nota, situacao: string, detalhe: ?string}> */
    private function comSituacao(Empresa $empresa, Collection $notas): Collection
    {
        $lotes = Lote::daEmpresa($empresa)->whereIn('id', $notas->pluck('lote_id')->filter()->unique())->get()->keyBy('id');

        return $notas->map(function (Nota $nota) use ($lotes) {
            [$situacao, $detalhe] = SituacaoEmissaoNfse::daNota($nota, $lotes->get($nota->lote_id));

            return ['nota' => $nota, 'situacao' => $situacao, 'detalhe' => $detalhe];
        })->values();
    }

    private function falhar(string $mensagem): never
    {
        throw ValidationException::withMessages(['emissao' => $mensagem]);
    }
}
