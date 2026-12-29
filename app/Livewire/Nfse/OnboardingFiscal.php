<?php

namespace App\Livewire\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Servico;
use App\Services\Nfse\AcervoHistoricoNfse;
use App\Services\Nfse\CadastrosAcervoNfse;
use App\Services\Nfse\CatalogoMunicipalNfse;
use App\Services\Nfse\CatalogoServicosNfse;
use App\Services\Nfse\ComboboxNfse;
use App\Services\Nfse\MunicipiosIbge;
use App\Services\Nfse\DescricaoNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\SituacaoOnboardingFiscalNfse;
use App\Services\Nfse\SugestaoFiscalOnboardingNfse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

class OnboardingFiscal extends Component
{
    use WithPagination;

    private const POR_PAGINA = 10;

    protected $layout = 'components.layouts.app';

    #[Locked]
    public ?int $empresaId = null;

    #[Locked]
    public ?int $origemServico = null;

    #[Locked]
    public ?int $servicoTributacao = null;

    #[Locked]
    public bool $nomeSugeridoIa = false;

    /** Resumo das notas do código em revisão, exibido no topo do modal. */
    #[Locked]
    public array $familiaServico = [];

    public string $buscaNacional = '';

    public string $buscaNbs = '';

    public string $buscaMunicipal = '';

    /** Páginas cujas descrições já foram enviadas à IA nesta tela. */
    #[Locked]
    public array $organizacaoSolicitada = [];

    public array $servicoForm = [];

    public array $servicosSugeridos = [];

    public array $atribuicoes = [];

    #[Locked]
    public string $avisoCadastro = '';

    /** Grupo de notas sendo vinculado a um serviço já cadastrado: chave, versão e códigos da família. */
    #[Locked]
    public array $vinculoFamilia = [];

    public string $vinculoServicoId = '';

    public function hydrate(): void
    {
        if ($this->empresaId) {
            $this->empresa();
        }
    }

    public function mount(): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurar(), 403);
        if ($id = session('empresa_selecionada_id')) {
            $this->empresaId = app(AcervoHistoricoNfse::class)->empresaSelecionada((int) $id)->id;
        }
    }

    private function empresa(): Empresa
    {
        abort_unless($this->empresaId, 403);

        return app(AcervoHistoricoNfse::class)->empresaSelecionada($this->empresaId);
    }

    private function exigirPerfil(Empresa $empresa): void
    {
        abort_unless(app(SituacaoOnboardingFiscalNfse::class)->perfilPronto($empresa), 422, 'Confirme primeiro o perfil tributário da empresa.');
    }

    public function abrirServico(string $chave): void
    {
        $empresa = $this->empresa();
        $this->exigirPerfil($empresa);
        abort_unless(preg_match('/^[a-f0-9]{16}$/D', $chave), 404);
        $cadastros = app(CadastrosAcervoNfse::class);
        $familia = $cadastros->familias($empresa)->firstWhere('chave', $chave);
        abort_unless($familia, 404);
        $nota = $cadastros->emitidas($empresa)->whereNotNull('nfse_grupo')->whereNull('nfse_servico_id')->findOrFail($familia['origem']);
        $this->resetValidation();
        $this->reset('servicosSugeridos', 'atribuicoes', 'avisoCadastro');
        $this->origemServico = $nota->id;
        $this->servicoForm = $cadastros->sugestaoFamilia($empresa, $nota, $familia);
        $this->reset('buscaNacional', 'buscaNbs', 'buscaMunicipal');
        $this->nomeSugeridoIa = false;
        $sugestao = app(SugestaoFiscalOnboardingNfse::class);
        $multiplos = count($familia['descricoes']) > 1;
        $resumo = $sugestao->resumosServicos($empresa, [$familia], $multiplos)[$chave] ?? null;
        $this->familiaServico = [
            'chave' => $familia['chave'],
            'versao' => $cadastros->versaoFamilia($familia),
            'revisao' => array_map(fn ($d) => ['texto' => $d['texto'], 'quantidade' => $d['quantidade']], $familia['descricoes']),
            'codigo' => $familia['codigo'],
            'quantidade' => $familia['quantidade'],
            'descricoes' => count($familia['descricoes']),
            'itens' => $resumo['itens'] ?? array_map(fn ($d) => ['texto' => $d['texto'], 'notas' => $d['quantidade']],
                array_slice($familia['descricoes'], 0, 3)),
            'municipais' => $familia['municipais'],
        ];
        if ($multiplos) {
            $this->nomeSugeridoIa = $resumo !== null;
            $existentes = $cadastros->existentesFamilia($empresa, $this->servicoForm);
            $itens = $resumo['itens'] ?? array_map(fn ($d, $i) => [
                'nome' => mb_substr($sugestao->mascararDescricao($d['texto_ia']), 0, 100), 'descricao' => $sugestao->mascararDescricao($d['texto_ia']), 'indices' => [$i],
            ], array_slice($familia['descricoes'], 0, 12), range(0, min(count($familia['descricoes']), 12) - 1));
            foreach ($itens as $i => $item) {
                $equivalentes = $cadastros->equivalentes($existentes, $item['nome'], $item['descricao']);
                $this->servicosSugeridos[$i] = [
                    'nome' => $item['nome'], 'descricao' => $item['descricao'],
                    'existente_id' => $equivalentes->count() === 1 ? (string) $equivalentes->first()->id : '',
                ];
                foreach ($item['indices'] as $indice) {
                    $this->atribuicoes[$indice] = (string) $i;
                }
            }
            foreach ($familia['descricoes'] as $i => $descricao) {
                $this->atribuicoes[$i] ??= '';
            }

            return;
        }
        $nome = $resumo['nome'] ?? null;
        $nome ??= $sugestao->nomeServico($empresa, (string) $this->servicoForm['codigo_tributacao_nacional']);
        if ($nome) {
            $this->servicoForm['nome'] = $nome;
            $this->nomeSugeridoIa = true;
        }
    }

    public function abrirVinculo(string $chave): void
    {
        $empresa = $this->empresa();
        $this->exigirPerfil($empresa);
        abort_unless(preg_match('/^[a-f0-9]{16}$/D', $chave), 404);
        $cadastros = app(CadastrosAcervoNfse::class);
        $familia = $cadastros->familias($empresa)->firstWhere('chave', $chave);
        abort_unless($familia, 404);
        $servicos = $cadastros->servicosParaVincular($empresa, [$familia['codigo']]);
        abort_if($servicos->isEmpty(), 422, 'Nenhum serviço cadastrado com o mesmo código nacional.');
        $this->resetValidation();
        $this->reset('avisoCadastro');
        $this->vinculoFamilia = ['chave' => $familia['chave'], 'versao' => $cadastros->versaoFamilia($familia), 'codigo' => $familia['codigo'],
            'municipal' => $familia['municipal'], 'nbs' => $familia['nbs'], 'quantidade' => $familia['quantidade'],
            'descricao' => $familia['descricoes'][0]['texto'] ?? ''];
        $this->vinculoServicoId = $servicos->count() === 1 ? (string) $servicos->first()->id : '';
    }

    public function confirmarVinculo(): void
    {
        $empresa = $this->empresa();
        $this->exigirPerfil($empresa);
        abort_unless($this->vinculoFamilia, 422);
        $this->validate(['vinculoServicoId' => 'required|integer|min:1'], ['required' => 'Escolha o serviço que recebe as notas.']);
        $r = app(CadastrosAcervoNfse::class)->vincularFamilia($empresa, $this->vinculoFamilia['chave'], $this->vinculoFamilia['versao'], (int) $this->vinculoServicoId);
        $this->fecharVinculo();
        $this->avisoCadastro = $r['notas'].' '.($r['notas'] === 1 ? 'nota vinculada' : 'notas vinculadas').' ao serviço '.$r['servico']->codigo.' - '.$r['servico']->nome.'. Nenhum serviço novo foi cadastrado.';
        $this->resetPage();
    }

    public function fecharVinculo(): void
    {
        $this->reset('vinculoFamilia', 'vinculoServicoId');
        $this->resetValidation();
    }

    public function organizarDescricoes(): void
    {
        $empresa = $this->empresa();
        $this->exigirPerfil($empresa);
        $pagina = $this->getPage();
        $this->organizacaoSolicitada[] = $pagina;
        $familias = app(CadastrosAcervoNfse::class)->familias($empresa)->forPage($pagina, self::POR_PAGINA);
        app(SugestaoFiscalOnboardingNfse::class)->resumosServicos($empresa, $familias, true);
    }

    public function adicionarServicoSugerido(): void
    {
        $this->exigirServicoAberto();
        abort_unless(($this->familiaServico['descricoes'] ?? 0) > 1, 422);
        if (count($this->servicosSugeridos) < 12) {
            $this->servicosSugeridos[] = ['nome' => '', 'descricao' => '', 'existente_id' => ''];
        }
    }

    public function descartarServicoSugerido(int $indice): void
    {
        $this->exigirServicoAberto();
        abort_unless(($this->familiaServico['descricoes'] ?? 0) > 1, 422);
        unset($this->servicosSugeridos[$indice]);
        foreach ($this->atribuicoes as $i => $destino) {
            if ((string) $destino === (string) $indice) {
                $this->atribuicoes[$i] = '';
            }
        }
    }

    private function exigirServicoAberto(): Empresa
    {
        $empresa = $this->empresa();
        abort_unless($this->origemServico, 422);
        $this->exigirPerfil($empresa);

        return $empresa;
    }

    public function escolherCodigoNacional(string $codigo): void
    {
        $this->exigirServicoAberto();
        abort_unless(app(CatalogoServicosNfse::class)->descricao('nacional', $codigo) !== null, 422, 'Código inexistente no Anexo B.');
        if (($this->servicoForm['codigo_tributacao_nacional'] ?? '') !== $codigo) {
            $this->servicoForm['codigo_tributacao_municipal'] = '';
            $this->servicoForm['nbs'] = '';
        }
        $this->servicoForm['codigo_tributacao_nacional'] = $codigo;
        $this->buscaNacional = '';
    }

    public function limparCodigoNacional(): void
    {
        $this->exigirServicoAberto();
        $this->servicoForm['codigo_tributacao_nacional'] = $this->servicoForm['codigo_tributacao_municipal'] = $this->servicoForm['nbs'] = '';
        $this->buscaNacional = '';
    }

    public function escolherNbs(string $codigo): void
    {
        $this->exigirServicoAberto();
        abort_unless(filled($this->servicoForm['codigo_tributacao_nacional'] ?? null)
            && app(CatalogoServicosNfse::class)->descricao('nbs', $codigo) !== null, 422, 'Selecione uma NBS existente no catálogo oficial.');
        $this->servicoForm['nbs'] = $codigo;
        $this->buscaNbs = '';
    }

    public function limparNbs(): void
    {
        $this->exigirServicoAberto();
        $this->servicoForm['nbs'] = '';
        $this->buscaNbs = '';
    }

    public function escolherMunicipal(string $codigo): void
    {
        $empresa = $this->exigirServicoAberto();
        $lista = app(CatalogoMunicipalNfse::class)->consultar($empresa->id, (string) ($this->servicoForm['codigo_tributacao_nacional'] ?? ''));
        abort_unless(collect($lista)->contains('municipal', $codigo), 422, 'Selecione um código municipal da lista.');
        $this->servicoForm['codigo_tributacao_municipal'] = $codigo;
        $this->buscaMunicipal = '';
    }

    public function limparMunicipal(): void
    {
        $this->exigirServicoAberto();
        $this->servicoForm['codigo_tributacao_municipal'] = '';
        $this->buscaMunicipal = '';
    }

    /** Dados do seletor de códigos compartilhado com o cadastro de serviços da Central. */
    private function seletorCodigos(Empresa $empresa): array
    {
        $form = $this->servicoForm;
        $nacional = (string) ($form['codigo_tributacao_nacional'] ?? '');
        $dados = ['descricaoNacional' => null, 'descricaoNbs' => null, 'opcoesNacional' => [], 'opcoesNbs' => [],
            'opcoesMunicipais' => [], 'catalogoErro' => false];
        try {
            $catalogo = app(CatalogoServicosNfse::class);
            $dados['descricaoNacional'] = $catalogo->descricao('nacional', $nacional);
            $dados['descricaoNbs'] = $catalogo->descricao('nbs', (string) ($form['nbs'] ?? ''));
            if ($nacional === '') {
                $dados['opcoesNacional'] = array_map(fn ($item) => ['valor' => $item['codigo'], 'titulo' => CatalogoServicosNfse::pontuarNacional($item['codigo']).' - '.$item['descricao'], 'detalhe' => ''],
                    $catalogo->buscar('nacional', $this->buscaNacional));
            }
            if (blank($form['nbs'] ?? null) && $nacional !== '') {
                $dados['opcoesNbs'] = array_map(fn ($item) => ['valor' => $item['codigo'], 'titulo' => $item['codigo'].' - '.$item['descricao'], 'detalhe' => ''],
                    trim($this->buscaNbs) === '' ? $catalogo->buscarNbsDoNacional($nacional, '') : $catalogo->buscar('nbs', $this->buscaNbs));
            }
        } catch (\RuntimeException) {
            $dados['catalogoErro'] = true;
        }
        $dados['codigosMunicipais'] = app(CatalogoMunicipalNfse::class)->consultar($empresa->id, $nacional);
        if (blank($form['codigo_tributacao_municipal'] ?? null)) {
            $dados['opcoesMunicipais'] = ComboboxNfse::filtrar($dados['codigosMunicipais'], $this->buscaMunicipal, fn ($item) => $item['municipal'],
                fn ($item) => CatalogoServicosNfse::pontuarMunicipal($nacional, $item['municipal']).' - '.$item['descricao']);
        }
        $aceitos = array_map('strval', array_column($dados['codigosMunicipais'], 'municipal'));
        $dados['municipaisNotas'] = array_map(fn ($m) => $m + ['aceito' => in_array($m['codigo'], $aceitos, true)], $this->familiaServico['municipais'] ?? []);
        $dados['municipioEmpresa'] = app(MunicipiosIbge::class)->rotuloCadastro($empresa->codigo_municipio_ibge, $empresa->municipio, $empresa->uf);
        $dados['oficialFamilia'] = app(CatalogoServicosNfse::class)->descricao('nacional', (string) ($this->familiaServico['codigo'] ?? ''));

        return $dados;
    }

    public function inserirReferenciaDescricaoServico(): void
    {
        $empresa = $this->empresa();
        abort_unless($this->origemServico, 422);
        $this->exigirPerfil($empresa);
        $this->servicoForm['descricao'] = DescricaoNfse::incluirReferencia((string) ($this->servicoForm['descricao'] ?? ''));
    }

    public function confirmarServico(): void
    {
        $empresa = $this->empresa();
        abort_unless($this->origemServico, 422);
        $this->validate(['servicoForm' => 'required|array', 'servicoForm.*' => 'nullable|string|max:2000']);
        if (($this->familiaServico['descricoes'] ?? 0) > 1) {
            $this->validate([
                'servicoForm.codigo_tributacao_nacional' => 'required|digits:6',
                'servicoForm.codigo_tributacao_municipal' => 'nullable|string|max:30',
                'servicoForm.nbs' => 'nullable|digits:9',
                'servicosSugeridos' => 'required|array|max:12',
                'servicosSugeridos.*' => 'array:nome,descricao,existente_id',
                'servicosSugeridos.*.nome' => 'nullable|string|max:255',
                'servicosSugeridos.*.descricao' => 'nullable|string|max:2000',
                'servicosSugeridos.*.existente_id' => 'nullable|integer|min:1',
                'atribuicoes' => 'required|array',
                'atribuicoes.*' => 'nullable|integer|min:0',
            ]);
            $salvos = DB::transaction(function () use ($empresa) {
                Empresa::where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
                $this->exigirPerfil($empresa);

                return app(CadastrosAcervoNfse::class)->confirmarDivisao($empresa, $this->familiaServico['chave'],
                    $this->familiaServico['versao'], $this->servicoForm, $this->servicosSugeridos, $this->atribuicoes);
            });
            $this->fecharServico();
            $this->avisoCadastro = $salvos->count().' '.($salvos->count() === 1 ? 'serviço cadastrado ou vinculado' : 'serviços cadastrados ou vinculados').'. Revise a tributação dos serviços pendentes.';

            return;
        }
        $servico = DB::transaction(function () use ($empresa) {
            Empresa::where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            $this->exigirPerfil($empresa);
            return app(CadastrosAcervoNfse::class)->confirmar($empresa, $this->origemServico, $this->servicoForm, familia: true);
        });
        $this->fecharServico();
        $this->servicoTributacao = $servico->id;
        $this->resetPage();
    }

    public function fecharServico(): void
    {
        $this->reset('origemServico', 'servicoForm', 'nomeSugeridoIa', 'familiaServico', 'servicosSugeridos', 'atribuicoes', 'buscaNacional', 'buscaNbs', 'buscaMunicipal');
        $this->resetValidation();
    }

    public function configurarServico(int $id): void
    {
        $empresa = $this->empresa();
        $this->exigirPerfil($empresa);
        $this->servicoTributacao = Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($id)->id;
    }

    public function voltarServicos(): void
    {
        $this->empresa();
        $this->servicoTributacao = null;
    }

    #[On('nfse-perfil-onboarding-salvo')]
    public function perfilSalvo(): void
    {
        $empresa = $this->empresa();
        if ($this->servicoTributacao !== null && ! app(SituacaoOnboardingFiscalNfse::class)->servicosPendentes($empresa)->contains('id', $this->servicoTributacao)) {
            $this->servicoTributacao = null;
        }
    }

    public function render()
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurar(), 403);
        $empresa = $this->empresaId ? $this->empresa() : null;
        $situacao = app(SituacaoOnboardingFiscalNfse::class);
        $perfilPronto = $empresa && $situacao->perfilPronto($empresa);
        $familias = $pendentes = $vinculaveis = $servicosVinculo = collect();
        $resumos = $oficiais = [];
        $organizandoDescricoes = false;
        $totalDescricoes = 0;
        $temServico = false;
        $revisarAcesso = $empresa && in_array(app(\App\Services\Nfse\AcompanhamentoOnboardingNfse::class)->consultar($empresa)['estado'],
            ['sem_acesso', 'procuracao_expirada', 'certificado_indisponivel'], true);
        if ($perfilPronto) {
            $cadastros = app(CadastrosAcervoNfse::class);
            $todas = $cadastros->familias($empresa);
            $totalDescricoes = $todas->sum(fn ($f) => count($f['descricoes']));
            $pagina = min($this->getPage(), max(1, (int) ceil($todas->count() / self::POR_PAGINA)));
            $familias = new LengthAwarePaginator($todas->forPage($pagina, self::POR_PAGINA)->values(), $todas->count(),
                self::POR_PAGINA, $pagina, ['pageName' => 'page']);
            $resumos = app(SugestaoFiscalOnboardingNfse::class)->resumosServicos($empresa, $familias->items(), false);
            $catalogo = app(CatalogoServicosNfse::class);
            foreach ($familias->items() as $familia) {
                $oficiais[$familia['codigo']] = $catalogo->descricao('nacional', $familia['codigo']);
            }
            $organizandoDescricoes = ! in_array($pagina, $this->organizacaoSolicitada, true)
                && collect($familias->items())->contains(fn ($f) => count($f['descricoes']) > 1 && ! isset($resumos[$f['chave']]));
            $vinculaveis = $cadastros->servicosParaVincular($empresa, collect($familias->items())->pluck('codigo')->unique()->all())
                ->groupBy('codigo_tributacao_nacional');
            if ($this->vinculoFamilia) {
                $servicosVinculo = $cadastros->servicosParaVincular($empresa, [$this->vinculoFamilia['codigo']]);
            }
            $pendentes = $situacao->servicosPendentes($empresa);
            $temServico = Servico::daEmpresa($empresa)->where('ativo', true)->exists();
        }
        $seletor = $empresa && $perfilPronto && $this->origemServico ? $this->seletorCodigos($empresa) : [];

        $existentes = $empresa && $perfilPronto && ($this->familiaServico['descricoes'] ?? 0) > 1
            ? app(CadastrosAcervoNfse::class)->existentesFamilia($empresa, $this->servicoForm) : collect();

        return view('livewire.nfse.onboarding-fiscal', ['seletor' => $seletor, 'existentes' => $existentes] + compact('empresa', 'perfilPronto', 'familias', 'resumos', 'oficiais', 'organizandoDescricoes', 'totalDescricoes', 'pendentes', 'temServico', 'revisarAcesso', 'vinculaveis', 'servicosVinculo'));
    }
}
