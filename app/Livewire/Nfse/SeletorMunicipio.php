<?php

namespace App\Livewire\Nfse;

use App\Services\Nfse\MunicipiosIbge;
use Livewire\Attributes\Modelable;
use Livewire\Component;

class SeletorMunicipio extends Component
{
    #[Modelable]
    public string $codigo = '';

    public string $busca = '';

    public function mount(MunicipiosIbge $municipios): void
    {
        $this->busca = $municipios->rotulo($this->codigo) ?? '';
    }

    public function updatedBusca(MunicipiosIbge $municipios): void
    {
        if ($this->busca !== ($municipios->rotulo($this->codigo) ?? '')) {
            $this->codigo = '';
        }
    }

    public function updatedCodigo(MunicipiosIbge $municipios): void
    {
        $rotulo = $municipios->rotulo($this->codigo) ?? '';
        if ($rotulo !== '') {
            $this->busca = $rotulo;
        }
    }

    public function escolher(string $codigo, MunicipiosIbge $municipios): void
    {
        $rotulo = $municipios->rotulo($codigo);
        abort_unless($rotulo !== null, 422, 'Selecione o município da prestação.');
        $this->codigo = $codigo;
        $this->busca = $rotulo;
    }

    public function render()
    {
        $municipios = app(MunicipiosIbge::class);
        $rotulo = $municipios->rotulo($this->codigo);
        $termo = trim($this->busca);
        $resultados = $termo !== '' && $termo !== $rotulo ? $municipios->buscar($termo) : [];

        return view('livewire.nfse.seletor-municipio', compact('resultados'));
    }
}
