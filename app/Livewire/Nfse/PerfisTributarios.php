<?php

namespace App\Livewire\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\PerfilTributario;
use App\Models\Nfse\Servico;
use App\Services\Nfse\AcessoEmissaoNfse;
use App\Services\Nfse\CatalogoTributarioNfse;
use App\Services\Nfse\CatalogoIndicadoresNfse;
use App\Services\Nfse\CatalogoServicosNfse;
use Illuminate\Support\Facades\DB;
use App\Services\Nfse\PerfisTributariosNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class PerfisTributarios extends Component
{
    use WithPagination;

    protected $layout = 'components.layouts.app';

    #[Locked]
    public ?int $empresaId = null;

    #[Locked]
    public ?int $servicoFixoId = null;

    #[Locked]
    public bool $formularioAberto = false;

    #[Locked]
    public ?int $perfilEditandoId = null;

    #[Locked]
    public ?string $revisaoOriginal = null;

    public string $servicoId = '';
    public string $vigencia = '';
    public bool $confirmado = false;

    public bool $padraoServicos = false;

    public string $buscaClassificacao = '';

    public string $buscaIndicador = '';

    public string $buscaNbs = '';

    #[Locked]
    public ?string $nbsPendente = null;

    #[Locked]
    public ?string $nbsAnterior = null;

    #[Locked]
    public bool $alterandoNbs = false;

    #[Locked]
    public ?int $versaoRevisada = null;

    #[Locked]
    public ?int $versaoIndopRevisada = null;

    public array $form = [
        'regime' => '', 'regApTribSN' => null, 'municipio_prestacao' => '',
        'iss' => '', 'iss_retido' => '', 'aliquota_iss' => null,
        'regime_especial' => '', 'regime_especial_codigo' => null, 'deducoes_beneficios' => '',
        'pis_cofins_situacao' => null, 'aliquota_pis' => null, 'aliquota_cofins' => null,
        'retencoes' => ['irrf' => '', 'pis' => '', 'cofins' => '', 'csll' => '', 'inss' => ''],
        'ibscbs' => '', 'cst' => null, 'cclass_trib' => null, 'ind_op' => null,
        'percentuais_tributos' => ['pTotTribFed' => '', 'pTotTribEst' => '', 'pTotTribMun' => ''],
        'fundamento' => '',
    ];

    public function mount(?int $servicoFixoId = null, ?int $empresaEsperadaId = null): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        $this->vigencia = now()->format('Y-m');
        if ($id = session('empresa_selecionada_id')) {
            $this->empresaId = app(AcessoEmissaoNfse::class)->empresaIndividual((int) $id)->id;
        }
        if ($servicoFixoId !== null) {
            abort_unless($empresaEsperadaId && $this->empresaId === $empresaEsperadaId, 403);
            $this->servicoFixoId = Servico::daEmpresa($this->empresa())->findOrFail($servicoFixoId)->id;
            $this->servicoId = (string) $this->servicoFixoId;
        }
    }

    public function novoPerfil(): void
    {
        $empresa = $this->empresa();
        $this->voltarListagem();
        $this->vigencia = now()->format('Y-m');
        $this->form['regime'] = Configuracao::daEmpresa($empresa)->value('regime_tributario') ?? '';
        if ($this->servicoFixoId !== null) {
            Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($this->servicoFixoId);
        }
        $this->form['municipio_prestacao'] = app(PerfisTributariosNfse::class)->municipioEmitente($empresa) ?? '';
        $this->formularioAberto = true;
    }

    public function voltarListagem(): void
    {
        $this->formularioAberto = false;
        $this->reset('perfilEditandoId', 'revisaoOriginal', 'form', 'servicoId', 'confirmado', 'padraoServicos', 'buscaClassificacao', 'buscaIndicador', 'buscaNbs', 'nbsPendente', 'nbsAnterior', 'alterandoNbs', 'versaoRevisada', 'versaoIndopRevisada');
        if ($this->servicoFixoId !== null) {
            $this->servicoId = (string) $this->servicoFixoId;
        }
        $this->resetValidation();
    }

    public function updated(string $campo): void
    {
        if (! in_array($campo, ['confirmado', 'buscaClassificacao', 'buscaIndicador', 'buscaNbs'], true)) {
            $this->confirmado = false;
        }
        if ($campo === 'servicoId') {
            $this->reset('buscaNbs', 'nbsPendente', 'nbsAnterior', 'alterandoNbs');
        }
        if ($campo === 'form.regime' && $this->form['regime'] !== 'simples_nacional') {
            $this->form['regApTribSN'] = null;
        }
        if ($campo === 'form.cst') {
            $classe = (string) ($this->form['cclass_trib'] ?? '');
            $this->buscaClassificacao = '';
            if ($classe !== '' && (blank($this->form['cst']) || ! str_starts_with($classe, (string) $this->form['cst']))) {
                $this->form['cclass_trib'] = null;
            }
            $this->versaoRevisada = filled($this->form['cst']) || filled($this->form['cclass_trib'])
                ? $this->versaoCatalogo() : null;
        }
        if ($campo === 'form.cclass_trib') {
            $classe = (string) ($this->form['cclass_trib'] ?? '');
            if ($classe !== '') {
                $this->form['cst'] = substr($classe, 0, 3);
            }
            $this->versaoRevisada = $classe !== '' || filled($this->form['cst']) ? $this->versaoCatalogo() : null;
        }
        if ($campo === 'form.ind_op') {
            $this->versaoIndopRevisada = filled($this->form['ind_op']) ? $this->versaoIndicador() : null;
        }
    }

    private function versaoCatalogo(): ?int
    {
        $id = (int) (app(CatalogoTributarioNfse::class)->atual()?->id ?? 0);

        return $id > 0 ? $id : null;
    }

    private function versaoIndicador(): ?int
    {
        $id = (int) (app(CatalogoIndicadoresNfse::class)->atual()?->id ?? 0);

        return $id > 0 ? $id : null;
    }

    public function escolherTipo(string $cst): void
    {
        $this->empresa();
        abort_unless($this->formularioAberto, 422);
        $itens = $this->classificacoesVigentes()->where('cst', $cst)->values();
        abort_unless($itens->isNotEmpty(), 422, 'Selecione uma classificação da lista.');
        $this->form['cst'] = $cst;
        $this->form['cclass_trib'] = null;
        $this->buscaClassificacao = '';
        $this->versaoRevisada = $this->versaoCatalogo();
        $this->confirmado = false;
    }

    public function escolherClassificacao(string $codigo): void
    {
        $this->empresa();
        abort_unless($this->formularioAberto, 422);
        $item = $this->classificacoesVigentes()->where('cst', (string) $this->form['cst'])->firstWhere('cclass_trib', $codigo);
        abort_unless($item, 422, 'Selecione uma classificação da lista.');
        $this->aplicarClassificacao($item);
    }

    public function limparClassificacao(): void
    {
        $this->empresa();
        abort_unless($this->formularioAberto, 422);
        $this->form['cclass_trib'] = null;
        $this->buscaClassificacao = '';
        $this->versaoRevisada = filled($this->form['cst']) ? $this->versaoCatalogo() : null;
        $this->confirmado = false;
    }

    public function escolherIndicador(string $codigo): void
    {
        $this->empresa();
        abort_unless($this->formularioAberto, 422);
        abort_unless($this->indicadoresVigentes()->contains('codigo', $codigo), 422, 'Selecione um indicador da lista.');
        $this->form['ind_op'] = $codigo;
        $this->buscaIndicador = '';
        $this->versaoIndopRevisada = $this->versaoIndicador();
        $this->confirmado = false;
    }

    public function limparIndicador(): void
    {
        $this->empresa();
        abort_unless($this->formularioAberto, 422);
        $this->form['ind_op'] = null;
        $this->buscaIndicador = '';
        $this->versaoIndopRevisada = null;
        $this->confirmado = false;
    }

    private function servicoParaNbs(): Servico
    {
        $empresa = $this->empresa();
        abort_unless($this->formularioAberto && ctype_digit($this->servicoId) && (int) $this->servicoId > 0, 422);
        abort_unless($this->servicoFixoId === null || (int) $this->servicoId === $this->servicoFixoId, 403);

        return Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail((int) $this->servicoId);
    }

    public function alterarNbs(): void
    {
        $servico = $this->servicoParaNbs();
        $this->nbsAnterior = $servico->nbs ?: null;
        $this->nbsPendente = null;
        $this->buscaNbs = '';
        $this->alterandoNbs = true;
        $this->confirmado = false;
    }

    public function escolherNbs(string $codigo): void
    {
        $this->servicoParaNbs();
        abort_unless($this->alterandoNbs && preg_match('/^\d{9}$/D', $codigo)
            && app(CatalogoServicosNfse::class)->descricao('nbs', $codigo) !== null, 422);
        $this->nbsPendente = $codigo;
        $this->buscaNbs = '';
    }

    public function limparNbsPendente(): void
    {
        $this->servicoParaNbs();
        abort_unless($this->alterandoNbs, 422);
        $this->nbsPendente = null;
    }

    public function cancelarNbs(): void
    {
        $this->reset('buscaNbs', 'nbsPendente', 'nbsAnterior', 'alterandoNbs');
        $this->resetValidation('nbs');
    }

    public function salvarNbs(): void
    {
        $servico = $this->servicoParaNbs();
        abort_unless($this->alterandoNbs && filled($this->nbsPendente), 422);
        app(PreparacaoNfse::class)->salvarNbsServico($this->empresaId, $servico->id, $this->nbsPendente, $this->nbsAnterior);
        $this->cancelarNbs();
        $this->confirmado = false;
        session()->flash('nfse_perfil_mensagem', 'NBS atualizada no cadastro do serviço.');
    }

    private function aplicarClassificacao(object $item): void
    {
        $this->form['cst'] = $item->cst;
        $this->form['cclass_trib'] = $item->cclass_trib;
        $this->buscaClassificacao = '';
        $this->versaoRevisada = $this->versaoCatalogo();
        $this->confirmado = false;
    }

    private function classificacoesVigentes(): Collection
    {
        $catalogo = app(CatalogoTributarioNfse::class);
        $versao = $catalogo->atual();
        if (! $versao || ! preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $this->vigencia)) {
            return collect();
        }

        return $catalogo->consulta((int) $versao->id, $this->vigencia)->orderBy('cst')->orderBy('cclass_trib')->get();
    }

    private function indicadoresVigentes(): Collection
    {
        $catalogo = app(CatalogoIndicadoresNfse::class);
        $versao = $catalogo->atual();
        if (! $versao || ! preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $this->vigencia)) {
            return collect();
        }

        return $catalogo->consulta((int) $versao->id, $this->vigencia)->orderBy('codigo')->get();
    }

    private function corresponde(string $texto, string $termo): bool
    {
        $termo = trim(Str::ascii(mb_strtolower($termo)));
        if (mb_strlen($termo) < 2) {
            return false;
        }

        return str_contains(Str::ascii(mb_strtolower($texto)), $termo);
    }

    public function editarPerfil(int $id): void
    {
        $empresa = $this->empresa();
        $perfil = PerfilTributario::daEmpresa($empresa)
            ->when($this->servicoFixoId !== null, fn ($q) => $q->where('servico_id', $this->servicoFixoId))
            ->findOrFail($id);
        abort_unless($perfil->vigencia->format('Y-m') === now()->format('Y-m'), 422, 'Somente o perfil do mês atual pode ser editado.');
        if ($perfil->servico_id !== null) {
            Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($perfil->servico_id);
        }
        $this->voltarListagem();
        $this->perfilEditandoId = $perfil->id;
        $this->revisaoOriginal = app(PerfisTributariosNfse::class)->assinaturaEdicao($perfil);
        $this->servicoId = $perfil->servico_id === null ? '' : (string) $perfil->servico_id;
        $this->padraoServicos = $perfil->servico_id === null && isset($perfil->dados['iss']);
        $this->vigencia = $perfil->vigencia->format('Y-m');
        $this->form = array_replace_recursive($this->form, array_intersect_key($perfil->dados, $this->form));
        $this->form['municipio_prestacao'] = $this->form['municipio_prestacao'] ?: (app(PerfisTributariosNfse::class)->municipioEmitente($empresa) ?? '');
        $this->versaoRevisada = $this->versaoCatalogo();
        $this->versaoIndopRevisada = $this->versaoIndicador();
        $this->formularioAberto = true;
    }

    public function copiar(int $id): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeGerenciarPerfis(), 403);
        $empresa = $this->empresa();
        $perfil = PerfilTributario::daEmpresa($empresa)
            ->when($this->servicoFixoId !== null, fn ($q) => $q->where('servico_id', $this->servicoFixoId))
            ->findOrFail($id);
        $this->novoPerfil();
        $this->form = array_replace($this->form, array_intersect_key($perfil->dados, $this->form));
        $this->versaoRevisada = null;
        $this->versaoIndopRevisada = null;
        $this->servicoId = $perfil->servico_id === null ? '' : (string) $perfil->servico_id;
        $this->padraoServicos = $perfil->servico_id === null && isset($perfil->dados['iss']);
        $this->vigencia = $perfil->vigencia->copy()->addMonthNoOverflow()->format('Y-m');
        $this->confirmado = false;
        $this->resetValidation();
    }

    public function salvar(): void
    {
        $empresa = $this->empresa();
        abort_unless($this->formularioAberto, 422);
        abort_unless($this->servicoFixoId === null || $this->servicoId === (string) $this->servicoFixoId, 403);
        $this->validate(['confirmado' => 'accepted', 'servicoId' => 'nullable|integer|min:1']);
        if ($this->alterandoNbs) {
            $this->addError('nbs', 'Salve ou cancele a alteração da NBS antes de registrar a versão tributária.');
            return;
        }
        $dados = array_map(fn ($v) => $v === '' ? null : $v, $this->form);
        $editando = $this->perfilEditandoId !== null;
        app(PerfisTributariosNfse::class)->cadastrar($empresa->id, $this->servicoId === '' ? null : (int) $this->servicoId, $this->vigencia, $dados, $this->versaoRevisada, $this->versaoIndopRevisada, true, $this->servicoId === '' && ! $this->padraoServicos, $this->perfilEditandoId, $this->revisaoOriginal);
        $this->voltarListagem();
        $this->resetPage($this->servicoFixoId === null ? 'page' : 'perfisServicoPage');
        session()->flash('nfse_perfil_mensagem', $editando ? 'Perfil do mês atualizado com sucesso. Atualize os dados das notas pendentes antes da emissão.' : 'Nova versão registrada. O cadastro não comprova enquadramento fiscal nem autorização de emissão.');
    }

    public function confirmarRevisao(): void
    {
        $this->empresa();
        abort_unless($this->formularioAberto, 422);
        // A ação ocorre depois da sincronização dos campos diferidos do formulário.
        $this->confirmado = ! $this->confirmado;
    }

    private function empresa(): Empresa
    {
        abort_unless($this->empresaId && (int) session('empresa_selecionada_id') === $this->empresaId, 403, 'Seleção da empresa mudou. Reabra a tela.');

        return app(AcessoEmissaoNfse::class)->empresaIndividual($this->empresaId);
    }

    public function render()
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        $empresa = $this->empresaId ? $this->empresa() : null;
        $servicos = collect();
        $perfis = null;
        $servicoFixo = null;
        $cfg = null;
        $tipos = $opcoesClasse = $indicadores = $referencias = $referenciasIndop = collect();
        $classificacaoEscolhida = $indicadorEscolhido = $servicoNbs = null;
        $opcoesNbs = [];
        $descricaoNbs = $descricaoNbsPendente = null;
        $erroCatalogoNbs = false;
        if ($empresa) {
            $servicos = Servico::daEmpresa($empresa)->orderBy('nome')->get(['id', 'nome', 'codigo', 'ativo', 'nbs', 'codigo_tributacao_nacional']);
            $servicoFixo = $this->servicoFixoId !== null ? $servicos->firstWhere('id', $this->servicoFixoId) : null;
            abort_unless($this->servicoFixoId === null || $servicoFixo, 404);
            $perfis = PerfilTributario::daEmpresa($empresa)
                ->when($this->servicoFixoId !== null, fn ($q) => $q->where('servico_id', $this->servicoFixoId))
                ->orderByDesc('vigencia')->orderByDesc('id')->paginate(20, ['*'], $this->servicoFixoId === null ? 'page' : 'perfisServicoPage');
            $cfg = Configuracao::daEmpresa($empresa)->first();
            if ($this->formularioAberto) {
                $vigentes = $this->classificacoesVigentes();
                $tipos = $vigentes->unique('cst')->values();
                $classesCst = $vigentes->where('cst', (string) $this->form['cst'])->values();
                $classificacaoEscolhida = filled($this->form['cclass_trib']) ? $classesCst->firstWhere('cclass_trib', $this->form['cclass_trib']) : null;
                if ($classificacaoEscolhida === null) {
                    $termo = trim($this->buscaClassificacao);
                    $opcoesClasse = mb_strlen($termo) >= 2
                        ? $classesCst->filter(fn ($item) => $this->corresponde($item->cclass_trib.' '.$item->descricao, $termo))->values()
                        : $classesCst;
                }
                $servicoNbs = $servicos->firstWhere('id', (int) $this->servicoId);
                if ($servicoNbs) {
                    try {
                        $catalogoNbs = app(CatalogoServicosNfse::class);
                        $descricaoNbs = $catalogoNbs->descricao('nbs', (string) $servicoNbs->nbs);
                        if ($this->alterandoNbs) {
                            $descricaoNbsPendente = $catalogoNbs->descricao('nbs', (string) $this->nbsPendente);
                            $listaNbs = trim($this->buscaNbs) === ''
                                ? $catalogoNbs->buscarNbsDoNacional((string) $servicoNbs->codigo_tributacao_nacional, '')
                                : $catalogoNbs->buscar('nbs', $this->buscaNbs);
                            $opcoesNbs = array_map(fn ($item) => ['valor' => $item['codigo'], 'titulo' => $item['codigo'].' — '.$item['descricao'], 'detalhe' => ''], $listaNbs);
                        }
                    } catch (\RuntimeException) {
                        $erroCatalogoNbs = true;
                    }
                }
                $listaIndicadores = $this->indicadoresVigentes();
                $indicadorEscolhido = filled($this->form['ind_op']) ? $listaIndicadores->firstWhere('codigo', $this->form['ind_op']) : null;
                if ($indicadorEscolhido === null) {
                    $termo = trim($this->buscaIndicador);
                    $indicadores = mb_strlen($termo) >= 2
                        ? $listaIndicadores->filter(fn ($item) => $this->corresponde($item->codigo.' '.$item->descricao, $termo))->values()
                        : $listaIndicadores;
                }
            }
            $referenciasIndop = DB::table('nfse_indop_codigos as c')->join('nfse_indop_versoes as v', 'v.id', '=', 'c.versao_id')
                ->whereIn('c.id', $perfis->pluck('indop_catalogo_id')->filter()->all())
                ->get(['c.id', 'c.descricao', 'v.versao', 'v.restrita_desde'])->keyBy('id');
            $referencias = DB::table('nfse_catalogo_classificacoes as c')->join('nfse_catalogo_versoes as v', 'v.id', '=', 'c.versao_id')
                ->whereIn('c.id', $perfis->pluck('classificacao_catalogo_id')->filter()->all())
                ->get(['c.id', 'c.descricao', 'v.versao', 'v.fonte', 'v.publicada_em'])->keyBy('id');
        }

        return view('livewire.nfse.perfis-tributarios', compact(
            'empresa', 'servicos', 'servicoFixo', 'perfis', 'cfg', 'tipos', 'opcoesClasse',
            'classificacaoEscolhida', 'indicadores', 'indicadorEscolhido',
            'referencias', 'referenciasIndop', 'servicoNbs', 'opcoesNbs', 'descricaoNbs', 'descricaoNbsPendente', 'erroCatalogoNbs'
        ))->layout($this->layout);
    }
}
