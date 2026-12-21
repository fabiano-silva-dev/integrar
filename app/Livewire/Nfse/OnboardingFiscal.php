<?php

namespace App\Livewire\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Servico;
use App\Services\Nfse\AcervoHistoricoNfse;
use App\Services\Nfse\CadastrosAcervoNfse;
use App\Services\Nfse\DescricaoNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\SituacaoOnboardingFiscalNfse;
use App\Services\Nfse\SugestaoFiscalOnboardingNfse;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class OnboardingFiscal extends Component
{
    use WithPagination;

    protected $layout = 'components.layouts.app';

    #[Locked]
    public ?int $empresaId = null;

    #[Locked]
    public ?int $origemServico = null;

    #[Locked]
    public ?int $servicoTributacao = null;

    #[Locked]
    public bool $nomeSugeridoIa = false;

    public array $servicoForm = [];

    public function hydrate(): void
    {
        if ($this->empresaId) {
            $this->empresa();
        }
    }

    public function mount(): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        if ($id = session('empresa_selecionada_id')) {
            $this->empresaId = app(AcervoHistoricoNfse::class)->empresaSelecionada((int) $id)->id;
        }
    }

    private function empresa(): Empresa
    {
        abort_unless($this->empresaId, 403);

        return app(AcervoHistoricoNfse::class)->empresaSelecionada($this->empresaId);
    }

    private function exigirPerfil(Empresa $empresa): void
    {
        abort_unless(app(SituacaoOnboardingFiscalNfse::class)->perfilPronto($empresa), 422, 'Confirme primeiro o perfil tributário da empresa.');
    }

    public function abrirServico(int $id): void
    {
        $empresa = $this->empresa();
        $this->exigirPerfil($empresa);
        $cadastros = app(CadastrosAcervoNfse::class);
        $nota = $cadastros->emitidas($empresa)->whereNotNull('nfse_grupo')->whereNull('nfse_servico_id')->findOrFail($id);
        $this->resetValidation();
        $this->origemServico = $nota->id;
        $this->servicoForm = $cadastros->sugestao($nota);
        $this->nomeSugeridoIa = false;
        $nome = app(SugestaoFiscalOnboardingNfse::class)->nomeServico($empresa, (string) $this->servicoForm['codigo_tributacao_nacional']);
        if ($nome) {
            $this->servicoForm['nome'] = $nome;
            $this->nomeSugeridoIa = true;
        }
    }

    public function inserirReferenciaDescricaoServico(): void
    {
        $empresa = $this->empresa();
        abort_unless($this->origemServico, 422);
        $this->exigirPerfil($empresa);
        $this->servicoForm['descricao'] = DescricaoNfse::incluirReferencia((string) ($this->servicoForm['descricao'] ?? ''));
    }

    public function confirmarServico(): void
    {
        $empresa = $this->empresa();
        abort_unless($this->origemServico, 422);
        $this->validate(['servicoForm' => 'required|array', 'servicoForm.*' => 'nullable|string|max:2000']);
        $servico = DB::transaction(function () use ($empresa) {
            Empresa::where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            $this->exigirPerfil($empresa);
            return app(CadastrosAcervoNfse::class)->confirmar($empresa, $this->origemServico, $this->servicoForm);
        });
        $this->fecharServico();
        $this->servicoTributacao = $servico->id;
        $this->resetPage();
    }

    public function fecharServico(): void
    {
        $this->reset('origemServico', 'servicoForm', 'nomeSugeridoIa');
        $this->resetValidation();
    }

    public function configurarServico(int $id): void
    {
        $empresa = $this->empresa();
        $this->exigirPerfil($empresa);
        $this->servicoTributacao = Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($id)->id;
    }

    public function voltarServicos(): void
    {
        $this->empresa();
        $this->servicoTributacao = null;
    }

    #[On('nfse-perfil-onboarding-salvo')]
    public function perfilSalvo(): void
    {
        $empresa = $this->empresa();
        if ($this->servicoTributacao !== null && ! app(SituacaoOnboardingFiscalNfse::class)->servicosPendentes($empresa)->contains('id', $this->servicoTributacao)) {
            $this->servicoTributacao = null;
        }
    }

    public function render()
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        $empresa = $this->empresaId ? $this->empresa() : null;
        $situacao = app(SituacaoOnboardingFiscalNfse::class);
        $perfilPronto = $empresa && $situacao->perfilPronto($empresa);
        $grupos = $pendentes = $origens = collect();
        $temServico = false;
        $revisarAcesso = $empresa && in_array(app(\App\Services\Nfse\AcompanhamentoOnboardingNfse::class)->consultar($empresa)['estado'],
            ['sem_acesso', 'procuracao_expirada', 'certificado_indisponivel'], true);
        if ($perfilPronto) {
            $cadastros = app(CadastrosAcervoNfse::class);
            $grupos = $cadastros->grupos($empresa)->paginate(10);
            $origens = $cadastros->emitidas($empresa)->whereIn('id', $grupos->pluck('origem'))->get()->keyBy('id');
            $pendentes = $situacao->servicosPendentes($empresa);
            $temServico = Servico::daEmpresa($empresa)->where('ativo', true)->exists();
        }
        return view('livewire.nfse.onboarding-fiscal', compact('empresa', 'perfilPronto', 'grupos', 'origens', 'pendentes', 'temServico', 'revisarAcesso'));
    }
}
