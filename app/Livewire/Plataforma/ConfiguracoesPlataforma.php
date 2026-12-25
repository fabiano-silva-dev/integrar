<?php

namespace App\Livewire\Plataforma;

use App\Models\EmissorVirtual\Liberacao;
use App\Models\EmpresasOperadora;
use App\Services\Documentos\TestarCredencialIaDocumentoService;
use App\Services\EmissorVirtual\CanalEmissorVirtual;
use App\Services\EmissorVirtual\LiberacaoEmissorVirtual;
use Livewire\Attributes\Locked;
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

    #[Locked]
    public ?int $escritorioId = null;

    public string $modoEscritorio = 'desligado';

    public string $iaCaminhoEscritorio = 'desligada';

    public string $limiteIaEscritorio = '';

    public bool $editandoUrl = false;

    public string $urlWebhook = '';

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

    public function abrirEscritorio(int $id): void
    {
        $this->autorizar();
        $operadora = EmpresasOperadora::query()->findOrFail($id);
        $liberacao = Liberacao::query()->where('empresa_operadora_id', $operadora->id)->first();
        $this->resetValidation();
        $this->escritorioId = (int) $operadora->id;
        $this->modoEscritorio = LiberacaoEmissorVirtual::modo($operadora->id);
        $this->iaCaminhoEscritorio = LiberacaoEmissorVirtual::iaCaminho($operadora->id);
        $this->limiteIaEscritorio = (string) ($liberacao?->limite_ia_diario ?? '');
    }

    public function fecharEscritorio(): void
    {
        $this->escritorioId = null;
        $this->resetValidation();
    }

    public function salvarEscritorio(): void
    {
        $this->autorizar();
        $this->limparAvisos();
        $operadora = EmpresasOperadora::query()->findOrFail((int) $this->escritorioId);
        $this->validate([
            'modoEscritorio' => 'required|in:'.implode(',', array_keys(LiberacaoEmissorVirtual::MODOS)),
            'limiteIaEscritorio' => 'nullable|integer|min:1|max:100000',
            'iaCaminhoEscritorio' => 'required|in:'.implode(',', array_keys(LiberacaoEmissorVirtual::IA_CAMINHO)),
        ], [], ['modoEscritorio' => 'situação', 'limiteIaEscritorio' => 'limite diário de IA', 'iaCaminhoEscritorio' => 'IA decide o caminho']);
        LiberacaoEmissorVirtual::definir((int) $operadora->id, $this->modoEscritorio,
            $this->limiteIaEscritorio !== '' ? (int) $this->limiteIaEscritorio : null, auth()->id(), $this->iaCaminhoEscritorio);
        $this->mensagem = 'Emissor Virtual de '.($operadora->nome_fantasia ?: $operadora->razao_social).': '
            .LiberacaoEmissorVirtual::MODOS[$this->modoEscritorio].'. IA: '.LiberacaoEmissorVirtual::IA_CAMINHO[$this->iaCaminhoEscritorio].'.';
        $this->fecharEscritorio();
    }

    public function abrirUrl(CredenciaisPlataforma $credenciais): void
    {
        $this->autorizar();
        $this->resetValidation();
        $definida = $credenciais->valor(CredenciaisPlataforma::WEBHOOK_URL);
        $this->urlWebhook = $definida;
        $this->editandoUrl = true;
    }

    public function fecharUrl(): void
    {
        $this->editandoUrl = false;
        $this->resetValidation();
    }

    public function salvarUrl(CredenciaisPlataforma $credenciais, CanalEmissorVirtual $canais): void
    {
        $this->autorizar();
        $this->limparAvisos();
        $this->validate(['urlWebhook' => 'nullable|string|max:500'], [], ['urlWebhook' => 'endereço']);
        try {
            $credenciais->definirUrlWebhook($this->urlWebhook, auth()->id());
        } catch (\InvalidArgumentException $e) {
            $this->addError('urlWebhook', $e->getMessage());

            return;
        }
        $this->fecharUrl();
        $resultado = $canais->reaplicarWebhooks();
        if ($resultado['falhas'] > 0) {
            $this->erro = "Endereço salvo, mas {$resultado['falhas']} número(s) de atendimento não foram reconfigurados. Reconecte esses números no Emissor Virtual.";

            return;
        }
        $this->mensagem = 'Endereço de recebimento salvo'.($resultado['atualizados'] > 0 ? " e aplicado a {$resultado['atualizados']} número(s) de atendimento." : '.');
    }

    public function render(CredenciaisPlataforma $credenciais)
    {
        $situacao = $credenciais->situacao();

        return view('livewire.plataforma.configuracoes-plataforma', [
            'chavesIa' => array_intersect_key($situacao, CredenciaisPlataforma::CHAVES_IA),
            'webhook' => $situacao[CredenciaisPlataforma::WEBHOOK],
            'webhookUrl' => $credenciais->urlWebhook(),
            'webhookUrlPadrao' => $credenciais->valor(CredenciaisPlataforma::WEBHOOK_URL) === '',
            'escritorios' => EmpresasOperadora::query()->orderBy('razao_social')->get(['id', 'razao_social', 'nome_fantasia', 'ativo']),
            'liberacoes' => Liberacao::query()->with('autor:id,name')->get()->keyBy('empresa_operadora_id'),
            'modos' => LiberacaoEmissorVirtual::MODOS,
            'modosIa' => LiberacaoEmissorVirtual::IA_CAMINHO,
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
