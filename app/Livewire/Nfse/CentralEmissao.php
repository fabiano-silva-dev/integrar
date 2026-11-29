<?php

namespace App\Livewire\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Rules\CnpjOuCpfValido;
use App\Services\Nfse\CatalogoMunicipalNfse;
use App\Services\Nfse\CatalogoServicosNfse;
use App\Services\Nfse\ComboboxNfse;
use App\Services\Nfse\ConsultaCepNfse;
use App\Services\Nfse\ConsultaDocumentoNfse;
use App\Services\Nfse\MunicipiosIbge;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\OperadoraContext;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class CentralEmissao extends Component
{
    use WithFileUploads;
    use WithPagination;

    protected $layout = 'components.layouts.app';

    #[Locked]
    public ?int $empresaId = null;

    #[Locked]
    public ?int $editandoId = null;

    #[Locked]
    public bool $formularioAberto = false;

    #[Locked]
    public string $intencao = '';

    #[Locked]
    public string $aba = 'notas';

    public string $busca = '';
    public string $buscaNacional = '';
    public string $buscaNbs = '';
    public string $buscaMunicipal = '';
    public string $buscaTomador = '';
    public string $buscaServico = '';
    public array $form = [];

    public bool $retemIssqn = false;

    public $tabelaMunicipal = null;
    public array $nota = [];
    public string $competencia = '';

    #[Locked]
    public string $situacaoInicial = 'rascunho';

    public function mount(): void
    {
        $id = OperadoraContext::id();
        if ($id !== null) {
            $empresa = Empresa::query()->where('empresa_operadora_id', $id)->where('ativo', true)
                ->find(session('empresa_selecionada_id'));
            $this->empresaId = $empresa?->id;
        }
        $mes = request()->query('mes');
        $this->competencia = is_string($mes) && preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $mes) ? $mes : now()->format('Y-m');
        $aba = request()->query('aba');
        if ($this->empresaId && is_string($aba) && in_array($aba, ['notas', 'tomadores', 'servicos', 'importar', 'conferencia', 'recorrencias'], true)) {
            $this->mudarAba($aba);
            if ($aba === 'conferencia' && request()->query('situacao') === 'em_lote') {
                $this->situacaoInicial = 'em_lote';
            }
        }
    }

    private function empresa(): Empresa
    {
        abort_unless($this->empresaId, 422, 'Selecione uma empresa no cabeçalho.');
        return app(PreparacaoNfse::class)->empresa($this->empresaId);
    }

    public function mudarAba(string $aba): void
    {
        $this->empresa();
        abort_unless(in_array($aba, ['notas', 'tomadores', 'servicos', 'importar', 'conferencia', 'recorrencias'], true), 404);
        $this->aba = $aba;
        $this->situacaoInicial = 'rascunho';
        $this->busca = '';
        $this->resetPage();
        $this->voltarListagem();
    }

    public function updatedBusca(): void
    {
        $this->resetPage();
    }

    public function updatedCompetencia(): void
    {
        $this->resetPage();
    }

    public function voltarListagem(): void
    {
        $this->resetValidation();
        $this->formularioAberto = false;
        $this->editandoId = null;
        $this->form = $this->nota = [];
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
            $this->form['documento'] = $this->formatarDocumento((string) ($this->form['documento'] ?? ''));
            $this->form['telefone'] = $this->formatarTelefone((string) ($this->form['telefone'] ?? ''));
            $this->form['cep'] = $this->formatarCep((string) ($this->form['cep'] ?? ''));
            $this->form['uf'] = strtoupper((string) ($this->form['uf'] ?? ''));
            $this->retemIssqn = filled($this->form['inscricao_municipal'] ?? null);
        }
        $this->resetValidation();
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
        abort_unless($catalogo->nbsCorresponde((string) ($this->form['codigo_tributacao_nacional'] ?? ''), $codigo), 422, 'A NBS não corresponde ao código nacional.');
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
        $this->buscaTomador = '';
    }

    public function limparTomadorNota(): void
    {
        abort_unless($this->formularioAberto && $this->aba === 'notas', 422);
        $this->nota['tomador_id'] = '';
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
        abort_unless($this->formularioAberto && $this->aba === 'notas', 422);
        $this->nota['servico_id'] = '';
        $this->buscaServico = '';
    }

    private function exigirServico(): void
    {
        $this->empresa();
        abort_unless($this->formularioAberto && $this->aba === 'servicos', 404);
    }

    private function preencherServicoNota(int $id): void
    {
        $servico = Servico::daEmpresa($this->empresa())->where('ativo', true)->findOrFail($id);
        $this->nota['servico_id'] = $servico->id;
        $this->nota['descricao'] = $servico->descricao;
        $this->nota['valor'] = $servico->valor_padrao ?? '';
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

    public function salvarCadastro(): void
    {
        $empresa = $this->empresa();
        abort_unless($this->formularioAberto && in_array($this->aba, ['tomadores', 'servicos'], true), 422);
        $service = app(PreparacaoNfse::class);
        if ($this->aba === 'tomadores' && ! $this->retemIssqn) {
            $this->form['inscricao_municipal'] = '';
        }
        $dados = array_map(fn ($valor) => $valor === '' ? null : $valor, $this->form);
        match ($this->aba) {
            'tomadores' => $service->salvarTomador($empresa->id, $this->editandoId, $dados),
            'servicos' => $service->salvarServico($empresa->id, $this->editandoId, $dados),
            default => abort(404),
        };
        $this->voltarListagem();
        $this->resetPage();
        session()->flash('nfse_mensagem', 'Cadastro salvo.');
    }

    public function novaNota(): void
    {
        $empresa = $this->empresa();
        abort_unless($this->aba === 'notas' && Configuracao::daEmpresa($empresa)->value('habilitado_preparo'), 422);
        $this->voltarListagem();
        $this->formularioAberto = true;
        $this->intencao = (string) Str::uuid();
        $data = preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $this->competencia) && $this->competencia !== now()->format('Y-m')
            ? $this->competencia.'-01' : now()->toDateString();
        $this->nota = ['tomador_id' => '', 'servico_id' => '', 'competencia' => $data, 'descricao' => '', 'valor' => ''];
        $this->resetValidation();
    }

    public function updatedNotaServicoId($id): void
    {
        abort_unless($this->formularioAberto && $this->aba === 'notas', 422);
        if (! $id) {
            return;
        }
        $this->preencherServicoNota((int) $id);
    }

    public function salvarNota(): void
    {
        abort_unless($this->formularioAberto && $this->aba === 'notas', 422);
        app(PreparacaoNfse::class)->salvarRascunho($this->empresa()->id, $this->intencao, $this->nota);
        $this->voltarListagem();
        $this->resetPage();
        session()->flash('nfse_mensagem', 'Rascunho salvo. Nenhum documento fiscal foi transmitido.');
    }

    public function render()
    {
        $empresa = $this->empresaId ? $this->empresa() : null;
        $registros = null;
        $tomadores = collect();
        $servicos = collect();
        $configuracao = null;
        $opcoesNacional = $opcoesNbs = $opcoesMunicipais = $opcoesTomador = $opcoesServico = $codigosMunicipais = [];
        $descricaoNacional = $descricaoNbs = null;
        $catalogoErro = false;
        if ($empresa) {
            $configuracao = Configuracao::daEmpresa($empresa)->first();
            if ($this->aba === 'notas') {
                if ($this->formularioAberto) {
                    $tomadores = Tomador::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome', 'documento']);
                    $servicos = Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome']);
                    $opcoesTomador = ComboboxNfse::filtrar($tomadores, $this->buscaTomador, fn ($t) => $t->id, fn ($t) => $t->nome, fn ($t) => $t->documento);
                    $opcoesServico = ComboboxNfse::filtrar($servicos, $this->buscaServico, fn ($s) => $s->id, fn ($s) => $s->nome);
                }
                $query = Nota::daEmpresa($empresa)->latest('id');
                if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $this->competencia)) {
                    $inicio = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $this->competencia);
                    $query->whereBetween('competencia', [$inicio->toDateString(), $inicio->endOfMonth()->toDateString()]);
                } else {
                    $query->whereRaw('1 = 0');
                }
                $registros = $query->paginate(20);
            } elseif (in_array($this->aba, ['tomadores', 'servicos'], true)) {
                $query = $this->aba === 'tomadores' ? Tomador::daEmpresa($empresa) : Servico::daEmpresa($empresa);
                $registros = $query->where(function ($q) {
                    $q->where('nome', 'like', '%'.$this->busca.'%');
                    $q->orWhere($this->aba === 'tomadores' ? 'documento' : 'codigo', 'like', '%'.$this->busca.'%');
                })->orderBy('nome')->paginate(20);
            }
        }
        if ($empresa && $this->formularioAberto && $this->aba === 'servicos') {
            try {
                $catalogo = app(CatalogoServicosNfse::class);
                $descricaoNacional = $catalogo->descricao('nacional', (string) ($this->form['codigo_tributacao_nacional'] ?? ''));
                $descricaoNbs = $catalogo->descricao('nbs', (string) ($this->form['nbs'] ?? ''));
                if (blank($this->form['codigo_tributacao_nacional'] ?? null)) {
                    $opcoesNacional = array_map(fn ($item) => ['valor' => $item['codigo'], 'titulo' => CatalogoServicosNfse::pontuarNacional($item['codigo']).' - '.$item['descricao'], 'detalhe' => ''], $catalogo->buscar('nacional', $this->buscaNacional));
                }
                if (blank($this->form['nbs'] ?? null) && filled($this->form['codigo_tributacao_nacional'] ?? null)) {
                    $opcoesNbs = array_map(fn ($item) => ['valor' => $item['codigo'], 'titulo' => $item['codigo'].' - '.$item['descricao'], 'detalhe' => ''], $catalogo->buscarNbsDoNacional((string) $this->form['codigo_tributacao_nacional'], $this->buscaNbs));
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
        return view('livewire.nfse.central-emissao', compact('empresa', 'registros', 'tomadores', 'servicos', 'configuracao',
            'opcoesNacional', 'opcoesNbs', 'opcoesMunicipais', 'opcoesTomador', 'opcoesServico', 'codigosMunicipais', 'descricaoNacional', 'descricaoNbs', 'catalogoErro', 'localEmitente', 'paisEmitente'))
            ->layout($this->layout);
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
