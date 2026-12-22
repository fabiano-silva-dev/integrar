<?php

namespace App\Livewire\Nfse;

use App\Models\EmissorVirtual\Remetente;
use App\Models\Nfse\Servico;
use App\Services\EmissorVirtual\ConfiguracaoEmissorVirtual;
use App\Services\EmissorVirtual\NumeroWhatsapp;
use Livewire\Attributes\Locked;
use Livewire\Component;

class EmissorVirtualConfiguracao extends Component
{
    protected $layout = 'components.layouts.app';

    #[Locked]
    public ?int $empresaId = null;

    #[Locked]
    public ?int $versao = null;

    public array $form = [];

    #[Locked]
    public bool $modalRemetente = false;

    public array $remetente = ['numero' => '', 'nome' => '', 'responsavel_id' => ''];

    public function hydrate(): void
    {
        if ($this->empresaId) {
            app(ConfiguracaoEmissorVirtual::class)->empresa($this->empresaId);
        }
    }

    public function mount(): void
    {
        abort_unless(\App\Services\EmissorVirtual\AutorizacaoEmissorVirtual::moduloHabilitado(), 404);
        $servico = app(ConfiguracaoEmissorVirtual::class);
        abort_unless($servico->podeAdministrar(), 403);
        if ($id = session('empresa_selecionada_id')) {
            $empresa = $servico->empresa((int) $id);
            $this->empresaId = $empresa->id;
            $this->carregar();
        }
    }

    private function carregar(): void
    {
        $servico = app(ConfiguracaoEmissorVirtual::class);
        $config = $servico->obter($servico->empresa($this->empresaId));
        $this->versao = $config->exists ? (int) $config->versao : null;
        $this->form = [
            'nome_atendimento' => (string) $config->nome_atendimento,
            'contexto' => (string) $config->contexto,
            'modelo_segmento' => (string) $config->modelo_segmento,
            'servicos_permitidos' => array_map('strval', $config->idsServicosPermitidos()),
            'servico_padrao_id' => (string) $config->servico_padrao_id,
            'aliases_servicos' => array_map(fn ($a) => ['alias' => (string) $a['alias'], 'servico_id' => (string) $a['servico_id']], (array) $config->aliases_servicos),
            'descricao_padrao' => (string) $config->descricao_padrao,
            'complemento_descricao' => $config->complemento_descricao ?: 'nao',
            'permite_cadastro_tomador' => (bool) $config->permite_cadastro_tomador,
            'enviar_pdf_whatsapp' => (bool) ($config->enviar_pdf_whatsapp ?? true),
            'enviar_email_tomador' => (bool) $config->enviar_email_tomador,
            'aceita_audio' => (bool) $config->aceita_audio,
            'aceita_imagem' => (bool) $config->aceita_imagem,
            'aceita_pdf' => (bool) $config->aceita_pdf,
            'teto_valor' => $config->teto_valor !== null ? (string) $config->teto_valor : '',
            'limite_ia_diario' => (string) $config->limite_ia_diario,
            'responsavel_id' => (string) $config->responsavel_id,
        ];
    }

    public function aplicarModelo(): void
    {
        $chave = (string) ($this->form['modelo_segmento'] ?? '');
        $modelo = config("emissor_virtual.modelos.$chave");
        if (! is_array($modelo)) {
            $this->addError('form.modelo_segmento', 'Selecione um modelo.');

            return;
        }
        $destino = (string) ($this->form['servico_padrao_id'] ?: ($this->form['servicos_permitidos'][0] ?? ''));
        $existentes = array_column($this->form['aliases_servicos'], 'alias');
        $this->form['contexto'] = $modelo['contexto'];
        foreach ($modelo['aliases'] as $alias) {
            if (! in_array($alias, $existentes, true)) {
                $this->form['aliases_servicos'][] = ['alias' => $alias, 'servico_id' => $destino];
            }
        }
        session()->flash('ev_config_mensagem', 'Modelo aplicado. Revise o texto e os apelidos antes de salvar.');
    }

    public function adicionarAlias(): void
    {
        $this->form['aliases_servicos'][] = ['alias' => '', 'servico_id' => (string) ($this->form['servico_padrao_id'] ?? '')];
    }

    public function removerAlias(int $indice): void
    {
        unset($this->form['aliases_servicos'][$indice]);
        $this->form['aliases_servicos'] = array_values($this->form['aliases_servicos']);
    }

    public function salvar(): void
    {
        $dados = $this->form;
        foreach (['permite_cadastro_tomador', 'enviar_pdf_whatsapp', 'enviar_email_tomador', 'aceita_audio', 'aceita_imagem', 'aceita_pdf'] as $campo) {
            $dados[$campo] = (bool) ($dados[$campo] ?? false);
        }
        $dados['modelo_segmento'] = ($dados['modelo_segmento'] ?? '') ?: null;
        $dados['teto_valor'] = (string) ($dados['teto_valor'] ?? '') === '' ? null : (string) $dados['teto_valor'];
        try {
            app(ConfiguracaoEmissorVirtual::class)->salvar($this->empresaId, $dados, $this->versao);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['form.'.$k => $m]));

            return;
        }
        $this->carregar();
        session()->flash('ev_config_mensagem', 'Configuração salva.');
    }

    public function ativar(): void
    {
        app(ConfiguracaoEmissorVirtual::class)->ativar($this->empresaId);
        session()->flash('ev_config_mensagem', 'Emissor Virtual ativado para esta empresa.');
    }

    public function suspender(): void
    {
        app(ConfiguracaoEmissorVirtual::class)->suspender($this->empresaId);
        session()->flash('ev_config_mensagem', 'Atendimento suspenso. Novas solicitações não serão atendidas.');
    }

    public function abrirRemetente(): void
    {
        $this->resetValidation();
        $this->remetente = ['numero' => '', 'nome' => '', 'responsavel_id' => (string) ($this->form['responsavel_id'] ?? '')];
        $this->modalRemetente = true;
    }

    public function fecharRemetente(): void
    {
        $this->modalRemetente = false;
        $this->resetValidation();
    }

    public function salvarRemetente(): void
    {
        try {
            app(ConfiguracaoEmissorVirtual::class)->adicionarRemetente($this->empresaId, (string) $this->remetente['numero'],
                (string) $this->remetente['nome'], (int) $this->remetente['responsavel_id']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['remetente.'.$k => $m]));

            return;
        }
        $this->modalRemetente = false;
        session()->flash('ev_config_mensagem', 'Número autorizado.');
    }

    public function revogarRemetente(int $id): void
    {
        app(ConfiguracaoEmissorVirtual::class)->revogarRemetente($this->empresaId, $id);
        session()->flash('ev_config_mensagem', 'Autorização revogada.');
    }

    public function render()
    {
        $servico = app(ConfiguracaoEmissorVirtual::class);
        $empresa = $this->empresaId ? $servico->empresa($this->empresaId) : null;
        $config = $empresa ? $servico->obter($empresa) : null;

        return view('livewire.nfse.emissor-virtual-configuracao', [
            'empresa' => $empresa,
            'config' => $config,
            'prontidao' => $empresa ? $servico->prontidao($empresa) : [],
            'servicos' => $empresa ? Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'codigo']) : collect(),
            'responsaveis' => $empresa ? $servico->responsaveisDisponiveis($empresa) : collect(),
            'remetentes' => $empresa ? Remetente::daEmpresa($empresa)->with('responsavel:id,name')->orderByDesc('ativo')->orderBy('nome')->get() : collect(),
            'modelos' => (array) config('emissor_virtual.modelos'),
            'formatarNumero' => fn ($n) => NumeroWhatsapp::formatar($n),
        ])->layout($this->layout);
    }
}
