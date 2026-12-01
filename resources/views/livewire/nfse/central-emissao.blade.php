<div class="mx-auto {{ $aba === 'importar' ? 'w-full max-w-none p-2 md:p-3' : 'max-w-7xl p-6' }}">
    @include('livewire.nfse.partials.mascara-moeda')
    <div class="bg-white rounded-lg shadow-md {{ $aba === 'importar' ? 'p-3 md:p-4' : 'p-6' }}">
        <div class="flex flex-wrap justify-between items-center gap-2"><h1 class="text-2xl font-bold text-gray-800">{{ ['notas' => 'Notas de serviço', 'tomadores' => 'Tomadores', 'servicos' => 'Serviços', 'importar' => 'Importar planilha', 'conferencia' => 'Conferência e lotes', 'recorrencias' => 'Recorrências'][$aba] ?? 'Emissão de NFS-e' }}</h1><a href="{{ route('nfse.painel') }}" class="text-blue-600">Visão geral do escritório</a></div>
        <p class="text-gray-600 mt-1">Prepare a nota, confira os dados e emita.</p>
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
                        @php
                            $c = $progressoEnderecos['contagem'];
                            $finalizado = $progressoEnderecos['finalizado'];
                            $processados = $progressoEnderecos['processados'];
                            $total = $progressoEnderecos['total'];
                            $etapas = $progressoEnderecos['etapas'] ?? [];
                            $statusEndereco = ($progressoEnderecos['cancelado'] ?? false) ? 'Processamento cancelado' : ($finalizado ? 'Busca finalizada' : (count($etapas) ? 'Em execução' : 'Na fila — aguardando worker de automações'));
                        @endphp
                        @if(!$modalEnderecosAberto)
                            <button type="button" wire:click="abrirModalEnderecos" class="mt-3 border border-gray-300 text-blue-700 px-4 py-2 rounded-lg">
                                Acompanhar busca de endereços ({{ $processados }}/{{ $total }})
                            </button>
                        @else
                            <div wire:key="modal-enderecos-nfse" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50" role="dialog" aria-modal="true" aria-labelledby="titulo-modal-enderecos" wire:keydown.escape="fecharModalEnderecos">
                                <div class="bg-white rounded-xl shadow-2xl w-full max-w-5xl max-h-[90vh] flex flex-col overflow-hidden">
                                    <div class="px-5 py-4 border-b border-gray-100 flex items-start justify-between gap-3 shrink-0">
                                        <div><h2 id="titulo-modal-enderecos" class="text-lg font-semibold text-gray-900">Completar endereços via NFS-e</h2><p class="text-sm text-gray-500">{{ $empresa->nome }}</p></div>
                                        <button type="button" wire:click="fecharModalEnderecos" class="text-gray-400 hover:text-gray-600 text-xl leading-none" aria-label="Fechar">&times;</button>
                                    </div>
                                    <div class="flex-1 overflow-y-auto px-5 py-4 bg-slate-50 space-y-4">
                                        <div class="bg-white rounded-xl border border-gray-100 p-4">
                                            <div class="flex justify-between gap-2"><strong>{{ $statusEndereco }}</strong><span>{{ $processados }} de {{ $total }} tomador(es)</span></div>
                                            <progress aria-label="Progresso de tomadores" class="w-full mt-2" value="{{ $processados }}" max="{{ max(1, $total) }}"></progress>
                                        </div>
                                        <div class="bg-slate-950 text-white rounded-xl overflow-hidden">
                                            <div class="px-4 py-3 border-b border-slate-700"><strong>Atividade da execução</strong><p class="text-xs text-slate-400">{{ $finalizado ? 'Processamento encerrado' : 'Atualização a cada 3 segundos' }}</p></div>
                                            <div class="grid grid-cols-1 md:grid-cols-3">
                                                <div class="p-4 border-b md:border-b-0 md:border-r border-slate-700">
                                                    <p class="text-xs text-slate-400 mb-3">ETAPAS</p>
                                                    @foreach(['pesquisando'=>'Pesquisar notas', 'xml_local'=>'Verificar XML local', 'download'=>'Ler nota no portal', 'validando'=>'Validar identidade e endereço', 'atualizando'=>'Atualizar cadastro'] as $codigo => $rotulo)
                                                        <p class="mb-2 text-sm {{ in_array($codigo, array_column($etapas, 'etapa'), true) ? 'text-emerald-300 font-semibold' : 'text-slate-300' }}">{{ $rotulo }}</p>
                                                    @endforeach
                                                </div>
                                                <div class="p-4 md:col-span-2 space-y-2">
                                                    @forelse($etapas as $evento)
                                                        <div wire:key="etapa-endereco-{{ $evento['id'] }}" class="rounded-lg border border-slate-700 p-3"><strong class="text-sm">{{ $evento['nome'] }}</strong><p class="text-sm text-slate-300">{{ $evento['mensagem'] }}</p><p class="text-xs text-slate-400">{{ date('H:i:s', $evento['at']) }}</p></div>
                                                    @empty
                                                        <p class="text-sm text-slate-300">{{ $finalizado ? 'Confira o resultado abaixo.' : 'Aguardando a próxima atividade do worker.' }}</p>
                                                    @endforelse
                                                </div>
                                            </div>
                                        </div>
                                        <div class="bg-white rounded-xl border border-gray-100 p-4">
                                            <h3 class="font-semibold mb-3">Resultado do processamento</h3>
                                            <div class="grid grid-cols-2 md:grid-cols-4 gap-3 text-sm">
                                                @foreach(['Completos'=>($c['completo'] ?? 0)+($c['ja_completo'] ?? 0),'Parciais'=>$c['parcial'] ?? 0,'Sem nota'=>$c['sem_nota'] ?? 0,'Sem identidade'=>$c['sem_identidade'] ?? 0,'Nota sem endereço'=>$c['xml_sem_endereco'] ?? 0,'Divergências'=>$c['divergencia'] ?? 0,'Leitura pendente'=>$c['download_pendente'] ?? 0,'Falhas'=>$progressoEnderecos['falhas']+($c['sem_permissao'] ?? 0)] as $rotulo => $quantidade)
                                                    <div class="border rounded-lg p-3"><p class="text-gray-500">{{ $rotulo }}</p><strong class="text-lg">{{ $quantidade }}</strong></div>
                                                @endforeach
                                            </div>
                                        </div>
                                    </div>
                                    <div class="px-5 py-4 border-t border-gray-100 flex items-center justify-between gap-3 bg-white shrink-0">
                                        @if(auth()->user()?->isSuperAdmin() || auth()->user()?->isEscritorioAdmin() || auth()->user()?->isGerente())
                                            <a href="{{ route('nfse.fila-processamento') }}" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">Ver fila de processamento</a>
                                        @else<span></span>@endif
                                        <button type="button" wire:click="fecharModalEnderecos" class="bg-gray-100 px-4 py-2 rounded-lg text-sm font-medium">{{ $finalizado ? 'Fechar' : 'Minimizar' }}</button>
                                    </div>
                                </div>
                            </div>
                        @endif
                    @endif
                </div>
            @endif
            @if (session('nfse_mensagem') && ! $errors->any())
                <p role="status" class="mt-4 text-sm text-gray-800">{{ session('nfse_mensagem') }}</p>
            @endif
            @if ($errors->any())
                <div role="alert" class="mt-4 border border-red-300 rounded-md bg-red-50 p-3 text-red-700">
                    @foreach ($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach
                </div>
            @endif
            @if ($aba === 'notas')
                @include('livewire.nfse.partials.andamento-operacao', ['empresaProgresso'=>$empresa->id, 'alvos'=>'salvarNota,emitirNota', 'titulo'=>'Processando nota fiscal', 'inicial'=>'Conferindo as informações da nota', 'orientacao'=>'Aguarde a resposta do Portal Nacional. Não envie novamente enquanto a operação estiver em andamento.'])
                @if($formularioAberto)
                    @include('livewire.nfse.partials.nota-avulsa')
                @else
                <div class="flex flex-wrap justify-between items-center mt-6 gap-4">
                    <h2 class="text-xl font-bold text-gray-800">Notas de serviço</h2>
                    <button type="button" wire:click="novaNota" @disabled(!$configuracao?->habilitado_preparo) class="bg-blue-600 text-white px-4 py-2 rounded-lg disabled:opacity-50">+ Nova nota</button>
                </div>
                @unless($configuracao?->habilitado_preparo)
                    <p class="mt-3 text-gray-600">A emissão desta empresa ainda não foi habilitada no cadastro.</p>
                @endunless
                <div class="mt-3"><label class="text-sm">Competência <input type="month" wire:model.live="competencia" class="rounded-md border-gray-300"></label></div>
                <div class="overflow-x-auto mt-3"><table class="min-w-full divide-y divide-gray-200 text-sm"><thead><tr><th class="text-left p-3">Tomador</th><th class="text-left p-3">Serviço</th><th class="text-left p-3">Competência</th><th class="text-right p-3">Valor</th><th class="text-left p-3">Situação</th><th class="text-left p-3">Ação</th></tr></thead><tbody>
                    @forelse ($registros as $registro)
                        <tr wire:key="nota-{{ $registro->id }}"><td class="p-3">{{ data_get($registro->snapshot, 'tomador.nome') }}<p class="text-gray-600">{{ data_get($registro->snapshot, 'tomador.documento') }}</p></td><td class="p-3">{{ data_get($registro->snapshot, 'servico.nome') }}<p class="text-gray-600">{{ $registro->descricao }}</p></td><td class="p-3">{{ $registro->competencia->format('d/m/Y') }}</td><td class="p-3 text-right">R$ {{ number_format($registro->valor, 2, ',', '.') }}</td><td class="p-3">{{ $registro->situacaoOperacional() }} @if ($registro->recorrencia_id)<p class="text-gray-600">Recorrência #{{ $registro->recorrencia_id }}</p>@endif @if ($registro->importacao_id)<p class="text-gray-600">Planilha #{{ $registro->importacao_id }} · linha {{ $registro->linha_importacao }}</p>@endif</td><td class="p-3">@if(!$registro->importacao_id && !$registro->recorrencia_id)<button type="button" wire:click="abrirNota({{ $registro->id }})" class="text-blue-600">Abrir</button>@endif</td></tr>
                    @empty <tr><td colspan="6" class="p-3 text-gray-600">Nenhuma nota nesta competência.</td></tr> @endforelse
                </tbody></table></div>
                {{ $registros->links() }}
                @endif
            @elseif ($aba === 'conferencia')
                <livewire:nfse.conferencia :empresa-id="$empresa->id" :mes-inicial="$competencia" :situacao-inicial="$situacaoInicial" :key="'nfse-conferencia-'.$empresa->id" />
            @elseif ($aba === 'recorrencias')
                @if ($configuracao?->habilitado_preparo)
                    <livewire:nfse.recorrencias :empresa-id="$empresa->id" :mes-inicial="$competencia" :key="'nfse-recorrencias-'.$empresa->id" />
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
                        <tr wire:key="{{ $aba }}-{{ $registro->id }}"><td class="p-3">{{ $registro->nome }}</td><td class="p-3">{{ $aba === 'tomadores' ? \App\Rules\CnpjOuCpfValido::format($registro->documento) : $registro->codigo }}</td><td class="p-3">{{ $registro->ativo ? 'Ativo' : 'Inativo' }} @if($aba === 'tomadores')<p class="text-sm text-gray-600">{{ $registro->enderecoIncompleto() ? 'Endereço incompleto' : 'Endereço completo' }}</p>@endif</td><td class="p-3"><button type="button" wire:click="editar({{ $registro->id }})" class="text-blue-600">Editar</button> @if($aba === 'tomadores' && $registro->enderecoIncompleto() && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())<button type="button" wire:click="buscarEnderecosXml({{ $registro->id }})" wire:loading.attr="disabled" @disabled($progressoEnderecos && !$progressoEnderecos['finalizado']) class="text-blue-600">Buscar endereço</button>@endif @if($aba === 'servicos' && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa()) <button type="button" wire:click="abrirTributacaoServico({{ $registro->id }})" class="text-blue-600">Tributação</button>@endif</td></tr>
                    @empty <tr><td colspan="4" class="p-3 text-gray-600">Nenhum cadastro encontrado.</td></tr> @endforelse
                </tbody></table></div>
                {{ $registros->links() }}
                @endif
            @endif
        @endif
    </div>
</div>
