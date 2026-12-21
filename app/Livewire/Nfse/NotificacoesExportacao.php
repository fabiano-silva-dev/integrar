<?php

namespace App\Livewire\Nfse;

use App\Models\Nfse\Exportacao;
use App\Services\OperadoraContext;
use App\Services\Nfse\NotificacoesOnboardingNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Support\Facades\Bus;
use Livewire\Attributes\On;
use Livewire\Component;

class NotificacoesExportacao extends Component
{
    public bool $aberto = false;

    private function consulta()
    {
        $op = OperadoraContext::id();
        return Exportacao::query()->where('empresa_operadora_id', $op)->where('usuario_id', auth()->id())
            ->whereIn('empresa_id', \App\Models\Empresa::query()->emissorasNfse()->select('empresas.id'))
            ->where('expira_em', '>', now());
    }

    #[On('exportacao-nfse-solicitada')]
    public function abrir(): void
    {
        $this->aberto = true;
    }

    public function alternar(): void
    {
        $this->aberto = ! $this->aberto;
    }

    public function marcarLidas(): void
    {
        abort_unless(auth()->user()?->podeAcessarSistema() && OperadoraContext::id(), 403);
        $this->consulta()->whereIn('status', ['concluido', 'parcial', 'erro'])->update(['lida_em' => now()]);
        if (app(PreparacaoNfse::class)->podeEmitir()) {
            app(NotificacoesOnboardingNfse::class)->marcarLidas();
        }
    }

    public function render()
    {
        $disponivel = auth()->user()?->podeAcessarSistema() && OperadoraContext::id();
        $exportacoes = $disponivel ? $this->consulta()->latest('id')->limit(20)->get() : collect();
        $naoLidas = $disponivel ? $this->consulta()->whereNull('lida_em')->whereIn('status', ['concluido', 'parcial', 'erro'])->count() : 0;
        $onboardings = collect();
        if ($disponivel && app(PreparacaoNfse::class)->podeEmitir()) {
            $notificacoes = app(NotificacoesOnboardingNfse::class);
            $naoLidas += $notificacoes->naoLidas();
            if ($this->aberto) {
                $onboardings = $notificacoes->recentes();
            }
        }
        $progresso = [];
        if ($this->aberto) foreach ($exportacoes as $e) {
            if ($e->batch_id && in_array($e->status, ['pendente', 'processando'], true)) {
                $batch = Bus::findBatch($e->batch_id);
                $progresso[$e->id] = $batch ? min($e->total, $batch->processedJobs() + $batch->failedJobs) : 0;
            }
        }

        return view('livewire.nfse.notificacoes-exportacao', compact('exportacoes', 'naoLidas', 'progresso', 'disponivel', 'onboardings'));
    }
}
