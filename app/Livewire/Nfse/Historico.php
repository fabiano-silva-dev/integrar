<?php

namespace App\Livewire\Nfse;

use App\Models\Nfse\Atividade;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\OperadoraContext;
use Livewire\Component;
use Livewire\WithPagination;

class Historico extends Component
{
    use WithPagination;

    public function render()
    {
        abort_unless(app(PreparacaoNfse::class)->podeGerenciarPerfis(), 403);
        $eventos = Atividade::query()->where('empresa_operadora_id', OperadoraContext::requireId())->whereIn('empresa_id', \App\Models\Empresa::query()->emissorasNfse()->select('empresas.id'))->latest('id')->paginate(30);

        return view('livewire.nfse.historico', compact('eventos'))->layout('components.layouts.app');
    }
}
