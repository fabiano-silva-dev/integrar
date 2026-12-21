<?php

namespace App\Livewire\Nfse;

use App\Models\Nfse\Recorrencia;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Services\Nfse\ComboboxNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\RecorrenciasNfse;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class Recorrencias extends Component
{
    use WithPagination;

    #[Locked]
    public int $empresaId;
    public string $mes = '';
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
    public array $previa = [];

    public function hydrate(): void
    {
        if ($this->empresaId) {
            app(\App\Services\Nfse\PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        }
    }

    public function mount(int $empresaId, ?string $mesInicial = null): void
    {
        $this->empresaId = app(PreparacaoNfse::class)->empresaEmissora($empresaId)->id;
        $this->mes = $mesInicial && preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $mesInicial) ? $mesInicial : now()->format('Y-m');
    }

    public function novoContrato(): void
    {
        app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $this->voltarListagem();
        $this->limpar();
        $this->formularioAberto = true;
        $this->resetValidation();
    }

    public function voltarListagem(): void
    {
        $this->formularioAberto = false;
        $this->form = $this->reajuste = [];
        $this->buscaTomador = $this->buscaServico = '';
        $this->reajustando = null;
        $this->resetValidation();
    }

    public function updatedBusca(): void
    {
        $this->resetPage('paginaRecorrencias');
    }

    private function limpar(): void
    {
        $this->form = ['referencia' => '', 'tomador_id' => '', 'servico_id' => '', 'inicio' => $this->mes, 'fim' => '', 'dia' => 1, 'valor' => '', 'descricao' => ''];
    }

    public function updatedMes(): void
    {
        $this->previa = [];
        $this->reajustando = null;
        $this->resetValidation();
    }

    public function updatedFormServicoId($id): void
    {
        $this->aplicarServico($id);
    }

    public function escolherTomador(string $id): void
    {
        abort_unless($this->formularioAberto && ! $this->reajustando, 422);
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $tomador = Tomador::daEmpresa($empresa)->where('ativo', true)->findOrFail((int) $id);
        $this->form['tomador_id'] = $tomador->id;
        $this->buscaTomador = '';
    }

    public function limparTomador(): void
    {
        abort_unless($this->formularioAberto && ! $this->reajustando, 422);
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
        abort_unless($this->formularioAberto && ! $this->reajustando, 422);
        $this->form['servico_id'] = '';
        $this->buscaServico = '';
    }

    private function aplicarServico($id): void
    {
        abort_unless($this->formularioAberto && ! $this->reajustando, 422);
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
        abort_unless($this->formularioAberto && ! $this->reajustando, 422);
        app(RecorrenciasNfse::class)->cadastrar($this->empresaId, array_map(fn ($v) => $v === '' ? null : $v, $this->form));
        $this->voltarListagem();
        $this->previa = [];
        $this->resetPage('paginaRecorrencias');
        session()->flash('nfse_rec_mensagem', 'Contrato cadastrado.');
    }

    public function abrirReajuste(int $id): void
    {
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $this->voltarListagem();
        $this->reajustando = Recorrencia::daEmpresa($empresa)->findOrFail($id)->id;
        $this->reajuste = ['mes' => $this->mes, 'valor' => '', 'descricao' => ''];
    }

    public function salvarReajuste(): void
    {
        abort_unless($this->reajustando, 422);
        app(RecorrenciasNfse::class)->reajustar($this->empresaId, $this->reajustando, (string) ($this->reajuste['mes'] ?? ''), $this->reajuste);
        $this->voltarListagem();
        $this->previa = [];
        session()->flash('nfse_rec_mensagem', 'Nova condição registrada. Notas existentes não foram alteradas.');
    }

    public function cancelarReajuste(): void
    {
        $this->voltarListagem();
    }

    public function pausar(int $id, bool $pausada): void
    {
        app(RecorrenciasNfse::class)->pausar($this->empresaId, $id, $this->mes, $pausada);
        $this->conferir();
    }

    public function encerrar(int $id): void
    {
        app(RecorrenciasNfse::class)->encerrar($this->empresaId, $id, $this->mes);
        $this->previa = [];
        session()->flash('nfse_rec_mensagem', 'Vigência encerrada ao final da competência selecionada.');
    }

    public function conferir(): void
    {
        $this->previa = [];
        $r = app(RecorrenciasNfse::class)->previa($this->empresaId, $this->mes);
        $this->previa = array_intersect_key($r, array_flip(['aptas', 'total', 'conferencia']));
        $this->previa['linhas'] = array_map(fn ($l) => array_diff_key($l, array_flip(['dados', 'cadastro_hash'])), $r['linhas']);
    }

    public function gerar(): void
    {
        if (! isset($this->previa['conferencia'])) {
            $this->addError('recorrencia', 'Confira as recorrências antes de gerar.');
            return;
        }
        $quantidade = app(RecorrenciasNfse::class)->gerar($this->empresaId, $this->mes, $this->previa['conferencia']);
        $this->conferir();
        session()->flash('nfse_rec_mensagem', $quantidade.' rascunhos gerados. Revise na aba Conferência e lotes. Nenhuma nota transmitida.');
    }

    public function render()
    {
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $tomadores = Tomador::daEmpresa($empresa)->orderBy('nome')->get(['id', 'nome', 'documento', 'ativo']);
        $servicos = Servico::daEmpresa($empresa)->orderBy('nome')->get(['id', 'nome', 'ativo']);
        $busca = trim($this->busca);
        $contratos = Recorrencia::daEmpresa($empresa)
            ->when($busca !== '', fn ($q) => $q->where(function ($q) use ($busca, $tomadores, $servicos) {
                $q->where('referencia', 'like', '%'.$busca.'%')
                    ->orWhereIn('tomador_id', $tomadores->filter(fn ($t) => mb_stripos($t->nome, $busca) !== false || str_contains((string) $t->documento, $busca))->pluck('id'))
                    ->orWhereIn('servico_id', $servicos->filter(fn ($s) => mb_stripos($s->nome, $busca) !== false)->pluck('id'));
            }))->latest('id')->paginate(20, ['*'], 'paginaRecorrencias');
        $opcoesTomador = $this->formularioAberto ? ComboboxNfse::filtrar($tomadores->where('ativo', true), $this->buscaTomador, fn ($t) => $t->id, fn ($t) => $t->nome, fn ($t) => $t->documento) : [];
        $opcoesServico = $this->formularioAberto ? ComboboxNfse::filtrar($servicos->where('ativo', true), $this->buscaServico, fn ($s) => $s->id, fn ($s) => $s->nome) : [];

        return view('livewire.nfse.recorrencias', compact('tomadores', 'servicos', 'contratos', 'opcoesTomador', 'opcoesServico'));
    }
}
