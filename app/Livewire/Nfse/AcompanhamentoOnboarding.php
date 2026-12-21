<?php

namespace App\Livewire\Nfse;

use App\Services\Nfse\AcompanhamentoOnboardingNfse;
use App\Services\Nfse\PreparacaoNfse;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class AcompanhamentoOnboarding extends Component
{
    #[Locked]
    public int $empresaId;

    #[Locked]
    public bool $compacto = true;

    public function hydrate(): void
    {
        if ($this->empresaId) {
            app(\App\Services\Nfse\PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        }
    }

    public function mount(int $empresaId, bool $compacto = true): void
    {
        $this->empresaId = $empresaId;
        $this->compacto = $compacto;
    }

    #[On('nfse-onboarding-atualizado')]
    public function atualizar(): void {}

    public function render()
    {
        abort_unless((int) session('empresa_selecionada_id') === $this->empresaId, 403);
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $andamento = app(AcompanhamentoOnboardingNfse::class)->consultar($empresa);

        return view('livewire.nfse.acompanhamento-onboarding', compact('andamento'));
    }
}
