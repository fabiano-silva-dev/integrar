<?php

namespace App\Livewire\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\PerfilTributario;
use App\Models\Nfse\Servico;
use App\Services\Nfse\GestaoPerfisNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\OperadoraContext;
use Livewire\Attributes\Locked;
use Livewire\Component;

class GestaoPerfis extends Component
{
    #[Locked]
    public ?int $empresaId = null;

    public string $origemEmpresa = '';

    public string $origemId = '';

    public string $destinoEmpresa = '';

    public string $destinoServico = '';

    public string $baseId = '';

    public string $vigencia = '';

    public string $acao = 'copiar';

    public bool $confirmado = false;

    #[Locked]
    public array $previa = [];

    #[Locked]
    public string $hash = '';

    public function mount(): void
    {
        $this->autorizar();
        $this->empresaId = Empresa::query()->where('empresa_operadora_id', OperadoraContext::requireId())->emissorasNfse()->whereKey(session('empresa_selecionada_id'))->value('id');
        $this->origemEmpresa = $this->destinoEmpresa = (string) ($this->empresaId ?? '');
        $this->vigencia = now()->addMonthNoOverflow()->format('Y-m');
    }

    private function autorizar(): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeGerenciarPerfis(), 403);
        OperadoraContext::requireId();
        if ($this->empresaId) {
            abort_unless((int) session('empresa_selecionada_id') === $this->empresaId, 403, 'Seleção da empresa mudou. Reabra a tela.');
        }
    }

    public function updated(string $campo): void
    {
        if ($campo !== 'confirmado') {
            $this->previa = [];
            $this->hash = '';
            $this->confirmado = false;
        }
        if ($campo === 'origemEmpresa') {
            $this->origemId = '';
        }
        if ($campo === 'destinoEmpresa') {
            $this->destinoServico = $this->baseId = '';
        }
    }

    public function conferir(): void
    {
        $this->autorizar();
        $this->validate(['origemEmpresa' => 'required|integer|min:1', 'origemId' => 'required|integer|min:1', 'destinoEmpresa' => 'required|integer|min:1', 'destinoServico' => 'nullable|integer|min:1', 'baseId' => 'nullable|integer|min:1']);
        $gestao = app(GestaoPerfisNfse::class);
        $this->previa = $gestao->previa((int) $this->origemEmpresa, (int) $this->origemId, (int) $this->destinoEmpresa, $this->destinoServico === '' ? null : (int) $this->destinoServico, $this->vigencia, $this->acao, $this->baseId === '' ? null : (int) $this->baseId);
        $this->hash = $gestao->hash($this->previa);
        $this->confirmado = false;
    }

    public function executar(): void
    {
        $this->autorizar();
        $this->validate(['confirmado' => 'accepted']);
        abort_unless($this->previa && $this->hash, 422);
        app(GestaoPerfisNfse::class)->executar($this->previa, $this->hash);
        $this->previa = [];
        $this->hash = '';
        $this->confirmado = false;
        session()->flash('nfse_gestao', 'Nova versão registrada. Perfis anteriores, vínculos e notas preservados.');
    }

    public function render()
    {
        $this->autorizar();
        $empresas = Empresa::query()->where('empresa_operadora_id', OperadoraContext::requireId())->emissorasNfse()->orderBy('nome')->get();
        $origem = $empresas->firstWhere('id', (int) $this->origemEmpresa);
        $destino = $empresas->firstWhere('id', (int) $this->destinoEmpresa);
        if ((! $origem && $this->origemEmpresa !== '') || (! $destino && $this->destinoEmpresa !== '')) {
            $this->previa = [];
            $this->hash = '';
            $this->confirmado = false;
        }
        $perfis = $origem ? PerfilTributario::daEmpresa($origem)->latest('vigencia')->get() : collect();
        $bases = $destino ? PerfilTributario::daEmpresa($destino)->latest('vigencia')->get() : collect();
        $servicos = $destino ? Servico::daEmpresa($destino)->where('ativo', true)->get() : collect();

        return view('livewire.nfse.gestao-perfis', compact('empresas', 'perfis', 'bases', 'servicos'))->layout('components.layouts.app');
    }
}
