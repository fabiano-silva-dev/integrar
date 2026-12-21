<div class="p-6">
    <div class="max-w-7xl mx-auto space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-semibold tracking-tight text-gray-900">Usuários</h1>
            <button type="button" wire:click="novoUsuario" @disabled($precisaSelecionarEscritorio)
                    class="inline-flex items-center gap-1.5 px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm font-semibold hover:bg-indigo-700 disabled:opacity-50 disabled:cursor-not-allowed">
                <svg class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 4.5v15m7.5-7.5h-15"/></svg>
                Novo usuário
            </button>
        </div>

        @if (session()->has('message'))
            <div role="status" class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded">{{ session('message') }}</div>
        @endif
        @if (session()->has('error'))
            <div role="alert" class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded">{{ session('error') }}</div>
        @endif
        @if ($precisaSelecionarEscritorio)
            <div class="bg-amber-100 border border-amber-400 text-amber-800 px-4 py-3 rounded">Selecione um escritório no menu superior para visualizar e gerenciar usuários.</div>
        @endif

        <div class="bg-white rounded-lg shadow-sm border border-gray-200">
            <div class="p-4 bg-gray-50 border-b border-gray-200 rounded-t-lg">
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3 items-end">
                    <div class="lg:col-span-2">
                        <label for="busca-usuarios" class="block text-sm font-medium text-gray-700 mb-1">Pesquisar</label>
                        <input id="busca-usuarios" type="search" wire:model.live.debounce.300ms="busca" placeholder="Nome ou e-mail"
                               class="w-full rounded-md border-gray-300 text-sm shadow-sm">
                    </div>
                    <div>
                        <label for="filtro-nivel-usuario" class="block text-sm font-medium text-gray-700 mb-1">Nível de acesso</label>
                        <select id="filtro-nivel-usuario" wire:model.live="filtroNivel" class="w-full rounded-md border-gray-300 text-sm shadow-sm">
                            <option value="">Todos</option>
                            @foreach ($niveisAcesso as $nivel => $info)
                                <option value="{{ $nivel }}">{{ $info['rotulo'] }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="filtro-status-usuario" class="block text-sm font-medium text-gray-700 mb-1">Status</label>
                        <select id="filtro-status-usuario" wire:model.live="filtroAtivo" class="w-full rounded-md border-gray-300 text-sm shadow-sm">
                            <option value="">Todos</option>
                            <option value="1">Ativos</option>
                            <option value="0">Inativos</option>
                        </select>
                    </div>
                </div>
                <div class="mt-3 flex items-center justify-between">
                    <button type="button" wire:click="limparFiltros" class="text-sm text-indigo-600 hover:text-indigo-800">Limpar filtros</button>
                    <span class="text-sm text-gray-500">{{ $usuarios->total() }} usuário(s)</span>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200">
                    <thead class="bg-gray-50">
                        <tr>
                            @foreach (['Nome', 'E-mail', 'Nível', 'Acesso às empresas', 'Status', 'Ações'] as $titulo)
                                <th scope="col" class="px-4 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">{{ $titulo }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="bg-white divide-y divide-gray-200">
                        @forelse ($usuarios as $usuario)
                            <tr wire:key="usuario-{{ $usuario->id }}" class="hover:bg-gray-50">
                                <td class="px-4 py-3 text-sm font-medium text-gray-900">{{ $usuario->name }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ $usuario->email }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">{{ $niveisAcesso[$usuario->role]['rotulo'] ?? $usuario->role }}</td>
                                <td class="px-4 py-3 text-sm text-gray-700">
                                    @switch($usuario->modoAcessoEmpresas())
                                        @case('exceto') Todas, com exceções @break
                                        @case('somente') Somente selecionadas @break
                                        @default Todas
                                    @endswitch
                                    @if ($usuario->gerencia_acesso_empresas)
                                        <span class="block text-xs text-gray-500">Gerencia acessos</span>
                                    @endif
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap">
                                    <span class="inline-flex px-2 py-1 text-xs font-semibold rounded-full {{ $usuario->ativo ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">{{ $usuario->ativo ? 'Ativo' : 'Inativo' }}</span>
                                </td>
                                <td class="px-4 py-3 whitespace-nowrap text-sm">
                                    <div class="flex flex-wrap items-center gap-2">
                                        @if (auth()->user()?->podeEditarUsuario($usuario))
                                            <button type="button" wire:click="editarUsuario({{ $usuario->id }})" class="ie-list-action">Editar</button>
                                        @endif
                                        @if (auth()->user()?->podeAlterarStatusUsuario($usuario))
                                            <button type="button" wire:click="toggleAtivo({{ $usuario->id }})"
                                                    wire:confirm="{{ $usuario->ativo ? 'Inativar este usuário? Ele não poderá entrar no sistema.' : 'Ativar este usuário novamente?' }}"
                                                    class="ie-list-action">{{ $usuario->ativo ? 'Inativar' : 'Ativar' }}</button>
                                        @endif
                                        @if (auth()->user()?->podeExcluirUsuario($usuario))
                                            <button type="button" wire:click="excluirUsuario({{ $usuario->id }})" wire:confirm="Excluir este usuário? Esta ação não pode ser desfeita."
                                                    class="ie-list-action ie-list-action-danger">Excluir</button>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="px-4 py-10 text-center text-sm text-gray-500">Nenhum usuário encontrado.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($usuarios->hasPages())
                <div class="px-4 py-3 border-t border-gray-200">{{ $usuarios->links() }}</div>
            @endif
        </div>
    </div>

    @if ($formAberto && !$precisaSelecionarEscritorio)
        <x-nfse.modal-edicao :titulo="$modoEdicao ? 'Editar usuário' : 'Novo usuário'" identificador="formulario-usuario"
                             fechar="resetarCampos" largura="max-w-2xl">
            <div class="pb-3 flex flex-wrap gap-2 border-b border-gray-200" role="tablist" aria-label="Cadastro de usuário">
                @foreach (['dados' => 'Dados do usuário', 'empresas' => 'Acesso às empresas'] as $aba => $rotulo)
                    <button type="button" id="aba-usuario-{{ $aba }}" role="tab" aria-selected="{{ $abaUsuario === $aba ? 'true' : 'false' }}"
                            aria-controls="painel-usuario-{{ $aba }}" wire:click="setAbaUsuario('{{ $aba }}')"
                            class="px-3 py-2 text-sm rounded-lg {{ $abaUsuario === $aba ? 'bg-indigo-600 text-white' : 'bg-gray-100 text-gray-700 hover:bg-gray-200' }}">{{ $rotulo }}</button>
                @endforeach
            </div>
            <form id="dados-formulario-usuario" wire:submit.prevent="salvarUsuario" autocomplete="off" novalidate>
                <div class="space-y-4" role="tabpanel" id="painel-usuario-{{ $abaUsuario }}" aria-labelledby="aba-usuario-{{ $abaUsuario }}">
                    @error('salvarUsuario') <p role="alert" class="text-sm text-red-600">{{ $message }}</p> @enderror
                    @if ($abaUsuario === 'dados')
                        @php($campo = 'mt-1 block w-full h-10 px-3 text-sm border border-gray-300 bg-white rounded-md shadow-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 disabled:bg-gray-100 disabled:cursor-not-allowed')
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            <div>
                                <label for="nome-usuario" class="block text-sm font-medium text-gray-700">Nome</label>
                                <input id="nome-usuario" type="text" wire:model="name" class="{{ $campo }}" autocomplete="off">
                                @error('name') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="email-usuario" class="block text-sm font-medium text-gray-700">E-mail</label>
                                <input id="email-usuario" type="email" wire:model="email" class="{{ $campo }}" autocomplete="off">
                                @error('email') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div>
                                <label for="senha-usuario" class="block text-sm font-medium text-gray-700">Senha</label>
                                <input id="senha-usuario" type="password" wire:model="password" class="{{ $campo }}" autocomplete="new-password" placeholder="{{ $modoEdicao ? 'Deixe em branco para manter' : 'Mínimo de 6 caracteres' }}">
                                @error('password') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                            </div>
                            <div class="flex items-end">
                                <label class="inline-flex items-center gap-2 h-10 text-sm font-medium text-gray-700">
                                    <input type="checkbox" wire:model="ativo" @disabled(!$podeAlterarStatus) class="rounded border-gray-300 text-indigo-600">
                                    Usuário ativo
                                </label>
                            </div>
                        </div>

                        <div>
                            <p class="block text-sm font-medium text-gray-700 mb-2">Nível de acesso</p>
                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                                @foreach ($niveisAcesso as $nivel => $info)
                                    <button type="button" wire:click="selecionarNivel('{{ $nivel }}')" @disabled(!$podeAlterarNivel || !in_array($nivel, $niveisAtribuiveis, true))
                                            aria-pressed="{{ $role === $nivel ? 'true' : 'false' }}"
                                            class="rounded-lg border p-3 text-left text-sm disabled:cursor-not-allowed {{ $role === $nivel ? 'border-indigo-500 bg-indigo-50 text-indigo-800' : 'border-gray-200 text-gray-700 hover:bg-gray-50 disabled:opacity-50' }}">
                                        <span class="block font-semibold">{{ $info['rotulo'] }}</span>
                                        <span class="block mt-1 text-xs">{{ $info['resumo'] }}</span>
                                    </button>
                                @endforeach
                            </div>
                            @error('role') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                            @if (isset($niveisAcesso[$role]))
                                <div class="mt-3 rounded-md border border-gray-200 bg-gray-50 p-3 text-xs text-gray-700 grid sm:grid-cols-2 gap-3">
                                    <div>
                                        <p class="font-semibold mb-1">Permissões do nível</p>
                                        <ul class="list-disc pl-4 space-y-1">
                                            @foreach ($niveisAcesso[$role]['acessos'] as $acesso)
                                                <li>{{ $acesso }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                    <div>
                                        <p class="font-semibold mb-1">Restrições do nível</p>
                                        <ul class="list-disc pl-4 space-y-1">
                                            @forelse ($niveisAcesso[$role]['restricoes'] as $restricao)
                                                <li>{{ $restricao }}</li>
                                            @empty
                                                <li>Sem restrições adicionais do nível.</li>
                                            @endforelse
                                        </ul>
                                        <p class="mt-2">O acesso a cada empresa é definido na aba Acesso às empresas, independentemente do nível.</p>
                                    </div>
                                </div>
                            @endif
                        </div>
                    @else
                        @if (!$podeEditarAcesso)
                            <p class="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">Somente o superadministrador ou um administrador autorizado pode alterar estes acessos. A própria permissão não pode ser alterada pelo usuário.</p>
                        @endif
                        <div>
                            <label for="modo-acesso-empresas" class="block text-sm font-medium text-gray-700 mb-1">Modalidade de acesso</label>
                            <select id="modo-acesso-empresas" wire:model.live="modoAcesso" @disabled(!$podeEditarAcesso)
                                    class="w-full border border-gray-300 rounded-md px-3 py-2 text-sm disabled:bg-gray-100">
                                <option value="todas">Todas as empresas</option>
                                <option value="exceto">Todas, exceto as selecionadas</option>
                                <option value="somente">Somente as empresas selecionadas</option>
                            </select>
                            @error('modoAcesso') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                        @if ($modoAcesso !== 'todas')
                            <div class="space-y-2">
                                <label for="busca-empresas-acesso" class="block text-sm font-medium text-gray-700">{{ $modoAcesso === 'exceto' ? 'Empresas bloqueadas' : 'Empresas autorizadas' }} ({{ count($empresasAcessoIds) }})</label>
                                <input id="busca-empresas-acesso" type="search" wire:model.live.debounce.300ms="buscaEmpresaAcesso" placeholder="Pesquisar nome ou CNPJ" class="w-full border border-gray-300 rounded-md px-3 py-2 text-sm">
                                @if ($podeEditarAcesso)
                                    <div class="flex flex-wrap gap-2">
                                        <button type="button" class="ie-list-action" wire:click="selecionarEmpresasAcesso(true)">Marcar resultados</button>
                                        <button type="button" class="ie-list-action" wire:click="selecionarEmpresasAcesso(false)">Desmarcar resultados</button>
                                    </div>
                                @endif
                                <div class="border border-gray-200 rounded-lg max-h-64 overflow-y-auto divide-y divide-gray-200">
                                    @forelse ($empresasAcesso as $empresa)
                                        <label class="flex items-center gap-3 px-3 py-2 text-sm" wire:key="acesso-empresa-{{ $empresa->id }}">
                                            <input type="checkbox" wire:model.live="empresasAcessoIds" value="{{ $empresa->id }}" @disabled(!$podeEditarAcesso) class="rounded border-gray-300 text-indigo-600">
                                            <span>{{ $empresa->nome }}<span class="block text-xs text-gray-500">{{ $empresa->cnpj }}{{ $empresa->ativo ? '' : ' · Inativa' }}</span></span>
                                        </label>
                                    @empty
                                        <p class="px-3 py-2 text-sm text-gray-500">Nenhuma empresa encontrada.</p>
                                    @endforelse
                                </div>
                                @error('empresasAcessoIds') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                                @error('empresasAcessoIds.*') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                                @if ($modoAcesso === 'somente' && count($empresasAcessoIds) === 0)
                                    <p class="text-sm text-amber-800">Nenhuma empresa autorizada. O usuário não terá acesso a empresas.</p>
                                @endif
                            </div>
                        @endif
                        @if ($role === 'admin' && $modoAcesso === 'todas')
                            <label class="flex items-center gap-2 text-sm text-gray-700">
                                <input type="checkbox" wire:model="delegarAcesso" @disabled(!$podeEditarAcesso || !auth()->user()?->isSuperAdmin()) class="rounded border-gray-300 text-indigo-600">
                                Permitir gerenciar os acessos de outros usuários
                            </label>
                            @error('delegarAcesso') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                        @endif
                    @endif
                </div>
            </form>
            <x-slot:rodape>
                <button type="button" wire:click="resetarCampos" class="ie-list-action" wire:loading.attr="disabled" wire:target="salvarUsuario">Cancelar</button>
                <button type="submit" form="dados-formulario-usuario" class="ie-list-action ie-list-action-primary" wire:loading.attr="disabled" wire:target="salvarUsuario">
                    <span wire:loading.remove wire:target="salvarUsuario">Salvar</span>
                    <span wire:loading wire:target="salvarUsuario">Salvando...</span>
                </button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif
</div>
