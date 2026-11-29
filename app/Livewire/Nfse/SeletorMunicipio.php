<?php

namespace App\Livewire\Nfse;

use App\Services\Nfse\MunicipiosIbge;
use Livewire\Attributes\Modelable;
use Livewire\Component;

class SeletorMunicipio extends Component
{
    #[Modelable]
    public $codigo = '';

    public string $rotulo = 'Município da prestação';

    public string $busca = '';

    public function mount(MunicipiosIbge $municipios): void
    {
        $this->codigo = (string) $this->codigo;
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
        $this->codigo = (string) $this->codigo;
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

    public function limpar(): void
    {
        $this->codigo = '';
        $this->busca = '';
    }

    public function render()
    {
        $municipios = app(MunicipiosIbge::class);
        $this->codigo = (string) $this->codigo;
        $rotuloAtual = $municipios->rotulo($this->codigo) ?? '';
        if ($rotuloAtual !== '' && $this->busca !== $rotuloAtual) {
            $this->busca = $rotuloAtual;
        }
        $termo = trim($this->busca);
        $resultados = $termo !== '' && $termo !== $rotuloAtual ? $municipios->buscar($termo) : [];
        $opcoes = array_map(fn (array $municipio) => [
            'valor' => $municipio['codigo'],
            'titulo' => $municipio['nome'].'/'.$municipio['uf'],
            'detalhe' => '',
        ], $resultados);

        return view('livewire.nfse.seletor-municipio', compact('rotuloAtual', 'opcoes'));
    }
}
