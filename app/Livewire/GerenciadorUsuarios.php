<?php

namespace App\Livewire;

use App\Models\Empresa;
use App\Models\User;
use App\Services\AcessoEmpresas;
use App\Services\OperadoraContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

class GerenciadorUsuarios extends Component
{
    use WithPagination;

    public string $busca = '';
    public string $filtroNivel = '';
    public string $filtroAtivo = '';

    #[Locked]
    public bool $formAberto = false;

    #[Locked]
    public string $abaUsuario = 'dados';

    #[Locked]
    public $usuario_id;
    public $name;
    public $email;
    public $password;
    public $role = 'operador';
    public $ativo = true;
    #[Locked]
    public $modoEdicao = false;

    #[Locked]
    public array $acessoOriginal = ['modo' => 'todas', 'ids' => [], 'delegar' => false, 'versao' => 0];
    public string $modoAcesso = 'todas';
    public array $empresasAcessoIds = [];
    public bool $delegarAcesso = false;
    public string $buscaEmpresaAcesso = '';

    protected function rules()
    {
        return [
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email,' . ($this->usuario_id ?? 'NULL'),
            'password' => $this->usuario_id ? 'nullable|min:6' : 'required|min:6',
            'role' => ['required', Rule::in($this->niveisValidosNoFormulario())],
            'ativo' => 'boolean',
        ];
    }

    protected $messages = [
        'name.required' => 'O nome é obrigatório.',
        'name.max' => 'O nome não pode ter mais de 255 caracteres.',
        'email.required' => 'O e-mail é obrigatório.',
        'email.email' => 'Digite um e-mail válido.',
        'email.unique' => 'Este e-mail já está em uso.',
        'password.min' => 'A senha deve ter pelo menos 6 caracteres.',
        'role.required' => 'O nível de acesso é obrigatório.',
        'role.in' => 'Nível de acesso inválido.',
    ];

    public function mount()
    {
        $user = Auth::user();

        if (! $user?->podeAdministrarUsuarios()) {
            abort(403, 'Acesso não autorizado.');
        }
    }

    public function hydrate(): void
    {
        abort_unless(Auth::user()?->podeAdministrarUsuarios(), 403);
    }

    public function updatedBusca(): void
    {
        $this->resetPage();
    }

    public function updatedFiltroNivel(): void
    {
        $this->resetPage();
    }

    public function updatedFiltroAtivo(): void
    {
        $this->resetPage();
    }

    public function limparFiltros(): void
    {
        $this->reset('busca', 'filtroNivel', 'filtroAtivo');
        $this->resetPage();
    }

    private function consultaUsuarios()
    {
        return User::doEscritorio()
            ->where('role', '!=', 'super_admin')
            ->when(OperadoraContext::superAdminPrecisaSelecionarEscritorio(), fn ($query) => $query->whereRaw('1 = 0'))
            ->when(trim($this->busca) !== '', function ($query) {
                $termo = '%'.mb_substr(trim($this->busca), 0, 100).'%';
                $query->where(fn ($q) => $q->where('name', 'like', $termo)->orWhere('email', 'like', $termo));
            })
            ->when(in_array($this->filtroNivel, ['admin', 'gerente', 'operador'], true), fn ($query) => $query->where('role', $this->filtroNivel))
            ->when(in_array($this->filtroAtivo, ['0', '1'], true), fn ($query) => $query->where('ativo', $this->filtroAtivo))
            ->orderByDesc('ativo')
            ->orderBy('name')
            ->orderBy('id');
    }

    public function resetarCampos(): void
    {
        $this->usuario_id = null;
        $this->name = '';
        $this->email = '';
        $this->password = '';
        $this->role = 'operador';
        $this->ativo = true;
        $this->modoEdicao = false;
        $this->formAberto = false;
        $this->abaUsuario = 'dados';
        $this->modoAcesso = 'todas';
        $this->empresasAcessoIds = [];
        $this->delegarAcesso = false;
        $this->buscaEmpresaAcesso = '';
        $this->reset('acessoOriginal');
        $this->resetValidation();
    }

    public function novoUsuario(): void
    {
        abort_unless(Auth::user()?->podeAdministrarUsuarios(), 403);
        OperadoraContext::requireId();
        $this->resetarCampos();
        $this->formAberto = true;
    }

    public function setAbaUsuario(string $aba): void
    {
        if ($this->formAberto && in_array($aba, ['dados', 'empresas'], true)) {
            $this->abaUsuario = $aba;
        }
    }

    public function selecionarNivel(string $role): void
    {
        if (! $this->podeSelecionarNivel($role)) {
            return;
        }

        $this->role = $role;
        if ($role !== 'admin') {
            $this->delegarAcesso = false;
        }
    }

    public function podeSelecionarNivel(string $role): bool
    {
        $ator = Auth::user();
        if (! $ator || ! $ator->podeAtribuirNivel($role)) {
            return false;
        }

        if ($this->usuario_id) {
            $alvo = User::doEscritorio()->find($this->usuario_id);
            if ($alvo && ! $ator->podeAlterarNivelDe($alvo)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    protected function niveisValidosNoFormulario(): array
    {
        $ator = Auth::user();
        if (! $ator) {
            return [];
        }

        if ($this->usuario_id) {
            $alvo = User::doEscritorio()->find($this->usuario_id);
            if ($alvo && ! $ator->podeAlterarNivelDe($alvo)) {
                return [$alvo->role];
            }
        }

        return $ator->niveisQuePodeAtribuir();
    }

    /**
     * Textos de acesso por nível para orientar o cadastro e a manutenção.
     *
     * @return array<string, array{rotulo: string, resumo: string, acessos: list<string>, restricoes: list<string>}>
     */
    public function niveisAcesso(): array
    {
        return [
            'operador' => [
                'rotulo' => 'Operador',
                'resumo' => 'Rotina operacional do dia a dia.',
                'acessos' => [
                    'Empresas e plano de contas',
                    'Importação e conversão de extratos',
                    'Lançamentos e ajustes em massa',
                    'Regras de amarração e terceiros',
                    'Painel e análises fiscais',
                    'Arquivos das empresas',
                    'Exportação contábil',
                ],
                'restricoes' => [
                    'Não cadastra usuários',
                    'Não altera configurações do escritório',
                    'Não dispara consultas fiscais',
                ],
            ],
            'gerente' => [
                'rotulo' => 'Gerente',
                'resumo' => 'Operação e gestão do escritório.',
                'acessos' => [
                    'Tudo o que o operador acessa',
                    'Cadastro e manutenção de usuários',
                    'Configurações da automação fiscal',
                    'WhatsApp e Google Drive',
                ],
                'restricoes' => [
                    'Não cadastra gerente nem administrador',
                    'Não altera o próprio nível',
                    'Não dispara consultas fiscais',
                    'Não gerencia históricos padrão por layout',
                ],
            ],
            'admin' => [
                'rotulo' => 'Administrador',
                'resumo' => 'Gestão completa do escritório.',
                'acessos' => [
                    'Tudo o que o gerente acessa',
                    'Executar consultas fiscais',
                    'Históricos padrão por layout',
                ],
                'restricoes' => [],
            ],
        ];
    }

    public function salvarUsuario()
    {
        $ator = Auth::user();
        abort_unless($ator?->podeAdministrarUsuarios() && $this->formAberto, 403);
        OperadoraContext::requireId();

        try {
            $dados = $this->validate();
            DB::transaction(function () use ($ator, $dados) {
                $servico = app(AcessoEmpresas::class);
                $usuario = $this->usuario_id
                    ? User::doEscritorio()->lockForUpdate()->findOrFail($this->usuario_id)
                    : null;

                if ($usuario) {
                    abort_unless($ator->podeEditarUsuario($usuario), 403);
                }
                $podeEditarAcesso = $this->podeEditarAcesso($usuario);

                $this->validate([
                    'modoAcesso' => ['required', Rule::in(AcessoEmpresas::MODOS)],
                    'empresasAcessoIds' => 'array',
                    'empresasAcessoIds.*' => 'integer|min:1|distinct',
                    'delegarAcesso' => 'boolean',
                ]);
                $ids = array_map('intval', $this->empresasAcessoIds);
                sort($ids);
                $mudouAcesso = $this->modoAcesso !== $this->acessoOriginal['modo']
                    || $ids !== $this->acessoOriginal['ids']
                    || $this->delegarAcesso !== $this->acessoOriginal['delegar'];

                if ($mudouAcesso) {
                    abort_unless($podeEditarAcesso, 403);
                    if ($usuario && (int) $usuario->versao_acesso_empresas !== $this->acessoOriginal['versao']) {
                        throw ValidationException::withMessages([
                            'modoAcesso' => 'Os acessos foram alterados em outro cadastro. Feche e reabra o formulário para atualizar.',
                        ]);
                    }
                }

                if ($usuario) {
                    $usuario->name = $dados['name'];
                    $usuario->email = $dados['email'];
                    if ($ator->podeAlterarStatusUsuario($usuario)) {
                        $usuario->ativo = (bool) $this->ativo;
                    }
                    if ($ator->podeAlterarNivelDe($usuario)) {
                        abort_unless($ator->podeAtribuirNivel($this->role), 403);
                        $usuario->role = $this->role;
                        if ($usuario->role !== 'admin') {
                            $usuario->gerencia_acesso_empresas = false;
                        }
                    }
                    if ($this->password) {
                        $usuario->password = Hash::make($this->password);
                    }
                    $usuario->save();
                } else {
                    abort_unless($ator->podeAtribuirNivel($this->role), 403);
                    $dados['password'] = Hash::make($this->password);
                    $dados['ativo'] = (bool) $this->ativo;
                    $usuario = User::create($dados);
                }

                if ($mudouAcesso) {
                    $servico->salvar($usuario->id, $this->modoAcesso, $ids, $this->delegarAcesso);
                }
            });

            session()->flash('message', $this->modoEdicao ? 'Usuário atualizado com sucesso!' : 'Usuário cadastrado com sucesso!');
            $this->resetarCampos();
        } catch (ValidationException $e) {
            $this->abaUsuario = collect(array_keys($e->errors()))->contains(
                fn ($campo) => in_array($campo, ['modoAcesso', 'delegarAcesso', 'empresasAcessoIds'], true)
                    || str_starts_with($campo, 'empresasAcessoIds.')
            ) ? 'empresas' : 'dados';
            throw $e;
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);
            $this->addError('salvarUsuario', 'Não foi possível salvar o usuário. Tente novamente.');
        }
    }

    public function editarUsuario($id)
    {
        OperadoraContext::requireId();
        $ator = Auth::user();
        $usuario = User::doEscritorio()->findOrFail($id);

        if (! $ator || ! $ator->podeEditarUsuario($usuario)) {
            session()->flash('error', 'Você não pode editar este usuário.');
            return;
        }

        $this->resetarCampos();
        $this->usuario_id = $usuario->id;
        $this->name = $usuario->name;
        $this->email = $usuario->email;
        $this->role = $usuario->role;
        $this->ativo = (bool) $usuario->ativo;
        $this->password = '';
        $this->modoEdicao = true;
        $this->formAberto = true;
        $this->modoAcesso = $usuario->modoAcessoEmpresas();
        $ids = app(AcessoEmpresas::class)->idsConfigurados($usuario);
        sort($ids);
        $this->empresasAcessoIds = array_map('strval', $ids);
        $this->delegarAcesso = (bool) $usuario->gerencia_acesso_empresas;
        $this->acessoOriginal = [
            'modo' => $this->modoAcesso,
            'ids' => $ids,
            'delegar' => $this->delegarAcesso,
            'versao' => (int) $usuario->versao_acesso_empresas,
        ];
    }

    public function excluirUsuario($id)
    {
        OperadoraContext::requireId();
        try {
            $ator = Auth::user();
            $usuario = User::doEscritorio()->findOrFail($id);

            if (! $ator || ! $ator->podeExcluirUsuario($usuario)) {
                session()->flash('error', $usuario->id === Auth::id()
                    ? 'Você não pode excluir seu próprio usuário!'
                    : 'Você não pode excluir este usuário.');
                return;
            }

            $usuario->delete();
            session()->flash('message', 'Usuário excluído com sucesso!');
            $this->resetarCampos();
        } catch (\Exception $e) {
            session()->flash('error', 'Erro ao excluir usuário: ' . $e->getMessage());
        }
    }

    public function toggleAtivo(int $id): void
    {
        OperadoraContext::requireId();
        try {
            $ator = Auth::user();
            $usuario = User::doEscritorio()->findOrFail($id);

            if (! $ator || ! $ator->podeAlterarStatusUsuario($usuario)) {
                session()->flash('error', $usuario->id === Auth::id()
                    ? 'Você não pode inativar o próprio usuário.'
                    : 'Você não pode alterar o status deste usuário.');
                return;
            }

            $usuario->ativo = ! $usuario->ativo;
            $usuario->save();

            session()->flash(
                'message',
                $usuario->ativo
                    ? 'Usuário ativado.'
                    : 'Usuário inativado. Ele não poderá entrar no sistema.'
            );

            if ((int) $this->usuario_id === (int) $usuario->id) {
                $this->ativo = (bool) $usuario->ativo;
            }
        } catch (\Exception $e) {
            session()->flash('error', 'Erro ao alterar status do usuário: ' . $e->getMessage());
        }
    }

    public function updatedModoAcesso(): void
    {
        $this->empresasAcessoIds = [];
        if ($this->modoAcesso !== 'todas') {
            $this->delegarAcesso = false;
        }
    }

    private function podeEditarAcesso(?User $alvo): bool
    {
        return $this->formAberto && OperadoraContext::hasOperadoraContext()
            && (! $this->usuario_id || $alvo !== null)
            && ($alvo ? app(AcessoEmpresas::class)->podeEditar($alvo) : Auth::user()?->podeGerenciarAcessosEmpresas());
    }

    private function consultaEmpresasAcesso()
    {
        return Empresa::query()->where('empresa_operadora_id', OperadoraContext::requireId())
            ->when(trim($this->buscaEmpresaAcesso) !== '', function ($query) {
                $termo = '%'.mb_substr(trim($this->buscaEmpresaAcesso), 0, 100).'%';
                $query->where(fn ($q) => $q->where('nome', 'like', $termo)
                    ->orWhere('razao_social', 'like', $termo)->orWhere('cnpj', 'like', $termo));
            })->orderBy('nome');
    }

    public function selecionarEmpresasAcesso(bool $selecionar): void
    {
        $alvo = $this->usuario_id ? User::doEscritorio()->findOrFail($this->usuario_id) : null;
        abort_unless($this->podeEditarAcesso($alvo), 403);
        $ids = $this->consultaEmpresasAcesso()->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->empresasAcessoIds = array_values($selecionar
            ? array_unique(array_merge($this->empresasAcessoIds, $ids))
            : array_diff($this->empresasAcessoIds, $ids));
    }

    public function render()
    {
        abort_unless(Auth::user()?->podeAdministrarUsuarios(), 403);

        $ator = Auth::user();
        $alvo = $this->usuario_id ? User::doEscritorio()->find($this->usuario_id) : null;
        $niveisAtribuiveis = $ator ? $ator->niveisQuePodeAtribuir() : [];
        $podeAlterarNivel = $alvo ? ($ator?->podeAlterarNivelDe($alvo) ?? false) : true;
        $podeAlterarStatus = $alvo ? ($ator?->podeAlterarStatusUsuario($alvo) ?? false) : true;

        return view('livewire.gerenciador-usuarios', [
            'precisaSelecionarEscritorio' => OperadoraContext::superAdminPrecisaSelecionarEscritorio(),
            'niveisAcesso' => $this->niveisAcesso(),
            'niveisAtribuiveis' => $niveisAtribuiveis,
            'podeAlterarNivel' => $podeAlterarNivel,
            'podeAlterarStatus' => $podeAlterarStatus,
            'usuarios' => $this->consultaUsuarios()->paginate(15),
            'podeEditarAcesso' => $this->podeEditarAcesso($alvo),
            'empresasAcesso' => $this->formAberto && $this->abaUsuario === 'empresas'
                && $this->modoAcesso !== 'todas' && OperadoraContext::hasOperadoraContext()
                && (! $this->usuario_id || ($alvo && $ator->podeEditarUsuario($alvo)))
                ? $this->consultaEmpresasAcesso()->get(['id', 'nome', 'razao_social', 'cnpj', 'ativo'])
                : collect(),
        ]);
    }
}
