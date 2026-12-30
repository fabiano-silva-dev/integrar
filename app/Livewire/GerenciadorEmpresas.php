<?php

namespace App\Livewire;

use App\Models\AgendaAutomacao;
use App\Models\AutomacaoExecucao;
use App\Models\CertificadoDigital;
use App\Models\Empresa;
use App\Models\User;
use App\Services\AcessoEmpresas;
use App\Models\EmpresaIntegracao;
use App\Models\PortalIntegracao;
use App\Rules\CnpjValido;
use App\Models\EmpresaIntegracaoRecurso;
use App\Models\Documentos\EmpresaPastaDrive;
use App\Models\Documentos\GrupoWhatsapp;
use App\Models\Nfse\AcessoEmissao;
use App\Models\Nfse\Configuracao as NfseConfiguracao;
use App\Services\AutomacaoFiscal\AutomacaoExecucaoService;
use App\Services\AutomacaoFiscal\CadastroEmpresaPorCertificadoService;
use App\Services\AutomacaoFiscal\ConsultaCadastroEmpresa;
use App\Services\AutomacaoFiscal\EmpresaIntegracaoService;
use App\Services\AutomacaoFiscal\FilaAutomacoesStatus;
use App\Services\Nfse\AcessoEmissaoNfse;
use App\Services\Nfse\EmissaoApiNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\OperadoraContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class GerenciadorEmpresas extends Component
{
    use \App\Livewire\Concerns\PreencheCadastroInteligente;
    use WithFileUploads;
    use WithPagination;

    private const CAMPOS_CONSULTA = ['razao_social', 'nome_fantasia', 'uf', 'municipio', 'codigo_municipio_ibge',
        'inscricao_estadual', 'cep', 'logradouro', 'numero', 'complemento', 'bairro', 'email', 'telefone',
        'situacao_cadastral', 'cnae_principal', 'descricao_cnae', 'enquadramento_cadastral'];

    protected $layout = 'components.layouts.app';

    #[\Livewire\Attributes\Locked]
    public bool $contextoNfse = false;

    #[\Livewire\Attributes\Locked]
    public bool $ativacaoNfse = false;

    #[\Livewire\Attributes\Locked]
    public ?array $ativacaoAcessoNfse = null;

    #[\Livewire\Attributes\Locked]
    public bool $acessoNfseCadastroSalvo = false;

    #[\Livewire\Attributes\Locked]
    public ?array $liberacaoAcessoNfse = null;

    public $nome = '';
    public $razao_social = '';
    public $nome_fantasia = '';
    public $cnpj = '';
    public $inscricao_estadual = '';
    public $inscricao_municipal = '';
    public $uf = '';
    public $codigo_municipio_ibge = '';
    public $municipio = '';
    public $cep = '';
    public $logradouro = '';
    public $numero = '';
    public $complemento = '';
    public $bairro = '';
    public $email = '';
    public $telefone = '';
    public $situacao_cadastral = '';
    public $cnae_principal = '';
    public $descricao_cnae = '';
    public $enquadramento_cadastral = '';
    public string $consultaCadastroMensagem = '';
    #[\Livewire\Attributes\Locked]
    public string $cnpjConsultado = '';
    #[\Livewire\Attributes\Locked]
    public array $dadosConsultados = [];
    public $codigo_sistema = '';
    public $codigo_conta_banco = '';
    public $ativo = true;
    #[\Livewire\Attributes\Locked]
    public $empresa_id = null;
    public $modo_edicao = false;
    public $busca = '';
    public string $filtroAtivo = '';
    public string $ordenar = 'nome';
    public string $direcao = 'asc';
    public $confirmando_exclusao = false;
    public $empresa_para_excluir = null;
    public string $aba = 'cadastro';
    public string $buscaUsuarioAcesso = '';

    public bool $nfseHabilitado = false;


    public bool $modalCadastroAberto = false;
    public string $modalAba = 'certificado';

    public $certificadoArquivo = null;
    public string $certificadoSenha = '';
    public bool $enviandoCertificado = false;
    public string $certificadoMensagem = '';
    public string $certificadoMensagemTipo = '';

    /** @var array<string, mixed> */
    public array $integracoesForm = [];

    protected function rules()
    {
        $operadoraId = OperadoraContext::id() ?? 0;

        return [
            'razao_social' => 'nullable|min:3|max:255',
            'nome_fantasia' => 'nullable|min:3|max:255',
            'nome' => 'nullable|min:3|max:255',
            'cnpj' => [
                'required',
                'string',
                'max:18',
                new CnpjValido(),
                function ($atributo, $valor, $falhar) use ($operadoraId) {
                    $duplicada = Empresa::withoutGlobalScope('acesso_empresa')->where('empresa_operadora_id', $operadoraId)
                        ->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(cnpj, '.', ''), '/', ''), '-', ''), ' ', '') = ?", [CnpjValido::digits($valor)])
                        ->when($this->empresa_id, fn ($q) => $q->where('id', '!=', $this->empresa_id))->exists();
                    if ($duplicada) $falhar('Este CNPJ já está cadastrado neste escritório. Selecione a empresa existente.');
                },
                Rule::unique('empresas', 'cnpj')
                    ->where('empresa_operadora_id', $operadoraId)
                    ->ignore($this->empresa_id),
            ],
            'inscricao_estadual' => 'nullable|max:32',
            'inscricao_municipal' => 'nullable|max:32',
            'uf' => 'nullable|size:2',
            'codigo_municipio_ibge' => 'nullable|max:10',
            'municipio' => 'nullable|max:255',
            'cep' => 'nullable|string|max:9',
            'logradouro' => 'nullable|string|max:255',
            'numero' => 'nullable|string|max:30',
            'complemento' => 'nullable|string|max:255',
            'bairro' => 'nullable|string|max:255',
            'email' => 'nullable|string|max:255|email',
            'telefone' => 'nullable|string|max:40',
            'situacao_cadastral' => 'nullable|string|max:80',
            'cnae_principal' => 'nullable|string|max:12',
            'descricao_cnae' => 'nullable|string|max:255',
            'enquadramento_cadastral' => 'nullable|string|max:40',
            'codigo_sistema' => 'nullable|max:50',
            'codigo_conta_banco' => 'nullable|max:50',
            'ativo' => 'boolean',
        ];
    }

    public function mount(): void
    {
        $this->limparFormulario();
        $this->modalCadastroAberto = false;
        $this->limparCertificado();
        $this->contextoNfse = request()->routeIs('nfse.empresas');
        $this->ativacaoNfse = ! $this->contextoNfse && request()->boolean('ativar_nfse');
        if ($this->contextoNfse && request()->boolean('novo')) {
            $this->novaEmpresa();
            return;
        }
        $empresaId = request()->integer('empresa');
        if ($empresaId > 0 && Empresa::query()->whereKey($empresaId)->exists()) {
            if ($this->contextoNfse) {
                app(PreparacaoNfse::class)->empresaEmissora($empresaId);
                session(['empresa_selecionada_id' => $empresaId]);
            }
            $this->editar($empresaId);
            if (request()->query('aba') === 'nfse' && app(PreparacaoNfse::class)->podeConfigurarEmpresa()) {
                $this->aba = 'nfse';
            }
        }
    }

    public function hydrate(): void
    {
        if ($this->empresa_id) {
            AcessoEmpresas::autorizarEmpresa((int) $this->empresa_id);
            if ($this->contextoNfse) {
                app(PreparacaoNfse::class)->empresaEmissora((int) $this->empresa_id);
            }
        }
    }

    public function updatedBusca()
    {
        $this->resetPage();
    }

    public function updatedFiltroAtivo(): void
    {
        $this->resetPage();
    }

    public function ordenarPor(string $coluna): void
    {
        $permitidas = ['nome', 'cnpj', 'uf', 'codigo_sistema', 'ativo'];
        if (! in_array($coluna, $permitidas, true)) {
            return;
        }

        if ($this->ordenar === $coluna) {
            $this->direcao = $this->direcao === 'asc' ? 'desc' : 'asc';
        } else {
            $this->ordenar = $coluna;
            $this->direcao = 'asc';
        }

        $this->resetPage();
    }

    public function novaEmpresa(): void
    {
        $this->limparFormulario();
        $this->abrirModalCadastro('dados');
    }

    public function setAba(string $aba): void
    {
        if ($aba === 'usuarios') {
            abort_unless(Auth::user()?->podeGerenciarAcessosEmpresas() && $this->empresa_id, 403);
            AcessoEmpresas::autorizarEmpresa((int) $this->empresa_id);
            $this->buscaUsuarioAcesso = '';
        }
        if (!$this->modo_edicao && $aba !== 'cadastro') {
            return;
        }

        if (! array_key_exists($aba, $this->abasDisponiveis())) {
            return;
        }

        $this->aba = $aba;
    }

    /**
     * Abas da ficha conforme o perfil. No módulo de NFS-e a ficha mostra só cadastro e emissão;
     * automação fiscal e documentos ficam no cadastro geral, restritos a quem gerencia empresas.
     *
     * @return array<string, string>
     */
    private function abasDisponiveis(): array
    {
        $user = Auth::user();
        $automacao = (bool) $user?->podeGerenciarEmpresas() && ! $this->contextoNfse;

        return array_filter([
            'cadastro' => 'Dados cadastrais',
            'nfse' => app(PreparacaoNfse::class)->podeConfigurarEmpresa() ? 'Nota de Serviço (NFS-e)' : null,
            'integracoes' => $automacao ? 'Integrações' : null,
            'certificados' => $automacao ? 'Certificados' : null,
            'agendamentos' => $automacao ? 'Agendamentos' : null,
            'historico' => $automacao ? 'Histórico de execuções' : null,
            'documentos' => $automacao ? 'Documentos' : null,
            'usuarios' => $user?->podeGerenciarAcessosEmpresas() ? 'Usuários autorizados' : null,
        ]);
    }

    private function autorizarGestao(): void
    {
        abort_unless(Auth::user()?->podeGerenciarEmpresas(), 403);
    }

    /** Inclusão e dados cadastrais: o operador também pode; a edição respeita o acesso por empresa. */
    private function autorizarCadastro(): void
    {
        abort_unless(Auth::user()?->podeCadastrarEmpresas(), 403);
    }

    /** A planilha atualiza empresas existentes pelo CNPJ e suas integrações; exige acesso integral. */
    private function podeImportarPlanilha(): bool
    {
        $user = Auth::user();

        return (bool) $user?->podeCadastrarEmpresas() && $user->temAcessoIntegralEmpresas();
    }

    public function abrirModalCadastro(string $aba = 'certificado'): void
    {
        $this->autorizarCadastro();
        if (OperadoraContext::superAdminPrecisaSelecionarEscritorio()) {
            session()->flash('error', 'Selecione um escritório no menu superior para gerenciar empresas.');

            return;
        }

        if (! in_array($aba, ['dados', 'certificado', 'excel'], true) || ($aba === 'excel' && ! $this->podeImportarPlanilha())) {
            $aba = 'certificado';
        }

        $this->limparFormulario();
        $this->limparCertificado();
        $this->modalAba = $aba;
        $this->modalCadastroAberto = true;
        $this->resetValidation();
    }

    public function fecharModalCadastro(): void
    {
        $this->limparCadastroIa();
        $this->modalCadastroAberto = false;
        $this->limparCertificado();
    }

    public function setModalAba(string $aba): void
    {
        if (! in_array($aba, ['dados', 'certificado', 'excel'], true) || ($aba === 'excel' && ! $this->podeImportarPlanilha())) {
            return;
        }

        $this->modalAba = $aba;
    }

    public function updatedCertificadoArquivo(): void
    {
        $this->certificadoMensagem = '';
        $this->certificadoMensagemTipo = '';
        $this->certificadoSenha = '';

        $this->validate([
            'certificadoArquivo' => 'required|file|extensions:pfx,p12|max:5120',
        ], [], [
            'certificadoArquivo' => 'certificado',
        ]);
    }

    public function limparCertificado(): void
    {
        $this->certificadoArquivo = null;
        $this->certificadoSenha = '';
        $this->enviandoCertificado = false;
        $this->certificadoMensagem = '';
        $this->certificadoMensagemTipo = '';
        $this->resetValidation(['certificadoArquivo', 'certificadoSenha']);
    }

    public function cadastrarPorCertificado(CadastroEmpresaPorCertificadoService $service)
    {
        $this->autorizarCadastro();
        if (OperadoraContext::superAdminPrecisaSelecionarEscritorio()) {
            $this->addError('certificadoArquivo', 'Selecione um escritório no menu superior.');

            return;
        }

        $this->validate([
            'certificadoArquivo' => 'required|file|extensions:pfx,p12|max:5120',
            'certificadoSenha' => 'required|string|max:255',
        ], [
            'certificadoSenha.required' => 'Informe a senha do certificado.',
        ], [
            'certificadoArquivo' => 'certificado',
            'certificadoSenha' => 'senha',
        ]);

        $this->enviandoCertificado = true;
        $this->certificadoMensagem = '';
        $this->certificadoMensagemTipo = '';

        try {
            $resultado = $service->cadastrar(
                $this->certificadoArquivo,
                OperadoraContext::requireId(),
                $this->certificadoSenha,
                pathinfo($this->certificadoArquivo->getClientOriginalName(), PATHINFO_FILENAME) ?: null
            );

            session()->flash(
                'message',
                $resultado['mensagem'] . ' CNPJ ' . $resultado['empresa']->cnpj . '.'
            );
            $this->fecharModalCadastro();
            if ($this->contextoNfse) {
                $this->abrirCadastroParaEmissao($resultado['empresa']);
                return;
            }
            $this->editar($resultado['empresa']->id);
            $fantasiaAnterior = $this->nome_fantasia;
            if ($resultado['criado']) {
                $this->nome_fantasia = '';
            }
            $this->consultarCadastro();
            if (blank($this->nome_fantasia)) {
                $this->nome_fantasia = $fantasiaAnterior;
            }
        } catch (\Throwable $e) {
            $this->certificadoSenha = '';
            $this->certificadoMensagem = $e->getMessage();
            $this->certificadoMensagemTipo = 'erro';
            $this->addError('certificadoSenha', $e->getMessage());
        } finally {
            $this->enviandoCertificado = false;
        }
    }

    public function preencherCadastroIa(): void
    {
        $this->autorizarCadastro();
        abort_unless(auth()->user()?->podeAcessarSistema() && $this->modo_edicao && $this->aba === 'cadastro', 403);
        $operadora = OperadoraContext::requireId();
        Empresa::query()->where('empresa_operadora_id', $operadora)->findOrFail($this->empresa_id);
        $dados = $this->interpretarCadastroIa($operadora);
        if (! $dados) {
            return;
        }
        if (isset($dados['documento'])) {
            if (! CnpjValido::isValid($dados['documento'])) {
                $this->addError('textoCadastroIa', 'O cadastro de empresas exige CNPJ. Confira os dados copiados.');
                $this->mensagemCadastroIa = '';
                return;
            }
            if (CnpjValido::digits($this->cnpj) !== $dados['documento']) {
                $this->addError('textoCadastroIa', 'O CNPJ copiado difere do cadastro atual. Confira a empresa antes de continuar.');
                $this->mensagemCadastroIa = '';
                return;
            }
            $this->cnpj = CnpjValido::format($dados['documento']);
        }
        $dados['razao_social'] ??= $dados['nome'] ?? null;
        foreach (['razao_social', 'nome_fantasia', 'inscricao_estadual', 'inscricao_municipal',
            'cep', 'logradouro', 'numero', 'complemento', 'bairro', 'email', 'telefone', 'municipio', 'uf', 'codigo_municipio_ibge'] as $campo) {
            if (isset($dados[$campo]) && ($campo !== 'inscricao_municipal' || mb_strlen($dados[$campo]) <= 32)) {
                $this->{$campo} = $dados[$campo];
            }
        }
        if (! isset($dados['codigo_municipio_ibge']) && (isset($dados['municipio']) || isset($dados['uf']))) {
            $this->codigo_municipio_ibge = app(\App\Services\Nfse\MunicipiosIbge::class)->porNome((string) $this->municipio, (string) $this->uf) ?? '';
        }
    }

    private function abrirCadastroParaEmissao(Empresa $empresa): void
    {
        $parametros = ['empresa' => $empresa->id, 'aba' => 'nfse'];
        if (Empresa::query()->emissorasNfse()->whereKey($empresa->id)->exists()) {
            session(['empresa_selecionada_id' => $empresa->id]);
            $this->redirectRoute('nfse.empresas', $parametros);
        } else {
            // Cadastro geral continua acessível para habilitar a emissão, sem selecionar uma não emissora.
            $this->redirectRoute('empresas', $parametros + ['ativar_nfse' => 1]);
        }
    }

    private function reaproveitarCadastroNfse(): bool
    {
        if (! $this->contextoNfse || $this->modo_edicao) {
            return false;
        }
        abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        $documento = CnpjValido::digits($this->cnpj);
        if (! in_array(strlen($documento), [11, 14], true)) {
            return false;
        }
        $empresa = Empresa::query()->where('empresa_operadora_id', OperadoraContext::requireId())
            ->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(cnpj, '.', ''), '/', ''), '-', ''), ' ', '') = ?", [$documento])
            ->first();
        if (! $empresa) {
            return false;
        }
        session()->flash('message', 'Empresa já cadastrada. Confira os dados e habilite a emissão de NFS-e, se necessário.');
        $this->abrirCadastroParaEmissao($empresa);

        return true;
    }

    public function updatedCnpj(): void
    {
        if (! $this->modo_edicao && $this->modalCadastroAberto && $this->modalAba === 'dados') {
            $this->limparDadosDeOutroCnpj();
            $this->resetValidation();
        }
    }

    public function trocarCnpjDoCadastro(): void
    {
        $this->autorizarCadastro();
        abort_unless(! $this->modo_edicao && $this->modalCadastroAberto && $this->modalAba === 'dados', 422);

        $this->reset('cnpj', 'cnpjConsultado', 'dadosConsultados', 'consultaCadastroMensagem');
        $this->resetValidation();
    }

    private function limparDadosDeOutroCnpj(): void
    {
        if ($this->cnpjConsultado === '' || $this->cnpjConsultado === CnpjValido::digits($this->cnpj)) {
            return;
        }
        $this->reset('cnpjConsultado', 'dadosConsultados', 'consultaCadastroMensagem');
    }

    public function consultarCadastro(): void
    {
        abort_unless(auth()->user()?->podeAcessarSistema(), 403);
        $this->autorizarCadastro();
        $operadora = OperadoraContext::requireId();
        if ($this->modo_edicao) {
            $empresa = Empresa::query()->where('empresa_operadora_id', $operadora)->findOrFail($this->empresa_id);
            if (CnpjValido::digits($empresa->cnpj) !== CnpjValido::digits($this->cnpj)) {
                $this->addError('cnpj', 'Salve ou restaure o CNPJ antes de consultar.');
                return;
            }
        }
        if ($this->reaproveitarCadastroNfse()) {
            return;
        }
        $this->cnpj = CnpjValido::format($this->cnpj);
        $this->validateOnly('cnpj');
        if (! $this->modo_edicao) {
            $this->limparDadosDeOutroCnpj();
            if ($this->cnpjConsultado !== '') {
                return;
            }
        }
        $this->resetValidation('cnpj');
        $this->consultaCadastroMensagem = '';
        $service = app(ConsultaCadastroEmpresa::class);
        $mensagens = [];
        $dados = [];
        try {
            $dados = $service->consultarPublico($this->cnpj);
            if (blank($dados['razao_social'] ?? null) && blank($dados['nome_fantasia'] ?? null)) {
                throw new \RuntimeException('A consulta não retornou o nome da empresa.');
            }
            $mensagens[] = 'BrasilAPI: dados localizados.';
        } catch (\Throwable $e) {
            if (! $this->modo_edicao) {
                $this->addError('cnpj', 'Não foi possível obter os dados deste CNPJ. Confira o número e tente novamente.');
                return;
            }
            $mensagens[] = 'BrasilAPI: consulta indisponível.';
        }
        if ($this->modo_edicao) {
            $this->aplicarDadosConsultados($dados);
        }
        if (strtoupper((string) ($this->modo_edicao ? $this->uf : ($dados['uf'] ?? ''))) === 'RS') {
            try {
                $proprio = null;
                if ($this->modo_edicao) {
                    $proprio = CertificadoDigital::query()->where('empresa_operadora_id', $operadora)
                        ->where('empresa_id', $this->empresa_id)->where('ativo', true)
                        ->where('tipo', 'A1')->where('valido_ate', '>=', now())->latest('id')->first();
                }
                $estaduais = $service->consultarEstadual($this->cnpj, 'RS', $proprio);
                if ($this->modo_edicao) {
                    $this->aplicarDadosConsultados($estaduais);
                } else {
                    $dados = array_replace($dados, $estaduais);
                }
                $mensagens[] = 'SEFAZ-RS: inscrição estadual localizada.';
            } catch (\Throwable $e) {
                $mensagens[] = 'SEFAZ-RS: não foi possível confirmar a inscrição estadual.';
            }
        } else {
            $mensagens[] = 'Consulta estadual automática disponível inicialmente no RS.';
        }
        $mensagens[] = 'Inscrição municipal: confira no cadastro ou no portal municipal.';
        $this->consultaCadastroMensagem = implode(' ', $mensagens);
        if (! $this->modo_edicao) {
            $this->cnpjConsultado = CnpjValido::digits($this->cnpj);
            $this->dadosConsultados = array_intersect_key($dados, array_flip(self::CAMPOS_CONSULTA));
            $this->consultaCadastroMensagem = 'Confira os dados do CNPJ antes de salvar.';
        }
    }

    private function aplicarDadosConsultados(array $dados): void
    {
        foreach (self::CAMPOS_CONSULTA as $campo) {
            if (isset($dados[$campo]) && blank($this->{$campo})) {
                $this->{$campo} = (string) $dados[$campo];
            }
        }
    }

    public function abrirConfiguracaoNfse(string $destino)
    {
        abort_unless(in_array($destino, ['nfse.acessos', 'nfse.perfis-tributarios', 'nfse.preparacao'], true), 422);
        $preparo = app(PreparacaoNfse::class);
        abort_unless($destino === 'nfse.preparacao' ? $preparo->podeConfigurar() : $preparo->podeConfigurarEmpresa(), 403);
        $empresa = $preparo->empresaEmissora((int) $this->empresa_id);
        session(['empresa_selecionada_id' => $empresa->id]);
        return $this->redirectRoute($destino, $destino === 'nfse.perfis-tributarios'
            ? ['configurar' => 1, 'empresa' => $empresa->id] : []);
    }

    public function salvar()
    {
        abort_unless(auth()->user()?->podeAcessarSistema(), 403);
        $this->autorizarCadastro();
        if (OperadoraContext::superAdminPrecisaSelecionarEscritorio()) {
            session()->flash('error', 'Selecione um escritório no menu superior para gerenciar empresas.');

            return;
        }
        if ($this->modo_edicao) {
            // O CNPJ identifica o prestador e o histórico fiscal; não muda depois do cadastro.
            $this->cnpj = (string) Empresa::query()->whereKey($this->empresa_id)->value('cnpj');
        }

        if ($this->reaproveitarCadastroNfse()) {
            return;
        }

        $this->cnpj = CnpjValido::format($this->cnpj);
        if (! $this->modo_edicao) {
            if ($this->cnpjConsultado !== CnpjValido::digits($this->cnpj)) {
                $this->validateOnly('cnpj');
                $this->limparDadosDeOutroCnpj();
                $this->addError('cnpj', 'Consulte o CNPJ e confira os dados antes de salvar.');
                return;
            }

            foreach (self::CAMPOS_CONSULTA as $campo) {
                $this->{$campo} = $this->dadosConsultados[$campo] ?? '';
            }
            $this->reset('nome', 'inscricao_municipal');
        }
        $this->validate();

        $nome = trim((string) ($this->nome_fantasia ?: $this->razao_social ?: $this->nome));
        if ($nome === '') {
            $this->addError('nome_fantasia', 'Informe a razão social ou o nome fantasia.');

            return;
        }

        $cnpj = CnpjValido::format($this->cnpj);
        $payload = [
            'nome' => $nome,
            'razao_social' => $this->razao_social ?: $nome,
            'nome_fantasia' => $this->nome_fantasia ?: $nome,
            'cnpj' => $cnpj,
            'inscricao_estadual' => $this->inscricao_estadual ?: null,
            'inscricao_municipal' => $this->inscricao_municipal ?: null,
            'uf' => $this->uf ? strtoupper($this->uf) : null,
            'codigo_municipio_ibge' => $this->codigo_municipio_ibge ?: null,
            'municipio' => $this->municipio ?: null,
            'cep' => $this->cep ?: null,
            'logradouro' => $this->logradouro ?: null,
            'numero' => $this->numero ?: null,
            'complemento' => $this->complemento ?: null,
            'bairro' => $this->bairro ?: null,
            'email' => $this->email ?: null,
            'telefone' => $this->telefone ?: null,
            'situacao_cadastral' => $this->situacao_cadastral ?: null,
            'cnae_principal' => $this->cnae_principal ?: null,
            'descricao_cnae' => $this->descricao_cnae ?: null,
            'enquadramento_cadastral' => $this->enquadramento_cadastral ?: null,
            'codigo_sistema' => $this->codigo_sistema,
            'codigo_conta_banco' => $this->codigo_conta_banco,
            'ativo' => (bool) $this->ativo,
        ];

        if (! Auth::user()->podeGerenciarEmpresas()) {
            // Campos contábeis e situação seguem com o gestor; o operador não os altera.
            $atual = $this->modo_edicao ? Empresa::findOrFail($this->empresa_id) : null;
            $payload['codigo_sistema'] = $atual?->codigo_sistema;
            $payload['codigo_conta_banco'] = $atual?->codigo_conta_banco;
            $payload['ativo'] = $atual ? (bool) $atual->ativo : true;
        }

        $novoCadastro = ! $this->modo_edicao;
        if (! $novoCadastro) {
            $empresa = Empresa::findOrFail($this->empresa_id);
            $empresa->update($payload);
            session()->flash('message', 'Empresa atualizada com sucesso!');
        } else {
            $empresa = Empresa::create($payload);
            session()->flash('message', 'Empresa criada com sucesso!');
        }

        if ($this->contextoNfse) {
            app(\App\Services\Nfse\HistoricoNfse::class)->registrar($empresa, 'salvar_empresa', 'empresa', $empresa->id, $empresa->only(['nome', 'razao_social', 'cnpj', 'codigo_municipio_ibge', 'ativo']));
        }
        if ($this->modalCadastroAberto) {
            $this->fecharModalCadastro();
        }
        if ($novoCadastro && $empresa->ativo && ($certificado = app(AcessoEmissaoNfse::class)->certificadoPadrao($empresa))) {
            $this->limparFormulario();
            $this->ativacaoAcessoNfse = [
                'empresa_id' => $empresa->id,
                'empresa' => $empresa->razao_social ?: $empresa->nome,
                'cnpj' => $empresa->cnpj,
                'certificado_id' => $certificado->id,
                'certificado' => $certificado->nome,
            ];

            return;
        }
        if ($this->contextoNfse) {
            $this->abrirCadastroParaEmissao($empresa);
        } elseif ($novoCadastro) {
            $this->editar($empresa->id);
        }
    }

    public function confirmarAtivacaoAcessoNfse(AcessoEmissaoNfse $acessos): bool
    {
        abort_unless($this->ativacaoAcessoNfse, 422);
        $this->resetValidation();
        ['empresa_id' => $empresaId, 'certificado_id' => $certificadoId] = $this->ativacaoAcessoNfse;
        $acessos->ativarProcuracaoApi($empresaId, $certificadoId);
        $this->acessoNfseCadastroSalvo = true;

        return true;
    }

    public function liberarAcessoNfseDoCadastro(AcessoEmissaoNfse $acessos, EmissaoApiNfse $emissao): void
    {
        abort_unless($this->ativacaoAcessoNfse && $this->acessoNfseCadastroSalvo, 422);
        $this->resetValidation();
        ['empresa_id' => $empresaId, 'certificado_id' => $certificadoId] = $this->ativacaoAcessoNfse;
        $empresa = $acessos->empresaIndividual($empresaId, true);
        if (! AcessoEmissao::daEmpresa($empresa)->where([
            'modo' => 'certificado_representante', 'canal' => 'api', 'certificado_digital_id' => $certificadoId,
        ])->exists()) {
            $this->addError('acesso', 'A configuração de acesso mudou. Confira em Acesso para emissão.');

            return;
        }

        set_time_limit(120);
        $this->liberacaoAcessoNfse = $emissao->liberar($empresaId);
        $this->dispatch('nfse-onboarding-atualizado');
    }

    public function fecharAtivacaoAcessoNfse(): void
    {
        $this->reset('ativacaoAcessoNfse', 'acessoNfseCadastroSalvo', 'liberacaoAcessoNfse');
        $this->resetValidation();
    }

    public function abrirAcessoNfseDoCadastro()
    {
        abort_unless($this->ativacaoAcessoNfse && $this->acessoNfseCadastroSalvo, 422);
        $empresa = app(AcessoEmissaoNfse::class)->empresaIndividual($this->ativacaoAcessoNfse['empresa_id'], true);
        session(['empresa_selecionada_id' => $empresa->id]);

        return $this->redirectRoute('nfse.acessos');
    }

    public function executarAgora(int $portalRecursoId, AutomacaoExecucaoService $service): void
    {
        $this->autorizarGestao();
        if (!$this->modo_edicao || !$this->empresa_id) {
            return;
        }

        $mensagemFila = app(FilaAutomacoesStatus::class)->mensagemBloqueioDesenvolvimento();
        if ($mensagemFila !== null) {
            session()->flash('error', $mensagemFila);

            return;
        }

        $vinculo = EmpresaIntegracaoRecurso::query()
            ->whereHas('empresaIntegracao', fn ($q) => $q->where('empresa_id', $this->empresa_id))
            ->where('portal_recurso_id', $portalRecursoId)
            ->where('ativo', true)
            ->first();

        if (!$vinculo) {
            session()->flash('error', 'Ative o recurso e salve as integrações antes de executar.');

            return;
        }

        try {
            $execucao = $service->enfileirarManual($vinculo, userId: Auth::id());
            session()->flash('message', 'Execução enfileirada: ' . $execucao->uuid);
            $this->aba = 'historico';
        } catch (\Throwable $e) {
            session()->flash('error', $e->getMessage());
        }
    }

    public function salvarIntegracoes(EmpresaIntegracaoService $service): void
    {
        $this->autorizarGestao();
        if (!$this->modo_edicao || !$this->empresa_id) {
            return;
        }

        $empresa = Empresa::findOrFail($this->empresa_id);
        $payload = [];

        foreach ($this->integracoesForm as $portalCodigo => $cfg) {
            $recursos = [];
            foreach (($cfg['recursos'] ?? []) as $recursoCodigo => $recursoCfg) {
                $recursoPayload = [
                    'ativo' => (bool) ($recursoCfg['ativo'] ?? false),
                    'agenda_automacao_id' => $recursoCfg['agenda_automacao_id'] ?: null,
                ];

                $parametros = $this->parametrosRecursoParaSalvar($recursoCodigo, $recursoCfg);
                if ($parametros !== null) {
                    $recursoPayload['parametros'] = $parametros;
                }

                $recursos[$recursoCodigo] = $recursoPayload;
            }

            $payload[] = [
                'portal_codigo' => $portalCodigo,
                'ativo' => (bool) ($cfg['ativo'] ?? false),
                'certificado_digital_id' => $cfg['certificado_digital_id'] ?: null,
                'recursos' => $recursos,
            ];
        }

        $service->sincronizar($empresa, $payload);
        $this->carregarIntegracoesForm($empresa);
        session()->flash('message', 'Integrações atualizadas.');
        $this->aba = 'integracoes';
    }

    public function editar($id)
    {
        $empresa = $this->contextoNfse ? app(PreparacaoNfse::class)->empresaEmissora((int) $id) : Empresa::findOrFail($id);
        if ($this->contextoNfse && (int) session('empresa_selecionada_id') !== (int) $empresa->id) {
            session(['empresa_selecionada_id' => $empresa->id]);
            return $this->redirectRoute('nfse.empresas', ['empresa' => $empresa->id]);
        }
        $this->limparCadastroIa();
        $this->empresa_id = $empresa->id;
        $this->nome = $empresa->nome;
        $this->razao_social = $empresa->razao_social ?? '';
        $this->nome_fantasia = $empresa->nome_fantasia ?? $empresa->nome;
        $this->cnpj = $empresa->cnpj;
        $this->inscricao_estadual = $empresa->inscricao_estadual ?? '';
        $this->inscricao_municipal = $empresa->inscricao_municipal ?? '';
        $this->uf = $empresa->uf ?? '';
        $this->codigo_municipio_ibge = $empresa->codigo_municipio_ibge ?? '';
        $this->municipio = $empresa->municipio ?? '';
        $this->cep = $empresa->cep ?? '';
        $this->logradouro = $empresa->logradouro ?? '';
        $this->numero = $empresa->numero ?? '';
        $this->complemento = $empresa->complemento ?? '';
        $this->bairro = $empresa->bairro ?? '';
        $this->email = $empresa->email ?? '';
        $this->telefone = $empresa->telefone ?? '';
        $this->situacao_cadastral = $empresa->situacao_cadastral ?? '';
        $this->cnae_principal = $empresa->cnae_principal ?? '';
        $this->descricao_cnae = $empresa->descricao_cnae ?? '';
        $this->enquadramento_cadastral = $empresa->enquadramento_cadastral ?? '';
        $this->consultaCadastroMensagem = '';
        $this->cnpjConsultado = '';
        $this->dadosConsultados = [];
        $this->codigo_sistema = $empresa->codigo_sistema;
        $this->codigo_conta_banco = $empresa->codigo_conta_banco;
        $this->ativo = (bool) $empresa->ativo;
        $this->modo_edicao = true;
        $this->aba = 'cadastro';
        $this->carregarIntegracoesForm($empresa);
        $this->carregarNfse($empresa);
    }

    public function salvarNfse(): void
    {
        $this->autorizarCadastro();
        abort_unless($this->modo_edicao && $this->empresa_id, 422);
        if ($this->contextoNfse) {
            abort_unless((int) session('empresa_selecionada_id') === (int) $this->empresa_id, 403, 'Seleção da empresa mudou. Reabra a tela.');
        }
        $empresa = Empresa::query()->findOrFail((int) $this->empresa_id);
        $dados = ['habilitado_preparo' => $this->nfseHabilitado];
        if (blank(NfseConfiguracao::daEmpresa($empresa)->value('serie_dps'))) {
            $dados['serie_dps'] = NfseConfiguracao::SERIE_DPS_PADRAO;
        }
        app(PreparacaoNfse::class)->salvarEmissao((int) $this->empresa_id, $dados);
        $this->aba = 'nfse';
        session()->flash('message', 'Emissão de NFS-e atualizada.');
        if ($this->contextoNfse || ($this->ativacaoNfse && $this->nfseHabilitado)) {
            if ($this->nfseHabilitado) {
                session(['empresa_selecionada_id' => $empresa->id]);
            } elseif ((int) session('empresa_selecionada_id') === (int) $empresa->id) {
                session()->forget('empresa_selecionada_id');
            }
            $this->redirectRoute('nfse.inicio');
        }
    }

    private function carregarNfse(Empresa $empresa): void
    {
        $configuracao = NfseConfiguracao::daEmpresa($empresa)->first();
        $this->nfseHabilitado = (bool) $configuracao?->habilitado_preparo;
    }

    public function cancelarEdicao()
    {
        $this->limparFormulario();
    }

    public function confirmarExclusao($id)
    {
        $this->autorizarGestao();
        if ($this->contextoNfse) {
            app(PreparacaoNfse::class)->empresaEmissora((int) $id);
        }
        $this->empresa_para_excluir = $id;
        $this->confirmando_exclusao = true;
    }

    public function excluir()
    {
        $this->autorizarGestao();
        $empresa = $this->contextoNfse ? app(PreparacaoNfse::class)->empresaEmissora((int) $this->empresa_para_excluir) : Empresa::findOrFail($this->empresa_para_excluir);

        if ($empresa->importacoes()->count() > 0 || $empresa->lancamentos()->count() > 0) {
            session()->flash('error', 'Não é possível excluir uma empresa que possui importações ou lançamentos associados.');
            $this->confirmando_exclusao = false;
            $this->empresa_para_excluir = null;

            return;
        }

        if (\App\Models\Nfse\Atividade::daEmpresa($empresa)->exists()) {
            session()->flash('error', 'Não é possível excluir uma empresa com histórico de NFS-e. Inative o cadastro para preservar os registros.');
            $this->cancelarExclusao();
            return;
        }

        $empresa->delete();
        session()->flash('message', 'Empresa excluída com sucesso!');
        $this->confirmando_exclusao = false;
        $this->empresa_para_excluir = null;
        $this->limparFormulario();
    }

    public function cancelarExclusao()
    {
        $this->confirmando_exclusao = false;
        $this->empresa_para_excluir = null;
    }

    private function carregarIntegracoesForm(Empresa $empresa): void
    {
        $portais = PortalIntegracao::query()
            ->with(['recursos' => fn ($q) => $q->where('ativo', true)->orderBy('nome')])
            ->where('ativo', true)
            ->orderBy('nome')
            ->get();

        $integracoes = EmpresaIntegracao::query()
            ->with(['recursos.portalRecurso'])
            ->where('empresa_id', $empresa->id)
            ->get()
            ->keyBy('portal_integracao_id');

        $form = [];
        foreach ($portais as $portal) {
            $integracao = $integracoes->get($portal->id);
            $recursosForm = [];
            foreach ($portal->recursos as $recurso) {
                if ($recurso->codigo === 'validar_acesso') {
                    continue;
                }
                $vinculo = $integracao
                    ? $integracao->recursos->firstWhere('portal_recurso_id', $recurso->id)
                    : null;
                $recursosForm[$recurso->codigo] = [
                    'ativo' => (bool) ($vinculo?->ativo ?? false),
                    'agenda_automacao_id' => $vinculo?->agenda_automacao_id,
                    'parametros' => $this->parametrosRecursoParaForm($recurso->codigo, $vinculo?->parametros),
                ];
            }

            $form[$portal->codigo] = [
                'ativo' => (bool) ($integracao?->ativo ?? false),
                'certificado_digital_id' => $integracao?->certificado_digital_id,
                'recursos' => $recursosForm,
            ];
        }

        $this->integracoesForm = $form;
    }

    /**
     * @param  array<string, mixed>  $recursoCfg
     * @return array<string, mixed>|null
     */
    private function parametrosRecursoParaSalvar(string $recursoCodigo, array $recursoCfg): ?array
    {
        if ($recursoCodigo !== 'nfe_emitidas' && $recursoCodigo !== 'nfce_emitidas') {
            return null;
        }

        $p = (array) ($recursoCfg['parametros'] ?? []);
        $modelo = (string) ($p['modelo'] ?? 'nfe');
        if (! in_array($modelo, ['nfe', 'nfce', 'ambos'], true)) {
            $modelo = 'nfe';
        }

        $operacao = (string) ($p['operacao'] ?? 'saida-consulente');
        $operacoesValidas = [
            'saida-consulente',
            'saida-terceiros',
            'entrada-consulente',
            'entrada-terceiros',
        ];
        if (! in_array($operacao, $operacoesValidas, true)) {
            $operacao = 'saida-consulente';
        }

        return [
            'modelo' => $modelo,
            'operacao' => $operacao,
            'situacao_normal' => filter_var($p['situacao_normal'] ?? true, FILTER_VALIDATE_BOOLEAN),
            'situacao_cancelada' => filter_var($p['situacao_cancelada'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'totalizado_por_mes' => filter_var($p['totalizado_por_mes'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'excluir_venda_fora_estabelecimento' => filter_var(
                $p['excluir_venda_fora_estabelecimento'] ?? false,
                FILTER_VALIDATE_BOOLEAN
            ),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $parametros
     * @return array<string, mixed>
     */
    private function parametrosRecursoParaForm(string $recursoCodigo, ?array $parametros): array
    {
        if ($recursoCodigo !== 'nfe_emitidas' && $recursoCodigo !== 'nfce_emitidas') {
            return is_array($parametros) ? $parametros : [];
        }

        $p = is_array($parametros) ? $parametros : [];

        return [
            'modelo' => $p['modelo'] ?? 'nfe',
            'operacao' => $p['operacao'] ?? 'saida-consulente',
            'situacao_normal' => array_key_exists('situacao_normal', $p)
                ? (bool) $p['situacao_normal']
                : true,
            'situacao_cancelada' => (bool) ($p['situacao_cancelada'] ?? false),
            'totalizado_por_mes' => (bool) ($p['totalizado_por_mes'] ?? false),
            'excluir_venda_fora_estabelecimento' => (bool) ($p['excluir_venda_fora_estabelecimento'] ?? false),
        ];
    }

    private function limparFormulario()
    {
        $this->limparCadastroIa();
        $this->nome = '';
        $this->razao_social = '';
        $this->nome_fantasia = '';
        $this->cnpj = '';
        $this->inscricao_estadual = '';
        $this->inscricao_municipal = '';
        $this->uf = '';
        $this->codigo_municipio_ibge = '';
        $this->municipio = '';
        $this->cep = '';
        $this->logradouro = '';
        $this->numero = '';
        $this->complemento = '';
        $this->bairro = '';
        $this->email = '';
        $this->telefone = '';
        $this->situacao_cadastral = '';
        $this->cnae_principal = '';
        $this->descricao_cnae = '';
        $this->enquadramento_cadastral = '';
        $this->consultaCadastroMensagem = '';
        $this->cnpjConsultado = '';
        $this->dadosConsultados = [];
        $this->codigo_sistema = '';
        $this->codigo_conta_banco = '';
        $this->ativo = true;
        $this->empresa_id = null;
        $this->modo_edicao = false;
        $this->aba = 'cadastro';
        $this->nfseHabilitado = false;
        $this->integracoesForm = [];
        $this->resetValidation();
    }

    public function atualizarAcessoUsuario(int $usuarioId, bool $permitir): void
    {
        abort_unless($this->modo_edicao && $this->empresa_id && Auth::user()?->podeGerenciarAcessosEmpresas(), 403);
        app(AcessoEmpresas::class)->definirAcesso($usuarioId, (int) $this->empresa_id, $permitir);
        session()->flash('message', 'Acesso do usuário atualizado.');
    }

    public function render()
    {
        $abas = $this->abasDisponiveis();
        if ($this->aba !== 'usuarios' && ! array_key_exists($this->aba, $abas)) {
            $this->aba = 'cadastro';
        }
        $usuariosAcesso = collect();
        if ($this->aba === 'usuarios') {
            abort_unless(Auth::user()?->podeGerenciarAcessosEmpresas() && $this->empresa_id, 403);
            AcessoEmpresas::autorizarEmpresa((int) $this->empresa_id);
            $usuariosAcesso = User::doEscritorio()->where('role', '!=', 'super_admin')
                ->when(trim($this->buscaUsuarioAcesso) !== '', function ($query) {
                    $termo = '%'.mb_substr(trim($this->buscaUsuarioAcesso), 0, 100).'%';
                    $query->where(fn ($q) => $q->where('name', 'like', $termo)->orWhere('email', 'like', $termo));
                })
                ->withCount(['empresasAcesso as vinculo_empresa_count' => fn ($q) => $q->where('empresas.id', $this->empresa_id)])
                ->orderBy('name')->get();
        }

        $ordenacao = in_array($this->ordenar, ['nome', 'cnpj', 'uf', 'codigo_sistema', 'ativo'], true)
            ? $this->ordenar
            : 'nome';
        $direcao = $this->direcao === 'desc' ? 'desc' : 'asc';

        $empresas = Empresa::query()
            ->when($this->contextoNfse, fn ($q) => $q->where('empresas.empresa_operadora_id', OperadoraContext::id())->emissorasNfse())
            ->when(trim($this->busca) !== '', function ($query) {
                $termo = '%' . trim($this->busca) . '%';
                $query->where(function ($q) use ($termo) {
                    $q->where('nome', 'like', $termo)
                        ->orWhere('razao_social', 'like', $termo)
                        ->orWhere('nome_fantasia', 'like', $termo)
                        ->orWhere('cnpj', 'like', $termo)
                        ->orWhere('codigo_sistema', 'like', $termo);
                });
            })
            ->when($this->filtroAtivo !== '', function ($query) {
                $query->where('ativo', $this->filtroAtivo === '1');
            })
            ->orderBy($ordenacao, $direcao)
            ->paginate(15);

        $portais = PortalIntegracao::query()
            ->with(['recursos' => fn ($q) => $q->where('ativo', true)->orderBy('nome')])
            ->where('ativo', true)
            ->orderBy('nome')
            ->get();

        $agendas = AgendaAutomacao::query()->where('ativo', true)->orderBy('nome')->get();
        $certificados = CertificadoDigital::query()
            ->when($this->contextoNfse, fn ($q) => $q->where(fn ($q) => $q->whereNull('empresa_id')->orWhereIn('empresa_id', Empresa::query()->emissorasNfse()->select('empresas.id'))))
            ->with('empresa')
            ->where('ativo', true)
            ->where('tipo', 'A1')
            ->where(function ($q) {
                $q->whereNull('valido_de')->orWhere('valido_de', '<=', now());
            })
            ->where(function ($q) {
                $q->whereNull('valido_ate')->orWhere('valido_ate', '>=', now());
            })
            ->orderBy('nome')
            ->get();

        $execucoes = collect();
        $gruposWhatsapp = collect();
        $pastaDriveRaiz = null;
        $modoAcessoNfse = null;
        if ($this->modo_edicao && $this->empresa_id) {
            $execucoes = AutomacaoExecucao::query()
                ->with(['portalRecurso.portal'])
                ->where('empresa_id', $this->empresa_id)
                ->orderByDesc('id')
                ->limit(20)
                ->get();
            $gruposWhatsapp = GrupoWhatsapp::query()
                ->where(function ($query) {
                    $query->where('empresa_id', $this->empresa_id)
                        ->orWhereHas('empresas', fn ($inner) => $inner->where('empresas.id', $this->empresa_id));
                })
                ->orderBy('nome')
                ->get();
            $pastaDriveRaiz = EmpresaPastaDrive::raizDaEmpresa((int) $this->empresa_id);
            if (OperadoraContext::id() !== null) {
                $modoAcessoNfse = \App\Models\Nfse\AcessoEmissao::query()
                    ->where('empresa_operadora_id', OperadoraContext::id())
                    ->where('empresa_id', $this->empresa_id)->value('modo');
            }
        }

        return view('livewire.gerenciador-empresas', [
            'empresas' => $empresas,
            'abas' => $abas,
            'podeGerenciar' => (bool) Auth::user()?->podeGerenciarEmpresas(),
            'podeCadastrar' => (bool) Auth::user()?->podeCadastrarEmpresas(),
            'podeImportarPlanilha' => $this->podeImportarPlanilha(),
            'usuariosAcesso' => $usuariosAcesso,
            'portais' => $portais,
            'agendas' => $agendas,
            'certificados' => $certificados,
            'execucoes' => $execucoes,
            'gruposWhatsapp' => $gruposWhatsapp,
            'pastaDriveRaiz' => $pastaDriveRaiz,
            'modoAcessoNfse' => $modoAcessoNfse,
            'precisaSelecionarEscritorio' => OperadoraContext::superAdminPrecisaSelecionarEscritorio(),
        ]);
    }
}
