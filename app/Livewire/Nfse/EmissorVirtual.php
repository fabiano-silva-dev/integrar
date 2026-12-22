<?php

namespace App\Livewire\Nfse;

use App\Services\EmissorVirtual\AutorizacaoEmissorVirtual;
use App\Services\EmissorVirtual\CanalEmissorVirtual;
use App\Services\EmissorVirtual\NumeroWhatsapp;
use App\Services\Nfse\PreparacaoNfse;
use Livewire\Attributes\Locked;
use Livewire\Component;

class EmissorVirtual extends Component
{
    protected $layout = 'components.layouts.app';

    #[Locked]
    public ?string $qrcode = null;

    public function mount(): void
    {
        abort_unless(AutorizacaoEmissorVirtual::moduloHabilitado(), 404);
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
    }

    public function conectar(): void
    {
        try {
            $this->qrcode = app(CanalEmissorVirtual::class)->conectar();
        } catch (\RuntimeException $e) {
            $this->addError('canal', $e->getMessage());
        }
    }

    public function atualizarCanal(): void
    {
        $canais = app(CanalEmissorVirtual::class);
        abort_unless($canais->podeAdministrar(), 403);
        try {
            $canal = $canais->atualizarEstado();
            if ($canal?->conectado()) {
                $this->qrcode = null;
            }
        } catch (\RuntimeException $e) {
            $this->addError('canal', $e->getMessage());
        }
    }

    public function desconectar(): void
    {
        try {
            app(CanalEmissorVirtual::class)->desconectar();
            $this->qrcode = null;
            session()->flash('ev_mensagem', 'Número desconectado. O atendimento fica parado até uma nova conexão.');
        } catch (\RuntimeException $e) {
            $this->addError('canal', $e->getMessage());
        }
    }

    public function render()
    {
        $canais = app(CanalEmissorVirtual::class);

        return view('livewire.nfse.emissor-virtual', [
            'canal' => $canais->atual(),
            'gerenciaCanal' => $canais->podeAdministrar(),
            'configura' => app(PreparacaoNfse::class)->podeConfigurar(),
            'formatarNumero' => fn ($n) => NumeroWhatsapp::formatar($n),
        ])->layout($this->layout);
    }
}
