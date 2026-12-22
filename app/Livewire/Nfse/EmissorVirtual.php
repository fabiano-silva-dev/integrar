<?php

namespace App\Livewire\Nfse;

use App\Services\EmissorVirtual\AutorizacaoEmissorVirtual;
use App\Services\EmissorVirtual\CanalEmissorVirtual;
use App\Services\EmissorVirtual\NumeroWhatsapp;
use App\Services\Nfse\PreparacaoNfse;
use App\Jobs\EmissorVirtual\EntregarNotaEmissorVirtualJob;
use App\Models\EmissorVirtual\Evento;
use App\Models\EmissorVirtual\Mensagem;
use App\Models\EmissorVirtual\Solicitacao;
use App\Services\EmissorVirtual\EventosEmissorVirtual;
use App\Services\EmissorVirtual\IndicadoresEmissorVirtual;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class EmissorVirtual extends Component
{
    use WithPagination;

    public const ATENCAO = ['pendente', 'incerta', 'rejeitada', 'falha'];

    protected $layout = 'components.layouts.app';

    #[Url(as: 'situacao')]
    public string $filtroEstado = 'atencao';

    #[Url(as: 'empresa')]
    public string $filtroEmpresa = '';

    #[Url(as: 'dias')]
    public int $filtroDias = 30;

    #[Url(as: 'solicitante')]
    public string $filtroSolicitante = '';

    #[Url(as: 'indicadores')]
    public bool $mostrarIndicadores = false;

    #[Locked]
    public ?int $detalheId = null;

    #[Locked]
    public ?string $qrcode = null;

    /** Vale para a abertura e para cada ação: permissões retiradas com a tela aberta já bloqueiam. */
    public function boot(): void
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

    public function updated(string $propriedade): void
    {
        if (str_starts_with($propriedade, 'filtro')) {
            $this->resetPage();
        }
    }

    public function abrirDetalhe(int $id): void
    {
        $this->detalheId = $this->consulta()->findOrFail($id)->id;
    }

    public function fecharDetalhe(): void
    {
        $this->detalheId = null;
    }

    public function reenviar(): void
    {
        $s = $this->consulta()->findOrFail($this->detalheId);
        if ($s->estado !== 'emitida') {
            $this->addError('detalhe', 'Só é possível reenviar notas emitidas.');

            return;
        }
        $remetente = \App\Models\EmissorVirtual\Remetente::query()->find($s->remetente_id);
        if (! $remetente || app(\App\Services\EmissorVirtual\AutorizacaoEmissorVirtual::class)->motivoBloqueio($remetente) !== null) {
            $this->addError('detalhe', 'O número do solicitante não está mais autorizado. O PDF não será reenviado pelo WhatsApp; baixe-o pelo link da nota.');

            return;
        }
        EntregarNotaEmissorVirtualJob::dispatch((int) $s->id, true);
        app(EventosEmissorVirtual::class)->registrar((int) $s->empresa_operadora_id, (int) $s->empresa_id, 'reenvio_solicitado', [], $s->id, (int) auth()->id());
        session()->flash('ev_detalhe', 'Reenvio do PDF solicitado. Nenhuma nova nota será emitida.');
    }

    public function marcarTratada(): void
    {
        $s = $this->consulta()->findOrFail($this->detalheId);
        if (! in_array($s->estado, self::ATENCAO, true) || ! empty($s->dados['tratada'])) {
            return;
        }
        $s->forceFill(['dados' => [...(array) $s->dados, 'tratada' => ['por' => auth()->id(), 'em' => now()->toDateTimeString()]]])->save();
        app(EventosEmissorVirtual::class)->registrar((int) $s->empresa_operadora_id, (int) $s->empresa_id, 'tratada', [], $s->id, (int) auth()->id());
        session()->flash('ev_detalhe', 'Solicitação marcada como tratada.');
    }

    private function consulta()
    {
        // Escopos do escritório e de acesso às empresas se aplicam (RegistroNfse).
        return Solicitacao::query()->where('simulacao', false)->whereNotNull('empresa_id');
    }

    public function alternarIndicadores(): void
    {
        $this->mostrarIndicadores = ! $this->mostrarIndicadores;
    }

    private function desde(): \Illuminate\Support\Carbon
    {
        return now()->subDays(max(1, min(365, $this->filtroDias)));
    }

    /** Período, empresa e solicitante: valem para a lista e para os indicadores. */
    private function filtrada()
    {
        $consulta = $this->consulta()->where('created_at', '>=', $this->desde());
        if (ctype_digit($this->filtroEmpresa)) {
            $consulta->where('empresa_id', (int) $this->filtroEmpresa);
        }
        // Só pelo final do número, como ele aparece mascarado na tela: a busca não revela o número completo.
        $digitos = preg_replace('/\D+/', '', $this->filtroSolicitante);
        if (strlen($digitos) >= 4) {
            $consulta->where('remetente_numero', 'like', '%'.substr($digitos, -4));
        }

        return $consulta;
    }

    public function render()
    {
        $canais = app(CanalEmissorVirtual::class);
        $consulta = $this->filtrada()->with('empresa:id,nome,razao_social');
        if ($this->filtroEstado === 'atencao') {
            $consulta->whereIn('estado', self::ATENCAO)->where(fn ($q) => $q->whereNull('dados->tratada'));
        } elseif (array_key_exists($this->filtroEstado, Solicitacao::ROTULOS)) {
            $consulta->where('estado', $this->filtroEstado);
        }
        $detalhe = $this->detalheId ? $this->consulta()->with(['empresa:id,nome,razao_social', 'nota:id,status,valor'])->find($this->detalheId) : null;

        return view('livewire.nfse.emissor-virtual', [
            'canal' => $canais->atual(),
            'gerenciaCanal' => $canais->podeAdministrar(),
            'configura' => app(PreparacaoNfse::class)->podeConfigurar(),
            'formatarNumero' => fn ($n) => NumeroWhatsapp::formatar($n),
            'mascararNumero' => fn ($n) => NumeroWhatsapp::mascarar($n),
            'solicitacoes' => $consulta->latest('id')->paginate(20),
            'empresas' => $this->consulta()->with('empresa:id,nome,razao_social')->select('empresa_id')->distinct()->get()
                ->map(fn ($s) => $s->empresa)->filter()->sortBy('nome')->values(),
            'detalhe' => $detalhe,
            'indicadores' => $this->mostrarIndicadores ? app(IndicadoresEmissorVirtual::class)
                ->calcular($this->filtrada(), $this->desde(), ctype_digit($this->filtroEmpresa) ? (int) $this->filtroEmpresa : null) : null,
            'mensagens' => $detalhe ? Mensagem::query()->where('solicitacao_id', $detalhe->id)->orderBy('id')->limit(200)->get() : collect(),
            'eventos' => $detalhe ? Evento::query()->where('solicitacao_id', $detalhe->id)->orderBy('id')->limit(100)->get() : collect(),
        ])->layout($this->layout);
    }
}
