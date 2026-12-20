<div class="py-12">
    <div class="max-w-full mx-auto sm:px-6 lg:px-8">
        <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
            <div class="p-8 text-gray-900">
                <!-- Header -->
                <div class="flex justify-between items-center mb-6">
                    <h2 class="text-2xl font-bold text-gray-800">👥 Gerenciador de Usuários</h2>
                    <div class="text-sm text-gray-500">
                        Total: {{ $usuarios->count() }} usuário(s)
                    </div>
                </div>

                <!-- Mensagens de Feedback -->
                @if (session()->has('message'))
                    <div class="mb-4 p-4 bg-green-100 border border-green-400 text-green-700 rounded-md">
                        ✅ {{ session('message') }}
                    </div>
                @endif

                @if (session()->has('error'))
                    <div class="mb-4 p-4 bg-red-100 border border-red-400 text-red-700 rounded-md">
                        ❌ {{ session('error') }}
                    </div>
                @endif

                @if ($precisaSelecionarEscritorio)
                    <div class="mb-4 p-4 bg-amber-100 border border-amber-400 text-amber-800 rounded-md">
                        Selecione um escritório no menu superior para visualizar e gerenciar usuários.
                    </div>
                @endif

                <!-- Form -->
                <div class="bg-gray-50 p-8 rounded-lg mb-6 mx-4" @if($precisaSelecionarEscritorio) style="opacity:0.5;pointer-events:none" @endif>
                    <form wire:submit.prevent="salvarUsuario" autocomplete="off">
                        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Nome</label>
                                <input type="text" 
                                       class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent" 
                                       placeholder="Nome completo" 
                                       wire:model="name" 
                                       autocomplete="off"
                                       required>
                                @error('name') <span class="text-red-500 text-xs">{{ $message }}</span> @enderror
                            </div>
                            
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">E-mail</label>
                                <input type="email" 
                                       class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent" 
                                       placeholder="email@exemplo.com" 
                                       wire:model="email" 
                                       autocomplete="off"
                                       required>
                                @error('email') <span class="text-red-500 text-xs">{{ $message }}</span> @enderror
                            </div>
                            
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">
                                    Senha 
                                    @if($modoEdicao)
                                        <span class="text-xs text-gray-500">(deixe em branco para não alterar)</span>
                                    @endif
                                </label>
                                <input type="password" 
                                       class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent" 
                                       placeholder="••••••••" 
                                       wire:model="password" 
                                       autocomplete="new-password"
                                       @if(!$modoEdicao) required @endif>
                                @error('password') <span class="text-red-500 text-xs">{{ $message }}</span> @enderror
                            </div>
                            
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Nível</label>
                                <select class="w-full px-3 py-2 border border-gray-300 rounded-md focus:outline-none focus:ring-2 focus:ring-blue-500 focus:border-transparent {{ $podeAlterarNivel ? '' : 'bg-gray-100' }}"
                                        wire:model.live="role"
                                        autocomplete="off"
                                        @disabled(! $podeAlterarNivel)
                                        required>
                                    @php
                                        $opcoesNivel = $podeAlterarNivel ? $niveisAtribuiveis : [$role];
                                    @endphp
                                    @foreach (['operador' => '👤 Operador', 'gerente' => '👨‍💼 Gerente', 'admin' => '👑 Administrador'] as $valor => $rotulo)
                                        @if (in_array($valor, $opcoesNivel, true))
                                            <option value="{{ $valor }}">{{ $rotulo }}</option>
                                        @endif
                                    @endforeach
                                </select>
                                @error('role') <span class="text-red-500 text-xs">{{ $message }}</span> @enderror
                                @if (! $podeAlterarNivel)
                                    <p class="mt-1 text-xs text-gray-500">O seu nível só pode ser alterado por um administrador.</p>
                                @elseif (isset($niveisAcesso[$role]))
                                    <p class="mt-1 text-xs text-gray-500">{{ $niveisAcesso[$role]['resumo'] }}</p>
                                @endif
                            </div>

                            <div class="flex items-center gap-2 md:col-span-2 lg:col-span-4">
                                <input id="usuario-ativo" type="checkbox" wire:model="ativo" class="rounded border-gray-300 text-indigo-600" @disabled($modoEdicao && ! $podeAlterarStatus)>
                                <label for="usuario-ativo" class="text-sm font-medium text-gray-700">Usuário ativo</label>
                                @if ($modoEdicao && ! $podeAlterarStatus)
                                    <span class="text-xs text-gray-500">Você não pode inativar o próprio usuário.</span>
                                @else
                                    <span class="text-xs text-gray-500">Desmarcado, a pessoa não entra no sistema.</span>
                                @endif
                            </div>
                            
                            <div class="flex items-end space-x-3">
                                <button type="submit" 
                                        class="flex-1 bg-blue-600 hover:bg-blue-700 text-white font-medium py-2 px-6 rounded-md transition duration-200 focus:outline-none focus:ring-2 focus:ring-blue-500 focus:ring-offset-2">
                                    @if($modoEdicao)
                                        🔄 Atualizar
                                    @else
                                        ➕ Cadastrar
                                    @endif
                                </button>
                            </div>
                        </div>
                        
                        <div class="mt-6 pt-6 border-t border-gray-200">
                            <p class="text-sm font-medium text-gray-800 mb-1">Acessos de cada nível</p>
                            <p class="text-xs text-gray-500 mb-4">
                                @if (count($niveisAtribuiveis) < 3)
                                    Você cadastra apenas operador. Gerente e administrador são informativos e só o administrador atribui.
                                @else
                                    Clique em um nível para selecioná-lo no cadastro. A lista abaixo mostra o que a pessoa poderá usar.
                                @endif
                            </p>
                            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                                @foreach($niveisAcesso as $chave => $nivel)
                                    @php
                                        $selecionado = $role === $chave;
                                        $podeSelecionar = $podeAlterarNivel && in_array($chave, $niveisAtribuiveis, true);
                                        $cores = [
                                            'operador' => ['borda' => 'border-green-300', 'anel' => 'ring-green-500', 'fundo' => 'bg-green-50', 'badge' => 'bg-green-100 text-green-800'],
                                            'gerente' => ['borda' => 'border-blue-300', 'anel' => 'ring-blue-500', 'fundo' => 'bg-blue-50', 'badge' => 'bg-blue-100 text-blue-800'],
                                            'admin' => ['borda' => 'border-purple-300', 'anel' => 'ring-purple-500', 'fundo' => 'bg-purple-50', 'badge' => 'bg-purple-100 text-purple-800'],
                                        ][$chave];
                                        $classeCard = 'text-left rounded-lg border p-4 '.$cores['borda'].' '.$cores['anel'].' '.($selecionado ? 'ring-2 '.$cores['fundo'] : 'bg-white');
                                    @endphp
                                    @if ($podeSelecionar)
                                        <button type="button"
                                                wire:click="selecionarNivel('{{ $chave }}')"
                                                class="{{ $classeCard }} transition duration-200 hover:shadow-md focus:outline-none focus:ring-2 focus:ring-offset-2">
                                    @else
                                        <div class="{{ $classeCard }} {{ $selecionado ? '' : 'opacity-80' }}">
                                    @endif
                                            <div class="flex items-center justify-between gap-2 mb-2">
                                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium {{ $cores['badge'] }}">
                                                    {{ $nivel['rotulo'] }}
                                                </span>
                                                @if($selecionado)
                                                    <span class="text-xs font-medium text-gray-600">Selecionado</span>
                                                @endif
                                            </div>
                                            <p class="text-sm text-gray-800 font-medium mb-3">{{ $nivel['resumo'] }}</p>
                                            <ul class="space-y-1 mb-3">
                                                @foreach($nivel['acessos'] as $acesso)
                                                    <li class="flex gap-2 text-xs text-gray-700">
                                                        <span class="mt-0.5 text-green-600" aria-hidden="true">✓</span>
                                                        <span>{{ $acesso }}</span>
                                                    </li>
                                                @endforeach
                                            </ul>
                                            @if(!empty($nivel['restricoes']))
                                                <ul class="space-y-1 border-t border-gray-100 pt-3">
                                                    @foreach($nivel['restricoes'] as $restricao)
                                                        <li class="flex gap-2 text-xs text-gray-500">
                                                            <span class="mt-0.5" aria-hidden="true">–</span>
                                                            <span>{{ $restricao }}</span>
                                                        </li>
                                                    @endforeach
                                                </ul>
                                            @endif
                                            @if (! $podeSelecionar)
                                                @if (! $podeAlterarNivel && $selecionado)
                                                    <p class="mt-3 text-xs text-gray-500">Este nível não pode ser alterado aqui.</p>
                                                @elseif ($podeAlterarNivel)
                                                    <p class="mt-3 text-xs text-gray-500">Somente o administrador atribui este nível.</p>
                                                @endif
                                            @endif
                                    @if ($podeSelecionar)
                                        </button>
                                    @else
                                        </div>
                                    @endif
                                @endforeach
                            </div>
                        </div>

                        @if($modoEdicao)
                            <div class="mt-4 flex justify-end">
                                <button type="button" 
                                        class="bg-gray-500 hover:bg-gray-600 text-white font-medium py-2 px-6 rounded-md transition duration-200 focus:outline-none focus:ring-2 focus:ring-gray-500 focus:ring-offset-2" 
                                        wire:click="resetarCampos">
                                    ❌ Cancelar edição
                                </button>
                            </div>
                        @endif
                    </form>
                </div>

                <!-- Table -->
                <div class="overflow-x-auto">
                    <table class="min-w-full bg-white border border-gray-200 rounded-lg overflow-hidden">
                        <thead class="bg-gray-50">
                            <tr>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">ID</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Nome</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">E-mail</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Nível</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Empresas</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Status</th>
                                <th class="px-6 py-3 text-left text-xs font-medium text-gray-500 uppercase tracking-wider">Ações</th>
                            </tr>
                        </thead>
                        <tbody class="bg-white divide-y divide-gray-200">
                            @foreach($usuarios as $usuario)
                                <tr class="hover:bg-gray-50 transition duration-200 {{ $usuario->ativo ? '' : 'bg-gray-50 opacity-80' }}">
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium text-gray-900">
                                        #{{ $usuario->id }}
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-900">
                                        {{ $usuario->name }}
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-500">
                                        {{ $usuario->email }}
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        @if($usuario->role === 'admin')
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-purple-100 text-purple-800"
                                                  title="{{ $niveisAcesso['admin']['resumo'] }}">
                                                👑 Admin
                                            </span>
                                        @elseif($usuario->role === 'gerente')
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-800"
                                                  title="{{ $niveisAcesso['gerente']['resumo'] }}">
                                                👨‍💼 Gerente
                                            </span>
                                        @else
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium bg-green-100 text-green-800"
                                                  title="{{ $niveisAcesso['operador']['resumo'] }}">
                                                👤 Operador
                                            </span>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm text-gray-700">
                                        {{ match($usuario->modoAcessoEmpresas()) {'todas' => 'Todas', 'exceto' => 'Com exceções', default => 'Selecionadas'} }}
                                        @if ($usuario->podeGerenciarAcessosEmpresas())
                                            <p class="text-xs text-gray-500">Gerencia acessos</p>
                                        @endif
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap">
                                        <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium {{ $usuario->ativo ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">
                                            {{ $usuario->ativo ? 'Ativo' : 'Inativo' }}
                                        </span>
                                    </td>
                                    <td class="px-6 py-4 whitespace-nowrap text-sm font-medium">
                                        <div class="flex space-x-2">
                                            @if (app(\App\Services\AcessoEmpresas::class)->podeEditar($usuario))
                                                <button type="button" wire:click="abrirAcessosEmpresas({{ $usuario->id }})" class="ie-list-action">Empresas</button>
                                            @endif
                                            @if (auth()->user()?->podeEditarUsuario($usuario))
                                                <button class="text-indigo-600 hover:text-indigo-900 bg-indigo-50 hover:bg-indigo-100 px-3 py-1 rounded-md transition duration-200"
                                                        wire:click="editarUsuario({{ $usuario->id }})">
                                                    ✏️ Editar
                                                </button>
                                            @endif
                                            @if (auth()->user()?->podeAlterarStatusUsuario($usuario))
                                                <button class="{{ $usuario->ativo ? 'text-amber-700 hover:text-amber-900 bg-amber-50 hover:bg-amber-100' : 'text-green-700 hover:text-green-900 bg-green-50 hover:bg-green-100' }} px-3 py-1 rounded-md transition duration-200"
                                                        wire:click="toggleAtivo({{ $usuario->id }})"
                                                        wire:confirm="{{ $usuario->ativo ? 'Inativar este usuário? Ele não poderá entrar no sistema.' : 'Ativar este usuário novamente?' }}">
                                                    {{ $usuario->ativo ? 'Inativar' : 'Ativar' }}
                                                </button>
                                            @endif
                                            @if (auth()->user()?->podeExcluirUsuario($usuario))
                                                <button class="text-red-600 hover:text-red-900 bg-red-50 hover:bg-red-100 px-3 py-1 rounded-md transition duration-200"
                                                        wire:click="excluirUsuario({{ $usuario->id }})"
                                                        onclick="return confirm('Tem certeza que deseja excluir este usuário? Esta ação não pode ser desfeita.')">
                                                    🗑️ Excluir
                                                </button>
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                @if($usuarios->isEmpty())
                    <div class="text-center py-8">
                        <div class="text-gray-400 text-6xl mb-4">👥</div>
                        <h3 class="text-lg font-medium text-gray-900 mb-2">Nenhum usuário encontrado</h3>
                        <p class="text-gray-500">Comece cadastrando o primeiro usuário usando o formulário acima.</p>
                    </div>
                @endif
            </div>
        </div>
    </div>
    @if ($usuarioAcesso)
        <div class="fixed inset-0 z-50 flex items-center justify-center bg-black bg-opacity-50 p-4" wire:click.self="fecharAcessosEmpresas" role="presentation">
            <div class="bg-white rounded-lg shadow-xl w-full max-w-2xl max-h-[90vh] overflow-y-auto p-6" role="dialog" aria-modal="true" aria-labelledby="titulo-acessos-empresas">
                <div class="flex justify-between items-center mb-4">
                    <div>
                        <h3 id="titulo-acessos-empresas" class="text-lg font-semibold text-gray-900">Acesso às empresas</h3>
                        <p class="text-sm text-gray-500">{{ $usuarioAcesso->name }}</p>
                    </div>
                    <button type="button" class="text-gray-500 hover:text-gray-700" wire:click="fecharAcessosEmpresas" aria-label="Fechar">✕</button>
                </div>
                <form wire:submit.prevent="salvarAcessosEmpresas" class="space-y-4">
                    <div>
                        <label for="modo-acesso-empresas" class="block text-sm font-medium text-gray-700 mb-1">Modalidade de acesso</label>
                        <select id="modo-acesso-empresas" wire:model.live="modoAcesso" class="w-full border border-gray-300 rounded-md px-3 py-2 text-sm">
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
                            <div class="flex flex-wrap gap-2">
                                <button type="button" class="ie-list-action" wire:click="selecionarEmpresasAcesso(true)">Marcar resultados</button>
                                <button type="button" class="ie-list-action" wire:click="selecionarEmpresasAcesso(false)">Desmarcar resultados</button>
                            </div>
                            <div class="border border-gray-200 rounded-lg max-h-64 overflow-y-auto divide-y divide-gray-200">
                                @forelse ($empresasAcesso as $empresa)
                                    <label class="flex items-center gap-3 px-3 py-2 text-sm" wire:key="acesso-empresa-{{ $empresa->id }}">
                                        <input type="checkbox" wire:model="empresasAcessoIds" value="{{ $empresa->id }}" class="rounded border-gray-300 text-indigo-600">
                                        <span>{{ $empresa->nome }}<span class="block text-xs text-gray-500">{{ $empresa->cnpj }}{{ $empresa->ativo ? '' : ' · Inativa' }}</span></span>
                                    </label>
                                @empty
                                    <p class="px-3 py-2 text-sm text-gray-500">Nenhuma empresa encontrada.</p>
                                @endforelse
                            </div>
                            @error('empresasAcessoIds') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                            @error('empresasAcessoIds.*') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                        </div>
                    @endif
                    @if (auth()->user()?->isSuperAdmin() && $usuarioAcesso->isEscritorioAdmin() && $modoAcesso === 'todas')
                        <label class="flex items-center gap-2 text-sm text-gray-700">
                            <input type="checkbox" wire:model="delegarAcesso" class="rounded border-gray-300 text-indigo-600">
                            Permitir gerenciar os acessos de outros usuários
                        </label>
                    @endif
                    <div class="flex justify-end gap-2">
                        <button type="button" class="ie-list-action" wire:click="fecharAcessosEmpresas">Cancelar</button>
                        <button type="submit" class="ie-list-action ie-list-action-primary" wire:loading.attr="disabled" wire:target="salvarAcessosEmpresas">Salvar acessos</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
