<?php

namespace App\Livewire\Nfse;

use App\Models\Nfse\Nota;
use App\Services\Nfse\AcervoHistoricoNfse;
use App\Services\Nfse\EnriquecimentoAcervoNfse;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class AcervoHistorico extends Component
{
    use WithPagination;

    #[Locked]
    public int $empresaId;

    #[Locked]
    public ?int $documentoId = null;

    public string $busca = '';

    public string $filtro = 'todos';

    public function mount(int $empresaId): void
    {
        app(AcervoHistoricoNfse::class)->empresaSelecionada($empresaId);
        $this->empresaId = $empresaId;
    }

    public function updatedBusca(): void
    {
        $this->resetPage();
    }

    public function updatedFiltro(): void
    {
        $this->resetPage();
    }

    public function abrirDetalhes(int $id): void
    {
        $acervo = app(AcervoHistoricoNfse::class);
        $nota = $acervo->notas($acervo->empresaSelecionada($this->empresaId))->findOrFail($id);
        $this->documentoId = $nota->id;
    }

    public function fecharDetalhes(): void
    {
        $this->documentoId = null;
    }

    public function preparar(int $id): void
    {
        $acervo = app(AcervoHistoricoNfse::class);
        $empresa = $acervo->empresaSelecionada($this->empresaId);
        DB::transaction(function () use ($acervo, $empresa, $id) {
            $nota = $acervo->notas($empresa)->whereNull('nfse_enriquecimento_status')->lockForUpdate()->findOrFail($id);
            app(EnriquecimentoAcervoNfse::class)->registrar($empresa, [$nota->id]);
        });
    }

    public function render()
    {
        $acervo = app(AcervoHistoricoNfse::class);
        $empresa = $acervo->empresaSelecionada($this->empresaId);
        $query = $acervo->notas($empresa);
        $busca = trim(mb_substr($this->busca, 0, 100));
        if ($busca !== '') {
            $query->where(fn ($q) => $q->where('nome_destinatario', 'like', '%'.$busca.'%')
                ->orWhere('cnpj_destinatario', 'like', '%'.$busca.'%')
                ->orWhere('numero', 'like', '%'.$busca.'%')
                ->orWhere('chave_acesso', 'like', '%'.$busca.'%'));
        }
        if ($this->filtro === 'pendentes') {
            $query->where(fn ($q) => $q->whereNull('nfse_enriquecimento_status')->orWhereIn('nfse_enriquecimento_status', ['pendente', 'na_fila', 'executando']));
        } elseif (in_array($this->filtro, ['xml_confirmado', 'detalhes_portal', 'acesso_pendente', 'falha'], true)) {
            $query->where('nfse_enriquecimento_status', $this->filtro);
        }
        $notas = $query->orderByDesc('data_emissao')->orderByDesc('id')->paginate(20);
        $centrais = Nota::daEmpresa($empresa)->whereIn('portal->chave', $notas->pluck('chave_acesso')->all())
            ->where('status', 'emitida')->get(['id', 'portal', 'competencia'])->keyBy(fn ($n) => data_get($n->portal, 'chave'));

        return view('livewire.nfse.acervo-historico', [
            'notas' => $notas,
            'resumo' => $acervo->resumo($empresa),
            'situacaoAutomacao' => app(\App\Services\Nfse\OnboardingAutomacaoNfse::class)->situacao($empresa),
            'centrais' => $centrais,
            'detalhe' => $this->documentoId ? $acervo->notas($empresa)->findOrFail($this->documentoId) : null,
        ]);
    }
}
