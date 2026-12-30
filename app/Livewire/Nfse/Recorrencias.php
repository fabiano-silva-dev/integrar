<?php

namespace App\Livewire\Nfse;

use App\Models\Nfse\Lote;
use App\Models\Nfse\Recorrencia;
use App\Models\Nfse\RecorrenciaReajuste;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Services\Nfse\ComboboxNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\RecorrenciasNfse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class Recorrencias extends Component
{
    use WithPagination;

    private const POR_PAGINA = 25;

    #[Locked]
    public int $empresaId;
    public string $mes = '';
    public string $aba = 'faturamento';
    public string $grupo = 'pendentes';
    public string $buscaFaturamento = '';
    /** Contratos marcados para emitir: ID => hash da linha que o usuário viu. */
    public array $selecionados = [];
    public array $form = [];
    public string $busca = '';
    public string $buscaTomador = '';
    public string $buscaServico = '';
    #[Locked]
    public bool $formularioAberto = false;
    public array $reajuste = [];
    #[Locked]
    public ?int $reajustando = null;
    #[Locked]
    public array $confirmacao = [];
    #[Locked]
    public array $acompanhamento = [];

    public function hydrate(): void
    {
        if ($this->empresaId) {
            app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        }
    }

    public function mount(int $empresaId, ?string $mesInicial = null): void
    {
        $this->empresaId = app(PreparacaoNfse::class)->empresaEmissora($empresaId)->id;
        $this->mes = $mesInicial && $this->mesValido($mesInicial) ? $mesInicial : now()->format('Y-m');
        $this->preSelecionar();
    }

    private function mesValido(string $mes): bool
    {
        return (bool) preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $mes);
    }

    public function mudarAba(string $aba): void
    {
        abort_unless(in_array($aba, ['faturamento', 'contratos'], true), 404);
        $this->aba = $aba;
        $this->voltarListagem();
    }

    public function updatedMes(): void
    {
        if (! $this->mesValido($this->mes)) {
            $this->mes = now()->format('Y-m');
        }
        $this->reajustando = null;
        $this->resetValidation();
        $this->resetPage('paginaFaturamento');
        $this->preSelecionar();
    }

    public function navegarMes(int $direcao): void
    {
        $this->mes = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $this->mes)->addMonthsNoOverflow($direcao <=> 0)->format('Y-m');
        $this->updatedMes();
    }

    public function updatedGrupo(): void
    {
        abort_unless($this->grupo === 'pendentes' || $this->grupo === 'todos' || array_key_exists($this->grupo, RecorrenciasNfse::GRUPOS), 422);
        $this->resetPage('paginaFaturamento');
    }

    public function updatedBuscaFaturamento(): void
    {
        $this->resetPage('paginaFaturamento');
    }

    public function updatedBusca(): void
    {
        $this->resetPage('paginaRecorrencias');
    }

    /** Lista do mês, ou [] quando a competência não pode ser exibida (ex.: acima do limite de contratos). */
    private function linhas(): array
    {
        try {
            return app(RecorrenciasNfse::class)->previa($this->empresaId, $this->mes)['linhas'];
        } catch (ValidationException) {
            return [];
        }
    }

    /** Ao abrir uma competência, tudo o que pode ser emitido já vem marcado; o usuário só desmarca. */
    private function preSelecionar(): void
    {
        $this->selecionados = collect($this->linhas())->where('grupo', 'emitir')->pluck('hash', 'id')->all();
    }

    /** Mantém só as marcações que continuam válidas depois de uma alteração na lista. */
    private function reconciliarSelecao(): void
    {
        $atuais = collect($this->linhas())->where('grupo', 'emitir')->pluck('hash', 'id');
        $this->selecionados = collect($this->selecionados)->filter(fn ($hash, $id) => $atuais->get($id) === $hash)->all();
    }

    public function alternarSelecao(int $id, string $hash): void
    {
        if (($this->selecionados[$id] ?? null) === $hash) {
            unset($this->selecionados[$id]);
            return;
        }
        $linha = collect($this->linhas())->firstWhere('id', $id);
        if ($linha && $linha['grupo'] === 'emitir' && hash_equals($linha['hash'], $hash)) {
            $this->selecionados[$id] = $hash;
        }
    }

    public function marcarTodos(): void
    {
        foreach ($this->filtrar($this->linhas()) as $linha) {
            if ($linha['grupo'] === 'emitir') {
                $this->selecionados[$linha['id']] = $linha['hash'];
            }
        }
    }

    public function desmarcarTodos(): void
    {
        $this->selecionados = [];
    }

    private function filtrar(array $linhas): array
    {
        $grupos = match ($this->grupo) {
            'pendentes' => ['emitir', 'atencao'],
            'todos' => array_keys(RecorrenciasNfse::GRUPOS),
            default => [$this->grupo],
        };
        $termo = mb_strtolower(trim($this->buscaFaturamento));
        $digitos = preg_replace('/\D/', '', $termo);

        return array_values(array_filter($linhas, fn ($l) => in_array($l['grupo'], $grupos, true) && ($termo === ''
            || str_contains(mb_strtolower($l['tomador'].' '.$l['servico'].' '.$l['referencia']), $termo)
            || ($digitos !== '' && str_contains((string) $l['documento'], $digitos)))));
    }

    public function pausar(int $id, bool $pausada): void
    {
        app(RecorrenciasNfse::class)->pausar($this->empresaId, $id, $this->mes, $pausada);
        $this->reconciliarSelecao();
        session()->flash('nfse_rec_mensagem', $pausada ? 'Contrato pausado nesta competência.' : 'Contrato retomado nesta competência.');
    }

    public function verContratosDoTomador(int $id): void
    {
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $contrato = Recorrencia::daEmpresa($empresa)->findOrFail($id);
        $this->mudarAba('contratos');
        $this->busca = (string) Tomador::daEmpresa($empresa)->whereKey($contrato->tomador_id)->value('nome');
        $this->resetPage('paginaRecorrencias');
    }

    public function abrirConfirmacao(): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir() && $this->acompanhamento === [], 403);
        $this->resetValidation();
        if ($this->emissaoEmAndamento()) {
            $this->addError('faturamento', 'Já existe uma emissão em andamento nesta empresa. Aguarde a conclusão para emitir novas notas.');
            return;
        }
        try {
            $this->confirmacao = app(RecorrenciasNfse::class)->prepararFaturamento($this->empresaId, $this->mes, $this->selecionados);
            // O preparo cria rascunhos e muda a situação das linhas; a marcação do usuário continua valendo.
            $this->selecionados = collect($this->linhas())->where('grupo', 'emitir')->whereIn('id', array_keys($this->selecionados))->pluck('hash', 'id')->all();
        } catch (ValidationException $e) {
            $this->reconciliarSelecao();
            $this->addError('faturamento', (string) collect($e->errors())->flatten()->first());
        }
    }

    public function confirmarFaturamento(): void
    {
        abort_unless(($this->confirmacao['itens'] ?? []) !== [] && $this->acompanhamento === [], 422);
        try {
            app(RecorrenciasNfse::class)->emitirFaturamento($this->empresaId, $this->confirmacao['mes'], $this->confirmacao['itens']);
        } catch (ValidationException $e) {
            $this->addError('confirmacao', (string) collect($e->errors())->flatten()->first());
            return;
        }
        $this->acompanhamento = array_column($this->confirmacao['itens'], 'nota_id');
        $this->selecionados = [];
    }

    public function fecharFaturamento(): void
    {
        $emitiu = $this->acompanhamento !== [];
        $this->confirmacao = $this->acompanhamento = [];
        $this->resetValidation();
        $emitiu ? $this->preSelecionar() : $this->reconciliarSelecao();
    }

    private function emissaoEmAndamento(): bool
    {
        return Lote::daEmpresa(app(PreparacaoNfse::class)->empresaEmissora($this->empresaId))->where('status', 'emitindo')->exists();
    }

    public function novoContrato(): void
    {
        app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $this->voltarListagem();
        $this->form = ['referencia' => '', 'tomador_id' => '', 'servico_id' => '', 'inicio' => $this->mes, 'fim' => '', 'dia' => 1, 'valor' => '', 'descricao' => ''];
        $this->formularioAberto = true;
    }

    public function voltarListagem(): void
    {
        $this->formularioAberto = false;
        $this->form = $this->reajuste = [];
        $this->buscaTomador = $this->buscaServico = '';
        $this->reajustando = null;
        $this->resetValidation();
    }

    public function updatedFormServicoId($id): void
    {
        $this->aplicarServico($id);
    }

    public function escolherTomador(string $id): void
    {
        abort_unless($this->formularioAberto, 422);
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $this->form['tomador_id'] = Tomador::daEmpresa($empresa)->where('ativo', true)->findOrFail((int) $id)->id;
        $this->buscaTomador = '';
    }

    public function limparTomador(): void
    {
        abort_unless($this->formularioAberto, 422);
        $this->form['tomador_id'] = '';
        $this->buscaTomador = '';
    }

    public function escolherServico(string $id): void
    {
        $this->aplicarServico($id);
        $this->buscaServico = '';
    }

    public function limparServico(): void
    {
        abort_unless($this->formularioAberto, 422);
        $this->form['servico_id'] = '';
        $this->buscaServico = '';
    }

    private function aplicarServico($id): void
    {
        abort_unless($this->formularioAberto, 422);
        if (! $id) {
            return;
        }
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $servico = Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($id);
        $this->form['servico_id'] = $servico->id;
        $this->form['descricao'] = $servico->descricao;
        $this->form['valor'] = $servico->valor_padrao ?? '';
    }

    public function cadastrar(): void
    {
        abort_unless($this->formularioAberto, 422);
        $r = app(RecorrenciasNfse::class)->cadastrar($this->empresaId, array_map(fn ($v) => $v === '' ? null : $v, $this->form));
        $this->voltarListagem();
        $this->resetPage('paginaRecorrencias');
        $this->reconciliarSelecao();
        session()->flash('nfse_rec_mensagem', 'Contrato “'.$r->referencia.'” cadastrado.');
    }

    public function abrirReajuste(int $id): void
    {
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $this->voltarListagem();
        $this->reajustando = Recorrencia::daEmpresa($empresa)->findOrFail($id)->id;
        $atual = RecorrenciaReajuste::daEmpresa($empresa)->where('recorrencia_id', $id)->where('vigencia', '<=', $this->mes.'-01')->orderByDesc('vigencia')->first();
        $this->reajuste = ['mes' => $this->mes, 'valor' => $atual?->valor ?? '', 'descricao' => $atual?->descricao ?? ''];
    }

    public function salvarReajuste(): void
    {
        abort_unless($this->reajustando, 422);
        app(RecorrenciasNfse::class)->reajustar($this->empresaId, $this->reajustando, (string) ($this->reajuste['mes'] ?? ''), $this->reajuste);
        $this->voltarListagem();
        $this->reconciliarSelecao();
        session()->flash('nfse_rec_mensagem', 'Nova condição registrada. Notas já criadas não foram alteradas.');
    }

    public function cancelarReajuste(): void
    {
        $this->voltarListagem();
    }

    public function encerrar(int $id): void
    {
        app(RecorrenciasNfse::class)->encerrar($this->empresaId, $id, $this->mes);
        $this->reconciliarSelecao();
        session()->flash('nfse_rec_mensagem', 'Vigência encerrada ao final da competência selecionada.');
    }

    public function render()
    {
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $dados = ['empresa' => $empresa, 'podeEmitir' => app(PreparacaoNfse::class)->podeEmitir()];
        if ($this->aba === 'faturamento') {
            $dados += $this->dadosFaturamento();
        } else {
            $dados += $this->dadosContratos($empresa);
        }
        if ($this->formularioAberto) {
            $tomadores = Tomador::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'documento']);
            $servicos = Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome']);
            $dados['tomadorContrato'] = $tomadores->firstWhere('id', (int) ($this->form['tomador_id'] ?? 0));
            $dados['servicoContrato'] = $servicos->firstWhere('id', (int) ($this->form['servico_id'] ?? 0));
            $dados['opcoesTomador'] = ComboboxNfse::filtrar($tomadores, $this->buscaTomador, fn ($t) => $t->id, fn ($t) => $t->nome, fn ($t) => $t->documento);
            $dados['opcoesServico'] = ComboboxNfse::filtrar($servicos, $this->buscaServico, fn ($s) => $s->id, fn ($s) => $s->nome);
        }
        if ($this->reajustando) {
            $dados['contratoReajuste'] = Recorrencia::daEmpresa($empresa)->find($this->reajustando);
        }
        if ($this->acompanhamento !== []) {
            $dados['andamento'] = app(RecorrenciasNfse::class)->situacaoNotas($this->empresaId, $this->acompanhamento);
        }

        return view('livewire.nfse.recorrencias', $dados);
    }

    private function dadosFaturamento(): array
    {
        $erroPrevia = null;
        try {
            $linhas = app(RecorrenciasNfse::class)->previa($this->empresaId, $this->mes)['linhas'];
        } catch (ValidationException $e) {
            $linhas = [];
            $erroPrevia = (string) collect($e->errors())->flatten()->first();
        }
        $contagem = array_fill_keys(array_keys(RecorrenciasNfse::GRUPOS), 0);
        foreach ($linhas as $l) {
            $contagem[$l['grupo']]++;
        }
        $filtradas = $this->filtrar($linhas);
        usort($filtradas, fn ($a, $b) => [array_search($a['grupo'], array_keys(RecorrenciasNfse::GRUPOS)), mb_strtolower($a['tomador']), $a['id']]
            <=> [array_search($b['grupo'], array_keys(RecorrenciasNfse::GRUPOS)), mb_strtolower($b['tomador']), $b['id']]);
        $pagina = $this->getPage('paginaFaturamento');
        $paginaLinhas = new LengthAwarePaginator(array_slice($filtradas, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA),
            count($filtradas), self::POR_PAGINA, $pagina, ['pageName' => 'paginaFaturamento']);
        $marcadas = array_values(array_filter($linhas, fn ($l) => ($this->selecionados[$l['id']] ?? null) === $l['hash'] && $l['grupo'] === 'emitir'));
        $idsPagina = array_column($paginaLinhas->items(), 'id');

        return [
            'linhasPagina' => $paginaLinhas, 'contagem' => $contagem, 'erroPrevia' => $erroPrevia,
            'aptasFiltro' => count(array_filter($filtradas, fn ($l) => $l['grupo'] === 'emitir')),
            'aptasSemMarca' => count(array_filter($filtradas, fn ($l) => $l['grupo'] === 'emitir' && ($this->selecionados[$l['id']] ?? null) !== $l['hash'])),
            'quantidadeSelecionada' => count($marcadas),
            'totalSelecionado' => \App\Services\Nfse\ConferenciaNfse::total(array_map(fn ($l) => (object) ['valor' => $l['valor']], $marcadas)),
            'selecionadasForaDaPagina' => count(array_diff(array_column($marcadas, 'id'), $idsPagina)),
            'emissaoEmAndamento' => $this->emissaoEmAndamento(),
        ];
    }

    private function dadosContratos($empresa): array
    {
        $busca = trim($this->busca);
        $digitos = preg_replace('/\D/', '', $busca);
        $contratos = Recorrencia::daEmpresa($empresa)
            ->when($busca !== '', fn ($q) => $q->where(function ($q) use ($busca, $digitos, $empresa) {
                $q->where('referencia', 'like', '%'.$busca.'%')
                    ->orWhereIn('tomador_id', Tomador::daEmpresa($empresa)->where(fn ($t) => $t->where('nome', 'like', '%'.$busca.'%')
                        ->when($digitos !== '', fn ($t) => $t->orWhere('documento', 'like', '%'.$digitos.'%')))->select('id'))
                    ->orWhereIn('servico_id', Servico::daEmpresa($empresa)->where('nome', 'like', '%'.$busca.'%')->select('id'));
            }))->latest('id')->paginate(20, ['*'], 'paginaRecorrencias');
        $ids = $contratos->getCollection();

        return [
            'contratos' => $contratos,
            'nomesTomador' => Tomador::daEmpresa($empresa)->whereIn('id', $ids->pluck('tomador_id'))->pluck('nome', 'id'),
            'nomesServico' => Servico::daEmpresa($empresa)->whereIn('id', $ids->pluck('servico_id'))->pluck('nome', 'id'),
            'valoresAtuais' => RecorrenciaReajuste::daEmpresa($empresa)->whereIn('recorrencia_id', $ids->pluck('id'))
                ->where('vigencia', '<=', $this->mes.'-01')->orderByDesc('vigencia')->get(['recorrencia_id', 'valor'])->unique('recorrencia_id')->pluck('valor', 'recorrencia_id'),
        ];
    }
}
