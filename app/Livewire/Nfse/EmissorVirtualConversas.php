<?php

namespace App\Livewire\Nfse;

use App\Models\EmissorVirtual\Remetente;
use App\Services\AcessoEmpresas;
use App\Services\EmissorVirtual\AtendimentoHumanoEmissorVirtual;
use App\Services\EmissorVirtual\AutorizacaoEmissorVirtual;
use App\Services\EmissorVirtual\ConversasEmissorVirtual;
use App\Services\Nfse\PreparacaoNfse;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class EmissorVirtualConversas extends Component
{
    use WithPagination;

    private const MENSAGENS = 100;

    protected $layout = 'components.layouts.app';

    #[Url(as: 'mostrar')]
    public string $filtroTipo = '';

    #[Url(as: 'empresa')]
    public string $filtroEmpresa = '';

    #[Url(as: 'dias')]
    public int $filtroDias = 30;

    // Sem #[Url]: nome e telefone não vão para o endereço da página.
    public string $filtroSolicitante = '';

    /** Id de uma mensagem da conversa aberta; o número do solicitante não vai para a página. */
    #[Locked]
    public ?int $conversaId = null;

    #[Locked]
    public int $limite = self::MENSAGENS;

    /** Vale para a abertura e para cada ação, como no painel de solicitações. */
    public function boot(): void
    {
        abort_unless(AutorizacaoEmissorVirtual::moduloHabilitado(), 404);
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
    }

    public function updated(string $propriedade): void
    {
        if (str_starts_with($propriedade, 'filtro')) {
            $this->resetPage();
        }
    }

    public function abrirConversa(int $mensagemId): void
    {
        $this->limite = self::MENSAGENS;
        $this->conversaId = $mensagemId;
    }

    public function carregarAnteriores(): void
    {
        $this->limite += self::MENSAGENS;
    }

    public function fecharConversa(): void
    {
        $this->conversaId = null;
    }

    public function render(ConversasEmissorVirtual $servico, AtendimentoHumanoEmissorVirtual $atendimento)
    {
        $conversas = $servico->listar(now()->subDays(max(1, min(365, $this->filtroDias))),
            ctype_digit($this->filtroEmpresa) ? (int) $this->filtroEmpresa : null, $this->filtroSolicitante, $this->filtroTipo);
        $conversa = $this->conversaId ? $servico->conversa($this->conversaId, $this->limite) : null;

        return view('livewire.nfse.emissor-virtual-conversas', [
            'conversas' => $conversas,
            'conversa' => $conversa,
            'identificacao' => $servico->identificacao($conversas->pluck('remetente_numero')->push($conversa['numero'] ?? null)->filter()->unique()),
            'emAtendimento' => $atendimento->pendentes()->pluck('humano_ate', 'remetente_numero'),
            'empresas' => Remetente::query()->with('empresa:id,nome,razao_social')->select('empresa_id')->distinct()->get()
                ->map(fn ($r) => $r->empresa)->filter()->sortBy(fn ($e) => mb_strtolower($e->razao_social ?: $e->nome))->values(),
            'restrito' => AcessoEmpresas::restrito(),
            'retencaoDias' => (int) config('emissor_virtual.retencao_texto_dias', 90),
        ])->layout($this->layout);
    }
}
