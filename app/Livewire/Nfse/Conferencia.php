<?php

namespace App\Livewire\Nfse;

use App\Models\Nfse\Lote;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Services\Nfse\ComboboxNfse;
use App\Services\Nfse\ConferenciaNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class Conferencia extends Component
{
    use WithPagination;

    #[Locked]
    public int $empresaId;

    #[Locked]
    public ?int $loteDetalhesId = null;

    public string $mes = '';
    public string $busca = '';
    public string $status = 'rascunho';
    public string $justificativa = '';

    #[Locked]
    public array $selecionadas = [];

    #[Locked]
    public array $versaoEdicao = [];

    public array $edicao = [];
    public array $massa = ['servico_id' => '', 'valor' => '', 'descricao' => ''];
    public string $buscaTomadorEdicao = '';
    public string $buscaServicoEdicao = '';
    public string $buscaServicoMassa = '';

    public function mount(int $empresaId, ?string $mesInicial = null, string $situacaoInicial = 'rascunho'): void
    {
        $this->empresaId = app(PreparacaoNfse::class)->empresa($empresaId)->id;
        $this->mes = $mesInicial && preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $mesInicial) ? $mesInicial : now()->format('Y-m');
        $this->status = $situacaoInicial === 'em_lote' ? 'em_lote' : 'rascunho';
    }

    public function updated(string $campo): void
    {
        if (in_array($campo, ['mes', 'busca', 'status'], true)) {
            $this->limparSelecao();
            $this->cancelarEdicao();
            $this->resetPage('paginaConferencia');
            $this->resetPage('paginaLotes');
            $this->loteDetalhesId = null;
        }
    }

    private function consulta(): Builder
    {
        $service = app(ConferenciaNfse::class);
        $valido = preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $this->mes);
        $query = $service->consulta($this->empresaId, $valido ? $this->mes : now()->format('Y-m'));
        if (! $valido || ! in_array($this->status, ['', 'rascunho', 'em_lote', 'descartada', 'emitida'], true)) {
            return $query->whereRaw('1 = 0');
        }
        if ($this->status !== '') {
            $query->where('status', $this->status);
        }
        if ($this->busca !== '') {
            $busca = '%'.mb_substr($this->busca, 0, 100).'%';
            $query->where(fn ($q) => $q->where('snapshot->tomador->nome', 'like', $busca)->orWhere('snapshot->tomador->documento', 'like', $busca)->orWhere('snapshot->servico->nome', 'like', $busca)->orWhere('descricao', 'like', $busca));
        }
        return $query;
    }

    public function alternar(int $id): void
    {
        if (isset($this->selecionadas[$id])) {
            unset($this->selecionadas[$id]);
            return;
        }
        $nota = $this->consulta()->where('status', 'rascunho')->whereNull('lote_id')->findOrFail($id);
        if (count($this->selecionadas) >= ConferenciaNfse::LIMITE) {
            $this->addError('conferencia', 'Limite de 200 notas por seleção.');
            return;
        }
        $this->selecionadas[$nota->id] = $nota->versao;
    }

    public function selecionarTodas(): void
    {
        $notas = $this->consulta()->where('status', 'rascunho')->whereNull('lote_id')->orderBy('id')->limit(ConferenciaNfse::LIMITE + 1)->get(['id', 'versao']);
        if ($notas->count() > ConferenciaNfse::LIMITE) {
            $this->addError('conferencia', 'Há mais de 200 rascunhos. Restrinja os filtros antes de selecionar todos.');
            return;
        }
        $this->selecionadas = $notas->pluck('versao', 'id')->all();
    }

    public function limparSelecao(): void
    {
        $this->selecionadas = [];
        $this->justificativa = '';
        $this->resetValidation();
    }

    public function abrirEdicao(int $id): void
    {
        $nota = $this->consulta()->where('status', 'rascunho')->whereNull('lote_id')->findOrFail($id);
        $this->versaoEdicao = [$nota->id => $nota->versao];
        $this->edicao = $nota->only(['tomador_id', 'servico_id', 'valor', 'descricao']);
        $this->edicao['competencia'] = $nota->competencia->toDateString();
    }

    public function cancelarEdicao(): void
    {
        $this->versaoEdicao = [];
        $this->edicao = [];
        $this->buscaTomadorEdicao = $this->buscaServicoEdicao = '';
    }

    public function salvarEdicao(): void
    {
        app(ConferenciaNfse::class)->editar($this->empresaId, $this->mes, $this->versaoEdicao, $this->edicao);
        $this->cancelarEdicao();
        $this->limparSelecao();
        session()->flash('nfse_conferencia_mensagem', 'Rascunho atualizado.');
    }

    public function alterarMassa(): void
    {
        $dados = array_filter($this->massa, fn ($valor) => $valor !== '' && $valor !== null);
        app(ConferenciaNfse::class)->editar($this->empresaId, $this->mes, $this->selecionadas, $dados);
        $this->reset('massa');
        $this->limparSelecao();
        session()->flash('nfse_conferencia_mensagem', 'Rascunhos atualizados. Revise antes de preparar o lote.');
    }

    public function descartar(): void
    {
        app(ConferenciaNfse::class)->descartar($this->empresaId, $this->mes, $this->selecionadas);
        $this->limparSelecao();
        session()->flash('nfse_conferencia_mensagem', 'Rascunhos descartados; histórico preservado.');
    }

    public function escolherTomadorEdicao(string $id): void
    {
        abort_unless($this->versaoEdicao !== [], 422);
        $tomador = Tomador::daEmpresa(app(PreparacaoNfse::class)->empresa($this->empresaId))->where('ativo', true)->findOrFail((int) $id);
        $this->edicao['tomador_id'] = $tomador->id;
        $this->buscaTomadorEdicao = '';
    }

    public function limparTomadorEdicao(): void
    {
        abort_unless($this->versaoEdicao !== [], 422);
        $this->edicao['tomador_id'] = '';
        $this->buscaTomadorEdicao = '';
    }

    public function escolherServicoEdicao(string $id): void
    {
        abort_unless($this->versaoEdicao !== [], 422);
        $servico = Servico::daEmpresa(app(PreparacaoNfse::class)->empresa($this->empresaId))->where('ativo', true)->findOrFail((int) $id);
        $this->edicao['servico_id'] = $servico->id;
        $this->buscaServicoEdicao = '';
    }

    public function limparServicoEdicao(): void
    {
        abort_unless($this->versaoEdicao !== [], 422);
        $this->edicao['servico_id'] = '';
        $this->buscaServicoEdicao = '';
    }

    public function escolherServicoMassa(string $id): void
    {
        $servico = Servico::daEmpresa(app(PreparacaoNfse::class)->empresa($this->empresaId))->where('ativo', true)->findOrFail((int) $id);
        $this->massa['servico_id'] = $servico->id;
        $this->buscaServicoMassa = '';
    }

    public function limparServicoMassa(): void
    {
        $this->massa['servico_id'] = '';
        $this->buscaServicoMassa = '';
    }

    public function prepararLote(): void
    {
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresaId, $this->mes, $this->selecionadas, $this->justificativa);
        $this->limparSelecao();
        session()->flash('nfse_conferencia_mensagem', "Lote #{$lote->id} preparado. Nenhuma NFS-e transmitida ou aprovada.");
    }

    public function emitirLote(int $id): void
    {
        app(\App\Services\Nfse\EmissaoLoteNfse::class)->iniciar($this->empresaId, $id);
        $this->loteDetalhesId = $id;
        session()->flash('nfse_conferencia_mensagem', 'Emissão solicitada. Acompanhe o processamento nesta tela.');
    }

    public function visualizarLote(int $id): void
    {
        $empresa = app(PreparacaoNfse::class)->empresa($this->empresaId);
        $this->loteDetalhesId = Lote::daEmpresa($empresa)->findOrFail($id)->id;
    }

    public function liberarNotaLote(int $loteId, int $notaId): void
    {
        app(\App\Services\Nfse\EmissaoLoteNfse::class)->liberarParaCorrecao($this->empresaId, $loteId, $notaId);
        session()->flash('nfse_conferencia_mensagem', 'Nota liberada para correção nos rascunhos.');
    }

    public function fecharLote(): void
    {
        $this->loteDetalhesId = null;
    }

    public function desfazerLote(int $id): void
    {
        app(ConferenciaNfse::class)->desfazerLote($this->empresaId, $id);
        $this->limparSelecao();
        session()->flash('nfse_conferencia_mensagem', 'Lote desfeito. Notas voltaram a rascunho.');
    }

    public function render()
    {
        $empresa = app(PreparacaoNfse::class)->empresa($this->empresaId);
        $service = app(ConferenciaNfse::class);
        $notas = $this->consulta()->latest('id')->paginate(20, ['*'], 'paginaConferencia');
        $detalhes = [];
        foreach ($notas as $nota) {
            $detalhes[$nota->id] = ['anterior' => $service->anterior($empresa, $nota), 'alertas' => $nota->status === 'rascunho' ? $service->alertas($empresa, $nota) : []];
        }
        $selecionadas = collect();
        $selecaoValida = true;
        if ($this->selecionadas !== []) {
            try {
                $selecionadas = $service->selecionadas($empresa->id, $this->mes, $this->selecionadas);
            } catch (\Illuminate\Validation\ValidationException) {
                $selecaoValida = false;
            }
        }
        $total = ConferenciaNfse::total($selecionadas);
        $servicos = Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome']);
        $tomadores = $this->versaoEdicao === [] ? collect() : Tomador::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'documento']);
        $opcoesTomadorEdicao = ComboboxNfse::filtrar($tomadores, $this->buscaTomadorEdicao, fn ($t) => $t->id, fn ($t) => $t->nome, fn ($t) => $t->documento);
        $opcoesServicoEdicao = ComboboxNfse::filtrar($servicos, $this->buscaServicoEdicao, fn ($s) => $s->id, fn ($s) => $s->nome);
        $opcoesServicoMassa = ComboboxNfse::filtrar($servicos, $this->buscaServicoMassa, fn ($s) => $s->id, fn ($s) => $s->nome);
        $alertasSelecionados = [];
        foreach ($selecionadas as $nota) {
            $alertas = $detalhes[$nota->id]['alertas'] ?? $service->alertas($empresa, $nota);
            if ($alertas !== []) {
                $alertasSelecionados[] = $nota->id;
            }
        }
        $lotesQuery = Lote::daEmpresa($empresa);
        if (preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $this->mes)) {
            $lotesQuery->where('competencia', $this->mes.'-01');
        } else {
            $lotesQuery->whereRaw('1 = 0');
        }
        $lotes = $lotesQuery->latest('id')->paginate(10, ['*'], 'paginaLotes');
        $loteDetalhes = $this->loteDetalhesId ? Lote::daEmpresa($empresa)->findOrFail($this->loteDetalhesId) : null;
        $notasLote = $loteDetalhes ? \App\Models\Nfse\Nota::daEmpresa($empresa)->where('lote_id', $loteDetalhes->id)->orderBy('id')->get() : collect();
        return view('livewire.nfse.conferencia', compact('notas', 'detalhes', 'total', 'selecaoValida', 'servicos', 'tomadores', 'opcoesTomadorEdicao', 'opcoesServicoEdicao', 'opcoesServicoMassa', 'alertasSelecionados', 'lotes', 'loteDetalhes', 'notasLote'));
    }
}
