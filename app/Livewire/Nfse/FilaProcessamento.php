<?php

namespace App\Livewire\Nfse;

use App\Services\FilaProcessamento as ServicoFila;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\Component;
use Livewire\WithPagination;

class FilaProcessamento extends Component
{
    use WithPagination;

    public string $empresaFiltro = '';
    public string $filaFiltro = '';
    public string $busca = '';

    public function mount(): void
    {
        app(ServicoFila::class)->autorizar();
    }

    public function updated($campo): void
    {
        if (in_array($campo, ['empresaFiltro','filaFiltro','busca'], true)) $this->resetPage();
    }

    public function cancelar(string $tipo, string $alvo): void
    {
        session()->flash('fila_mensagem', app(ServicoFila::class)->cancelar($tipo, $alvo));
    }

    public function reiniciar(): void
    {
        session()->flash('fila_mensagem', app(ServicoFila::class)->reiniciar());
    }

    public function render()
    {
        $dados = app(ServicoFila::class)->consultar();
        $grupos = collect($dados['tarefas'])->filter(fn ($t) =>
            ($this->empresaFiltro === '' || (string) $t['empresa_id'] === $this->empresaFiltro)
            && ($this->filaFiltro === '' || $t['fila'] === $this->filaFiltro)
            && ($this->busca === '' || str_contains(mb_strtolower($t['titulo'].' '.$t['empresa']), mb_strtolower(trim($this->busca)))))
            ->sortBy(fn ($t) => [$t['processando'] > 0 ? 0 : 1, $t['criada']])->values();
        $tarefas = new LengthAwarePaginator($grupos->forPage($this->getPage(), 20)->values(), $grupos->count(), 20,
            $this->getPage(), ['path'=>route('nfse.fila-processamento')]);

        return view('livewire.nfse.fila-processamento', compact('dados','tarefas'))->layout('components.layouts.app');
    }
}
