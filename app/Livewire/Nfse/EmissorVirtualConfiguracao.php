<?php

namespace App\Livewire\Nfse;

use App\Models\EmissorVirtual\Remetente;
use App\Models\Nfse\Servico;
use App\Services\EmissorVirtual\AssistenteConfiguracaoEmissorVirtual;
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

    public string $mensagemSimulada = '';

    #[Locked]
    public array $simulacao = [];

    /** Sugestão do assistente (IA ou cadastro), exibida para revisão antes de ir ao formulário. */
    #[Locked]
    public ?array $sugestao = null;

    #[Locked]
    public bool $modalCopia = false;

    public string $copiarDe = '';

    #[Locked]
    public ?array $previaCopia = null;

    /** Origem do que foi adotado no formulário; gravada pelo servidor ao salvar. */
    #[Locked]
    public ?array $origemAdotada = null;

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
        // Vindo da tela do escritório (?empresa=), a empresa passa a ser a selecionada, como no seletor do topo.
        $escolhida = request()->integer('empresa');
        if ($id = $escolhida ?: session('empresa_selecionada_id')) {
            try {
                $empresa = $servico->empresa((int) $id);
            } catch (\Illuminate\Validation\ValidationException) {
                abort(404);
            }
            if ($escolhida) {
                session(['empresa_selecionada_id' => $empresa->id]);
            }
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
        $this->origemAdotada = ['tipo' => 'modelo'];
        session()->flash('ev_config_mensagem', 'Modelo aplicado. Revise o texto e os apelidos antes de salvar.');
    }

    public function sugerir(): void
    {
        $servico = app(ConfiguracaoEmissorVirtual::class);
        try {
            $this->sugestao = app(AssistenteConfiguracaoEmissorVirtual::class)
                ->sugerir($servico->empresa($this->empresaId), (array) ($this->form['servicos_permitidos'] ?? []));
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->setErrorBag($e->errors());
        }
    }

    public function fecharSugestao(): void
    {
        $this->sugestao = null;
    }

    public function usarSugestao(): void
    {
        if (! $this->sugestao) {
            return;
        }
        if (! empty($this->sugestao['contexto'])) {
            $this->form['contexto'] = (string) $this->sugestao['contexto'];
        }
        $this->adicionarApelidos((array) $this->sugestao['aliases']);
        $this->origemAdotada = ['tipo' => $this->sugestao['origem'] === 'ia' ? 'ia' : 'cadastro'];
        $this->sugestao = null;
        session()->flash('ev_config_mensagem', 'Sugestão aplicada ao formulário. Revise e salve para valer.');
    }

    public function abrirCopia(): void
    {
        $this->resetValidation();
        $this->copiarDe = '';
        $this->previaCopia = null;
        $this->modalCopia = true;
    }

    public function fecharCopia(): void
    {
        $this->modalCopia = false;
        $this->previaCopia = null;
    }

    public function updatedCopiarDe(): void
    {
        $this->previaCopia = null;
        if (! ctype_digit($this->copiarDe)) {
            return;
        }
        $servico = app(ConfiguracaoEmissorVirtual::class);
        try {
            $this->previaCopia = app(AssistenteConfiguracaoEmissorVirtual::class)
                ->previaCopia($servico->empresa($this->empresaId), (int) $this->copiarDe, $this->form);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->setErrorBag($e->errors());
        }
    }

    public function aplicarCopia(): void
    {
        if (! $this->previaCopia) {
            return;
        }
        foreach ($this->previaCopia['campos'] as $item) {
            if (array_key_exists($item['campo'], AssistenteConfiguracaoEmissorVirtual::CAMPOS_COPIAVEIS)) {
                $this->form[$item['campo']] = is_bool($item['novo']) ? $item['novo'] : (string) $item['novo'];
            }
        }
        $this->adicionarApelidos($this->previaCopia['aliases']);
        $origem = $this->previaCopia['origem'];
        $this->origemAdotada = ['tipo' => 'copia', 'empresa_id' => (int) $origem['empresa_id'], 'versao' => (int) $origem['versao']];
        $this->fecharCopia();
        session()->flash('ev_config_mensagem', 'Preferências de '.$origem['nome'].' aplicadas ao formulário. Revise e salve para valer.');
    }

    public function enviarTeste(int $remetenteId): void
    {
        $servico = app(ConfiguracaoEmissorVirtual::class);
        try {
            app(AssistenteConfiguracaoEmissorVirtual::class)->enviarTeste($servico->empresa($this->empresaId), $remetenteId);
            session()->flash('ev_config_mensagem', 'Mensagem de teste enviada. Confira no celular autorizado.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->setErrorBag($e->errors());
        }
    }

    /** @param list<array{alias: string, servico_id: int}> $aliases */
    private function adicionarApelidos(array $aliases): void
    {
        $existentes = array_map(fn ($a) => mb_strtolower(trim((string) $a['alias'])), $this->form['aliases_servicos'] ?? []);
        foreach ($aliases as $a) {
            $alias = mb_strtolower(trim((string) $a['alias']));
            if ($alias !== '' && ! in_array($alias, $existentes, true)) {
                $this->form['aliases_servicos'][] = ['alias' => $alias, 'servico_id' => (string) $a['servico_id']];
                $existentes[] = $alias;
                // O serviço do apelido precisa estar entre os permitidos.
                if (! in_array((string) $a['servico_id'], $this->form['servicos_permitidos'] ?? [], true)) {
                    $this->form['servicos_permitidos'][] = (string) $a['servico_id'];
                }
            }
        }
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
            app(ConfiguracaoEmissorVirtual::class)->salvar($this->empresaId, $dados, $this->versao, $this->origemAdotada);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['form.'.$k => $m])->all());

            return;
        }
        $this->origemAdotada = null;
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
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['remetente.'.$k => $m])->all());

            return;
        }
        $this->modalRemetente = false;
        session()->flash('ev_config_mensagem', 'Número autorizado.');
    }

    public function definirCancelamentoRemetente(int $id, bool $permitir): void
    {
        $this->resetErrorBag('cancelamentoRemetente');
        app(ConfiguracaoEmissorVirtual::class)->definirCancelamentoRemetente($this->empresaId, $id, $permitir);
        session()->flash('ev_config_mensagem', $permitir
            ? 'Cancelamento pelo WhatsApp liberado para este número.'
            : 'Cancelamento pelo WhatsApp retirado deste número.');
    }

    public function revogarRemetente(int $id): void
    {
        app(ConfiguracaoEmissorVirtual::class)->revogarRemetente($this->empresaId, $id);
        session()->flash('ev_config_mensagem', 'Autorização revogada.');
    }

    public function simular(): void
    {
        $texto = trim($this->mensagemSimulada);
        if ($texto === '' || mb_strlen($texto) > 2000) {
            $this->addError('mensagemSimulada', 'Digite uma mensagem de até 2.000 caracteres.');

            return;
        }
        $servico = app(ConfiguracaoEmissorVirtual::class);
        $empresa = $servico->empresa($this->empresaId);
        $config = $servico->obter($empresa);
        if (! $config->exists) {
            $this->addError('mensagemSimulada', 'Salve a configuração antes de simular.');

            return;
        }
        $resultado = app(\App\Services\EmissorVirtual\ConversaEmissorVirtual::class)->simular($empresa, (int) auth()->id(), $texto);
        $solicitacao = $resultado['solicitacao'];
        $this->simulacao[] = ['de' => 'solicitante', 'texto' => $texto];
        foreach ($resultado['respostas'] as $resposta) {
            $this->simulacao[] = ['de' => 'emissor', 'texto' => $resposta];
        }
        if ($solicitacao) {
            $this->simulacao[] = ['de' => 'dados', 'texto' => $this->descreverOrigens((array) $solicitacao->dados)];
            if ($solicitacao->resumo_hash) {
                $servico->registrarSimulacao($empresa, (int) $config->versao);
            }
        }
        $this->simulacao[] = ['de' => 'diagnostico', 'texto' => $this->descreverDiagnostico($resultado['diagnostico'])];
        $this->mensagemSimulada = '';
    }

    public function novaSimulacao(): void
    {
        $servico = app(ConfiguracaoEmissorVirtual::class);
        app(\App\Services\EmissorVirtual\ConversaEmissorVirtual::class)->encerrarSimulacoes($servico->empresa($this->empresaId), (int) auth()->id());
        $this->simulacao = [];
    }

    private function descreverDiagnostico(array $dados): string
    {
        $intencoes = [
            'emissao' => 'Pedido de nota / complemento', 'saudacao' => 'Cumprimento', 'ajuda' => 'Ajuda',
            'humano' => 'Atendimento humano', 'situacao' => 'Situação do pedido', 'consulta_notas' => 'Consulta de notas',
            'consulta_periodo' => 'Período não reconhecido', 'pdf' => 'Pedido de PDF', 'reenviar' => 'Reenvio de PDF',
            'confirmar' => 'Confirmação expressa', 'confirmacao_informal' => 'Confirmação informal',
            'cancelar' => 'Desistência', 'cancelar_nota' => 'Pedido de cancelamento fiscal',
            'cancelar_ambiguo' => 'Cancelamento ambíguo', 'motivo_cancelamento' => 'Motivo de cancelamento',
            'continuar' => 'Retomada', 'voltar' => 'Retorno à etapa anterior', 'trocar_empresa' => 'Troca de empresa',
            'despedida' => 'Despedida', 'fora_do_assunto' => 'Assunto não reconhecido', 'mensagem_nao_lida' => 'Mensagem não lida',
        ];
        $ia = [
            'nao_avaliada' => 'Não avaliada', 'desligada' => 'Desativada para o escritório', 'arquivo' => 'Arquivo tratado à parte',
            'sem_texto' => 'Sem texto', 'escolha_empresa' => 'Escolha de empresa por regra', 'sem_atendimento' => 'Sem atendimento',
            'indisponivel' => 'Indisponível', 'atalho' => 'Atalho por regra, sem chamada', 'mensagem_longa' => 'Mensagem acima do limite',
            'limite_atendimento' => 'Limite de chamadas do atendimento', 'limite' => 'Limite diário atingido',
            'falha_ou_sem_resposta' => 'Sem resposta válida; regras mantidas', 'regras_prevaleceram' => 'Regras prevaleceram', 'arquivo_recusado' => 'Arquivo sem dados seguros para o pedido',
            'aplicada' => 'Decisão da IA aplicada', 'sombra' => 'Modo sombra: sugestão não aplicada', 'nao_utilizada' => 'Não utilizada', 'retornou_dados' => 'Retornou dados',
        ];
        $estados = \App\Models\EmissorVirtual\Solicitacao::ROTULOS + ['simulacao_confirmada' => 'Confirmação simulada; nenhuma nota emitida'];
        $linhas = [
            'Intenção reconhecida: '.($intencoes[$dados['intencao'] ?? ''] ?? 'Sem intenção identificada'),
            'Intenção pelas regras: '.($intencoes[$dados['intencao_regra'] ?? ''] ?? 'Sem intenção específica'),
            'Estado: '.($estados[$dados['estado'] ?? ''] ?? 'Sem pedido em andamento'),
            'Pendência: '.($dados['pendencia'] ?? 'Nenhuma'),
            'IA (decisão): '.($ia[$dados['ia_decisao'] ?? ''] ?? 'Não avaliada'),
            'IA (extração de texto): '.($ia[$dados['ia_extracao'] ?? ''] ?? 'Não utilizada'),
        ];
        if (isset($dados['caminho_ia'])) {
            $linhas[] = 'Caminho sugerido: '.str_replace('_', ' ', $dados['caminho_ia']).' (confiança '.($dados['confianca_ia'] ?? 'não informada').')';
        }

        if (isset($dados['comparacao_ia'])) {
            $linhas[] = 'Caminho pelas regras: '.($intencoes[$dados['caminho_regra'] ?? ''] ?? 'Não identificado');
            $linhas[] = $dados['comparacao_ia'] === 'divergem' ? 'Comparação: caminhos divergentes' : 'Comparação: caminhos concordantes';
        }
        if (! empty($dados['resposta'])) {
            $linhas[] = 'Resposta: '.$dados['resposta'];
        }
        if (! empty($dados['endereco'])) {
            $exigencia = ['obrigatorio' => 'obrigatório', 'dispensavel' => 'dispensável', 'indeterminado' => 'indeterminado (pedido por segurança)'];
            $motivos = $dados['endereco_motivos'] ?? [];
            $linhas[] = 'Endereço do cliente: '.($exigencia[$dados['endereco']] ?? $dados['endereco'])
                .($motivos ? ' — '.\App\Services\Nfse\ExigenciaEnderecoTomadorNfse::descreverMotivos(['motivos' => $motivos]) : '');
        }
        if (array_key_exists('chamadas', $dados)) {
            $numero = fn ($v) => number_format((int) $v, 0, ',', '.');
            $chamadas = array_map(fn ($c) => '  • '.implode(' · ', array_filter([
                $c['modalidade'] ?? null, $c['modelo'] ?? $c['provedor'] ?? null, $c['status'] ?? null,
                isset($c['unidades_entrada']) ? $numero($c['unidades_entrada']).' entrada / '.$numero($c['unidades_saida'] ?? 0).' saída' : null,
                isset($c['latencia_ms']) ? $numero($c['latencia_ms']).' ms' : null,
            ])), $dados['chamadas']);
            $linhas[] = 'Chamadas de IA nesta mensagem: '.($chamadas ? count($chamadas)."\n".implode("\n", $chamadas) : 'nenhuma');
            $linhas[] = 'Uso de IA hoje no escritório: '.$dados['consumo_dia'].' de '.$dados['limite_dia'].' chamadas';
        }

        return implode("\n", $linhas);
    }

    private function descreverOrigens(array $dados): string
    {
        $rotulos = ['documento' => 'CPF/CNPJ', 'valor' => 'valor', 'servico_id' => 'serviço', 'tomador_id' => 'tomador', 'nome' => 'nome',
            'nome_busca' => 'nome pesquisado', 'complemento' => 'complemento', 'endereco' => 'endereço', 'email' => 'e-mail', 'referencia' => 'mês de referência'];
        $origens = ['mensagem' => 'mensagem', 'ia' => 'leitura inteligente', 'padrao' => 'padrão da empresa', 'escolha' => 'escolha', 'documento_enviado' => 'documento enviado'];
        $partes = [];
        foreach ((array) ($dados['origens'] ?? []) as $campo => $origem) {
            $partes[] = ($rotulos[$campo] ?? $campo).': '.($origens[$origem] ?? $origem);
        }

        return $partes ? 'Origem dos dados — '.implode(' · ', $partes) : 'Nenhum dado identificado ainda.';
    }

    /** Como o atendimento vai entender os pedidos com o formulário atual, sem expor instruções internas. */
    private function previaEntendimento($servicos): array
    {
        $nomes = $servicos->keyBy(fn ($s) => (string) $s->id);
        $permitidos = collect($this->form['servicos_permitidos'] ?? [])->map(fn ($id) => $nomes[(string) $id]->nome ?? null)->filter();
        $padrao = $nomes[(string) ($this->form['servico_padrao_id'] ?? '')]->nome ?? null;
        $apelidos = collect($this->form['aliases_servicos'] ?? [])->filter(fn ($a) => trim((string) $a['alias']) !== '' && isset($nomes[(string) $a['servico_id']]))
            ->map(fn ($a) => '"'.trim($a['alias']).'" → '.$nomes[(string) $a['servico_id']]->nome);
        $midias = collect(['aceita_audio' => 'áudio', 'aceita_imagem' => 'foto de documento', 'aceita_pdf' => 'PDF e planilha'])->filter(fn ($r, $c) => ! empty($this->form[$c]));

        return array_values(array_filter([
            $permitidos->isNotEmpty() ? 'Serviços aceitos: '.$permitidos->implode(', ').'.' : 'Nenhum serviço permitido ainda.',
            $padrao ? "Sem serviço citado, usa {$padrao}." : 'Sem serviço citado, pergunta qual é.',
            $apelidos->isNotEmpty() ? 'Entende: '.$apelidos->take(8)->implode('; ').($apelidos->count() > 8 ? '…' : '').'.' : null,
            match ($this->form['complemento_descricao'] ?? 'nao') { 'obrigatorio' => 'Pede sempre o complemento da descrição.', 'opcional' => 'Usa o complemento quando a empresa informar.', default => null },
            $permitidos->isNotEmpty() && (\App\Services\EmissorVirtual\ReferenciaDescricao::usaReferencia((string) ($this->form['descricao_padrao'] ?? ''))
                || collect($this->form['servicos_permitidos'] ?? [])->contains(fn ($id) => \App\Services\EmissorVirtual\ReferenciaDescricao::usaReferencia((string) ($nomes[(string) $id]->descricao ?? ''))))
                ? 'Mês de {mes}/{ano} na descrição: pedido do dia 20 ao fim do mês usa o próprio mês; do dia 1 ao 15, o mês anterior; do 16 ao 19, pergunta. A competência é a data do pedido.' : null,
            ! empty($this->form['permite_cadastro_tomador']) ? 'Cadastra tomador novo pela conversa.' : 'Tomador sem cadastro vira pendência no escritório.',
            'Lê texto'.($midias->isNotEmpty() ? ', '.$midias->implode(', ') : '').'.',
            ($this->form['teto_valor'] ?? '') !== '' ? 'Acima de R$ '.number_format((float) $this->form['teto_valor'], 2, ',', '.').' vira pendência.' : null,
            'Sempre mostra o resumo e só segue com SIM.',
        ]));
    }

    public function render()
    {
        $servico = app(ConfiguracaoEmissorVirtual::class);
        $empresa = $this->empresaId ? $servico->empresa($this->empresaId) : null;
        $config = $empresa ? $servico->obter($empresa) : null;
        $assistente = app(AssistenteConfiguracaoEmissorVirtual::class);
        $servicos = $empresa ? Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'codigo', 'descricao']) : collect();

        return view('livewire.nfse.emissor-virtual-configuracao', [
            'empresa' => $empresa,
            'config' => $config,
            'prontidao' => $empresa ? $servico->prontidao($empresa) : [],
            'servicos' => $servicos,
            'etapas' => $empresa ? $assistente->etapas($empresa) : null,
            'origensCopia' => $empresa && $this->modalCopia ? $assistente->origensParaCopia($empresa) : collect(),
            'entendimento' => $empresa ? $this->previaEntendimento($servicos) : [],
            'iaDisponivel' => app(\App\Services\EmissorVirtual\ClienteIaEmissorVirtual::class)->disponivel(),
            'responsaveis' => $empresa ? $servico->responsaveisDisponiveis($empresa) : collect(),
            'remetentes' => $empresa ? Remetente::daEmpresa($empresa)->with('responsavel:id,name')->orderByDesc('ativo')->orderBy('nome')->get() : collect(),
            'modelos' => (array) config('emissor_virtual.modelos'),
            'formatarNumero' => fn ($n) => NumeroWhatsapp::formatar($n),
        ])->layout($this->layout);
    }
}
