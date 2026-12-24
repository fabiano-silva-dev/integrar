<?php

namespace App\Livewire\Nfse;

use App\Services\EmissorVirtual\AutorizacaoEmissorVirtual;
use App\Services\EmissorVirtual\CanalEmissorVirtual;
use App\Services\EmissorVirtual\EscritorioEmissorVirtual;
use App\Services\EmissorVirtual\NumeroWhatsapp;
use App\Models\EmissorVirtual\Solicitacao;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Configurações › Emissor Virtual: o que é do escritório (organização cliente da plataforma).
 * O número de atendimento, o nome nas mensagens e a visão de todas as empresas clientes e seus números autorizados.
 */
class EmissorVirtualEscritorio extends Component
{
    protected $layout = 'components.layouts.app';

    #[Locked]
    public ?string $qrcode = null;

    public string $nomeAtendimento = '';

    public string $mensagemSaudacao = '';

    public string $mensagemAbertura = '';

    #[Url(as: 'numero')]
    public string $buscaNumero = '';

    public string $novaEmpresa = '';

    /** Vale para a abertura e para cada ação: permissões retiradas com a tela aberta já bloqueiam. */
    public function boot(): void
    {
        abort_unless(AutorizacaoEmissorVirtual::moduloHabilitado(), 404);
        abort_unless(app(CanalEmissorVirtual::class)->podeAdministrar(), 403);
    }

    public function mount(): void
    {
        $preferencias = app(EscritorioEmissorVirtual::class)->preferencias();
        $this->nomeAtendimento = $preferencias['nome_atendimento'];
        $this->mensagemSaudacao = $preferencias['mensagem_saudacao'];
        $this->mensagemAbertura = $preferencias['mensagem_abertura'];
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
        try {
            if (app(CanalEmissorVirtual::class)->atualizarEstado()?->conectado()) {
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
            session()->flash('ev_escritorio', 'Número desconectado. O atendimento fica parado até uma nova conexão.');
        } catch (\RuntimeException $e) {
            $this->addError('canal', $e->getMessage());
        }
    }

    public function salvarNome(): void
    {
        $this->resetErrorBag();
        try {
            app(EscritorioEmissorVirtual::class)->salvarNome($this->nomeAtendimento);
            session()->flash('ev_escritorio', 'Nome do atendimento salvo.');
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
        }
    }

    public function salvarMensagens(): void
    {
        $this->resetErrorBag();
        try {
            app(EscritorioEmissorVirtual::class)->salvarMensagens($this->mensagemSaudacao, $this->mensagemAbertura);
            session()->flash('ev_escritorio', 'Mensagens do atendimento salvas.');
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
        }
    }

    public function restaurarSaudacao(): void
    {
        $this->mensagemSaudacao = EscritorioEmissorVirtual::SAUDACAO_PADRAO;
    }

    /** Prévia com os dados do escritório e um nome de exemplo, sem salvar. */
    private function previa(string $modelo): string
    {
        return trim((string) preg_replace('/[ \t]*,[ \t]*([!.?])/u', '$1', strtr($modelo, [
            '{escritorio}' => EscritorioEmissorVirtual::nomeAtendimento((int) \App\Services\OperadoraContext::requireId()), '{nome}' => 'Ana',
        ])));
    }

    public function revogarEmTodas(int $remetenteId): void
    {
        $total = app(EscritorioEmissorVirtual::class)->revogarEmTodas($remetenteId);
        session()->flash('ev_escritorio', $total > 1 ? "Número revogado em {$total} empresas." : 'Número revogado.');
    }

    /** Abre a configuração da empresa já selecionada; o acesso é conferido de novo na tela de destino. */
    public function configurarEmpresa(int $empresaId)
    {
        return $this->redirectRoute('nfse.emissor-virtual.configuracao', ['empresa' => $empresaId], navigate: false);
    }

    public function adicionarEmpresa()
    {
        if (! ctype_digit($this->novaEmpresa)) {
            $this->addError('novaEmpresa', 'Selecione a empresa.');

            return null;
        }

        return $this->configurarEmpresa((int) $this->novaEmpresa);
    }

    public function render()
    {
        $escritorio = app(EscritorioEmissorVirtual::class);
        $canais = app(CanalEmissorVirtual::class);
        $empresas = $escritorio->empresas();

        return view('livewire.nfse.emissor-virtual-escritorio', [
            'canal' => $canais->atual(),
            'plataforma' => $escritorio->situacaoPlataforma(),
            'nomePadrao' => EscritorioEmissorVirtual::nomeAtendimento((int) \App\Services\OperadoraContext::requireId()),
            'empresas' => $empresas,
            'disponiveis' => $escritorio->empresasDisponiveis($empresas),
            'numeros' => $escritorio->numerosAutorizados($this->buscaNumero),
            'atencao' => Solicitacao::query()->where('simulacao', false)->whereIn('estado', EmissorVirtual::ATENCAO)
                ->whereNull('dados->tratada')->count(),
            'formatarNumero' => fn ($n) => NumeroWhatsapp::formatar($n),
            'previaSaudacao' => $this->previa(trim($this->mensagemSaudacao) !== '' ? $this->mensagemSaudacao : EscritorioEmissorVirtual::SAUDACAO_PADRAO),
            'previaAbertura' => trim($this->mensagemAbertura) !== '' ? $this->previa($this->mensagemAbertura) : '',
            'tamanhoMensagem' => EscritorioEmissorVirtual::TAMANHO_MENSAGEM,
        ])->layout($this->layout);
    }
}
