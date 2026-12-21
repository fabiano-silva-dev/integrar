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
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class OnboardingFiscal extends Component
{
    use WithPagination;

    private const POR_PAGINA = 10;

    protected $layout = 'components.layouts.app';

    #[Locked]
    public ?int $empresaId = null;

    #[Locked]
    public ?int $origemServico = null;

    #[Locked]
    public ?int $servicoTributacao = null;

    #[Locked]
    public bool $nomeSugeridoIa = false;

    #[Locked]
    public int $notasServico = 0;

    #[Locked]
    public int $variacoesServico = 0;

    /** Páginas cujas descrições já foram enviadas à IA nesta tela. */
    #[Locked]
    public array $organizacaoSolicitada = [];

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

    public function abrirServico(string $codigo): void
    {
        $empresa = $this->empresa();
        $this->exigirPerfil($empresa);
        abort_unless(preg_match('/^[0-9]{6}$/D', $codigo), 404);
        $cadastros = app(CadastrosAcervoNfse::class);
        $familia = $cadastros->familias($empresa)->firstWhere('codigo', $codigo);
        abort_unless($familia, 404);
        $nota = $cadastros->emitidas($empresa)->whereNotNull('nfse_grupo')->whereNull('nfse_servico_id')->findOrFail($familia['origem']);
        $this->resetValidation();
        $this->origemServico = $nota->id;
        $this->notasServico = $familia['quantidade'];
        $this->variacoesServico = $familia['variacoes'];
        $this->servicoForm = $cadastros->sugestao($nota);
        $this->nomeSugeridoIa = false;
        $sugestao = app(SugestaoFiscalOnboardingNfse::class);
        $nome = $sugestao->resumosServicos($empresa, [$familia], false)[$codigo]['nome'] ?? null;
        $nome ??= $sugestao->nomeServico($empresa, (string) $this->servicoForm['codigo_tributacao_nacional']);
        if ($nome) {
            $this->servicoForm['nome'] = $nome;
            $this->nomeSugeridoIa = true;
        }
    }

    public function organizarDescricoes(): void
    {
        $empresa = $this->empresa();
        $this->exigirPerfil($empresa);
        $pagina = $this->getPage();
        $this->organizacaoSolicitada[] = $pagina;
        $familias = app(CadastrosAcervoNfse::class)->familias($empresa)->forPage($pagina, self::POR_PAGINA);
        app(SugestaoFiscalOnboardingNfse::class)->resumosServicos($empresa, $familias, true);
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
            return app(CadastrosAcervoNfse::class)->confirmar($empresa, $this->origemServico, $this->servicoForm, familia: true);
        });
        $this->fecharServico();
        $this->servicoTributacao = $servico->id;
        $this->resetPage();
    }

    public function fecharServico(): void
    {
        $this->reset('origemServico', 'servicoForm', 'nomeSugeridoIa', 'notasServico', 'variacoesServico');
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
        $familias = $pendentes = collect();
        $resumos = $oficiais = [];
        $organizandoDescricoes = false;
        $totalDescricoes = 0;
        $temServico = false;
        $revisarAcesso = $empresa && in_array(app(\App\Services\Nfse\AcompanhamentoOnboardingNfse::class)->consultar($empresa)['estado'],
            ['sem_acesso', 'procuracao_expirada', 'certificado_indisponivel'], true);
        if ($perfilPronto) {
            $cadastros = app(CadastrosAcervoNfse::class);
            $todas = $cadastros->familias($empresa);
            $totalDescricoes = $todas->sum(fn ($f) => count($f['descricoes']));
            $pagina = min($this->getPage(), max(1, (int) ceil($todas->count() / self::POR_PAGINA)));
            $familias = new LengthAwarePaginator($todas->forPage($pagina, self::POR_PAGINA)->values(), $todas->count(),
                self::POR_PAGINA, $pagina, ['pageName' => 'page']);
            $resumos = app(SugestaoFiscalOnboardingNfse::class)->resumosServicos($empresa, $familias->items(), false);
            $catalogo = app(\App\Services\Nfse\CatalogoServicosNfse::class);
            foreach ($familias->items() as $familia) {
                $oficiais[$familia['codigo']] = $catalogo->descricao('nacional', $familia['codigo']);
            }
            $organizandoDescricoes = ! in_array($pagina, $this->organizacaoSolicitada, true)
                && collect($familias->items())->contains(fn ($f) => count($f['descricoes']) > 1 && ! isset($resumos[$f['codigo']]));
            $pendentes = $situacao->servicosPendentes($empresa);
            $temServico = Servico::daEmpresa($empresa)->where('ativo', true)->exists();
        }
        return view('livewire.nfse.onboarding-fiscal', compact('empresa', 'perfilPronto', 'familias', 'resumos', 'oficiais', 'organizandoDescricoes', 'totalDescricoes', 'pendentes', 'temServico', 'revisarAcesso'));
    }
}
