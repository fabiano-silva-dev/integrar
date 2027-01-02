<?php

namespace App\Livewire\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Services\Nfse\ExigenciaEnderecoTomadorNfse;
use App\Rules\CnpjOuCpfValido;
use App\Services\Nfse\CatalogoMunicipalNfse;
use App\Services\Nfse\CatalogoServicosNfse;
use App\Services\Nfse\ComboboxNfse;
use App\Services\Nfse\ConsultaCepNfse;
use App\Services\Nfse\ConsultaDocumentoNfse;
use App\Services\Nfse\DescricaoNfse;
use App\Services\Nfse\MunicipiosIbge;
use App\Services\Nfse\NotaPortalNfse;
use App\Services\Nfse\AndamentoNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\PerfisTributariosNfse;
use Illuminate\Validation\ValidationException;
use App\Services\OperadoraContext;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class CentralEmissao extends Component
{
    use \App\Livewire\Concerns\PreencheCadastroInteligente;
    use WithFileUploads;
    use WithPagination;

    protected $layout = 'components.layouts.app';

    #[Locked]
    public ?int $empresaId = null;

    #[Locked]
    public ?int $cancelamentoNotaId = null;

    /** Modal de emissão do rascunho avulso: confirmação e acompanhamento até o resultado. */
    #[Locked]
    public ?int $emissaoRascunhoId = null;

    #[Locked]
    public ?int $emissaoRascunhoVersao = null;

    #[Locked]
    public bool $emissaoRascunhoEnviada = false;

    public string $cancelamentoMotivo = '1';

    public string $cancelamentoJustificativa = '';

    #[Locked]
    public ?int $editandoId = null;

    #[Locked]
    public bool $formularioAberto = false;

    #[Locked]
    public string $abaServico = 'dados';

    #[Locked]
    public string $intencao = '';

    #[Locked]
    public string $aba = 'notas';

    public string $busca = '';

    #[Locked]
    public string $modoPeriodoNota = 'personalizado';

    public string $dataInicialNota = '';

    public string $dataFinalNota = '';

    public string $situacaoNota = 'emitidas';

    public string $origemNota = '';

    public ?int $filtroLoteNota = null;

    public bool $agruparNotas = false;

    #[Locked]
    public array $notasSelecionadas = [];

    #[Locked]
    public array $confirmacaoEmissao = [];

    public int $notasPorPagina = 20;

    #[Locked]
    public string $ordemNota = 'id';

    #[Locked]
    public string $direcaoNota = 'desc';

    #[Locked]
    public ?int $notaConsultaId = null;

    public bool $somenteEnderecoIncompleto = false;

    #[Locked]
    public array $progressoEnderecos = [];

    #[Locked]
    public bool $modalEnderecosAberto = false;

    public function fecharModalEnderecos(): void
    {
        $this->modalEnderecosAberto = false;
    }

    public function abrirModalEnderecos(): void
    {
        $this->atualizarProgressoEnderecos();
        $this->modalEnderecosAberto = $this->progressoEnderecos !== [];
    }

    public function updatedSomenteEnderecoIncompleto(): void
    {
        $this->resetPage();
    }

    private function chaveEnderecos(Empresa $empresa): string
    {
        return 'nfse:enderecos:'.$empresa->empresa_operadora_id.':'.$empresa->id.':'.auth()->id();
    }

    public function buscarEnderecosXml(?int $tomadorId = null): void
    {
        abort_unless($this->aba === 'tomadores' && app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        $empresa = $this->empresa();
        $chave = $this->chaveEnderecos($empresa);
        \Illuminate\Support\Facades\Cache::lock($chave.':lock', 30)->block(3, function () use ($empresa, $chave, $tomadorId) {
            $atual = \Illuminate\Support\Facades\Cache::get($chave);
            if ($atual && ($batch = \Illuminate\Support\Facades\Bus::findBatch($atual['batch'])) && ! $batch->finished() && ! $batch->cancelled() && $batch->pendingJobs > $batch->failedJobs) {
                session()->flash('nfse_mensagem', 'Já existe uma busca de endereços em andamento.');
                return;
            }
            $query = Tomador::daEmpresa($empresa)->enderecoIncompleto();
            if ($tomadorId !== null) {
                Tomador::daEmpresa($empresa)->findOrFail($tomadorId);
                $query->whereKey($tomadorId);
            }
            $ids = $query->orderBy('id')->pluck('id')->all();
            if ($ids === []) {
                session()->flash('nfse_mensagem', 'Nenhum tomador com endereço incompleto.');
                return;
            }
            $jobs = array_map(fn ($id) => new \App\Jobs\Nfse\CompletarEnderecoTomadorJob(
                (int) $empresa->empresa_operadora_id, (int) $empresa->id, (int) auth()->id(), (int) $id
            ), $ids);
            $batch = \Illuminate\Support\Facades\Bus::batch($jobs)->name('Completar endereços NFS-e')
                ->allowFailures()->onConnection('database')->onQueue('automacoes')->dispatch();
            \Illuminate\Support\Facades\Cache::put($chave, ['batch' => $batch->id, 'ids' => $ids], now()->addDays(2));
            $this->progressoEnderecos = [];
            session()->flash('nfse_mensagem', count($ids).' tomador(es) encaminhado(s) para consulta.');
        });
        $this->abrirModalEnderecos();
    }

    public function atualizarProgressoEnderecos(): void
    {
        abort_unless($this->aba === 'tomadores' && app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        $empresa = $this->empresa();
        $dados = \Illuminate\Support\Facades\Cache::get($this->chaveEnderecos($empresa));
        $batch = $dados ? \Illuminate\Support\Facades\Bus::findBatch($dados['batch']) : null;
        if (! $batch) {
            $this->progressoEnderecos = [];
            return;
        }
        $chaves = array_map(fn ($id) => \App\Jobs\Nfse\CompletarEnderecoTomadorJob::chave($batch->id, (int) $id), $dados['ids']);
        $resultados = \Illuminate\Support\Facades\Cache::many($chaves);
        $contagem = array_count_values(array_filter($resultados, 'is_string'));
        $finalizado = $batch->finished() || $batch->cancelled() || $batch->pendingJobs <= $batch->failedJobs;
        $anterior = $this->progressoEnderecos;
        $etapas = [];
        $idsPendentes = [];
        foreach ($dados['ids'] as $id) {
            if (! is_string($resultados[\App\Jobs\Nfse\CompletarEnderecoTomadorJob::chave($batch->id, (int) $id)] ?? null)) {
                $idsPendentes[] = (int) $id;
            }
        }
        if ($idsPendentes !== []) {
            $chavesEtapas = array_map(fn ($id) => \App\Jobs\Nfse\CompletarEnderecoTomadorJob::chave($batch->id, $id).':etapa', $idsPendentes);
            foreach (\Illuminate\Support\Facades\Cache::many($chavesEtapas) as $evento) {
                if (is_array($evento)) $etapas[] = $evento;
            }
            usort($etapas, fn ($a, $b) => $b['at'] <=> $a['at']);
        }
        $ativos = count($etapas);
        $etapas = array_slice($etapas, 0, 10);
        $nomes = Tomador::daEmpresa($empresa)->whereIn('id', array_column($etapas, 'id'))->pluck('nome', 'id');
        foreach ($etapas as &$evento) $evento['nome'] = $nomes[$evento['id']] ?? 'Tomador';
        unset($evento);
        $this->progressoEnderecos = ['total' => $batch->totalJobs, 'processados' => min($batch->totalJobs, $batch->processedJobs() + $batch->failedJobs),
            'finalizado' => $finalizado, 'contagem' => $contagem, 'falhas' => $batch->failedJobs,
            'ativos' => $ativos, 'etapas' => $etapas, 'cancelado' => $batch->cancelled()];
        if ($finalizado && ! ($anterior['finalizado'] ?? false) && $this->editandoId && $this->formularioAberto
            && count($dados['ids']) === 1 && (int) $dados['ids'][0] === $this->editandoId) {
            $registro = Tomador::daEmpresa($empresa)->find($this->editandoId);
            if ($registro) {
                foreach (array_merge(Tomador::CAMPOS_ENDERECO, ['complemento']) as $campo) {
                    if (blank($this->form[$campo] ?? null) && filled($registro->{$campo})) {
                        $this->form[$campo] = $campo === 'cep' ? $this->formatarCep($registro->cep) : $registro->{$campo};
                    }
                }
            }
        }
    }

    public string $buscaNacional = '';

    public string $buscaNbs = '';

    public string $buscaMunicipal = '';

    public string $buscaTomador = '';

    public string $buscaServico = '';

    public array $form = [];

    public bool $retemIssqn = false;

    public $tabelaMunicipal = null;

    public $xmlAutorizado = null;

    public array $nota = [];

    #[Locked]
    public ?string $modeloDescricaoNota = null;

    #[Locked]
    public ?string $descricaoAutomaticaNota = null;

    public string $competencia = '';

    #[Locked]
    public string $situacaoInicial = 'rascunho';

    #[Locked]
    public ?int $notaId = null;

    #[Locked]
    public ?int $notaVersao = null;

    #[Locked]
    public bool $resumoNota = false;

    #[Locked]
    public string $secaoNota = 'todas';

    #[Locked]
    public string $cadastroNota = '';

    public function hydrate(): void
    {
        if ($this->empresaId) {
            app(\App\Services\Nfse\PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        }
    }

    public function mount(): void
    {
        $id = OperadoraContext::id();
        if ($id !== null) {
            $empresa = Empresa::query()->where('empresa_operadora_id', $id)->emissorasNfse()
                ->find(session('empresa_selecionada_id'));
            $this->empresaId = $empresa?->id;
        }
        $mes = request()->query('mes');
        $mesExplicito = is_string($mes) && preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $mes);
        $hoje = now()->toImmutable();
        $this->competencia = $mesExplicito ? $mes : $hoje->format('Y-m');
        $this->modoPeriodoNota = $mesExplicito ? 'mensal' : 'personalizado';
        $this->dataInicialNota = $hoje->subDays(30)->toDateString();
        $this->dataFinalNota = $hoje->toDateString();
        $aba = request()->query('aba');
        if ($this->empresaId && is_string($aba) && in_array($aba, ['notas', 'tomadores', 'servicos', 'importar', 'conferencia', 'recorrencias', 'acervo'], true)) {
            $this->mudarAba($aba);
            if ($aba === 'conferencia' && request()->query('situacao') === 'em_lote') {
                $this->situacaoInicial = 'em_lote';
            }
        }
        if ($this->empresaId && $this->aba === 'notas') {
            $resumo = $this->consultaListagemNotas()['resumo'];
            if ($resumo['a_emitir'] > 0) {
                $this->situacaoNota = 'a_emitir';
            }
        }
        $notaInicial = request()->query('nota');
        if ($this->empresaId && $aba === 'notas' && is_string($notaInicial) && ctype_digit($notaInicial)) {
            $this->abrirNota((int) $notaInicial);
        }
    }

    private function empresa(): Empresa
    {
        abort_unless($this->empresaId, 422, 'Selecione uma empresa no cabeçalho.');
        abort_unless((int) session('empresa_selecionada_id') === $this->empresaId, 403, 'A empresa selecionada mudou. Reabra a tela antes de continuar.');

        return app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
    }

    public function mudarAba(string $aba): void
    {
        $this->empresa();
        abort_unless(in_array($aba, ['notas', 'tomadores', 'servicos', 'importar', 'conferencia', 'recorrencias', 'acervo'], true), 404);
        $this->aba = $aba;
        $this->limparSelecaoNotas();
        $this->modalEnderecosAberto = false;
        $this->somenteEnderecoIncompleto = false;
        $this->progressoEnderecos = [];
        if ($aba === 'tomadores' && app(PreparacaoNfse::class)->podeConfigurarEmpresa()) $this->atualizarProgressoEnderecos();
        $this->situacaoInicial = 'rascunho';
        $this->busca = '';
        $this->resetPage();
        $this->voltarListagem();
    }

    public function updatedBusca(): void
    {
        $this->limparSelecaoNotas();
        $this->notaConsultaId = null;
        $this->resetPage();
    }

    public function updatedCompetencia(): void
    {
        $this->limparSelecaoNotas();
        $this->notaConsultaId = null;
        $this->resetPage();
    }

    public function selecionarPeriodoNotas(string $modo): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && in_array($modo, ['mensal', 'personalizado'], true), 422);
        $this->empresa();
        if ($modo === 'personalizado' && $this->modoPeriodoNota !== $modo) {
            $hoje = now()->toImmutable();
            $this->dataInicialNota = $hoje->subDays(30)->toDateString();
            $this->dataFinalNota = $hoje->toDateString();
        }
        $this->modoPeriodoNota = $modo;
        $this->updatedCompetencia();
    }

    public function navegarCompetencia(int $direcao): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && in_array($direcao, [-1, 1], true), 422);
        $this->empresa();
        $mes = preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $this->competencia) ? $this->competencia : now()->format('Y-m');
        $proximo = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $mes)->addMonthsNoOverflow($direcao)->format('Y-m');
        if (preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $proximo)) {
            $this->competencia = $proximo;
        }
        $this->modoPeriodoNota = 'mensal';
        $this->updatedCompetencia();
    }

    public function updatedDataInicialNota(): void
    {
        $this->updatedCompetencia();
    }

    public function updatedDataFinalNota(): void
    {
        $this->updatedCompetencia();
    }

    public function updatedSituacaoNota(): void
    {
        $this->filtroLoteNota = null;
        $this->limparSelecaoNotas();
        $this->notaConsultaId = null;
        $this->resetPage();
    }

    public function updatedOrigemNota(): void
    {
        $this->limparSelecaoNotas();
        $this->notaConsultaId = null;
        $this->resetPage();
    }

    public function updatedNotasPorPagina(): void
    {
        $this->limparSelecaoNotas();
        $this->notaConsultaId = null;
        $this->resetPage();
    }

    private function consultaListagemNotas(): array
    {
        return app(\App\Services\Nfse\ListagemNotasNfse::class)->consultar(
            $this->empresa(), $this->competencia, $this->busca, $this->situacaoNota, $this->origemNota,
            $this->ordemNota, $this->direcaoNota, $this->notasPorPagina,
            $this->modoPeriodoNota === 'personalizado' ? $this->dataInicialNota : null,
            $this->modoPeriodoNota === 'personalizado' ? $this->dataFinalNota : null,
            $this->filtroLoteNota, $this->agruparNotas
        );
    }

    public function limparSelecaoNotas(): void
    {
        $this->notasSelecionadas = $this->confirmacaoEmissao = [];
    }

    public function updatedFiltroLoteNota(): void
    {
        $this->limparSelecaoNotas();
        $this->notaConsultaId = null;
        $this->resetPage();
    }

    public function alternarAgrupamentoNotas(): void
    {
        $this->agruparNotas = ! $this->agruparNotas;
        $this->resetPage();
    }

    public function alternarNotaSelecionada(int $id): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && app(PreparacaoNfse::class)->podeEmitir(), 403);
        $nota = $this->consultaListagemNotas()['prontas']->whereKey($id)->firstOrFail();
        $this->confirmacaoEmissao = [];
        if (isset($this->notasSelecionadas[$id])) {
            unset($this->notasSelecionadas[$id]);
        } else {
            $this->notasSelecionadas[$id] = (int) $nota->versao;
        }
    }

    public function selecionarPaginaNotas(): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && app(PreparacaoNfse::class)->podeEmitir(), 403);
        $notas = $this->consultaListagemNotas()['registros']->getCollection()->where('categoria_listagem', 'lotes');
        $marcadas = $notas->isNotEmpty() && $notas->every(fn ($n) => isset($this->notasSelecionadas[$n->id]));
        foreach ($notas as $nota) {
            if ($marcadas) {
                unset($this->notasSelecionadas[$nota->id]);
            } else {
                $this->notasSelecionadas[$nota->id] = (int) $nota->versao;
            }
        }
        $this->confirmacaoEmissao = [];
    }

    public function prepararEmissaoListagem(bool $todas = false, ?int $id = null, ?int $loteId = null): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && app(PreparacaoNfse::class)->podeEmitir(), 403);
        $query = $this->consultaListagemNotas()['prontas'];
        if ($loteId !== null) {
            $query->where('lote_id', $loteId);
        }
        if ($id !== null) {
            $query->whereKey($id);
        } elseif (! $todas) {
            $query->whereIn('id', array_keys($this->notasSelecionadas));
        }
        $notas = $query->get();
        if ($notas->isEmpty() || (! $todas && $id === null && ($notas->count() !== count($this->notasSelecionadas)
            || $notas->contains(fn ($n) => (int) $n->versao !== $this->notasSelecionadas[$n->id])))) {
            throw ValidationException::withMessages(['emissao' => 'A seleção mudou. Atualize e selecione novamente.']);
        }
        if ($notas->map(fn ($n) => $n->competencia->format('Y-m'))->unique()->count() !== 1) {
            throw ValidationException::withMessages(['emissao' => 'Selecione notas de uma mesma competência mensal para emitir.']);
        }
        $this->confirmacaoEmissao = $notas->mapWithKeys(fn ($n) => [$n->id => (int) $n->versao])->all();
    }

    public function emitirNotaDoLote(int $id, int $versao): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && app(PreparacaoNfse::class)->podeEmitir(), 403);
        $empresa = $this->empresa();
        $nota = Nota::daEmpresa($empresa)->whereNotNull('lote_id')->findOrFail($id);
        app(\App\Services\Nfse\EmissaoLoteNfse::class)->iniciar($empresa->id, $nota->lote_id, $nota->id, $versao);
        $this->limparSelecaoNotas();
        session()->flash('nfse_mensagem', 'Solicitação registrada. Confira o andamento e as pendências nesta tela.');
    }

    private function rascunhoAvulsoParaEmitir(Empresa $empresa, int $id): Nota
    {
        abort_unless(Configuracao::daEmpresa($empresa)->where('habilitado_preparo', true)->exists(), 422);

        return Nota::daEmpresa($empresa)->whereNull('importacao_id')->whereNull('recorrencia_id')
            ->whereNull('lote_id')->where('status', 'rascunho')->findOrFail($id);
    }

    public function abrirEmissaoRascunho(int $id): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && app(PreparacaoNfse::class)->podeEmitir(), 403);
        $nota = $this->rascunhoAvulsoParaEmitir($this->empresa(), $id);
        abort_unless($nota->podeExcluirRascunho(), 422);
        $this->resetErrorBag();
        $this->emissaoRascunhoId = $nota->id;
        $this->emissaoRascunhoVersao = (int) $nota->versao;
        $this->emissaoRascunhoEnviada = false;
    }

    /** Monta um lote só com o rascunho e inicia a emissão; o modal passa a acompanhar o resultado. */
    public function confirmarEmissaoRascunho(): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && $this->emissaoRascunhoId !== null
            && ! $this->emissaoRascunhoEnviada && app(PreparacaoNfse::class)->podeEmitir(), 403);
        $empresa = $this->empresa();
        $nota = $this->rascunhoAvulsoParaEmitir($empresa, $this->emissaoRascunhoId);
        $versao = (int) $this->emissaoRascunhoVersao;
        $conferencia = app(\App\Services\Nfse\ConferenciaNfse::class);
        $alertas = $conferencia->alertas($empresa, $nota);
        $justificativa = $alertas === [] ? '' : 'Emissão individual confirmada na listagem após o aviso: '.implode('; ', $alertas).'.';
        \Illuminate\Support\Facades\DB::transaction(function () use ($empresa, $nota, $versao, $justificativa, $conferencia) {
            $lote = $conferencia->prepararLote($empresa->id, $nota->competencia->format('Y-m'), [$nota->id => $versao], $justificativa);
            app(\App\Services\Nfse\EmissaoLoteNfse::class)->iniciar($empresa->id, $lote->id);
        });
        $this->emissaoRascunhoEnviada = true;
        $this->limparSelecaoNotas();
        $this->notaConsultaId = null;
    }

    public function fecharEmissaoRascunho(): void
    {
        $this->resetErrorBag();
        $this->emissaoRascunhoId = $this->emissaoRascunhoVersao = null;
        $this->emissaoRascunhoEnviada = false;
    }

    public function excluirRascunhoListagem(int $id, int $versao): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto, 422);
        app(PreparacaoNfse::class)->excluirRascunho($this->empresa()->id, $id, $versao);
        $this->limparSelecaoNotas();
        $this->notaConsultaId = null;
        session()->flash('nfse_mensagem', 'Rascunho #'.$id.' excluído do IntegraExpert.');
    }

    public function consultarEmissaoApi(int $id): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && app(PreparacaoNfse::class)->podeEmitir(), 403);
        $nota = app(\App\Services\Nfse\EmissaoApiNfse::class)->reconciliar($this->empresa()->id, $id);
        session()->flash('nfse_mensagem', $nota->status === 'emitida'
            ? 'NFS-e localizada e autorizada pela SEFIN. A nota foi marcada como emitida.'
            : (string) ($nota->portal['mensagem'] ?? 'A SEFIN ainda não confirmou o resultado. Não emita novamente esta nota.'));
    }

    public function abrirCancelamentoNfse(int $id): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && app(PreparacaoNfse::class)->podeConfigurar(), 403);
        $nota = Nota::daEmpresa($this->empresa())->findOrFail($id);
        abort_unless(\App\Services\Nfse\CancelamentoApiNfse::podeCancelar($nota), 422);
        $this->resetErrorBag();
        $this->cancelamentoNotaId = $nota->id;
        $this->cancelamentoMotivo = '1';
        $this->cancelamentoJustificativa = '';
    }

    public function fecharCancelamentoNfse(): void
    {
        $this->resetErrorBag();
        $this->cancelamentoNotaId = null;
        $this->cancelamentoJustificativa = '';
    }

    public function cancelarNfseApi(): void
    {
        abort_unless($this->aba === 'notas' && $this->cancelamentoNotaId !== null, 422);
        $nota = app(\App\Services\Nfse\CancelamentoApiNfse::class)->cancelar($this->empresa()->id, $this->cancelamentoNotaId,
            $this->cancelamentoMotivo, $this->cancelamentoJustificativa);
        $this->fecharCancelamentoNfse();
        session()->flash('nfse_mensagem', (string) ($nota->portal['cancelamento']['mensagem'] ?? 'Pedido de cancelamento registrado.'));
    }

    public function consultarCancelamentoApi(int $id): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && app(PreparacaoNfse::class)->podeConfigurar(), 403);
        $nota = app(\App\Services\Nfse\CancelamentoApiNfse::class)->consultar($this->empresa()->id, $id);
        session()->flash('nfse_mensagem', (string) ($nota->portal['cancelamento']['mensagem'] ?? 'A SEFIN ainda não confirmou o cancelamento.'));
    }

    public function reprocessarLoteListagem(int $id): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && app(PreparacaoNfse::class)->podeEmitir(), 403);
        $empresa = $this->empresa();
        app(\App\Services\Nfse\EmissaoLoteNfse::class)->iniciar($empresa->id, $id);
        $this->limparSelecaoNotas();
        session()->flash('nfse_mensagem', 'Reprocessamento solicitado. Confira o andamento e as pendências nesta tela.');
    }

    public function cancelarEmissaoListagem(): void
    {
        $this->confirmacaoEmissao = [];
    }

    public function confirmarEmissaoListagem(): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto && $this->confirmacaoEmissao !== []
            && app(PreparacaoNfse::class)->podeEmitir(), 403);
        $empresa = $this->empresa();
        $versoes = $this->confirmacaoEmissao;
        \Illuminate\Support\Facades\DB::transaction(function () use ($empresa, $versoes) {
            $lote = app(\App\Services\Nfse\ConferenciaNfse::class)->reunirPreparadas($empresa->id, $versoes);
            app(\App\Services\Nfse\EmissaoLoteNfse::class)->iniciar($empresa->id, $lote->id);
        });
        $this->limparSelecaoNotas();
        $this->filtroLoteNota = null;
        $this->situacaoNota = 'a_emitir';
        $this->resetPage();
        session()->flash('nfse_mensagem', 'Emissão solicitada. Acompanhe o processamento e as pendências nesta tela.');
    }

    public function exportarNotas(string $formato): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto, 422);
        $empresa = $this->empresa();
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
        $dados = $this->consultaListagemNotas();
        try {
            app(\App\Services\Nfse\ExportacaoNotasNfse::class)->solicitar($empresa, $dados['consulta'], $formato);
            session()->flash('nfse_mensagem', 'Exportação solicitada. Acompanhe o progresso e baixe o arquivo pelo sino de notificações.');
            $this->dispatch('exportacao-nfse-solicitada');
        } catch (ValidationException $e) {
            $this->addError('exportacao', $e->validator->errors()->first());
        }
    }

    public function limparFiltrosNotas(): void
    {
        abort_unless($this->aba === 'notas', 422);
        $this->empresa();
        $this->busca = $this->situacaoNota = $this->origemNota = '';
        $this->filtroLoteNota = null;
        $this->agruparNotas = false;
        $this->limparSelecaoNotas();
        $this->notaConsultaId = null;
        $this->resetPage();
    }

    public function ordenarNotas(string $coluna): void
    {
        abort_unless($this->aba === 'notas' && in_array($coluna, \App\Services\Nfse\ListagemNotasNfse::ORDENS, true), 422);
        $this->empresa();
        $this->direcaoNota = $this->ordemNota === $coluna && $this->direcaoNota === 'desc' ? 'asc' : 'desc';
        $this->ordemNota = $coluna;
        $this->notaConsultaId = null;
        $this->resetPage();
    }

    public function visualizarNota(int $id): void
    {
        abort_unless($this->aba === 'notas' && ! $this->formularioAberto, 422);
        abort_unless(Nota::daEmpresa($this->empresa())->where(function ($q) {
            $q->whereNotNull('importacao_id')->orWhereNotNull('recorrencia_id')->orWhereNotNull('lote_id');
        })->whereKey($id)->exists(), 404);
        $this->notaConsultaId = $this->notaConsultaId === $id ? null : $id;
    }

    public function fecharConsultaNota(): void
    {
        $this->notaConsultaId = null;
    }

    public function voltarListagem(): void
    {
        $this->limparCadastroIa();
        $this->notaConsultaId = null;
        $this->resetValidation();
        $this->reset('xmlAutorizado');
        $this->formularioAberto = false;
        $this->abaServico = 'dados';
        $this->notaId = $this->notaVersao = null;
        $this->resumoNota = false;
        $this->secaoNota = 'todas';
        $this->cadastroNota = '';
        $this->editandoId = null;
        $this->form = $this->nota = [];
        $this->modeloDescricaoNota = $this->descricaoAutomaticaNota = null;
        $this->retemIssqn = false;
        $this->intencao = '';
        $this->buscaNacional = $this->buscaNbs = $this->buscaMunicipal = $this->buscaTomador = $this->buscaServico = '';
        $this->reset('tabelaMunicipal');
    }

    public function novoCadastro(): void
    {
        $this->empresa();
        abort_unless(in_array($this->aba, ['tomadores', 'servicos'], true), 404);
        $this->voltarListagem();
        $this->formularioAberto = true;
        $this->form = match ($this->aba) {
            'tomadores' => array_fill_keys((new Tomador)->getFillable(), ''),
            'servicos' => array_fill_keys((new Servico)->getFillable(), ''),
            default => [],
        };
        if (in_array($this->aba, ['tomadores', 'servicos'], true)) {
            $this->form['ativo'] = true;
        }
        if ($this->aba === 'servicos') {
            $this->form['codigo'] = $this->proximoCodigoServico();
        }
    }

    private function proximoCodigoServico(): string
    {
        $maior = Servico::daEmpresa($this->empresa())->pluck('codigo')
            ->filter(fn ($codigo) => preg_match('/^\d+$/D', (string) $codigo))
            ->map(fn ($codigo) => (int) $codigo)
            ->max();

        return (string) (($maior ?? 0) + 1);
    }

    public function editar(int $id): void
    {
        $empresa = $this->empresa();
        $registro = match ($this->aba) {
            'tomadores' => Tomador::daEmpresa($empresa)->findOrFail($id),
            'servicos' => Servico::daEmpresa($empresa)->findOrFail($id),
            default => abort(404),
        };
        $this->voltarListagem();
        $this->formularioAberto = true;
        $this->editandoId = $registro->id;
        $this->form = $registro->only($registro->getFillable());
        if ($this->aba === 'tomadores') {
            $this->formatarFormTomador();
        }
        $this->resetValidation();
    }

    // Já no formato das máscaras da tela: se o campo se reformatar sozinho, o descarte acusa alteração.
    private function formatarFormTomador(): void
    {
        $this->form['documento'] = $this->formatarDocumento((string) ($this->form['documento'] ?? ''));
        $this->form['telefone'] = $this->formatarTelefone((string) ($this->form['telefone'] ?? ''));
        $this->form['cep'] = $this->formatarCep((string) ($this->form['cep'] ?? ''));
        $this->form['uf'] = strtoupper((string) ($this->form['uf'] ?? ''));
        $this->retemIssqn = filled($this->form['inscricao_municipal'] ?? null);
    }

    public function preencherCadastroIa(): void
    {
        $empresa = $this->empresa();
        abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa()
            && $this->formularioAberto
            && ($this->aba === 'tomadores' || ($this->aba === 'notas' && ! $this->resumoNota && $this->cadastroNota === 'tomadores')), 403);
        $dados = $this->interpretarCadastroIa((int) $empresa->empresa_operadora_id);
        if (! $dados) {
            return;
        }
        $nome = $dados['razao_social'] ?? $dados['nome'] ?? $dados['nome_fantasia'] ?? null;
        if ($nome !== null) {
            $dados['nome'] = $nome;
        }
        foreach (['nome', 'email', 'logradouro', 'numero', 'complemento', 'bairro', 'codigo_externo'] as $campo) {
            if (isset($dados[$campo])) {
                $this->form[$campo] = $dados[$campo];
            }
        }
        if (isset($dados['documento'])) {
            $this->form['documento'] = $this->formatarDocumento($dados['documento']);
            $this->updatedFormDocumento();
        }
        if (isset($dados['telefone'])) {
            $this->form['telefone'] = $this->formatarTelefone($dados['telefone']);
        }
        if (isset($dados['cep'])) {
            $this->form['cep'] = $this->formatarCep($dados['cep']);
        }
        if (isset($dados['codigo_municipio_ibge'])) {
            $this->form['codigo_municipio_ibge'] = $dados['codigo_municipio_ibge'];
            $this->updatedFormCodigoMunicipioIbge();
        }
        // Uma inscrição municipal não determina se o tomador retém ISSQN.
        if (isset($dados['inscricao_municipal'])) {
            if ($this->retemIssqn) {
                $this->form['inscricao_municipal'] = $dados['inscricao_municipal'];
            } else {
                $this->mensagemCadastroIa .= ' Inscrição municipal identificada; confira a retenção de ISSQN antes de informá-la.';
            }
        }
    }

    public function updatedFormDocumento(): void
    {
        $formatado = $this->formatarDocumento((string) ($this->form['documento'] ?? ''));
        if (($this->form['documento'] ?? '') !== $formatado) {
            $this->form['documento'] = $formatado;
        }
        $digitos = preg_replace('/\D/', '', $formatado) ?? '';
        if (! in_array(strlen($digitos), [11, 14], true)) {
            return;
        }
        if (validator(['documento' => $digitos], ['documento' => [new CnpjOuCpfValido]])->fails()) {
            $this->addError('form.documento', strlen($digitos) === 11 ? 'CPF inválido.' : 'CNPJ inválido.');

            return;
        }
        $this->resetValidation('form.documento');
    }

    public function consultarDocumento(): void
    {
        $this->empresa();
        $digitos = preg_replace('/\D/', '', (string) ($this->form['documento'] ?? '')) ?? '';
        if (! in_array(strlen($digitos), [11, 14], true) || validator(['documento' => $digitos], ['documento' => [new CnpjOuCpfValido]])->fails()) {
            $this->addError('form.documento', strlen($digitos) === 11 ? 'CPF inválido.' : (strlen($digitos) === 14 ? 'CNPJ inválido.' : 'Informe o CPF ou CNPJ completo.'));

            return;
        }
        $cadastro = app(ConsultaDocumentoNfse::class)->consultar($digitos, $this->empresaId);
        if (! $cadastro) {
            $this->addError('form.documento', 'Cadastro não encontrado.');

            return;
        }
        $this->resetValidation('form.documento');
        $this->aplicarCadastroDocumento($cadastro);
    }

    public function updatedFormEmail(): void
    {
        $email = trim((string) ($this->form['email'] ?? ''));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->addError('form.email', 'Informe um e-mail válido.');

            return;
        }
        $this->resetValidation('form.email');
    }

    public function updatedFormTelefone(): void
    {
        $formatado = $this->formatarTelefone((string) ($this->form['telefone'] ?? ''));
        if (($this->form['telefone'] ?? '') !== $formatado) {
            $this->form['telefone'] = $formatado;
        }
    }

    public function updatedFormCep(): void
    {
        $formatado = $this->formatarCep((string) ($this->form['cep'] ?? ''));
        if (($this->form['cep'] ?? '') !== $formatado) {
            $this->form['cep'] = $formatado;
        }
        $digitos = preg_replace('/\D/', '', $formatado) ?? '';
        if (strlen($digitos) !== 8) {
            $this->resetValidation('form.cep');

            return;
        }
        $endereco = app(ConsultaCepNfse::class)->consultar($digitos);
        if (! $endereco) {
            $this->addError('form.cep', 'CEP não encontrado. Confira o número ou informe o endereço.');

            return;
        }
        $this->resetValidation('form.cep');
        if ($endereco['logradouro'] !== '') {
            $this->form['logradouro'] = $endereco['logradouro'];
        }
        if ($endereco['bairro'] !== '') {
            $this->form['bairro'] = $endereco['bairro'];
        }
        if ($endereco['ibge'] !== '') {
            $this->form['codigo_municipio_ibge'] = $endereco['ibge'];
        }
        if ($endereco['uf'] !== '') {
            $this->form['uf'] = $endereco['uf'];
        }
    }

    public function updatedFormCodigoMunicipioIbge(): void
    {
        $this->form['uf'] = app(MunicipiosIbge::class)->uf((string) ($this->form['codigo_municipio_ibge'] ?? '')) ?? '';
    }

    public function updatedRetemIssqn(): void
    {
        if (! $this->retemIssqn) {
            $this->form['inscricao_municipal'] = '';
        }
    }

    public function escolherCodigoNacional(string $codigo): void
    {
        $this->exigirServico();
        abort_unless(app(CatalogoServicosNfse::class)->descricao('nacional', $codigo) !== null, 422, 'Código inexistente no Anexo B.');
        if (($this->form['codigo_tributacao_nacional'] ?? '') !== $codigo) {
            $this->form['codigo_tributacao_municipal'] = '';
            $this->form['nbs'] = '';
        }
        $this->form['codigo_tributacao_nacional'] = $codigo;
        $this->buscaNacional = '';
    }

    public function limparCodigoNacional(): void
    {
        $this->exigirServico();
        $this->form['codigo_tributacao_nacional'] = '';
        $this->form['codigo_tributacao_municipal'] = '';
        $this->form['nbs'] = '';
        $this->buscaNacional = '';
    }

    public function escolherNbs(string $codigo): void
    {
        $this->exigirServico();
        $catalogo = app(CatalogoServicosNfse::class);
        abort_unless(filled($this->form['codigo_tributacao_nacional'] ?? null) && $catalogo->descricao('nbs', $codigo) !== null, 422, 'Selecione uma NBS existente no catálogo oficial.');
        $this->form['nbs'] = $codigo;
        $this->buscaNbs = '';
    }

    public function limparNbs(): void
    {
        $this->exigirServico();
        $this->form['nbs'] = '';
        $this->buscaNbs = '';
    }

    public function escolherMunicipal(string $codigo): void
    {
        $this->exigirServico();
        $lista = app(CatalogoMunicipalNfse::class)->consultar($this->empresa()->id, (string) ($this->form['codigo_tributacao_nacional'] ?? ''));
        abort_unless(collect($lista)->contains('municipal', $codigo), 422, 'Selecione um código municipal da lista.');
        $this->form['codigo_tributacao_municipal'] = $codigo;
        $this->buscaMunicipal = '';
    }

    public function limparMunicipal(): void
    {
        $this->exigirServico();
        $this->form['codigo_tributacao_municipal'] = '';
        $this->buscaMunicipal = '';
    }

    public function escolherTomadorNota(string $id): void
    {
        abort_unless($this->formularioAberto && $this->aba === 'notas', 422);
        $tomador = Tomador::daEmpresa($this->empresa())->where('ativo', true)->findOrFail((int) $id);
        $this->nota['tomador_id'] = $tomador->id;
        $this->sugerirRetencao();
        $this->buscaTomador = '';
    }

    public function limparTomadorNota(): void
    {
        abort_unless($this->formularioAberto && $this->aba === 'notas', 422);
        $this->nota['tomador_id'] = '';
        $this->sugerirRetencao();
        $this->buscaTomador = '';
    }

    public function escolherServicoNota(string $id): void
    {
        abort_unless($this->formularioAberto && $this->aba === 'notas', 422);
        $this->preencherServicoNota((int) $id);
        $this->buscaServico = '';
    }

    public function limparServicoNota(): void
    {
        $this->retencaoSugerida = null;
        abort_unless($this->formularioAberto && $this->aba === 'notas', 422);
        $this->nota['servico_id'] = '';
        $this->modeloDescricaoNota = $this->descricaoAutomaticaNota = null;
        $this->nota['tributacao'] = $this->tributacaoVazia();
        $this->buscaServico = '';
    }

    private function exigirServico(): void
    {
        $this->empresa();
        abort_unless($this->formularioAberto && ($this->aba === 'servicos' || $this->cadastroNota === 'servicos'), 404);
    }

    public function inserirReferenciaDescricaoServico(): void
    {
        $this->exigirServico();
        $this->form['descricao'] = DescricaoNfse::incluirReferencia((string) ($this->form['descricao'] ?? ''));
    }

    private function preencherServicoNota(int $id): void
    {
        $servico = Servico::daEmpresa($this->empresa())->where('ativo', true)->findOrFail($id);
        $this->nota['servico_id'] = $servico->id;
        $this->modeloDescricaoNota = $servico->descricao;
        $this->nota['descricao'] = $this->descricaoAutomaticaNota = DescricaoNfse::renderizar($servico->descricao, $this->nota['competencia'] ?? null);
        $this->nota['valor'] = $servico->valor_padrao ?? '';
        $this->aplicarPerfilNota();
    }

    public function importarTabelaMunicipal(): void
    {
        $empresa = $this->empresa();
        abort_unless($this->formularioAberto && $this->aba === 'servicos' && app(PreparacaoNfse::class)->podeConfigurar(), 403);
        $this->validate(['tabelaMunicipal' => 'required|file|max:2048|extensions:csv,txt']);
        $csv = file_get_contents($this->tabelaMunicipal->getRealPath(), false, null, 0, 2097153);
        $quantidade = app(CatalogoMunicipalNfse::class)->importar($empresa->id, $csv === false ? '' : $csv);
        $this->reset('tabelaMunicipal');
        session()->flash('nfse_mensagem', $quantidade.' códigos complementares carregados para o município da empresa.');
    }

    public function abrirTributacaoServico(int $id): void
    {
        abort_unless($this->aba === 'servicos' && app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        $this->editar($id);
        $this->selecionarAbaServico('tributacao');
    }

    public function selecionarAbaServico(string $aba): void
    {
        $empresa = $this->empresa();
        abort_unless($this->formularioAberto && $this->aba === 'servicos' && in_array($aba, ['dados', 'tributacao'], true), 422);
        if ($aba === 'tributacao') {
            abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
            abort_unless($this->editandoId, 422, 'Salve o serviço antes de configurar a tributação.');
            Servico::daEmpresa($empresa)->findOrFail($this->editandoId);
        }
        if ($aba === 'dados' && $this->abaServico === 'tributacao' && $this->editandoId) {
            $this->form['nbs'] = Servico::daEmpresa($empresa)->findOrFail($this->editandoId)->nbs;
        }
        $this->abaServico = $aba;
    }

    public function salvarCadastro(bool $configurarTributacao = false): void
    {
        $empresa = $this->empresa();
        abort_unless($this->formularioAberto && in_array($this->aba, ['tomadores', 'servicos'], true), 422);
        $service = app(PreparacaoNfse::class);
        if ($configurarTributacao) {
            abort_unless($this->aba === 'servicos' && $service->podeConfigurarEmpresa(), 403);
            abort_unless((bool) ($this->form['ativo'] ?? false), 422, 'Ative o serviço para configurar sua tributação.');
        }
        if ($this->aba === 'tomadores' && ! $this->retemIssqn) {
            $this->form['inscricao_municipal'] = '';
        }
        $dados = array_map(fn ($valor) => $valor === '' ? null : $valor, $this->form);
        $registro = match ($this->aba) {
            'tomadores' => $service->salvarTomador($empresa->id, $this->editandoId, $dados),
            'servicos' => $service->salvarServico($empresa->id, $this->editandoId, $dados),
            default => abort(404),
        };
        if ($configurarTributacao) {
            $this->editar($registro->id);
            $this->selecionarAbaServico('tributacao');
        } else {
            $this->voltarListagem();
            $this->resetPage();
        }
        session()->flash('nfse_mensagem', 'Cadastro salvo.');
    }

    public function excluirServico(int $id): void
    {
        $empresa = $this->empresa();
        abort_unless($this->aba === 'servicos', 404);
        app(PreparacaoNfse::class)->excluirServico($empresa->id, $id);
        if ($this->formularioAberto) {
            $this->voltarListagem();
        }
        $this->resetValidation();
        session()->flash('nfse_mensagem', 'Serviço excluído.');
    }

    public function novaNota(): void
    {
        $this->retencaoSugerida = null;
        $empresa = $this->empresa();
        abort_unless($this->aba === 'notas' && Configuracao::daEmpresa($empresa)->value('habilitado_preparo'), 422);
        $this->voltarListagem();
        $this->formularioAberto = true;
        $this->intencao = (string) Str::uuid();
        $data = preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $this->competencia) && $this->competencia !== now()->format('Y-m')
            ? $this->competencia.'-01' : now()->toDateString();
        $this->nota = ['tomador_id' => '', 'servico_id' => '', 'competencia' => $data, 'descricao' => '', 'valor' => '',
            'tributacao' => $this->tributacaoVazia()];
        $this->resetValidation();
    }

    public function updatedNotaServicoId($id): void
    {
        abort_unless($this->formularioAberto && $this->aba === 'notas', 422);
        if (! $id) {
            $this->modeloDescricaoNota = $this->descricaoAutomaticaNota = null;

            return;
        }
        $this->preencherServicoNota((int) $id);
    }

    private function tributacaoVazia(): array
    {
        return array_replace(array_fill_keys(array_keys(NotaPortalNfse::ROTULOS_TRIBUTARIOS), ''), [
            'municipio_prestacao' => app(PerfisTributariosNfse::class)->municipioEmitente($this->empresa()) ?? '',
        ]);
    }

    #[Locked]
    public ?string $retencaoSugerida = null;

    private function resolverRetencao(): ?string
    {
        return app(\App\Services\Nfse\RetencaoAcervoNfse::class)->resolver(
            $this->empresa(), (int) ($this->nota['tomador_id'] ?? 0), (int) ($this->nota['servico_id'] ?? 0),
            (string) ($this->nota['competencia'] ?? ''), (string) ($this->nota['tributacao']['municipio_prestacao'] ?? '')
        );
    }

    private function sugerirRetencao(): void
    {
        if (empty($this->nota['servico_id'])) {
            $this->retencaoSugerida = null;

            return;
        }
        $anterior = $this->retencaoSugerida;
        $this->retencaoSugerida = $this->resolverRetencao();
        if ($this->retencaoSugerida !== null) {
            $this->nota['tributacao']['iss_retido'] = $this->retencaoSugerida === 'revisar' ? '' : $this->retencaoSugerida;
        } elseif ($anterior !== null) {
            $this->nota['tributacao']['iss_retido'] = '';
        }
    }

    public function updatedNotaTributacaoMunicipioPrestacao(): void
    {
        if ($this->formularioAberto && ! $this->resumoNota) {
            $this->sugerirRetencao();
        }
    }

    public function updatedNotaTributacaoIssRetido(): void
    {
        $this->retencaoSugerida = null;
    }

    public function aplicarPerfilNota(): void
    {
        abort_unless($this->formularioAberto && $this->aba === 'notas' && ! $this->resumoNota, 422);
        $empresa = $this->empresa();
        $this->nota['tributacao'] = array_replace($this->tributacaoVazia(), filled($this->nota['servico_id'] ?? null)
            ? app(PerfisTributariosNfse::class)->dadosParaNota($empresa, (int) $this->nota['servico_id'], (string) ($this->nota['competencia'] ?? ''))
            : []);
        $this->retencaoSugerida = null;
        $this->sugerirRetencao();
        $this->resetValidation();
    }

    private function atualizarDescricaoAutomaticaNota(): void
    {
        if ($this->modeloDescricaoNota !== null && ($this->nota['descricao'] ?? null) === $this->descricaoAutomaticaNota) {
            $this->nota['descricao'] = $this->descricaoAutomaticaNota = DescricaoNfse::renderizar($this->modeloDescricaoNota, $this->nota['competencia'] ?? null);
        }
    }

    public function updatedNotaCompetencia(): void
    {
        // A vigência muda os parâmetros. Não reaproveitar a tributação de outro período.
        if ($this->formularioAberto && ! $this->resumoNota && filled($this->nota['servico_id'] ?? null)) {
            $this->atualizarDescricaoAutomaticaNota();
            $this->aplicarPerfilNota();
        }
    }

    public function updatedNotaTributacaoCst($codigo): void
    {
        if (blank($codigo) || ! str_starts_with((string) ($this->nota['tributacao']['cclass_trib'] ?? ''), (string) $codigo)) {
            $this->nota['tributacao']['cclass_trib'] = '';
        }
    }

    public function updatedNotaTributacaoCclassTrib($codigo): void
    {
        if (preg_match('/^\d{6}$/D', (string) $codigo)) {
            $this->nota['tributacao']['cst'] = substr((string) $codigo, 0, 3);
        }
    }

    /** Salva sem conferir e volta à listagem, onde o rascunho pode ser emitido ou reaberto. */
    public function salvarRascunhoNota(): void
    {
        $registro = $this->persistirNota(false);
        if ($registro === null) {
            return;
        }
        $this->voltarListagem();
        session()->flash('nfse_mensagem', 'Rascunho #'.$registro->id.' salvo no IntegraExpert. Use "Emitir" na listagem quando quiser emitir.');
    }

    private function andamentoNota(string $etapa): void
    {
        if ($this->empresaId) {
            AndamentoNfse::informar($this->empresaId, $this->getId(), AndamentoNfse::ETAPAS_NOTA[$etapa] ?? 'Processando a nota');
        }
    }

    public function salvarNota(): void
    {
        $this->andamentoNota('conferir_nota');
        try {
            $this->persistirNota(true);
        } finally {
            if ($this->empresaId) {
                AndamentoNfse::limpar($this->empresaId, $this->getId());
            }
        }
    }

    private function persistirNota(bool $conferir): ?Nota
    {
        abort_unless($this->formularioAberto && $this->aba === 'notas', 422);
        $empresa = $this->empresa();
        $preparo = app(PreparacaoNfse::class);
        $portal = app(NotaPortalNfse::class);
        $this->resetValidation();
        session()->forget('nfse_mensagem');
        try {
            $this->atualizarDescricaoAutomaticaNota();
            if (filled($this->nota['servico_id'] ?? null) && filled($this->nota['competencia'] ?? null)) {
                $this->nota['tributacao'] = app(PerfisTributariosNfse::class)->completarMunicipioNota(
                    $empresa, (int) $this->nota['servico_id'], (string) $this->nota['competencia'], $this->nota['tributacao'] ?? []
                );
            }
            if ($this->retencaoSugerida !== null && $this->retencaoSugerida !== $this->resolverRetencao()) {
                throw ValidationException::withMessages(['nota.tributacao.iss_retido' => 'O contexto da retenção mudou. Recarregue o perfil ou indique a retenção desta nota.']);
            }
            if ($conferir && $preparo->podeEmitir()) {
                $tributacao = $portal->validarTributacao($this->nota['tributacao'] ?? [], true);
                if (filled($this->nota['servico_id'] ?? null) && filled($this->nota['competencia'] ?? null)) {
                    app(PerfisTributariosNfse::class)->validarContextoPortal($empresa, (int) $this->nota['servico_id'], (string) $this->nota['competencia'], $tributacao);
                }
                $this->nota['tributacao'] = $tributacao;
            }
            $registro = $preparo->salvarRascunho($empresa->id, $this->intencao, $this->nota, $this->notaId, $this->notaVersao);
            $this->carregarNota($registro);
            if (! $conferir || ! $preparo->podeEmitir()) {
                session()->flash('nfse_mensagem', 'Rascunho salvo no IntegraExpert. Ainda não conferido no portal.');

                return $registro;
            }
            if (\App\Services\Nfse\EmissaoApiNfse::canalApi($empresa)) {
                // Pela API não há etapa no portal: segue direto para o modal de emissão.
                if (! $registro->podeExcluirRascunho()) {
                    session()->flash('nfse_mensagem', 'Nota salva. Ela já tem uma tentativa de emissão registrada: confira o histórico antes de emitir.');

                    return $registro;
                }
                $this->voltarListagem();
                $this->abrirEmissaoRascunho($registro->id);

                return $registro;
            }
            $registro = $portal->executar($empresa->id, $registro->id, 'salvar', (int) $registro->versao, progresso: fn ($etapa) => $this->andamentoNota($etapa));
            $this->carregarNota($registro);
            if (($registro->portal['estado'] ?? '') === 'salva') {
                session()->flash('nfse_mensagem', 'Dados conferidos no portal. Revise o resumo antes de emitir.');
            }

            return $registro;
        } catch (ValidationException $e) {
            $this->resumoNota = false;
            $this->secaoNota = 'todas';
            foreach ($e->errors() as $campo => $mensagens) {
                $chave = in_array($campo, array_keys(NotaPortalNfse::ROTULOS_TRIBUTARIOS), true) ? 'nota.tributacao.'.$campo
                    : (in_array($campo, ['tomador_id', 'servico_id', 'competencia', 'descricao', 'valor'], true) ? 'nota.'.$campo : $campo);
                foreach ($mensagens as $mensagem) {
                    $this->addError($chave, $mensagem);
                }
            }

            return null;
        }
    }

    public function importarXmlAutorizado(): void
    {
        abort_unless($this->aba === 'notas' && $this->notaId !== null, 422);
        $this->validate(['xmlAutorizado' => 'required|file|max:8192']);
        $empresa = $this->empresa();
        $nota = Nota::daEmpresa($empresa)->where('status', 'emitida')->findOrFail($this->notaId);
        try {
            app(\App\Services\Nfse\DocumentosAutorizadosNfse::class)->guardarOriginal($empresa, $nota, $this->xmlAutorizado->get());
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['xmlAutorizado' => $e->getMessage()]);
        }
        $this->reset('xmlAutorizado');
        session()->flash('nfse_mensagem', 'XML autorizado armazenado. XML e PDF já podem ser baixados pelo IntegraExpert.');
    }

    public function excluirRascunhoNota(): void
    {
        abort_unless($this->aba === 'notas' && $this->notaId !== null && $this->notaVersao !== null, 422);
        app(PreparacaoNfse::class)->excluirRascunho($this->empresa()->id, $this->notaId, $this->notaVersao);
        $this->voltarListagem();
        $this->resetPage();
        session()->flash('nfse_mensagem', 'Rascunho excluído do IntegraExpert.');
    }

    public function abrirNota(int $id): void
    {
        $empresa = $this->empresa();
        abort_unless($this->aba === 'notas', 422);
        $registro = Nota::daEmpresa($empresa)->whereNull('importacao_id')->whereNull('recorrencia_id')->findOrFail($id);
        $this->voltarListagem();
        $this->carregarNota($registro);
    }

    private function carregarNota(Nota $registro): void
    {
        $this->retencaoSugerida = null;
        $this->notaId = $registro->id;
        $this->notaVersao = (int) $registro->versao;
        $this->intencao = $registro->intencao;
        $this->nota = $registro->only(['tomador_id', 'servico_id', 'descricao', 'valor']);
        $this->nota['competencia'] = $registro->competencia->toDateString();
        $this->modeloDescricaoNota = $this->descricaoAutomaticaNota = null;
        if ($registro->status === 'rascunho') {
            $modelo = Servico::daEmpresa($this->empresa())->whereKey($registro->servico_id)->value('descricao');
            if ($modelo !== null && DescricaoNfse::renderizar($modelo, $this->nota['competencia']) === $registro->descricao) {
                $this->modeloDescricaoNota = $modelo;
                $this->descricaoAutomaticaNota = $registro->descricao;
            }
        }
        $tributacao = $registro->snapshot['tributacao'] ?? [];
        if ($registro->status === 'rascunho' && blank($tributacao['municipio_prestacao'] ?? null)) {
            $tributacao = app(PerfisTributariosNfse::class)->completarMunicipioNota($this->empresa(), $registro->servico_id, $registro->competencia->toDateString(), $tributacao);
        }
        $this->nota['tributacao'] = array_replace($this->tributacaoVazia(), $tributacao);
        $this->formularioAberto = true;
        $this->resumoNota = true;
        $this->secaoNota = 'todas';
    }

    public function editarSecaoNota(string $secao): void
    {
        abort_unless(in_array($secao, ['tomador', 'servico', 'tributos', 'valores', 'todas'], true) && $this->notaId, 422);
        $n = Nota::daEmpresa($this->empresa())->findOrFail($this->notaId);
        abort_unless($n->status === 'rascunho' && $n->lote_id === null && ! in_array($n->portal['estado'] ?? '', ['salvando', 'emitindo', 'emitida', 'incerta'], true), 422);
        $this->resetValidation();
        $this->resumoNota = false;
        $this->secaoNota = $secao;
        $padroes = app(PerfisTributariosNfse::class)->dadosParaNota($this->empresa(), $n->servico_id, $n->competencia->toDateString());
        $preenchidos = array_filter($this->nota['tributacao'] ?? [], fn ($valor) => $valor !== '' && $valor !== null);
        $this->nota['tributacao'] = array_replace($this->tributacaoVazia(), $padroes, $preenchidos);
    }

    public function emitirNota(): void
    {
        abort_unless($this->formularioAberto && $this->aba === 'notas' && $this->resumoNota && $this->notaId, 422);
        session()->forget('nfse_mensagem');
        $this->andamentoNota('conferir_nota');
        try {
            $registro = app(NotaPortalNfse::class)->executar($this->empresa()->id, $this->notaId, 'emitir', $this->notaVersao, progresso: fn ($etapa) => $this->andamentoNota($etapa));
        } finally {
            AndamentoNfse::limpar($this->empresaId, $this->getId());
        }
        $this->carregarNota($registro);
        if ($registro->status === 'emitida') {
            session()->flash('nfse_mensagem', 'Nota emitida.');
        }
    }

    public function editarCadastroDaNota(string $tipo): void
    {
        abort_unless($this->formularioAberto && $this->aba === 'notas' && ! $this->resumoNota && in_array($tipo, ['tomadores', 'servicos'], true), 422);
        $empresa = $this->empresa();
        $registro = $tipo === 'tomadores'
            ? Tomador::daEmpresa($empresa)->where('ativo', true)->findOrFail($this->nota['tomador_id'] ?? 0)
            : Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($this->nota['servico_id'] ?? 0);
        $this->limparCadastroIa();
        $this->cadastroNota = $tipo;
        $this->editandoId = $registro->id;
        $this->form = $registro->only($registro->getFillable());
        if ($tipo === 'tomadores') {
            $this->formatarFormTomador();
        }
    }

    public function novoTomadorDaNota(): void
    {
        abort_unless($this->formularioAberto && $this->aba === 'notas' && ! $this->resumoNota, 422);
        $this->empresa();
        $busca = trim($this->buscaTomador);
        $this->limparCadastroIa();
        $this->resetValidation();
        $this->cadastroNota = 'tomadores';
        $this->editandoId = null;
        $this->retemIssqn = false;
        $this->form = array_fill_keys((new Tomador)->getFillable(), '');
        $this->form['ativo'] = true;
        if (preg_match('/^[\d.\/\-\s]+$/D', $busca)) {
            $this->form['documento'] = $this->formatarDocumento($busca);
        } else {
            $this->form['nome'] = $busca;
        }
    }

    public function fecharCadastroDaNota(): void
    {
        $this->limparCadastroIa();
        $this->cadastroNota = '';
        $this->editandoId = null;
        $this->form = [];
        $this->resetValidation();
    }

    public function salvarCadastroDaNota(): void
    {
        abort_unless($this->aba === 'notas' && $this->formularioAberto && ! $this->resumoNota && in_array($this->cadastroNota, ['tomadores', 'servicos'], true), 422);
        $service = app(PreparacaoNfse::class);
        $dados = array_map(fn ($v) => $v === '' ? null : $v, $this->form);
        if ($this->cadastroNota === 'tomadores') {
            $tomador = $service->salvarTomador($this->empresa()->id, $this->editandoId, $dados);
            if (! $this->editandoId) {
                $this->escolherTomadorNota((string) $tomador->id);
            }
        } else {
            $service->salvarServico($this->empresa()->id, $this->editandoId, $dados);
        }
        $this->fecharCadastroDaNota();
    }

    public function render()
    {
        $empresa = $this->empresaId ? $this->empresa() : null;
        $registros = null;
        $resumoNotas = [];
        $lotesNotas = $selecionadasListagem = $notasConfirmacao = $lotesDaPagina = collect();
        $totalProntas = 0;
        $valorProntas = 0;
        $emissaoEmAndamento = false;
        $tomadores = collect();
        $servicos = collect();
        $configuracao = null;
        $avisoEnderecoIncompleto = null;
        $opcoesNacional = $opcoesNbs = $opcoesMunicipais = $opcoesTomador = $opcoesServico = $codigosMunicipais = [];
        $descricaoNacional = $descricaoNbs = null;
        $catalogoErro = false;
        $notaSalva = $empresa && $this->notaId ? Nota::daEmpresa($empresa)->findOrFail($this->notaId) : null;
        $classificacoesNota = $indicadoresNota = collect();
        $avisoEnderecoNota = $empresa && $this->aba === 'notas' && $this->formularioAberto ? $this->avisoEnderecoNota($empresa, $notaSalva) : null;
        if ($empresa) {
            $configuracao = Configuracao::daEmpresa($empresa)->first();
            if ($this->aba === 'notas') {
                if ($this->formularioAberto) {
                    $tomadores = Tomador::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'documento']);
                    $servicos = Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'codigo', 'nbs', 'codigo_tributacao_nacional']);
                    $opcoesTomador = ComboboxNfse::filtrar($tomadores, $this->buscaTomador, fn ($t) => $t->id, fn ($t) => $t->nome, fn ($t) => $t->documento);
                    $opcoesServico = ComboboxNfse::filtrar($servicos, $this->buscaServico, fn ($s) => $s->id, fn ($s) => $s->codigo.' — '.$s->nome);
                }
                $dados = $this->consultaListagemNotas();
                $registros = $dados['registros'];
                $resumoNotas = $dados['resumo'];
                $lotesNotas = $dados['lotes'];
                $lotesDaPagina = \App\Models\Nfse\Lote::daEmpresa($empresa)
                    ->whereIn('id', $registros->getCollection()->pluck('lote_id')->filter()->unique())->get()->keyBy('id');
                $totalProntas = (clone $dados['prontas'])->count();
                $valorProntas = (clone $dados['prontas'])->sum('valor');
                $selecionadasListagem = (clone $dados['prontas'])->whereIn('id', array_keys($this->notasSelecionadas))->get();
                $notasConfirmacao = (clone $dados['prontas'])->whereIn('id', array_keys($this->confirmacaoEmissao))->get();
                $emissaoEmAndamento = \App\Models\Nfse\Lote::daEmpresa($empresa)->where('status', 'emitindo')->exists();
            } elseif (in_array($this->aba, ['tomadores', 'servicos'], true)) {
                $query = $this->aba === 'tomadores' ? Tomador::daEmpresa($empresa) : Servico::daEmpresa($empresa);
                if ($this->aba === 'tomadores' && $this->somenteEnderecoIncompleto) $query->enderecoIncompleto();
                $registros = $query->where(function ($q) {
                    $q->where('nome', 'like', '%'.$this->busca.'%');
                    $q->orWhere($this->aba === 'tomadores' ? 'documento' : 'codigo', 'like', '%'.$this->busca.'%');
                })->orderBy('nome')->paginate(20);
                if ($this->aba === 'tomadores' && $registros->getCollection()->contains(fn ($t) => $t->enderecoIncompleto())) {
                    // O endereço só impede a emissão nos serviços que o exigem (ExigenciaEnderecoTomadorNfse).
                    $exigem = app(ExigenciaEnderecoTomadorNfse::class)->servicosQueExigem($empresa, now()->toDateString());
                    $avisoEnderecoIncompleto = ['texto' => ExigenciaEnderecoTomadorNfse::avisoCadastro($exigem), 'impede' => $exigem !== [],
                        'detalhe' => implode('; ', array_map(fn ($s) => $s['nome'].': '.ExigenciaEnderecoTomadorNfse::descreverMotivos($s), $exigem))];
                }
            }
        }
        if ($empresa && $this->formularioAberto && ($this->aba === 'servicos' || $this->cadastroNota === 'servicos')) {
            try {
                $catalogo = app(CatalogoServicosNfse::class);
                $descricaoNacional = $catalogo->descricao('nacional', (string) ($this->form['codigo_tributacao_nacional'] ?? ''));
                $descricaoNbs = $catalogo->descricao('nbs', (string) ($this->form['nbs'] ?? ''));
                if (blank($this->form['codigo_tributacao_nacional'] ?? null)) {
                    $opcoesNacional = array_map(fn ($item) => ['valor' => $item['codigo'], 'titulo' => CatalogoServicosNfse::pontuarNacional($item['codigo']).' - '.$item['descricao'], 'detalhe' => ''], $catalogo->buscar('nacional', $this->buscaNacional));
                }
                if (blank($this->form['nbs'] ?? null) && filled($this->form['codigo_tributacao_nacional'] ?? null)) {
                    $opcoesNbs = array_map(fn ($item) => ['valor' => $item['codigo'], 'titulo' => $item['codigo'].' - '.$item['descricao'], 'detalhe' => ''], trim($this->buscaNbs) === ''
                        ? $catalogo->buscarNbsDoNacional((string) $this->form['codigo_tributacao_nacional'], '')
                        : $catalogo->buscar('nbs', $this->buscaNbs));
                }
            } catch (\RuntimeException) {
                $catalogoErro = true;
            }
            $codigosMunicipais = app(CatalogoMunicipalNfse::class)->consultar($empresa->id, (string) ($this->form['codigo_tributacao_nacional'] ?? ''));
            if (blank($this->form['codigo_tributacao_municipal'] ?? null)) {
                $nacional = (string) ($this->form['codigo_tributacao_nacional'] ?? '');
                $opcoesMunicipais = ComboboxNfse::filtrar($codigosMunicipais, $this->buscaMunicipal, fn ($item) => $item['municipal'], fn ($item) => CatalogoServicosNfse::pontuarMunicipal($nacional, $item['municipal']).' - '.$item['descricao']);
            }
        }
        $localEmitente = $empresa ? app(MunicipiosIbge::class)->rotuloCadastro($empresa->codigo_municipio_ibge, $empresa->municipio, $empresa->uf) : '';
        $paisEmitente = $empresa ? 'Brasil' : '';
        if ($empresa && $this->aba === 'notas' && $this->formularioAberto && ! $this->resumoNota) {
            $mes = substr($this->nota['competencia'] ?? '', 0, 7);
            if (preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $mes)) {
                $catalogo = app(\App\Services\Nfse\CatalogoTributarioNfse::class);
                if ($v = $catalogo->atual()) {
                    $classificacoesNota = $catalogo->consulta($v->id, $mes)->get();
                }
                $indicadores = app(\App\Services\Nfse\CatalogoIndicadoresNfse::class);
                if ($v = $indicadores->atual()) {
                    $indicadoresNota = $indicadores->consulta($v->id, $mes)->get();
                }
            }
        }

        return view('livewire.nfse.central-emissao', compact('empresa', 'registros', 'resumoNotas', 'lotesNotas', 'lotesDaPagina', 'totalProntas', 'valorProntas', 'selecionadasListagem', 'notasConfirmacao', 'emissaoEmAndamento', 'tomadores', 'servicos', 'configuracao',
            'notaSalva', 'classificacoesNota', 'indicadoresNota', 'opcoesNacional', 'opcoesNbs', 'opcoesMunicipais', 'opcoesTomador', 'opcoesServico', 'codigosMunicipais', 'descricaoNacional', 'descricaoNbs', 'catalogoErro', 'localEmitente', 'paisEmitente', 'avisoEnderecoIncompleto', 'avisoEnderecoNota'))
            ->layout($this->layout);
    }

    /**
     * Aviso de endereço do tomador incompleto na nota: se impede a emissão e por quê (ExigenciaEnderecoTomadorNfse).
     * No resumo vale o snapshot, o mesmo que o lote confere; no formulário, a tributação em edição.
     *
     * @return array{texto: string, impede: bool}|null
     */
    private function avisoEnderecoNota($empresa, ?Nota $notaSalva): ?array
    {
        $regra = app(ExigenciaEnderecoTomadorNfse::class);
        if ($this->resumoNota) {
            if (! $notaSalva || in_array($notaSalva->status, ['emitida', 'cancelada'], true)
                || ExigenciaEnderecoTomadorNfse::faltantes((array) data_get($notaSalva->snapshot, 'tomador', [])) === []) {
                return null;
            }
            $avaliacao = $regra->daNota($notaSalva);
        } else {
            $tomador = filled($this->nota['tomador_id'] ?? null) ? Tomador::daEmpresa($empresa)->find((int) $this->nota['tomador_id']) : null;
            if (! $tomador || ! $tomador->enderecoIncompleto()) {
                return null;
            }
            $servico = filled($this->nota['servico_id'] ?? null) ? Servico::daEmpresa($empresa)->find((int) $this->nota['servico_id']) : null;
            if (! $servico) {
                return ['texto' => 'Endereço do tomador incompleto. Escolha o serviço para saber se ele impede a emissão.', 'impede' => false];
            }
            $competencia = (string) ($this->nota['competencia'] ?? '');
            $avaliacao = $regra->avaliar((array) ($this->nota['tributacao'] ?? []), (string) $servico->codigo_tributacao_nacional,
                preg_match('/^\d{4}-\d{2}-\d{2}$/D', $competencia) ? $competencia : now()->toDateString());
        }
        $impede = ExigenciaEnderecoTomadorNfse::exige($avaliacao);

        return ['texto' => ExigenciaEnderecoTomadorNfse::avisoNota($avaliacao).($impede ? '. Complete o endereço do tomador antes de emitir.' : '.'), 'impede' => $impede];
    }

    private function aplicarCadastroDocumento(array $cadastro): void
    {
        foreach (['nome', 'email', 'logradouro', 'numero', 'complemento', 'bairro', 'inscricao_municipal'] as $campo) {
            if (($cadastro[$campo] ?? '') !== '') {
                $this->form[$campo] = $cadastro[$campo];
            }
        }
        if (($cadastro['telefone'] ?? '') !== '') {
            $this->form['telefone'] = $this->formatarTelefone($cadastro['telefone']);
        }
        if (($cadastro['cep'] ?? '') !== '') {
            $this->form['cep'] = $this->formatarCep($cadastro['cep']);
        }
        if (($cadastro['ibge'] ?? '') !== '') {
            $this->form['codigo_municipio_ibge'] = $cadastro['ibge'];
            $this->form['uf'] = $cadastro['uf'] ?? '';
        } elseif (($cadastro['uf'] ?? '') !== '') {
            $this->form['uf'] = $cadastro['uf'];
        }
    }

    private function formatarDocumento(string $valor): string
    {
        $digitos = substr(preg_replace('/\D/', '', $valor) ?? '', 0, 14);
        if (strlen($digitos) <= 11) {
            $saida = substr($digitos, 0, 3);
            if (strlen($digitos) > 3) {
                $saida .= '.'.substr($digitos, 3, 3);
            }
            if (strlen($digitos) > 6) {
                $saida .= '.'.substr($digitos, 6, 3);
            }
            if (strlen($digitos) > 9) {
                $saida .= '-'.substr($digitos, 9, 2);
            }

            return $saida;
        }
        $saida = substr($digitos, 0, 2);
        if (strlen($digitos) > 2) {
            $saida .= '.'.substr($digitos, 2, 3);
        }
        if (strlen($digitos) > 5) {
            $saida .= '.'.substr($digitos, 5, 3);
        }
        if (strlen($digitos) > 8) {
            $saida .= '/'.substr($digitos, 8, 4);
        }
        if (strlen($digitos) > 12) {
            $saida .= '-'.substr($digitos, 12, 2);
        }

        return $saida;
    }

    private function formatarTelefone(string $valor): string
    {
        $digitos = substr(preg_replace('/\D/', '', $valor) ?? '', 0, 11);
        $tamanho = strlen($digitos);
        if ($tamanho < 3) {
            return $digitos;
        }
        $meio = $tamanho > 10 ? 5 : 4;
        $saida = '('.substr($digitos, 0, 2).') '.substr($digitos, 2, $meio);
        $resto = substr($digitos, 2 + $meio);
        if ($resto !== '') {
            $saida .= '-'.$resto;
        }

        return $saida;
    }

    private function formatarCep(string $valor): string
    {
        $digitos = substr(preg_replace('/\D/', '', $valor) ?? '', 0, 8);
        if (strlen($digitos) <= 5) {
            return $digitos;
        }

        return substr($digitos, 0, 5).'-'.substr($digitos, 5);
    }
}
