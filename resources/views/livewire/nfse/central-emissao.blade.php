<div class="mx-auto {{ in_array($aba, ['importar', 'notas', 'acervo'], true) ? 'w-full max-w-none p-2 md:p-4' : 'max-w-7xl p-6' }}">
    @include('livewire.nfse.partials.mascara-moeda')
    <div class="bg-white rounded-lg {{ $aba === 'notas' ? 'border border-gray-200 p-3 md:p-5' : ($aba === 'importar' ? 'shadow-md p-3 md:p-4' : 'shadow-md p-6') }}">
        <header class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold text-gray-900">{{ ['notas' => 'Notas de serviço', 'acervo' => 'Acervo de NFS-e', 'tomadores' => 'Tomadores', 'servicos' => 'Serviços', 'importar' => 'Importar planilha', 'conferencia' => 'Conferência e lotes', 'recorrencias' => 'Recorrências'][$aba] ?? 'Emissão de NFS-e' }}</h1>
                <p class="mt-1 text-sm text-gray-600">{{ $aba === 'acervo' ? 'Consulte as notas emitidas recuperadas do histórico fiscal.' : ($aba === 'notas' && !$formularioAberto ? 'Consulte e acompanhe suas notas fiscais de serviço.' : ($aba === 'notas' && $resumoNota ? 'Consulte os dados e documentos da nota.' : 'Prepare a nota, confira os dados e emita.')) }}</p>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                <a href="{{ route('nfse.painel') }}" class="text-sm font-medium text-blue-700 hover:underline">Visão geral do escritório</a>
                @if($empresa && $aba === 'notas' && !$formularioAberto)
                    <button type="button" wire:click="novaNota" @disabled(!$configuracao?->habilitado_preparo) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50">+ Nova nota</button>
                @endif
            </div>
        </header>
        @if($empresa && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
            <a href="{{ route('nfse.perfis-tributarios') }}" class="text-blue-600 text-sm">Perfis tributários da empresa e dos serviços</a>
        @endif
        @if (!$empresa)
            <p class="mt-4 border border-gray-200 rounded-md bg-gray-50 p-3">Selecione o escritório e a empresa emissora no menu lateral.</p>
        @else
            <div class="mt-4 border border-gray-200 rounded-md bg-gray-50 p-3">
                <strong>{{ $empresa->razao_social ?: $empresa->nome }}</strong> · {{ $empresa->cnpj }}
            </div>
            @if($aba === 'tomadores' && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
                <div @if($progressoEnderecos && !$progressoEnderecos['finalizado']) wire:poll.3s="atualizarProgressoEnderecos" @endif>
                    @if($progressoEnderecos)
                        @include('livewire.nfse.partials.modal-enderecos-nfse')
                    @endif
                </div>
            @endif
            @if (session('nfse_mensagem') && ! $errors->any())
                <p role="status" class="mt-4 text-sm text-gray-800">{{ session('nfse_mensagem') }}</p>
            @endif
            @if ($errors->any() && !($aba === 'notas' && $formularioAberto))
                <div role="alert" class="mt-4 border border-red-300 rounded-md bg-red-50 p-3 text-red-700">
                    @foreach ($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach
                </div>
            @endif
            @if ($aba === 'servicos' && !$formularioAberto && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurar())
                <a href="{{ route('nfse.preparacao') }}" class="inline-block py-2 text-sm font-medium text-blue-700 underline">Revisar serviços sugeridos na preparação da empresa</a>
            @elseif($aba === 'tomadores' && !$formularioAberto)
                <a href="{{ route('nfse.central', ['aba'=>'acervo']) }}" class="inline-block py-2 text-sm font-medium text-blue-700 underline">Consultar tomadores do acervo de NFS-e</a>
            @endif
            @if ($aba === 'notas')
                @include('livewire.nfse.partials.andamento-operacao', ['empresaProgresso'=>$empresa->id, 'alvos'=>'salvarNota,emitirNota', 'titulo'=>'Processando nota fiscal', 'inicial'=>'Conferindo as informações da nota', 'orientacao'=>'Aguarde a resposta do Portal Nacional. Não envie novamente enquanto a operação estiver em andamento.'])
                <div wire:key="nfse-listagem-notas">
                    @include('livewire.nfse.partials.listagem-notas')
                </div>
                @if($formularioAberto)
                    <x-nfse.modal-edicao :titulo="$notaId ? 'Nota #'.$notaId : 'Nova nota avulsa'" identificador="nfse-modal-nota" fechar="voltarListagem" largura="max-w-7xl" :confirmar="!$resumoNota" confirmar-se-alterado="nota" :escape-habilitado="$cadastroNota === ''">
                        <div wire:key="nfse-erros-nota">
                            @if($errors->any())
                                <div role="alert" class="border border-red-300 rounded-md bg-red-50 p-3 text-sm text-red-700">
                                    @foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach
                                </div>
                            @endif
                        </div>
                        @include('livewire.nfse.partials.nota-avulsa')
                    </x-nfse.modal-edicao>
                @endif
            @elseif ($aba === 'acervo')
                <livewire:nfse.acervo-historico :empresa-id="$empresa->id" :key="'nfse-acervo-'.$empresa->id" />
            @elseif ($aba === 'conferencia')
                <livewire:nfse.conferencia :empresa-id="$empresa->id" :mes-inicial="$competencia" :situacao-inicial="$situacaoInicial" :key="'nfse-conferencia-'.$empresa->id" />
            @elseif ($aba === 'recorrencias')
                @if ($configuracao?->habilitado_preparo)
                    <livewire:nfse.recorrencias :empresa-id="$empresa->id" :mes-inicial="$competencia" :abrir-assistente="request()->query('assistente') === '1'" :key="'nfse-recorrencias-'.$empresa->id" />
                @else
                    <p class="mt-3 text-gray-600">A emissão desta empresa ainda não foi habilitada no cadastro.</p>
                @endif
            @elseif ($aba === 'importar')
                @if ($configuracao?->habilitado_preparo)
                    <livewire:nfse.importar-planilha :empresa-id="$empresa->id" :mes-inicial="$competencia" :key="'nfse-importar-'.$empresa->id" />
                @else
                    <p class="mt-3 text-gray-600">A emissão desta empresa ainda não foi habilitada no cadastro.</p>
                @endif
            @else
                @if($formularioAberto)
                <div class="flex flex-wrap items-center justify-between gap-3 mt-6">
                    <h2 class="text-xl font-bold text-gray-800">{{ $editandoId ? 'Editar' : 'Cadastrar' }} {{ $aba === 'tomadores' ? 'tomador' : 'serviço' }}</h2>
                    <button type="button" wire:click="voltarListagem" class="text-blue-700">Voltar à listagem</button>
                </div>
                @if($aba === 'servicos' && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
                    <div class="flex flex-wrap gap-2 mt-4 border-b border-gray-200 pb-3">
                        <button type="button" wire:click="selecionarAbaServico('dados')" class="px-4 py-2 rounded-lg {{ $abaServico === 'dados' ? 'bg-blue-600 text-white' : 'bg-gray-50 text-gray-800' }}">Dados gerais</button>
                        <button type="button" wire:click="selecionarAbaServico('tributacao')" @disabled(!$editandoId) class="px-4 py-2 rounded-lg disabled:opacity-50 {{ $abaServico === 'tributacao' ? 'bg-blue-600 text-white' : 'bg-gray-50 text-gray-800' }}">Tributação</button>
                    </div>
                @endif
                @if($aba === 'servicos' && $abaServico === 'tributacao' && $editandoId)
                    <livewire:nfse.perfis-tributarios :servico-fixo-id="$editandoId" :empresa-esperada-id="$empresa->id" :key="'nfse-tributacao-servico-'.$empresa->id.'-'.$editandoId" />
                @else
                <form wire:submit="salvarCadastro" class="mt-4 grid grid-cols-1 md:grid-cols-3 gap-4">
                    @if($aba === 'tomadores')
                        @include('livewire.nfse.partials.form-tomador')
                        @if($editandoId && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
                            <div class="md:col-span-3"><button type="button" wire:click="buscarEnderecosXml({{ $editandoId }})" wire:loading.attr="disabled" @disabled($progressoEnderecos && !$progressoEnderecos['finalizado']) class="border border-gray-300 text-blue-700 px-4 py-2 rounded-lg">Buscar endereço nas NFS-e</button></div>
                        @endif
                    @else
                        @include('livewire.nfse.partials.form-servico')
                    @endif
                    <label class="block text-sm"><input type="checkbox" wire:model="form.ativo"> Ativo</label>
                    <div class="flex flex-wrap gap-2 md:col-span-3">
                        <button type="submit" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg">Salvar</button>
                        @if($aba === 'servicos' && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
                            <button type="button" wire:click="salvarCadastro(true)" wire:loading.attr="disabled" class="border border-gray-300 text-blue-700 px-4 py-2 rounded-lg">Salvar e configurar tributação</button>
                        @endif
                        <button type="button" wire:click="voltarListagem" class="bg-gray-50 px-4 py-2 rounded-lg">Cancelar</button>
                        @if($aba === 'servicos' && $editandoId && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
                            <button type="button" wire:click="excluirServico({{ $editandoId }})" wire:confirm="Excluir este serviço? Os perfis tributários dele também serão removidos e as notas do acervo ligadas a ele voltam para a preparação da empresa." wire:loading.attr="disabled" class="md:ml-auto border border-red-300 text-red-700 px-4 py-2 rounded-lg hover:bg-red-50">Excluir serviço</button>
                        @endif
                    </div>
                </form>
                @endif
                @else
                <div class="flex flex-wrap items-center justify-between gap-3 mt-6">
                    <h2 class="text-xl font-bold text-gray-800">{{ $aba === 'tomadores' ? 'Tomadores cadastrados' : 'Serviços cadastrados' }}</h2>
                    <button type="button" wire:click="novoCadastro" class="bg-blue-600 text-white px-4 py-2 rounded-lg">{{ $aba === 'tomadores' ? '+ Novo tomador' : '+ Novo serviço' }}</button>
                </div>
                @if($aba === 'tomadores' && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
                    <div class="flex flex-wrap items-center gap-3 mt-3">
                        <label class="text-sm"><input type="checkbox" wire:model.live="somenteEnderecoIncompleto"> Endereço incompleto</label>
                        <button type="button" wire:click="buscarEnderecosXml" wire:loading.attr="disabled" @disabled($progressoEnderecos && !$progressoEnderecos['finalizado']) class="border border-gray-300 text-blue-700 px-4 py-2 rounded-lg">Completar endereços via NFS-e</button>
                    </div>
                @endif
                <div class="mt-3"><input type="search" wire:model.live.debounce.300ms="busca" placeholder="Pesquisar por nome ou código/documento" aria-label="Pesquisar cadastros" class="w-full rounded-md border-gray-300"></div>
                <div class="overflow-x-auto mt-3"><table class="min-w-full divide-y divide-gray-200 text-sm"><thead><tr><th class="text-left p-3">Nome</th><th class="text-left p-3">{{ $aba === 'tomadores' ? 'CPF/CNPJ' : 'Código' }}</th><th class="text-left p-3">Situação</th><th class="text-left p-3">Ação</th></tr></thead><tbody>
                    @forelse ($registros as $registro)
                        <tr wire:key="{{ $aba }}-{{ $registro->id }}"><td class="p-3">{{ $registro->nome }}</td><td class="p-3">{{ $aba === 'tomadores' ? \App\Rules\CnpjOuCpfValido::format($registro->documento) : $registro->codigo }}</td><td class="p-3">{{ $registro->ativo ? 'Ativo' : 'Inativo' }} @if($aba === 'tomadores')@if($registro->enderecoIncompleto() && $avisoEnderecoIncompleto)<p class="text-sm {{ $avisoEnderecoIncompleto['impede'] ? 'text-amber-800' : 'text-gray-600' }}">{{ $avisoEnderecoIncompleto['texto'] }}</p>@if($avisoEnderecoIncompleto['detalhe'] !== '')<p class="text-xs text-gray-600">{{ $avisoEnderecoIncompleto['detalhe'] }}</p>@endif @else<p class="text-sm text-gray-600">Endereço completo</p>@endif @endif</td><td class="p-3"><button type="button" wire:click="editar({{ $registro->id }})" class="text-blue-600 ie-list-action">Editar</button> @if($aba === 'tomadores' && $registro->enderecoIncompleto() && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())<button type="button" wire:click="buscarEnderecosXml({{ $registro->id }})" wire:loading.attr="disabled" @disabled($progressoEnderecos && !$progressoEnderecos['finalizado']) class="text-blue-600 ie-list-action ie-list-action-primary">Buscar endereço</button>@endif @if($aba === 'servicos' && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa()) <button type="button" wire:click="abrirTributacaoServico({{ $registro->id }})" class="text-blue-600 ie-list-action">Tributação</button> <button type="button" wire:click="excluirServico({{ $registro->id }})" wire:confirm="Excluir o serviço {{ $registro->nome }}? Os perfis tributários dele também serão removidos e as notas do acervo ligadas a ele voltam para a preparação da empresa." wire:loading.attr="disabled" class="ie-list-action ie-list-action-danger">Excluir</button>@endif</td></tr>
                    @empty <tr><td colspan="4" class="p-3 text-gray-600">Nenhum cadastro encontrado.</td></tr> @endforelse
                </tbody></table></div>
                {{ $registros->links() }}
                @endif
            @endif
        @endif
    </div>
</div>
