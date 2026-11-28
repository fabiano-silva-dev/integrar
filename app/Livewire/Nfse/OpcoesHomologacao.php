<?php

namespace App\Livewire\Nfse;

use App\Services\Nfse\PreparacaoNfse;
use Livewire\Component;

class OpcoesHomologacao extends Component
{
    protected $layout = 'components.layouts.app';

    public function mount(): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurar(), 403);
    }

    public function render()
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurar(), 403);

        return view('livewire.nfse.opcoes-homologacao', [
            'opcoes' => [
                ['rota' => 'nfse.acessos', 'nome' => 'Acesso para emissão', 'texto' => 'Senha, certificado e teste do portal da empresa selecionada.'],
                ['rota' => 'nfse.simulacoes', 'nome' => 'Processamento simulado', 'texto' => 'Simula o lote preparado, sem emitir documento.'],
                ['rota' => 'nfse.homologacao', 'nome' => 'Homologação', 'texto' => 'Prepara a DPS de teste e acompanha o envio à SEFIN restrita.'],
                ['rota' => 'nfse.fila-homologacao', 'nome' => 'Fila de homologação', 'texto' => 'Acompanha os envios de teste já aprovados.'],
                ['rota' => 'nfse.perfis-tributarios', 'nome' => 'Perfis tributários', 'texto' => 'Regras fiscais usadas na preparação da DPS de teste.'],
            ],
        ])->layout($this->layout);
    }
}
