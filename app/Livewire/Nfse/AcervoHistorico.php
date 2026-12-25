<?php

namespace App\Livewire\Nfse;

use App\Models\AutomacaoExecucao;
use App\Models\Empresa;
use App\Models\Nfse\Nota;
use App\Services\AutomacaoFiscal\RecuperacaoFilaAutomacoes;
use App\Services\Nfse\AcervoHistoricoNfse;
use App\Services\Nfse\CadastrosAcervoNfse;
use App\Services\Nfse\CargaInicialNfse;
use App\Services\Nfse\EnriquecimentoAcervoNfse;
use App\Services\Nfse\OnboardingAutomacaoNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\RetencaoAcervoNfse;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class AcervoHistorico extends Component
{
    use WithPagination;

    #[Locked]
    public int $empresaId;

    #[Locked]
    public ?int $documentoId = null;

    public string $busca = '';

    public string $filtro = 'todos';

    public bool $exibirResumoTributario = false;

    public function alternarResumoTributario(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        app(AcervoHistoricoNfse::class)->empresaSelecionada($this->empresaId);
        $this->exibirResumoTributario = ! $this->exibirResumoTributario;
    }

    public function mount(int $empresaId): void
    {
        app(AcervoHistoricoNfse::class)->empresaSelecionada($empresaId);
        $this->empresaId = $empresaId;
    }

    public function updatedBusca(): void
    {
        $this->resetPage();
    }

    public function updatedFiltro(): void
    {
        $this->resetPage();
    }

    #[Locked]
    public int $versaoIss = 0;

    public string $escopoIss = 'combinacao';

    public string $decisao = '';

    public string $vigencia = '';

    public function confirmarRetencao(): void
    {
        $empresa = app(AcervoHistoricoNfse::class)->empresaSelecionada($this->empresaId);
        $regras = app(RetencaoAcervoNfse::class);
        $regras->confirmar($empresa, (int) $this->documentoId, $this->escopoIss, $this->decisao, $this->vigencia, $this->versaoIss);
        $this->versaoIss = $regras->versao($empresa);
        $this->decisao = '';
        $this->mensagem = 'Regra de retenção registrada para a vigência selecionada.';
    }

    public function abrirDetalhes(int $id): void
    {
        $acervo = app(AcervoHistoricoNfse::class);
        $nota = $acervo->notas($acervo->empresaSelecionada($this->empresaId))->findOrFail($id);
        $this->documentoId = $nota->id;
        $this->reset('decisao', 'escopoIss', 'vigencia', 'mensagem');
        $this->resetValidation();
        $this->versaoIss = app(RetencaoAcervoNfse::class)->versao($acervo->empresaSelecionada($this->empresaId));
    }

    public function fecharDetalhes(): void
    {
        $this->documentoId = null;
    }

    public function preparar(int $id): void
    {
        $acervo = app(AcervoHistoricoNfse::class);
        $empresa = $acervo->empresaSelecionada($this->empresaId);
        DB::transaction(function () use ($acervo, $empresa, $id) {
            $nota = $acervo->notas($empresa)->whereNull('nfse_enriquecimento_status')->lockForUpdate()->findOrFail($id);
            app(EnriquecimentoAcervoNfse::class)->registrar($empresa, [$nota->id]);
        });
    }

    public array $selecionados = [];

    public array $ajustes = [];

    public string $mensagem = '';

    public function editarSugestao(int $id): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $empresa = app(AcervoHistoricoNfse::class)->empresaSelecionada($this->empresaId);
        $cadastros = app(CadastrosAcervoNfse::class);
        $nota = $cadastros->emitidas($empresa)->whereNotNull('nfse_grupo')->whereNull('nfse_servico_id')->findOrFail($id);
        $this->ajustes[$id] = $cadastros->sugestao($nota);
    }

    public function confirmarServicos(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $empresa = app(AcervoHistoricoNfse::class)->empresaSelecionada($this->empresaId);
        $ids = $this->validate(['selecionados' => 'required|array|min:1|max:10', 'selecionados.*' => 'integer|distinct',
            'ajustes.*' => 'array', 'ajustes.*.*' => 'nullable|string|max:2000'])['selecionados'];
        DB::transaction(function () use ($empresa, $ids) {
            foreach ($ids as $id) {
                app(CadastrosAcervoNfse::class)->confirmar($empresa, (int) $id, $this->ajustes[$id] ?? []);
            }
        });
        $this->mensagem = count($ids).' grupo(s) de serviços vinculado(s).';
        $this->reset('selecionados', 'ajustes');
        $this->resetPage('grupos');
    }

    public function revisar(int $id): void
    {
        $empresa = app(AcervoHistoricoNfse::class)->empresaSelecionada($this->empresaId);
        app(CadastrosAcervoNfse::class)->processar($empresa, $id);
        $this->mensagem = 'Conferência atualizada.';
    }

    public function analisarAnteriores(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $empresa = app(AcervoHistoricoNfse::class)->empresaSelecionada($this->empresaId);
        abort_unless(app(OnboardingAutomacaoNfse::class)->situacao($empresa) === 'configurada', 422);
        $quantidade = app(CadastrosAcervoNfse::class)->emitidas($empresa)->whereNull('nfse_cadastro')
            ->update(['nfse_enriquecimento_status' => 'pendente']);
        app(EnriquecimentoAcervoNfse::class)->tentarDespachar($empresa->empresa_operadora_id);
        $this->mensagem = "$quantidade XML(s) aguardando reanálise na fila.";
    }

    public function continuarProcessamento(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $acervo = app(AcervoHistoricoNfse::class);
        $empresa = $acervo->empresaSelecionada($this->empresaId);
        $andamento = app(\App\Services\Nfse\AcompanhamentoOnboardingNfse::class)->consultar($empresa);
        if ($andamento['estado'] !== 'preparando_documentos' || $andamento['prontas'] !== $andamento['total']) {
            $this->mensagem = 'O processamento ainda não pode ser retomado. Confira a preparação da empresa.';
            return;
        }

        $servico = app(EnriquecimentoAcervoNfse::class);
        try {
            $recuperadas = 0;
            $usuario = auth()->user();
            if ($usuario->isSuperAdmin() || $usuario->isEscritorioAdmin() || $usuario->isGerente()) {
                $recuperadas = app(RecuperacaoFilaAutomacoes::class)->recuperar((int) $empresa->empresa_operadora_id);
            }
            $enviado = DB::transaction(function () use ($acervo, $empresa, $servico) {
                \App\Models\EmpresasOperadora::where('ativo', true)->lockForUpdate()->findOrFail($empresa->empresa_operadora_id);
                // Inclui documentos do histórico anterior que ainda não receberam um estado.
                $acervo->notas($empresa)->whereNull('nfse_enriquecimento_status')
                    ->update(['nfse_enriquecimento_status' => 'pendente']);
                return $servico->despachar((int) $empresa->empresa_operadora_id, (int) $empresa->id);
            }, 3);
        } catch (\Throwable $e) {
            report($e);
            $this->mensagem = 'Não foi possível enviar os XMLs à fila. Solicite apoio ao suporte.';
            return;
        }

        $this->mensagem = ($recuperadas ? "$recuperadas bloqueio(s) antigo(s) recuperado(s). " : '')
            .($enviado ? 'Primeiro XML encaminhado à fila. Os próximos serão processados automaticamente.'
                : 'Nenhum novo XML foi encaminhado agora. Confira as consultas bloqueadoras no diagnóstico.');
    }

    public function retomar(): void
    {
        abort_unless(auth()->user()?->isSuperAdmin(), 403);
        $acervo = app(AcervoHistoricoNfse::class);
        $empresa = $acervo->empresaSelecionada($this->empresaId);
        abort_unless(app(OnboardingAutomacaoNfse::class)->situacao($empresa) === 'configurada', 422);
        $falhas = $acervo->notas($empresa)->whereIn('nfse_enriquecimento_status', ['acesso_pendente', 'falha', 'detalhes_portal'])
            ->update(['nfse_enriquecimento_status' => 'pendente', 'nfse_enriquecimento_erro' => null,
                'nfse_enriquecimento_tentativas' => 0, 'nfse_enriquecimento_repetir_em' => null]);
        $periodos = $this->periodos($empresa)->whereIn('status', ['falha', 'sucesso_parcial'])->update([
            'status' => 'pendente', 'etapa_atual' => 'aguardando_fila', 'tentativa' => DB::raw('tentativa + 1'),
            'iniciada_em' => null, 'finalizada_em' => null, 'mensagem_usuario' => 'Aguardando nova consulta.',
        ]);
        app(CargaInicialNfse::class)->despachar($empresa->empresa_operadora_id);
        app(EnriquecimentoAcervoNfse::class)->tentarDespachar($empresa->empresa_operadora_id, $empresa->id);
        $this->mensagem = "$periodos período(s) e $falhas documento(s) registrados para nova tentativa. Os XMLs conferidos foram preservados.";
    }

    private function periodos(Empresa $empresa)
    {
        return AutomacaoExecucao::where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('empresa_id', $empresa->id)->where('gatilho', CargaInicialNfse::GATILHO);
    }

    public function render()
    {
        $acervo = app(AcervoHistoricoNfse::class);
        $empresa = $acervo->empresaSelecionada($this->empresaId);
        $query = $acervo->notas($empresa);
        $busca = trim(mb_substr($this->busca, 0, 100));
        if ($busca !== '') {
            $query->where(fn ($q) => $q->where('nome_destinatario', 'like', '%'.$busca.'%')
                ->orWhere('cnpj_destinatario', 'like', '%'.$busca.'%')
                ->orWhere('numero', 'like', '%'.$busca.'%')
                ->orWhere('chave_acesso', 'like', '%'.$busca.'%'));
        }
        if ($this->filtro === 'revisao') {
            $query->whereIn('nfse_cadastro', ['revisar', 'divergente', 'incompleto', 'inativo', 'ambiguo']);
        } elseif ($this->filtro === 'pendentes') {
            $query->where(fn ($q) => $q->whereNull('nfse_enriquecimento_status')->orWhereIn('nfse_enriquecimento_status', ['pendente', 'na_fila', 'executando']));
        } elseif (in_array($this->filtro, ['xml_confirmado', 'detalhes_portal', 'acesso_pendente', 'falha'], true)) {
            $query->where('nfse_enriquecimento_status', $this->filtro);
        }
        $notas = $query->orderByDesc('data_emissao')->orderByDesc('id')->paginate(20);
        $centrais = Nota::daEmpresa($empresa)->whereIn('portal->chave', $notas->pluck('chave_acesso')->all())
            ->where('status', 'emitida')->get(['id', 'portal', 'competencia'])->keyBy(fn ($n) => data_get($n->portal, 'chave'));

        $cadastros = app(CadastrosAcervoNfse::class);
        $tecnico = auth()->user()?->isSuperAdmin();
        $grupos = $origens = collect();
        // A busca dos seis meses é acompanhada por todos que consultam o acervo.
        $janelas = $this->periodos($empresa)->orderByDesc('periodo_fim')->get(['gatilho', 'status', 'etapa_atual', 'tentativa', 'periodo_inicio', 'periodo_fim', 'finalizada_em']);
        $andamento = app(PreparacaoNfse::class)->podeEmitir()
            ? app(\App\Services\Nfse\AcompanhamentoOnboardingNfse::class)->consultar($empresa) : null;
        if ($tecnico) {
            $grupos = $cadastros->grupos($empresa)->paginate(10, ['*'], 'grupos');
            $origens = $cadastros->emitidas($empresa)->whereIn('id', $grupos->pluck('origem'))->get()->keyBy('id');
        }
        $contagens = $cadastros->emitidas($empresa)->selectRaw('nfse_cadastro, count(*) as total')
            ->groupBy('nfse_cadastro')->pluck('total', 'nfse_cadastro');
        $revisar = $contagens->only(['revisar', 'divergente', 'incompleto', 'inativo', 'ambiguo'])->sum();
        $vinculos = $cadastros->emitidas($empresa)->whereIn('nfse_cadastro', ['criado', 'vinculado', 'complementado'])
            ->distinct()->count('nfse_tomador_id');

        $detalhe = $this->documentoId ? $acervo->notas($empresa)->findOrFail($this->documentoId) : null;

        return view('livewire.nfse.acervo-historico', compact('janelas', 'grupos', 'origens', 'revisar', 'vinculos', 'contagens') + [
            'notas' => $notas,
            'resumo' => $acervo->resumo($empresa),
            'andamento' => $andamento,
            'situacaoAutomacao' => app(\App\Services\Nfse\OnboardingAutomacaoNfse::class)->situacao($empresa),
            'centrais' => $centrais,
            'detalhe' => $detalhe,
            'padroes' => $detalhe && $cadastros->emitidas($empresa)->whereKey($detalhe->id)->exists()
                ? app(RetencaoAcervoNfse::class)->historico($empresa, $detalhe) : [],
            'resumoTributario' => $tecnico && $this->exibirResumoTributario ? app(RetencaoAcervoNfse::class)->resumoHistorico($empresa) : null,
            'podeDefinir' => app(PreparacaoNfse::class)->podeGerenciarPerfis(),
        ]);
    }
}
