<?php

namespace App\Livewire\Nfse;

use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Recorrencia;
use App\Models\Nfse\RecorrenciaReajuste;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Services\Nfse\AssistenteRecorrenciasNfse;
use App\Services\Nfse\ComboboxNfse;
use App\Services\Nfse\EmissaoLoteNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\RecorrenciasNfse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class Recorrencias extends Component
{
    use WithPagination;

    private const POR_PAGINA = 25;

    #[Locked]
    public int $empresaId;
    public string $mes = '';
    public string $aba = 'faturamento';
    public string $grupo = 'pendentes';
    public string $buscaFaturamento = '';
    /** Contratos marcados para emitir: ID => hash da linha que o usuário viu. */
    public array $selecionados = [];
    public array $form = [];
    public string $busca = '';
    public string $buscaTomador = '';
    public string $buscaServico = '';
    #[Locked]
    public bool $formularioAberto = false;
    public array $reajuste = [];
    #[Locked]
    public ?int $reajustando = null;
    #[Locked]
    public array $confirmacao = [];
    #[Locked]
    public array $acompanhamento = [];
    /** Ajuste da nota do mês: contrato em edição e o hash da linha quando o modal foi aberto. */
    #[Locked]
    public ?int $ajustando = null;
    #[Locked]
    public string $ajusteHash = '';
    public array $ajuste = [];
    /** Contrato cuja comparação com o acervo de notas está aberta. */
    #[Locked]
    public ?int $conferindoAcervo = null;
    #[Locked]
    public bool $assistenteAberto = false;
    /** Sugestões prontas que o acervo indica e ainda não viraram contrato (aviso proativo). */
    #[Locked]
    public array $sugestoesAcervo = ['quantidade' => 0, 'valor' => '0.00'];

    public function hydrate(): void
    {
        if ($this->empresaId) {
            app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        }
    }

    public function mount(int $empresaId, ?string $mesInicial = null, bool $abrirAssistente = false): void
    {
        $this->empresaId = app(PreparacaoNfse::class)->empresaEmissora($empresaId)->id;
        $this->mes = $mesInicial && $this->mesValido($mesInicial) ? $mesInicial : now()->format('Y-m');
        $this->preSelecionar();
        $this->atualizarSugestoesAcervo();
        if ($abrirAssistente) {
            $this->abrirAssistente();
        }
    }

    private function atualizarSugestoesAcervo(): void
    {
        $this->sugestoesAcervo = app(AssistenteRecorrenciasNfse::class)->resumo($this->empresaId);
    }

    private function mesValido(string $mes): bool
    {
        return (bool) preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $mes);
    }

    public function mudarAba(string $aba): void
    {
        abort_unless(in_array($aba, ['faturamento', 'contratos'], true), 404);
        $this->aba = $aba;
        $this->voltarListagem();
    }

    public function updatedMes(): void
    {
        if (! $this->mesValido($this->mes)) {
            $this->mes = now()->format('Y-m');
        }
        $this->voltarListagem();
        $this->resetPage('paginaFaturamento');
        $this->preSelecionar();
    }

    public function navegarMes(int $direcao): void
    {
        $this->mes = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $this->mes)->addMonthsNoOverflow($direcao <=> 0)->format('Y-m');
        $this->updatedMes();
    }


    public function updatedGrupo(): void
    {
        abort_unless($this->grupo === 'pendentes' || $this->grupo === 'todos' || array_key_exists($this->grupo, RecorrenciasNfse::GRUPOS), 422);
        $this->resetPage('paginaFaturamento');
    }

    public function updatedBuscaFaturamento(): void
    {
        $this->resetPage('paginaFaturamento');
    }

    public function updatedBusca(): void
    {
        $this->resetPage('paginaRecorrencias');
    }

    /** Lista do mês, ou [] quando a competência não pode ser exibida (ex.: acima do limite de contratos). */
    private function linhas(): array
    {
        try {
            return app(RecorrenciasNfse::class)->previa($this->empresaId, $this->mes)['linhas'];
        } catch (ValidationException) {
            return [];
        }
    }

    /** Ao abrir uma competência, tudo o que pode ser emitido já vem marcado; o usuário só desmarca. */
    private function preSelecionar(): void
    {
        $this->selecionados = collect($this->linhas())->where('grupo', 'emitir')->pluck('hash', 'id')->all();
    }

    /** Mantém só as marcações que continuam válidas depois de uma alteração na lista. */
    private function reconciliarSelecao(): void
    {
        $atuais = collect($this->linhas())->where('grupo', 'emitir')->pluck('hash', 'id');
        $this->selecionados = collect($this->selecionados)->filter(fn ($hash, $id) => $atuais->get($id) === $hash)->all();
    }

    public function alternarSelecao(int $id, string $hash): void
    {
        if (($this->selecionados[$id] ?? null) === $hash) {
            unset($this->selecionados[$id]);
            return;
        }
        $linha = collect($this->linhas())->firstWhere('id', $id);
        if ($linha && $linha['grupo'] === 'emitir' && hash_equals($linha['hash'], $hash)) {
            $this->selecionados[$id] = $hash;
        }
    }

    public function marcarTodos(): void
    {
        foreach ($this->filtrar($this->linhas()) as $linha) {
            if ($linha['grupo'] === 'emitir') {
                $this->selecionados[$linha['id']] = $linha['hash'];
            }
        }
    }

    public function desmarcarTodos(): void
    {
        $this->selecionados = [];
    }

    public function alternarTodas(): void
    {
        $aptas = array_filter($this->filtrar($this->linhas()), fn ($l) => $l['grupo'] === 'emitir');
        $todasMarcadas = $aptas !== [] && collect($aptas)->every(fn ($l) => ($this->selecionados[$l['id']] ?? null) === $l['hash']);
        foreach ($aptas as $linha) {
            if ($todasMarcadas) {
                unset($this->selecionados[$linha['id']]);
            } else {
                $this->selecionados[$linha['id']] = $linha['hash'];
            }
        }
    }

    private function filtrar(array $linhas): array
    {
        $grupos = match ($this->grupo) {
            'pendentes' => ['emitir', 'atencao'],
            'todos' => array_keys(RecorrenciasNfse::GRUPOS),
            default => [$this->grupo],
        };
        $termo = mb_strtolower(trim($this->buscaFaturamento));
        $digitos = preg_replace('/\D/', '', $termo);

        return array_values(array_filter($linhas, fn ($l) => in_array($l['grupo'], $grupos, true) && ($termo === ''
            || str_contains(mb_strtolower($l['tomador'].' '.$l['servico'].' '.$l['referencia']), $termo)
            || ($digitos !== '' && str_contains((string) $l['documento'], $digitos)))));
    }

    public function pausar(int $id, bool $pausada): void
    {
        app(RecorrenciasNfse::class)->pausar($this->empresaId, $id, $this->mes, $pausada);
        $this->reconciliarSelecao();
        session()->flash('nfse_rec_mensagem', $pausada ? 'Contrato pausado nesta competência.' : 'Contrato retomado nesta competência.');
    }

    private function linha(int $id): array
    {
        $linha = collect($this->linhas())->firstWhere('id', $id);
        abort_unless($linha !== null, 404);

        return $linha;
    }

    /** Depois de uma correção, o contrato que estava marcado continua marcado com a situação nova. */
    private function manterMarcacao(int $id, bool $marcar = false): void
    {
        $linha = collect($this->linhas())->firstWhere('id', $id);
        $estava = $marcar || array_key_exists($id, $this->selecionados);
        $this->reconciliarSelecao();
        if ($estava && $linha && $linha['grupo'] === 'emitir') {
            $this->selecionados[$id] = $linha['hash'];
        }
    }

    public function abrirAjuste(int $id): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
        $linha = $this->linha($id);
        abort_unless($linha['grupo'] === 'emitir' && in_array($linha['situacao'], ['pendente', 'rascunho'], true), 422);
        $this->voltarListagem();
        $this->ajustando = $id;
        $this->ajusteHash = $linha['hash'];
        $this->ajuste = ['escopo' => 'mes', 'valor' => (string) $linha['valor'], 'descricao' => (string) $linha['descricao'], 'data' => $linha['data']];
    }

    public function salvarAjuste(): void
    {
        abort_unless($this->ajustando, 422);
        $daquiEmDiante = ($this->ajuste['escopo'] ?? 'mes') === 'contrato';
        app(RecorrenciasNfse::class)->ajustarMes($this->empresaId, $this->mes, $this->ajustando, $this->ajusteHash,
            ['valor' => $this->ajuste['valor'] ?? '', 'descricao' => $this->ajuste['descricao'] ?? '', 'data' => $this->ajuste['data'] ?? ''], $daquiEmDiante);
        $id = $this->ajustando;
        $this->voltarListagem();
        $this->manterMarcacao($id);
        session()->flash('nfse_rec_mensagem', $daquiEmDiante ? 'Valor do contrato alterado a partir de '.$this->mesExibicao().'.' : 'Nota de '.$this->mesExibicao().' ajustada. O contrato não mudou.');
    }

    public function abrirAcervo(int $id): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir() && $this->linha($id)['acervo'] !== [], 422);
        $this->voltarListagem();
        $this->conferindoAcervo = $id;
    }

    public function decidirAcervo(string $decisao, ?int $documentoId = null): void
    {
        abort_unless($this->conferindoAcervo, 422);
        $id = $this->conferindoAcervo;
        try {
            app(RecorrenciasNfse::class)->conciliar($this->empresaId, $this->mes, $id, $this->linha($id)['hash'], $decisao, $documentoId);
        } catch (ValidationException $e) {
            $this->addError('acervo', (string) collect($e->errors())->flatten()->first());
            return;
        }
        $this->voltarListagem();
        $this->manterMarcacao($id, $decisao === \App\Models\Nfse\RecorrenciaConciliacao::LIBERADA);
        session()->flash('nfse_rec_mensagem', $decisao === \App\Models\Nfse\RecorrenciaConciliacao::LIBERADA
            ? 'Contrato liberado para emitir neste mês.' : 'Contrato marcado como faturado neste mês pela nota do acervo.');
    }

    public function desfazerAcervo(): void
    {
        abort_unless($this->conferindoAcervo, 422);
        $id = $this->conferindoAcervo;
        try {
            app(RecorrenciasNfse::class)->desfazerConciliacao($this->empresaId, $this->mes, $id);
        } catch (ValidationException $e) {
            $this->addError('acervo', (string) collect($e->errors())->flatten()->first());
            return;
        }
        $this->voltarListagem();
        $this->reconciliarSelecao();
        session()->flash('nfse_rec_mensagem', 'Decisão desfeita. O contrato voltou a ser comparado com o acervo.');
    }

    /** Reativa o tomador ou o serviço inativo que impede a emissão do contrato. */
    public function reativarCadastro(int $id): void
    {
        $linha = $this->linha($id);
        abort_unless(in_array($linha['correcao'], ['tomador', 'servico'], true), 422);
        $preparo = app(PreparacaoNfse::class);
        $empresa = $preparo->empresaEmissora($this->empresaId);
        try {
            if ($linha['correcao'] === 'tomador') {
                $t = Tomador::daEmpresa($empresa)->findOrFail($linha['tomador_id']);
                $preparo->salvarTomador($empresa->id, $t->id, ['ativo' => true] + $t->only($t->getFillable()));
            } else {
                $sv = Servico::daEmpresa($empresa)->findOrFail($linha['servico_id']);
                $preparo->salvarServico($empresa->id, $sv->id, ['ativo' => true] + $sv->only($sv->getFillable()));
            }
        } catch (ValidationException $e) {
            $this->addError('faturamento', 'Não foi possível reativar: '.collect($e->errors())->flatten()->first().' Corrija o cadastro em '.($linha['correcao'] === 'tomador' ? 'Tomadores' : 'Serviços').'.');
            return;
        }
        $this->manterMarcacao($id, true);
        session()->flash('nfse_rec_mensagem', ($linha['correcao'] === 'tomador' ? 'Tomador ' : 'Serviço ').'reativado. O contrato pode ser emitido.');
    }

    /** Devolve ao rascunho a nota que falhou com segurança, para corrigir e emitir de novo junto com as demais. */
    public function liberarParaCorrecao(int $id): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
        $linha = $this->linha($id);
        abort_unless($linha['situacao'] === 'erro' && $linha['nota_id'], 422);
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $nota = Nota::daEmpresa($empresa)->findOrFail($linha['nota_id']);
        try {
            abort_unless($nota->lote_id, 422);
            app(EmissaoLoteNfse::class)->liberarParaCorrecao($empresa->id, $nota->lote_id, $nota->id);
        } catch (ValidationException $e) {
            $this->addError('faturamento', (string) collect($e->errors())->flatten()->first().' Abra a nota para ver o que aconteceu.');
            return;
        }
        $this->manterMarcacao($id, true);
        session()->flash('nfse_rec_mensagem', 'Nota liberada. Ajuste o que for preciso e emita novamente.');
    }

    private function mesExibicao(): string
    {
        return \Carbon\CarbonImmutable::createFromFormat('!Y-m', $this->mes)->format('m/Y');
    }

    public function abrirAssistente(): void
    {
        app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $this->voltarListagem();
        $this->assistenteAberto = true;
    }

    #[On('assistente-recorrencias-fechado')]
    public function assistenteFechado(int $criados = 0): void
    {
        $this->assistenteAberto = false;
        $this->atualizarSugestoesAcervo();
        if ($criados > 0) {
            $this->resetPage('paginaRecorrencias');
            $this->preSelecionar();
            session()->flash('nfse_rec_mensagem', $criados === 1 ? '1 contrato criado pelo assistente.' : $criados.' contratos criados pelo assistente.');
        }
    }

    public function verContratosDoTomador(int $id): void
    {
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $contrato = Recorrencia::daEmpresa($empresa)->findOrFail($id);
        $this->mudarAba('contratos');
        $this->busca = (string) Tomador::daEmpresa($empresa)->whereKey($contrato->tomador_id)->value('nome');
        $this->resetPage('paginaRecorrencias');
    }

    public function abrirConfirmacao(): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir() && $this->acompanhamento === [], 403);
        $this->resetValidation();
        if ($this->emissaoEmAndamento()) {
            $this->addError('faturamento', 'Já existe uma emissão em andamento nesta empresa. Aguarde a conclusão para emitir novas notas.');
            return;
        }
        if (app(RecorrenciasNfse::class)->faturamentoEmBlocos($this->empresaId)) {
            $this->addError('faturamento', 'Há um faturamento em blocos em andamento nesta empresa. Continue ou encerre esse faturamento antes de emitir novas notas.');
            return;
        }
        try {
            $this->confirmacao = app(RecorrenciasNfse::class)->prepararFaturamento($this->empresaId, $this->mes, $this->selecionados);
            // O preparo cria rascunhos e muda a situação das linhas; a marcação do usuário continua valendo.
            $this->selecionados = collect($this->linhas())->where('grupo', 'emitir')->whereIn('id', array_keys($this->selecionados))->pluck('hash', 'id')->all();
        } catch (ValidationException $e) {
            $this->reconciliarSelecao();
            $this->addError('faturamento', (string) collect($e->errors())->flatten()->first());
        }
    }

    /**
     * Chamado pela atualização automática da tela: quando o lote do bloco atual termina, inicia o próximo bloco
     * do faturamento já confirmado. Só segue enquanto alguém com permissão de emitir está com a tela aberta.
     */
    public function acompanharFaturamento(): void
    {
        // Consulta leve a cada atualização; a trava da empresa só é pedida quando há bloco para começar.
        $resumo = app(RecorrenciasNfse::class)->faturamentoEmBlocos($this->empresaId);
        if (! app(PreparacaoNfse::class)->podeEmitir() || ($resumo['status'] ?? null) !== \App\Models\Nfse\Faturamento::ANDAMENTO || $resumo['emitindo']) {
            return;
        }
        try {
            app(RecorrenciasNfse::class)->continuarFaturamento($this->empresaId);
        } catch (ValidationException $e) {
            $this->addError('faturamento', (string) collect($e->errors())->flatten()->first());
        }
    }

    /** Retomada explícita: depois de sair da tela ou de uma interrupção, o usuário decide seguir com os próximos blocos. */
    public function continuarEmissao(): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
        $resumo = app(RecorrenciasNfse::class)->faturamentoEmBlocos($this->empresaId);
        abort_unless($resumo !== null, 404);
        try {
            app(RecorrenciasNfse::class)->continuarFaturamento($this->empresaId, $resumo['status'] === \App\Models\Nfse\Faturamento::INTERROMPIDO);
        } catch (ValidationException $e) {
            $this->addError('faturamento', (string) collect($e->errors())->flatten()->first());
        }
        $this->reconciliarSelecao();
    }

    public function encerrarFaturamento(): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
        try {
            app(RecorrenciasNfse::class)->encerrarFaturamento($this->empresaId);
        } catch (ValidationException $e) {
            $this->addError('faturamento', (string) collect($e->errors())->flatten()->first());

            return;
        }
        session()->flash('nfse_rec_mensagem', 'Faturamento encerrado. As notas que não foram emitidas voltaram para a lista.');
        $this->preSelecionar();
    }

    public function confirmarFaturamento(): void
    {
        abort_unless(($this->confirmacao['itens'] ?? []) !== [] && $this->acompanhamento === [], 422);
        try {
            app(RecorrenciasNfse::class)->emitirFaturamento($this->empresaId, $this->confirmacao['mes'], $this->confirmacao['itens']);
        } catch (ValidationException $e) {
            $this->addError('confirmacao', (string) collect($e->errors())->flatten()->first());
            return;
        }
        $this->acompanhamento = array_column($this->confirmacao['itens'], 'nota_id');
        $this->selecionados = [];
    }

    public function fecharFaturamento(): void
    {
        $emitiu = $this->acompanhamento !== [];
        $this->confirmacao = $this->acompanhamento = [];
        $this->resetValidation();
        $emitiu ? $this->preSelecionar() : $this->reconciliarSelecao();
    }

    private function emissaoEmAndamento(): bool
    {
        return Lote::daEmpresa(app(PreparacaoNfse::class)->empresaEmissora($this->empresaId))->where('status', 'emitindo')->exists();
    }

    public function novoContrato(): void
    {
        app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $this->voltarListagem();
        $this->form = ['referencia' => '', 'tomador_id' => '', 'servico_id' => '', 'inicio' => $this->mes, 'fim' => '', 'dia' => 1, 'valor' => '', 'descricao' => ''];
        $this->formularioAberto = true;
    }

    public function voltarListagem(): void
    {
        $this->formularioAberto = false;
        $this->form = $this->reajuste = [];
        $this->buscaTomador = $this->buscaServico = '';
        $this->reajustando = $this->ajustando = $this->conferindoAcervo = null;
        $this->ajusteHash = '';
        $this->ajuste = [];
        $this->resetValidation();
    }

    public function updatedFormServicoId($id): void
    {
        $this->aplicarServico($id);
    }

    public function escolherTomador(string $id): void
    {
        abort_unless($this->formularioAberto, 422);
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $this->form['tomador_id'] = Tomador::daEmpresa($empresa)->where('ativo', true)->findOrFail((int) $id)->id;
        $this->buscaTomador = '';
    }

    public function limparTomador(): void
    {
        abort_unless($this->formularioAberto, 422);
        $this->form['tomador_id'] = '';
        $this->buscaTomador = '';
    }

    public function escolherServico(string $id): void
    {
        $this->aplicarServico($id);
        $this->buscaServico = '';
    }

    public function limparServico(): void
    {
        abort_unless($this->formularioAberto, 422);
        $this->form['servico_id'] = '';
        $this->buscaServico = '';
    }

    private function aplicarServico($id): void
    {
        abort_unless($this->formularioAberto, 422);
        if (! $id) {
            return;
        }
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $servico = Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($id);
        $this->form['servico_id'] = $servico->id;
        $this->form['descricao'] = $servico->descricao;
        $this->form['valor'] = $servico->valor_padrao ?? '';
    }

    public function cadastrar(): void
    {
        abort_unless($this->formularioAberto, 422);
        $r = app(RecorrenciasNfse::class)->cadastrar($this->empresaId, array_map(fn ($v) => $v === '' ? null : $v, $this->form));
        $this->voltarListagem();
        $this->resetPage('paginaRecorrencias');
        $this->reconciliarSelecao();
        session()->flash('nfse_rec_mensagem', 'Contrato “'.$r->referencia.'” cadastrado.');
    }

    public function abrirReajuste(int $id): void
    {
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $this->voltarListagem();
        $this->reajustando = Recorrencia::daEmpresa($empresa)->findOrFail($id)->id;
        $atual = RecorrenciaReajuste::daEmpresa($empresa)->where('recorrencia_id', $id)->where('vigencia', '<=', $this->mes.'-01')->orderByDesc('vigencia')->first();
        $this->reajuste = ['mes' => $this->mes, 'valor' => $atual?->valor ?? '', 'descricao' => $atual?->descricao ?? ''];
    }

    public function salvarReajuste(): void
    {
        abort_unless($this->reajustando, 422);
        app(RecorrenciasNfse::class)->reajustar($this->empresaId, $this->reajustando, (string) ($this->reajuste['mes'] ?? ''), $this->reajuste);
        $this->voltarListagem();
        $this->reconciliarSelecao();
        session()->flash('nfse_rec_mensagem', 'Nova condição registrada. Notas já criadas não foram alteradas.');
    }

    public function cancelarReajuste(): void
    {
        $this->voltarListagem();
    }

    public function encerrar(int $id): void
    {
        app(RecorrenciasNfse::class)->encerrar($this->empresaId, $id, $this->mes);
        $this->reconciliarSelecao();
        session()->flash('nfse_rec_mensagem', 'Vigência encerrada ao final da competência selecionada.');
    }

    public function render()
    {
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $dados = ['empresa' => $empresa, 'podeEmitir' => app(PreparacaoNfse::class)->podeEmitir()];
        if ($this->aba === 'faturamento') {
            $dados += $this->dadosFaturamento();
            $dados['aEmitir'] = $dados['contagem']['emitir'];
        } else {
            $dados += $this->dadosContratos($empresa);
            $dados['aEmitir'] = collect($this->linhas())->where('grupo', 'emitir')->count();
        }
        // Números das abas: o que falta emitir no mês e quantos contratos seguem cobrando.
        $dados['contratosMensais'] = Recorrencia::daEmpresa($empresa)
            ->where(fn ($q) => $q->whereNull('fim')->orWhere('fim', '>=', now()->startOfMonth()->toDateString()))->count();
        if ($this->formularioAberto) {
            $tomadores = Tomador::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'documento']);
            $servicos = Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome']);
            $dados['tomadorContrato'] = $tomadores->firstWhere('id', (int) ($this->form['tomador_id'] ?? 0));
            $dados['servicoContrato'] = $servicos->firstWhere('id', (int) ($this->form['servico_id'] ?? 0));
            $dados['opcoesTomador'] = ComboboxNfse::filtrar($tomadores, $this->buscaTomador, fn ($t) => $t->id, fn ($t) => $t->nome, fn ($t) => $t->documento);
            $dados['opcoesServico'] = ComboboxNfse::filtrar($servicos, $this->buscaServico, fn ($s) => $s->id, fn ($s) => $s->nome);
        }
        if ($this->reajustando) {
            $dados['contratoReajuste'] = Recorrencia::daEmpresa($empresa)->find($this->reajustando);
        }
        if ($this->ajustando || $this->conferindoAcervo) {
            $dados['linhaModal'] = collect($this->linhas())->firstWhere('id', $this->ajustando ?? $this->conferindoAcervo);
        }
        if ($this->acompanhamento !== []) {
            $dados['andamento'] = app(RecorrenciasNfse::class)->situacaoNotas($this->empresaId, $this->acompanhamento);
        }
        $dados['faturamentoBlocos'] ??= app(RecorrenciasNfse::class)->faturamentoEmBlocos($this->empresaId);

        return view('livewire.nfse.recorrencias', $dados);
    }

    private function dadosFaturamento(): array
    {
        $erroPrevia = null;
        try {
            $linhas = app(RecorrenciasNfse::class)->previa($this->empresaId, $this->mes)['linhas'];
        } catch (ValidationException $e) {
            $linhas = [];
            $erroPrevia = (string) collect($e->errors())->flatten()->first();
        }
        $contagem = array_fill_keys(array_keys(RecorrenciasNfse::GRUPOS), 0);
        foreach ($linhas as $l) {
            $contagem[$l['grupo']]++;
        }
        $filtradas = $this->filtrar($linhas);
        usort($filtradas, fn ($a, $b) => [array_search($a['grupo'], array_keys(RecorrenciasNfse::GRUPOS)), mb_strtolower($a['tomador']), $a['id']]
            <=> [array_search($b['grupo'], array_keys(RecorrenciasNfse::GRUPOS)), mb_strtolower($b['tomador']), $b['id']]);
        $pagina = $this->getPage('paginaFaturamento');
        $paginaLinhas = new LengthAwarePaginator(array_slice($filtradas, ($pagina - 1) * self::POR_PAGINA, self::POR_PAGINA),
            count($filtradas), self::POR_PAGINA, $pagina, ['pageName' => 'paginaFaturamento']);
        $marcadas = array_values(array_filter($linhas, fn ($l) => ($this->selecionados[$l['id']] ?? null) === $l['hash'] && $l['grupo'] === 'emitir'));
        $idsPagina = array_column($paginaLinhas->items(), 'id');

        return [
            'linhasPagina' => $paginaLinhas, 'contagem' => $contagem, 'erroPrevia' => $erroPrevia,
            'aptasFiltro' => count(array_filter($filtradas, fn ($l) => $l['grupo'] === 'emitir')),
            'aptasSemMarca' => count(array_filter($filtradas, fn ($l) => $l['grupo'] === 'emitir' && ($this->selecionados[$l['id']] ?? null) !== $l['hash'])),
            'quantidadeSelecionada' => count($marcadas),
            'totalSelecionado' => \App\Services\Nfse\ConferenciaNfse::total(array_map(fn ($l) => (object) ['valor' => $l['valor']], $marcadas)),
            'selecionadasForaDaPagina' => count(array_diff(array_column($marcadas, 'id'), $idsPagina)),
            'emissaoEmAndamento' => $this->emissaoEmAndamento(),
            'acervoAtualizadoEm' => app(RecorrenciasNfse::class)->acervoAtualizadoEm($this->empresaId),
        ];
    }

    private function dadosContratos($empresa): array
    {
        $busca = trim($this->busca);
        $digitos = preg_replace('/\D/', '', $busca);
        $contratos = Recorrencia::daEmpresa($empresa)
            ->when($busca !== '', fn ($q) => $q->where(function ($q) use ($busca, $digitos, $empresa) {
                $q->where('referencia', 'like', '%'.$busca.'%')
                    ->orWhereIn('tomador_id', Tomador::daEmpresa($empresa)->where(fn ($t) => $t->where('nome', 'like', '%'.$busca.'%')
                        ->when($digitos !== '', fn ($t) => $t->orWhere('documento', 'like', '%'.$digitos.'%')))->select('id'))
                    ->orWhereIn('servico_id', Servico::daEmpresa($empresa)->where('nome', 'like', '%'.$busca.'%')->select('id'));
            }))->latest('id')->paginate(20, ['*'], 'paginaRecorrencias');
        $ids = $contratos->getCollection();

        return [
            'contratos' => $contratos,
            'nomesTomador' => Tomador::daEmpresa($empresa)->whereIn('id', $ids->pluck('tomador_id'))->pluck('nome', 'id'),
            'nomesServico' => Servico::daEmpresa($empresa)->whereIn('id', $ids->pluck('servico_id'))->pluck('nome', 'id'),
            'valoresAtuais' => RecorrenciaReajuste::daEmpresa($empresa)->whereIn('recorrencia_id', $ids->pluck('id'))
                ->where('vigencia', '<=', $this->mes.'-01')->orderByDesc('vigencia')->get(['recorrencia_id', 'valor'])->unique('recorrencia_id')->pluck('valor', 'recorrencia_id'),
        ];
    }
}
