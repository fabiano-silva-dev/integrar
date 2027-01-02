<?php

namespace App\Livewire\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\PerfilTributario;
use App\Models\Nfse\Servico;
use App\Services\Nfse\AcessoEmissaoNfse;
use App\Services\Nfse\AprovacaoPerfilFiscalNfse;
use App\Services\Nfse\CatalogoTributarioNfse;
use App\Services\Nfse\CatalogoIndicadoresNfse;
use App\Services\Nfse\CatalogoServicosNfse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Services\Nfse\PerfisTributariosNfse;
use App\Services\Nfse\TabelaIbptNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\SituacaoOnboardingFiscalNfse;
use App\Services\Nfse\SugestaoFiscalOnboardingNfse;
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

    #[Locked]
    public bool $modoOnboarding = false;

    #[Locked]
    public bool $analisarPerfilAtual = false;

    #[Locked]
    public bool $formFiscalAlterado = false;

    #[Locked]
    public bool $sugestaoConsultada = false;

    #[Locked]
    public array $sugestaoHistorico = [];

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
        'fundamento' => '',
    ];

    public function hydrate(): void
    {
        if ($this->empresaId) {
            app(AcessoEmissaoNfse::class)->empresaIndividual($this->empresaId, true);
        }
    }

    public function mount(?int $servicoFixoId = null, ?int $empresaEsperadaId = null, bool $modoOnboarding = false): void
    {
        $preparo = app(PreparacaoNfse::class);
        // O modo de preparação acompanha a tela de onboarding, restrita ao gestor.
        abort_unless($modoOnboarding ? $preparo->podeConfigurar() : $preparo->podeConfigurarEmpresa(), 403);
        $this->vigencia = now()->format('Y-m');
        if ($id = session('empresa_selecionada_id')) {
            $this->empresaId = app(AcessoEmissaoNfse::class)->empresaIndividual((int) $id, true)->id;
        }
        $this->modoOnboarding = $modoOnboarding;
        if ($modoOnboarding) {
            abort_unless($empresaEsperadaId && $this->empresaId === $empresaEsperadaId, 403);
            if ($servicoFixoId !== null) {
                abort_unless(app(SituacaoOnboardingFiscalNfse::class)->perfilPronto($this->empresa()), 422);
            }
        }
        if ($servicoFixoId !== null) {
            abort_unless($empresaEsperadaId && $this->empresaId === $empresaEsperadaId, 403);
            abort_unless(Servico::daEmpresa($this->empresa())->whereKey($servicoFixoId)->exists(), 404);
            $this->servicoFixoId = $servicoFixoId;
            $this->servicoId = (string) $this->servicoFixoId;
            if (Servico::daEmpresa($this->empresa())->whereKey($this->servicoFixoId)->where('ativo', true)->exists()) {
                $this->abrirConfiguracaoAtual();
            }
        } elseif ($modoOnboarding) {
            $this->abrirConfiguracaoAtual();
        } elseif ($this->empresaId && request()->boolean('configurar')) {
            abort_unless(request()->integer('empresa') === $this->empresaId, 403, 'Seleção da empresa mudou. Reabra a tela.');
            $mes = request()->query('mes');
            $this->abrirConfiguracaoPara(is_string($mes) && preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $mes)
                ? $mes : $this->vigencia);
        }
    }

    public function sugerirHistorico(): void
    {
        $empresa = $this->empresa();
        abort_unless($this->formularioAberto && ($this->modoOnboarding || ($this->analisarPerfilAtual && $this->servicoId === '')), 422);
        $primeira = ! $this->sugestaoConsultada;
        $this->sugestaoConsultada = true;
        $resultado = app(SugestaoFiscalOnboardingNfse::class)->perfil($empresa, $this->servicoFixoId);
        $this->sugestaoHistorico = $resultado;
        if ($this->servicoFixoId === null && $this->servicoId === '' && $this->vigencia === now()->format('Y-m') && $this->perfilEditandoId === null
            && ! $this->formFiscalAlterado && ! $this->padraoServicos) {
            try {
                $aprovacao = app(AprovacaoPerfilFiscalNfse::class)->tentar($empresa, $this->vigencia, $resultado);
                if ($aprovacao['perfil']) {
                    $this->voltarListagem();
                    session()->flash('nfse_perfil_mensagem', 'Perfil tributário aprovado automaticamente com base nas notas conferidas e na análise da IA.');
                    if ($this->modoOnboarding) {
                        $this->dispatch('nfse-perfil-onboarding-salvo', automatico: true);
                    }
                    return;
                }
                $this->sugestaoHistorico['pendencia_aprovacao'] = $aprovacao['pendencia'];
            } catch (ValidationException $e) {
                $this->sugestaoHistorico['pendencia_aprovacao'] = $e->validator->errors()->first();
            }
        }
        // Preservar edição de perfil existente e campos já informados; valores sugeridos
        // podem ser adotados explicitamente pelo responsável antes de gravar.
        if ($primeira && $this->perfilEditandoId === null) {
            $this->aplicarSugestao(false);
        }
    }

    public function aplicarSugestao(bool $substituir = false): void
    {
        $this->empresa();
        abort_unless($this->formularioAberto && ($this->modoOnboarding || ($this->analisarPerfilAtual && $this->servicoId === '')), 422);
        $substituir = $substituir && $this->servicoFixoId === null;
        $campos = $this->sugestaoHistorico['campos'] ?? [];
        if (! $substituir && isset($campos['cst'], $campos['cclass_trib'])
            && ((filled($this->form['cst']) && $this->form['cst'] !== $campos['cst'])
                || (filled($this->form['cclass_trib']) && $this->form['cclass_trib'] !== $campos['cclass_trib'])
                || $this->form['ibscbs'] === 'dispensado')) {
            unset($campos['cst'], $campos['cclass_trib'], $campos['ind_op']);
        }
        foreach ($campos as $campo => $valor) {
            if ($substituir || blank(data_get($this->form, $campo)) || data_get($this->form, $campo) === 'indefinido') {
                data_set($this->form, $campo, $valor);
            }
        }
        if ($this->servicoFixoId === null && $this->form['regime'] !== 'simples_nacional') {
            $this->form['regApTribSN'] = null;
        }
        if ($this->servicoFixoId === null && $this->form['regime_especial'] !== 'sim') {
            $this->form['regime_especial_codigo'] = null;
        }
        $this->versaoRevisada = $this->versaoCatalogo();
        $this->versaoIndopRevisada = $this->versaoIndicador();
        $this->confirmado = false;
    }

    public function abrirConfiguracaoAtual(): void
    {
        $this->abrirConfiguracaoPara(now()->format('Y-m'));
    }

    private function abrirConfiguracaoPara(string $mes): void
    {
        $empresa = $this->empresa();
        $escopo = $this->servicoFixoId === null ? 'empresa' : 'servico:'.$this->servicoFixoId;
        $perfil = PerfilTributario::daEmpresa($empresa)->where('escopo', $escopo)
            ->where('servico_id', $this->servicoFixoId)->where('vigencia', '<=', $mes.'-01')
            ->latest('vigencia')->first();
        if ($perfil && $perfil->vigencia->format('Y-m') === $mes) {
            if ($mes === now()->format('Y-m')) {
                $this->editarPerfil($perfil->id);
            }
            return;
        }
        $this->iniciarNovoPerfil($mes);
        if (! $this->modoOnboarding && $this->servicoFixoId === null && $mes === now()->format('Y-m')) {
            $this->analisarPerfilAtual = true;
            $this->reset('sugestaoConsultada', 'sugestaoHistorico');
        }
        if (! $perfil && $this->servicoFixoId !== null && ! $this->modoOnboarding) {
            $geral = PerfilTributario::daEmpresa($empresa)->where('escopo', 'empresa')->whereNull('servico_id')
                ->where('vigencia', '<=', $mes.'-01')->latest('vigencia')->first();
            if (isset($geral?->dados['iss'])) {
                $perfil = $geral;
            }
        }
        if ($perfil) {
            $this->form = array_replace_recursive($this->form, array_intersect_key($perfil->dados, $this->form));
            $this->padraoServicos = $this->servicoFixoId === null && isset($perfil->dados['iss']);
            $this->versaoRevisada = $this->versaoCatalogo();
            $this->versaoIndopRevisada = $this->versaoIndicador();
        }
        // Em cadastro novo do onboarding, o município do XML tem precedência sobre o padrão.
        if (! $perfil && $this->modoOnboarding && $this->servicoFixoId !== null) {
            $this->form['municipio_prestacao'] = '';
        } else {
            $this->form['municipio_prestacao'] = $this->form['municipio_prestacao'] ?: (app(PerfisTributariosNfse::class)->municipioEmitente($empresa) ?? '');
        }
    }

    public function novoPerfil(): void
    {
        if ($this->servicoFixoId !== null) {
            $this->abrirConfiguracaoAtual();
            return;
        }
        $this->iniciarNovoPerfil();
    }

    private function iniciarNovoPerfil(?string $mes = null): void
    {
        $empresa = $this->empresa();
        $this->voltarListagem();
        $atual = now()->format('Y-m');
        $this->vigencia = $mes ?? $atual;
        if ($this->vigencia === $atual && $this->servicoFixoId === null) {
            $this->form['regime'] = Configuracao::daEmpresa($empresa)->value('regime_tributario')
                ?? app(PerfisTributariosNfse::class)->regimeCadastral($empresa) ?? '';
        }
        if ($this->servicoFixoId !== null) {
            Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($this->servicoFixoId);
        }
        $this->form['municipio_prestacao'] = app(PerfisTributariosNfse::class)->municipioEmitente($empresa) ?? '';
        $this->formularioAberto = true;
    }

    public function voltarListagem(): void
    {
        $this->formularioAberto = false;
        $this->reset('analisarPerfilAtual', 'formFiscalAlterado');
        $this->reset('perfilEditandoId', 'revisaoOriginal', 'form', 'servicoId', 'confirmado', 'padraoServicos', 'buscaClassificacao', 'buscaIndicador', 'buscaNbs', 'nbsPendente', 'nbsAnterior', 'alterandoNbs', 'versaoRevisada', 'versaoIndopRevisada');
        if ($this->servicoFixoId !== null) {
            $this->servicoId = (string) $this->servicoFixoId;
        }
        $this->resetValidation();
    }

    public function updated(string $campo): void
    {
        if (str_starts_with($campo, 'form.') || in_array($campo, ['vigencia', 'servicoId', 'padraoServicos'], true)) {
            $this->formFiscalAlterado = true;
        }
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

    /** Informativo (não gravado): IBPT vigente hoje para o serviço selecionado; null se indisponível. */
    private function ibptInformativo(?Servico $servico): ?array
    {
        if (! $servico || ! $this->empresaId) {
            return null;
        }
        $nbs = filled($this->nbsPendente) ? $this->nbsPendente : $servico->nbs;

        return app(TabelaIbptNfse::class)->paraServico($this->empresa(), $nbs, $servico->codigo_tributacao_nacional);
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
        if ($this->nbsPendente === null) {
            $this->nbsAnterior = $servico->nbs ?: null;
        }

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
        $this->servicoParaNbs();
        abort_unless($this->alterandoNbs && filled($this->nbsPendente), 422);
        // A seleção somente é persistida junto com a tributação.
        $this->alterandoNbs = false;
        $this->buscaNbs = '';
        $this->resetValidation('nbs');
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
            ->when($this->modoOnboarding && $this->servicoFixoId === null, fn ($q) => $q->whereNull('servico_id')->where('escopo', 'empresa'))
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
            ->when($this->modoOnboarding && $this->servicoFixoId === null, fn ($q) => $q->whereNull('servico_id')->where('escopo', 'empresa'))
            ->findOrFail($id);
        $this->iniciarNovoPerfil();
        $this->form = array_replace($this->form, array_intersect_key($perfil->dados, $this->form));
        $this->versaoRevisada = null;
        $this->versaoIndopRevisada = null;
        $this->servicoId = $perfil->servico_id === null ? '' : (string) $perfil->servico_id;
        $this->padraoServicos = $perfil->servico_id === null && isset($perfil->dados['iss']);
        $this->vigencia = $perfil->vigencia->copy()->addMonthNoOverflow()->format('Y-m');
        $this->confirmado = false;
        $this->resetValidation();
    }

    private function percentualDigitado($valor): ?string
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }
        $valor = trim((string) $valor);
        // Aceita tanto 0,00 como 0.00 e inteiros; não presume zero quando vazio.
        if (preg_match('/^\d{1,3}(?:[,.]\d{1,2})?$/D', $valor)) {
            [$inteiro, $decimal] = array_pad(explode('.', str_replace(',', '.', $valor), 2), 2, '');
            return (string) (int) $inteiro.'.'.str_pad($decimal, 2, '0');
        }
        return $valor;
    }

    public function salvar(): void
    {
        $empresa = $this->empresa();
        abort_unless($this->formularioAberto, 422);
        abort_unless($this->servicoFixoId === null || $this->servicoId === (string) $this->servicoFixoId, 403);
        $this->resetValidation();
        if ($this->modoOnboarding) {
            abort_unless($this->vigencia === now()->format('Y-m') && $this->servicoId === ($this->servicoFixoId === null ? '' : (string) $this->servicoFixoId), 422);
            if ($this->servicoFixoId === null && ! in_array($this->form['regime_especial'] ?? null, ['sim', 'nao'], true)) {
                $this->addError('regime_especial', 'Confirme se a empresa possui regime especial.');
                return;
            }
        }
        $this->validate(['servicoId' => 'nullable|integer|min:1']);
        if ($this->alterandoNbs && blank($this->nbsPendente)) {
            $this->addError('nbs', 'Selecione a NBS ou cancele sua alteração antes de salvar.');
            return;
        }
        $dados = array_map(fn ($v) => $v === '' ? null : $v, $this->form);
        foreach (['aliquota_iss', 'aliquota_pis', 'aliquota_cofins'] as $campo) {
            $dados[$campo] = $this->percentualDigitado($dados[$campo] ?? null);
        }
        unset($dados['percentuais_tributos']); // calculados pelo IBPT na geração de cada nota
        $editando = $this->perfilEditandoId !== null;
        $servicoId = $this->servicoId === '' ? null : (int) $this->servicoId;
        try {
            $perfil = DB::transaction(function () use ($empresa, $servicoId, $dados) {
                Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
                    ->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
                if (Lote::daEmpresa($empresa)->where('status', 'emitindo')->exists()
                    || Nota::daEmpresa($empresa)->whereIn('portal->estado', ['salvando', 'emitindo'])->exists()) {
                    throw ValidationException::withMessages(['perfil_tributario' => 'Há notas em processamento. Aguarde a conclusão antes de alterar a tributação.']);
                }
                if ($this->modoOnboarding && $servicoId !== null) {
                    abort_unless(app(SituacaoOnboardingFiscalNfse::class)->perfilPronto($empresa), 422, 'Confirme primeiro o perfil da empresa.');
                }
                // Não remover regras de serviço previamente declaradas ao confirmar o prestador.
                if ($this->modoOnboarding && $servicoId === null) {
                    $geral = app(SituacaoOnboardingFiscalNfse::class)->perfilEmpresa($empresa);
                    if (isset($geral?->dados['iss']) && ! $this->padraoServicos) {
                        throw ValidationException::withMessages(['perfil_tributario' => 'Preserve as regras padrão existentes da empresa.']);
                    }
                }
                $perfil = app(PerfisTributariosNfse::class)->cadastrar($empresa->id, $servicoId, $this->vigencia, $dados,
                    $this->versaoRevisada, $this->versaoIndopRevisada, true, $servicoId === null && ! $this->padraoServicos,
                    $this->perfilEditandoId, $this->revisaoOriginal);
                if ($servicoId === null) {
                    app(PerfisTributariosNfse::class)->sincronizarRegimeVigente($empresa, $perfil);
                }
                if ($servicoId !== null && filled($this->nbsPendente)) {
                    app(PreparacaoNfse::class)->salvarNbsServico($empresa->id, $servicoId, $this->nbsPendente, $this->nbsAnterior);
                }
                return $perfil->refresh();
            });
        } catch (ValidationException $e) {
            // Não limpar o formulário nem esconder erros de validação após a tentativa de gravação.
            $this->setErrorBag($e->validator->errors());
            return;
        }
        $mesSalvo = $perfil->vigencia->format('m/Y');
        $idSalvo = $perfil->id;
        if (($this->servicoFixoId !== null || $this->modoOnboarding) && $perfil->vigencia->format('Y-m') === now()->format('Y-m')) {
            $this->editarPerfil($idSalvo);
        } else {
            $this->voltarListagem();
        }
        if ($this->modoOnboarding && $this->servicoFixoId !== null
            && ! app(SituacaoOnboardingFiscalNfse::class)->regrasDefinidas($perfil->dados)) {
            session()->flash('nfse_perfil_mensagem', 'Tributação salva. Ainda existem regras a confirmar; revise as opções indefinidas e, quando exigidos, os códigos vigentes de IBS/CBS.');
            $this->dispatch('nfse-perfil-onboarding-salvo');
            return;
        }
        $this->resetPage($this->servicoFixoId === null ? 'page' : 'perfisServicoPage');
        session()->flash('nfse_perfil_mensagem', ($editando ? 'Perfil do mês atualizado com sucesso' : 'Tributação salva com sucesso')
            .' — registro #'.$idSalvo.' · vigência '.$mesSalvo.'. Atualize os dados das notas pendentes antes da emissão.');
        if ($this->modoOnboarding) {
            $this->dispatch('nfse-perfil-onboarding-salvo');
        }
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

        return app(AcessoEmissaoNfse::class)->empresaIndividual($this->empresaId, true);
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
        $perfilGeral = $perfilServicoVigente = null;
        if ($empresa) {
            $servicos = Servico::daEmpresa($empresa)->orderBy('nome')->get(['id', 'nome', 'codigo', 'ativo', 'nbs', 'codigo_tributacao_nacional']);
            $servicoFixo = $this->servicoFixoId !== null ? $servicos->firstWhere('id', $this->servicoFixoId) : null;
            abort_unless($this->servicoFixoId === null || $servicoFixo, 404);
            $perfis = PerfilTributario::daEmpresa($empresa)
                ->when($this->servicoFixoId !== null, fn ($q) => $q->where('servico_id', $this->servicoFixoId))
                ->orderByDesc('vigencia')->orderByDesc('id')->paginate(20, ['*'], $this->servicoFixoId === null ? 'page' : 'perfisServicoPage');
            $cfg = Configuracao::daEmpresa($empresa)->first();
            $mesConsulta = preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $this->vigencia) ? $this->vigencia : now()->format('Y-m');
            $perfilGeral = PerfilTributario::daEmpresa($empresa)->where('escopo', 'empresa')->whereNull('servico_id')
                ->where('vigencia', '<=', $mesConsulta.'-01')->latest('vigencia')->first();
            if ($this->servicoId !== '') {
                $perfilServicoVigente = PerfilTributario::daEmpresa($empresa)->where('escopo', 'servico:'.$this->servicoId)
                    ->where('servico_id', (int) $this->servicoId)->where('vigencia', '<=', $mesConsulta.'-01')->latest('vigencia')->first();
            }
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
                        if (filled($this->nbsPendente)) {
                            $descricaoNbsPendente = $catalogoNbs->descricao('nbs', (string) $this->nbsPendente);
                        }
                        if ($this->alterandoNbs) {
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

        $servicoIbpt = $this->servicoId !== '' && $empresa ? $servicos->firstWhere('id', (int) $this->servicoId) : null;
        $ibpt = $servicoIbpt ? $this->ibptInformativo(Servico::query()->find($servicoIbpt->id)) : null;
        $ibptConsultado = $servicoIbpt !== null;
        $avisoIbpt = TabelaIbptNfse::aviso($ibpt);
        $motivoIbpt = $ibptConsultado && ! $ibpt ? app(TabelaIbptNfse::class)->motivoIndisponivel($empresa,
            filled($this->nbsPendente) ? $this->nbsPendente : $servicoIbpt->nbs, $servicoIbpt->codigo_tributacao_nacional) : null;

        return view('livewire.nfse.perfis-tributarios', compact(
            'ibpt', 'ibptConsultado', 'avisoIbpt', 'motivoIbpt',
            'empresa', 'servicos', 'servicoFixo', 'perfis', 'cfg', 'tipos', 'opcoesClasse',
            'classificacaoEscolhida', 'indicadores', 'indicadorEscolhido',
            'referencias', 'referenciasIndop', 'servicoNbs', 'opcoesNbs', 'descricaoNbs', 'descricaoNbsPendente', 'erroCatalogoNbs', 'perfilGeral', 'perfilServicoVigente'
        ))->layout($this->layout);
    }
}
