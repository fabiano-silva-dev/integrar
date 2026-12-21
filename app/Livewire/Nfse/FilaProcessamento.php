<?php

namespace App\Livewire\Nfse;

use App\Services\FilaProcessamento as ServicoFila;
use App\Services\Nfse\AcervoHistoricoNfse;
use App\Services\Nfse\EnriquecimentoAcervoNfse;
use App\Services\Nfse\MonitorAcervo;
use Illuminate\Support\Facades\DB;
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

    public function retomarXml(int $id): void
    {
        app(ServicoFila::class)->autorizar();
        abort_unless((string) $id === $this->empresaFiltro, 403);
        $acervo = app(AcervoHistoricoNfse::class);
        $empresa = $acervo->empresaSelecionada($id);
        $servico = app(EnriquecimentoAcervoNfse::class);
        if (config('automacao_fiscal.fake_mode', true) || !$servico->habilitada($empresa)) {
            $this->addError('fila', 'Confira o modo simulado, o acesso e a agenda da empresa.');
            return;
        }
        try {
            $enviado = DB::transaction(function () use ($empresa, $acervo, $servico) {
                $op = (int) $empresa->empresa_operadora_id;
                \App\Models\EmpresasOperadora::where('ativo', true)->lockForUpdate()->findOrFail($op);
                $acervo->notas($empresa)->whereIn('nfse_enriquecimento_status', ['falha','acesso_pendente','detalhes_portal'])
                    ->update(['nfse_enriquecimento_status'=>'pendente','nfse_enriquecimento_erro'=>null,
                        'nfse_enriquecimento_tentativas' => 0, 'nfse_enriquecimento_repetir_em' => null]);
                return $servico->despachar($op, (int) $empresa->id);
            }, 3);
        } catch (\Throwable $erro) {
            report($erro);
            $this->addError('fila', 'Não foi possível confirmar o despacho. Confira o painel antes de repetir.');
            return;
        }
        session()->flash('fila_mensagem', $enviado ? 'Um XML foi encaminhado para a fila.'
            : 'Nenhum novo despacho imediato. Confira as pendências e as automações em andamento.');
    }

    public function render()
    {
        $dados = app(ServicoFila::class)->consultar();
        $empresa = $dados['empresas']->firstWhere('id', (int) $this->empresaFiltro);
        $monitor = $empresa ? app(MonitorAcervo::class)->consultar($empresa, $dados['tarefas']) : null;
        $grupos = collect($dados['tarefas'])->filter(fn ($t) =>
            ($this->empresaFiltro === '' || (string) $t['empresa_id'] === $this->empresaFiltro)
            && ($this->filaFiltro === '' || $t['fila'] === $this->filaFiltro)
            && ($this->busca === '' || str_contains(mb_strtolower($t['titulo'].' '.$t['empresa']), mb_strtolower(trim($this->busca)))))
            ->sortBy(fn ($t) => [$t['processando'] > 0 ? 0 : 1, $t['criada']])->values();
        $tarefas = new LengthAwarePaginator($grupos->forPage($this->getPage(), 20)->values(), $grupos->count(), 20,
            $this->getPage(), ['path'=>route('nfse.fila-processamento')]);

        return view('livewire.nfse.fila-processamento', compact('dados','tarefas','monitor'))->layout('components.layouts.app');
    }
}
