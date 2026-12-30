<?php

namespace App\Livewire\Nfse;

use App\Services\EmissorVirtual\AutorizacaoEmissorVirtual;
use App\Services\EmissorVirtual\CanalEmissorVirtual;
use App\Services\EmissorVirtual\NumeroWhatsapp;
use App\Services\Nfse\PreparacaoNfse;
use App\Jobs\EmissorVirtual\EntregarNotaEmissorVirtualJob;
use App\Models\EmissorVirtual\Evento;
use App\Models\EmissorVirtual\Mensagem;
use App\Models\EmissorVirtual\PedidoCancelamento;
use App\Services\EmissorVirtual\CancelamentoEmissorVirtual;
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
    public ?int $cancelamentoId = null;

    public string $cancelamentoMotivo = '1';

    public string $cancelamentoJustificativa = '';

    public string $cancelamentoResposta = '';

    /** Vale para a abertura e para cada ação: permissões retiradas com a tela aberta já bloqueiam. */
    public function boot(): void
    {
        abort_unless(AutorizacaoEmissorVirtual::moduloHabilitado(), 404);
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
    }

    /** Link da tela de conversas: abre o painel já no pedido, se o usuário tiver acesso a ele. */
    public function mount(): void
    {
        $this->detalheId = $this->consulta()->find(request()->integer('solicitacao'))?->id;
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

    public function devolverAtendimento(int $id): void
    {
        app(\App\Services\EmissorVirtual\AtendimentoHumanoEmissorVirtual::class)->devolver($id);
        session()->flash('ev_atendimento', 'O número voltou ao atendimento automático.');
    }

    public function abrirCancelamento(int $id): void
    {
        $pedido = PedidoCancelamento::query()->findOrFail($id);
        $this->resetErrorBag();
        $this->cancelamentoId = $pedido->id;
        $this->cancelamentoMotivo = '1';
        // O leiaute da SEFIN pede de 15 a 255 caracteres, sem emojis nem aspas tipográficas.
        $motivo = trim((string) preg_replace(['/[^\x{20}-\x{7E}\x{A0}-\x{FF}]+/u', '/\s+/u'], ['', ' '], (string) $pedido->motivo));
        $this->cancelamentoJustificativa = mb_substr('Cancelamento solicitado pelo prestador'.($motivo !== '' ? ': '.$motivo : '.'), 0, 255);
        $this->cancelamentoResposta = '';
    }

    public function fecharCancelamento(): void
    {
        $this->cancelamentoId = null;
        $this->resetErrorBag();
    }

    public function aprovarCancelamento(): void
    {
        $this->decidirCancelamento(fn (CancelamentoEmissorVirtual $s) => $s->aprovar((int) $this->cancelamentoId, $this->cancelamentoMotivo, $this->cancelamentoJustificativa));
    }

    public function consultarCancelamento(): void
    {
        $this->decidirCancelamento(fn (CancelamentoEmissorVirtual $s) => $s->consultar((int) $this->cancelamentoId));
    }

    public function concluirCancelamentoNoPortal(): void
    {
        $this->decidirCancelamento(fn (CancelamentoEmissorVirtual $s) => $s->concluirNoPortal((int) $this->cancelamentoId));
    }

    public function recusarCancelamento(): void
    {
        $this->decidirCancelamento(fn (CancelamentoEmissorVirtual $s) => $s->recusar((int) $this->cancelamentoId, $this->cancelamentoResposta));
    }

    private function decidirCancelamento(\Closure $acao): void
    {
        abort_unless($this->cancelamentoId !== null, 422);
        $this->resetErrorBag();
        try {
            session()->flash('ev_cancelamento', $acao(app(CancelamentoEmissorVirtual::class)));
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->setErrorBag($e->errors());
        }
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
        $pedidosCancelamento = PedidoCancelamento::query()->whereIn('estado', PedidoCancelamento::ABERTOS)
            ->when(ctype_digit($this->filtroEmpresa), fn ($q) => $q->where('empresa_id', (int) $this->filtroEmpresa))
            ->with(['empresa:id,nome,razao_social', 'nota'])->oldest('id')->limit(50)->get();
        $atendimentos = app(\App\Services\EmissorVirtual\AtendimentoHumanoEmissorVirtual::class)
            ->pendentes(ctype_digit($this->filtroEmpresa) ? (int) $this->filtroEmpresa : null);
        $nomesRemetentes = \App\Models\EmissorVirtual\Remetente::query()
            ->whereIn('numero', $atendimentos->flatMap(fn ($c) => NumeroWhatsapp::variantes($c->remetente_numero))->unique()->values())
            ->pluck('nome', 'numero');
        $pedidoCancelamento = $this->cancelamentoId ? PedidoCancelamento::query()->with(['empresa:id,nome,razao_social', 'nota'])->find($this->cancelamentoId) : null;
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
            'pedidosCancelamento' => $pedidosCancelamento,
            'atendimentos' => $atendimentos,
            'nomeRemetente' => fn ($numero) => collect(NumeroWhatsapp::variantes($numero))->map(fn ($v) => $nomesRemetentes[$v] ?? null)->filter()->first(),
            'pedidoCancelamento' => $pedidoCancelamento,
            'motivosCancelamento' => \App\Services\Nfse\CancelamentoApiNfse::MOTIVOS,
            'indicadores' => $this->mostrarIndicadores ? app(IndicadoresEmissorVirtual::class)
                ->calcular($this->filtrada(), $this->desde(), ctype_digit($this->filtroEmpresa) ? (int) $this->filtroEmpresa : null) : null,
            'mensagens' => $detalhe ? Mensagem::query()->where('solicitacao_id', $detalhe->id)->orderBy('id')->limit(200)->get() : collect(),
            'eventos' => $detalhe ? Evento::query()->where('solicitacao_id', $detalhe->id)->orderBy('id')->limit(100)->get() : collect(),
        ])->layout($this->layout);
    }
}
