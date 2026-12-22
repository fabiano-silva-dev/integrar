<?php

namespace App\Livewire\Plataforma;

use App\Services\Documentos\TestarCredencialIaDocumentoService;
use App\Services\EmissorVirtual\CanalEmissorVirtual;
use App\Services\Plataforma\CredenciaisPlataforma;
use Livewire\Component;

/** Informações gerais da plataforma: chaves de serviços pagos pela plataforma, trocadas ou revogadas aqui. */
class ConfiguracoesPlataforma extends Component
{
    public ?string $editando = null;

    public string $novaChave = '';

    /** @var array<string, array{ok: bool, mensagem: string}> */
    public array $testes = [];

    public ?string $mensagem = null;

    public ?string $erro = null;

    public function mount(): void
    {
        $this->autorizar();
    }

    public function abrirTroca(string $chave): void
    {
        $this->autorizar();
        abort_unless(array_key_exists($chave, CredenciaisPlataforma::CHAVES_IA), 404);
        $this->resetValidation();
        $this->novaChave = '';
        $this->editando = $chave;
    }

    public function fecharTroca(): void
    {
        $this->editando = null;
        $this->novaChave = '';
        $this->resetValidation();
    }

    public function salvarChave(CredenciaisPlataforma $credenciais): void
    {
        $this->autorizar();
        $this->limparAvisos();
        $chave = (string) $this->editando;
        abort_unless(array_key_exists($chave, CredenciaisPlataforma::CHAVES_IA), 404);
        $this->validate(['novaChave' => 'required|string|min:10|max:500'], [], ['novaChave' => 'chave']);
        $credenciais->definir($chave, $this->novaChave, auth()->id());
        unset($this->testes[$chave]);
        $this->mensagem = 'Chave do '.CredenciaisPlataforma::CHAVES_IA[$chave].' salva. Ela já vale para as próximas leituras.';
        $this->fecharTroca();
    }

    public function revogar(string $chave, CredenciaisPlataforma $credenciais): void
    {
        $this->autorizar();
        $this->limparAvisos();
        abort_unless(array_key_exists($chave, CredenciaisPlataforma::CHAVES_IA), 404);
        $credenciais->revogar($chave, auth()->id());
        unset($this->testes[$chave]);
        $this->mensagem = 'Chave do '.CredenciaisPlataforma::CHAVES_IA[$chave].' revogada. Lembre-se de revogá-la também no painel do provedor.';
    }

    public function testar(string $chave, CredenciaisPlataforma $credenciais, TestarCredencialIaDocumentoService $teste): void
    {
        $this->autorizar();
        abort_unless(array_key_exists($chave, CredenciaisPlataforma::CHAVES_IA), 404);
        $provedor = substr($chave, strrpos($chave, '.') + 1);
        $valor = $credenciais->valor($chave);
        $this->testes[$chave] = $valor === ''
            ? ['ok' => false, 'mensagem' => 'Nenhuma chave cadastrada.']
            : $teste->testar($provedor, $valor);
    }

    /** Com $imediato (suspeita de vazamento), o segredo anterior deixa de valer na hora. */
    public function gerarNovoSegredo(CredenciaisPlataforma $credenciais, CanalEmissorVirtual $canais, bool $imediato = false): void
    {
        $this->autorizar();
        $this->limparAvisos();
        $credenciais->gerarNovoSegredoWebhook(auth()->id(), $imediato);
        $resultado = $canais->reaplicarWebhooks();
        $minutos = CredenciaisPlataforma::TOLERANCIA_SEGREDO_ANTERIOR_MINUTOS;
        if ($resultado['falhas'] > 0) {
            $this->erro = "Novo segredo gerado, mas {$resultado['falhas']} número(s) de atendimento não foram reconfigurados"
                .($imediato ? ' e deixaram de receber mensagens' : "; o segredo anterior ainda vale por {$minutos} minutos")
                .'. Gere de novo ou reconecte esses números no Emissor Virtual.';

            return;
        }
        $this->mensagem = $resultado['atualizados'] > 0
            ? "Novo segredo gerado e aplicado a {$resultado['atualizados']} número(s) de atendimento."
            : 'Novo segredo gerado. Ele será aplicado ao conectar um número de atendimento.';
    }

    public function render(CredenciaisPlataforma $credenciais)
    {
        $situacao = $credenciais->situacao();

        return view('livewire.plataforma.configuracoes-plataforma', [
            'chavesIa' => array_intersect_key($situacao, CredenciaisPlataforma::CHAVES_IA),
            'webhook' => $situacao[CredenciaisPlataforma::WEBHOOK],
            'webhookUrl' => (string) config('emissor_virtual.webhook_url'),
        ]);
    }

    private function autorizar(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
    }

    private function limparAvisos(): void
    {
        $this->mensagem = null;
        $this->erro = null;
    }
}
