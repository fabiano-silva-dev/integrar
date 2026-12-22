<div class="max-w-7xl mx-auto p-4 space-y-4">
    <section class="bg-white rounded-lg border border-gray-200 p-5 space-y-4">
        <div class="flex flex-wrap justify-between gap-3">
            <div>
                <h1 class="text-2xl font-semibold text-gray-900">Preparação da empresa</h1>
                <p class="text-sm text-gray-600 mt-1">Confira o perfil tributário e os serviços sugeridos a partir das notas emitidas.</p>
            </div>
            @if($empresa && auth()->user()?->isSuperAdmin())
                <a href="{{ route('nfse.central', ['aba'=>'acervo']) }}" class="text-blue-700 text-sm">Acompanhar recuperação do acervo</a>
            @endif
        </div>
        @if(!$empresa)
            <p>Selecione a empresa emissora no menu lateral.</p>
        @else
            <div class="rounded-md border border-gray-200 bg-gray-50 p-3"><strong>{{ $empresa->razao_social ?: $empresa->nome }}</strong> · {{ $empresa->cnpj }}</div>
            @if($revisarAcesso)
                <div class="rounded-md bg-amber-50 p-3 text-sm text-amber-900">
                    Para recuperar novas notas, confira o acesso ao Portal Nacional.
                    <a href="{{ route('nfse.acessos') }}" class="font-semibold underline">Configurar acesso</a>
                </div>
            @endif
            <ol class="grid grid-cols-1 md:grid-cols-2 gap-3 text-sm">
                <li class="border rounded-md p-3 {{ $perfilPronto ? 'border-green-300 bg-green-50 text-green-700' : 'border-blue-200 bg-blue-50 text-blue-800' }}">
                    <strong>1. Perfil tributário da empresa</strong>
                    <p>{{ $perfilPronto ? 'Confirmado' : 'Confira e confirme o regime tributário' }}</p>
                </li>
                <li class="border rounded-md p-3 {{ $perfilPronto ? 'border-blue-200 bg-blue-50 text-blue-800' : 'border-gray-200 text-gray-600' }}">
                    <strong>2. Serviços e tributação</strong>
                    <p>{{ $perfilPronto ? 'Revise os serviços que precisam de configuração' : 'Após confirmar o perfil da empresa' }}</p>
                </li>
            </ol>
            @if(!$perfilPronto)
                <livewire:nfse.perfis-tributarios :modo-onboarding="true" :empresa-esperada-id="$empresa->id" :key="'onboarding-perfil-'.$empresa->id" />
            @elseif($servicoTributacao)
                <button type="button" wire:click="voltarServicos" class="text-blue-700 text-sm" wire:confirm="Voltar à lista? Alterações não salvas serão perdidas.">Voltar aos serviços</button>
                <livewire:nfse.perfis-tributarios :modo-onboarding="true" :servico-fixo-id="$servicoTributacao" :empresa-esperada-id="$empresa->id" :key="'onboarding-servico-'.$empresa->id.'-'.$servicoTributacao" />
            @else
                <div class="flex flex-wrap justify-between items-center gap-2">
                    <p class="text-sm text-gray-600">Novos serviços podem aparecer conforme o histórico é recuperado.</p>
                    <button type="button" wire:click="$refresh" class="text-blue-700 text-sm">Atualizar sugestões</button>
                </div>
                @if($pendentes->isNotEmpty())
                    <h2 class="font-semibold">Serviços que precisam de tributação</h2>
                    @foreach($pendentes as $servico)
                        <div wire:key="pendente-{{ $servico->id }}" class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-gray-200 p-3">
                            <div><strong>{{ $servico->nome }}</strong><p class="text-sm text-gray-600">{{ $servico->codigo_tributacao_nacional }}</p></div>
                            <button type="button" wire:click="configurarServico({{ $servico->id }})" class="bg-blue-600 text-white rounded-md px-3 py-2 text-sm">Configurar tributação</button>
                        </div>
                    @endforeach
                @endif
                @if($familias->isNotEmpty())
                    <div>
                        <h2 class="font-semibold">Serviços encontrados nas notas</h2>
                        <p class="text-sm text-gray-600">{{ $familias->total() }} {{ $familias->total() === 1 ? 'grupo' : 'grupos' }} com {{ $totalDescricoes }} {{ $totalDescricoes === 1 ? 'descrição' : 'descrições' }} nas notas. Cada grupo reúne notas com os mesmos códigos nacional, municipal e NBS, e vira um serviço cadastrado.</p>
                    </div>
                    @if($organizandoDescricoes)
                        <p wire:init="organizarDescricoes" role="status" class="text-sm text-gray-600">
                            <span wire:loading wire:target="organizarDescricoes">Organizando as descrições com IA…</span>
                        </p>
                    @endif
                    @foreach($familias as $familia)
                        @php $resumo = $resumos[$familia['chave']] ?? null; @endphp
                        @php $oficial = $oficiais[$familia['codigo']] ?? null; @endphp
                        <div wire:key="familia-{{ $familia['chave'] }}" class="rounded-md border border-gray-200 p-4 space-y-3">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0 max-w-3xl space-y-1">
                                    @if($resumo['nome'] ?? null)
                                        <p class="font-semibold text-gray-900">{{ $resumo['nome'] }}</p>
                                    @endif
                                    <ul class="flex flex-wrap gap-2 text-xs" aria-label="Códigos fiscais">
                                        <li class="rounded-md bg-gray-100 px-2 py-1 text-gray-800">Nacional <span class="font-mono font-semibold">{{ \App\Services\Nfse\CatalogoServicosNfse::pontuarNacional($familia['codigo']) }}</span></li>
                                        <li class="rounded-md bg-gray-100 px-2 py-1 {{ $familia['municipal'] ? 'text-gray-800' : 'text-gray-500' }}">@if($familia['municipal']) Municipal <span class="font-mono font-semibold">{{ $familia['municipal'] }}</span> @else Sem código municipal @endif</li>
                                        <li class="rounded-md bg-gray-100 px-2 py-1 {{ $familia['nbs'] ? 'text-gray-800' : 'text-gray-500' }}">@if($familia['nbs']) NBS <span class="font-mono font-semibold">{{ $familia['nbs'] }}</span> @else Sem NBS @endif</li>
                                    </ul>
                                    @if($oficial)
                                        <p class="text-xs text-gray-500 break-words">{{ \Illuminate\Support\Str::limit($oficial, 160) }}</p>
                                    @endif
                                </div>
                                <div class="flex items-center gap-3">
                                    <span class="text-sm text-gray-600 whitespace-nowrap">{{ $familia['quantidade'] }} {{ $familia['quantidade'] === 1 ? 'nota' : 'notas' }}</span>
                                    <button type="button" wire:click="abrirServico('{{ $familia['chave'] }}')" wire:loading.attr="disabled" class="bg-blue-600 text-white rounded-md px-3 py-2 text-sm">Revisar sugestão</button>
                                </div>
                            </div>
                            @if($resumo)
                                <div>
                                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500">Serviços prestados <span class="normal-case font-normal">(resumo da IA)</span></p>
                                    <ul class="mt-1 max-w-3xl space-y-1 text-sm text-gray-800">
                                        @foreach($resumo['itens'] as $item)
                                            <li class="flex justify-between gap-3"><span class="break-words">• {{ $item['texto'] }}</span><span class="text-gray-500 whitespace-nowrap">{{ $item['notas'] }} {{ $item['notas'] === 1 ? 'nota' : 'notas' }}</span></li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                            @php $descricoes = $familia['descricoes']; @endphp
                            @if(!$resumo && count($descricoes) === 1)
                                <p class="max-w-3xl text-sm text-gray-800 break-words">{{ \Illuminate\Support\Str::limit($descricoes[0]['texto'], 160) }}</p>
                            @endif
                            @if($resumo || count($descricoes) > 1)
                                <details class="text-sm">
                                    <summary class="cursor-pointer text-blue-700">Ver descrições originais ({{ count($descricoes) }})</summary>
                                    <ul class="mt-2 max-w-3xl space-y-1 text-gray-700">
                                        @foreach($descricoes as $descricao)
                                            <li class="flex justify-between gap-3"><span class="break-words">{{ $descricao['texto'] }}</span><span class="text-gray-500 whitespace-nowrap">{{ $descricao['quantidade'] }} {{ $descricao['quantidade'] === 1 ? 'nota' : 'notas' }}</span></li>
                                        @endforeach
                                    </ul>
                                </details>
                            @endif
                        </div>
                    @endforeach
                    {{ $familias->links() }}
                    <p wire:loading wire:target="abrirServico" class="text-sm text-gray-600">Preparando sugestão de serviço…</p>
                @endif
                @if($pendentes->isEmpty() && $familias->isEmpty())
                    <div role="status" class="rounded-md {{ $temServico ? 'bg-green-50 text-green-800' : 'bg-blue-50 text-blue-800' }} p-4">
                        <p class="font-semibold">{{ $temServico ? 'Configuração fiscal atual concluída' : 'Nenhum serviço sugerido ainda' }}</p>
                        <p class="text-sm">{{ $temServico ? 'Os serviços disponíveis estão configurados. Volte se surgirem novas sugestões no acervo.' : 'As notas continuam sendo recuperadas conforme o acesso disponível. Você também pode cadastrar um serviço manualmente.' }}</p>
                    </div>
                    @if($temServico)
                        <a href="{{ route('nfse.central', ['aba'=>'notas']) }}" class="inline-block bg-blue-600 text-white rounded-md px-4 py-2">Ir para notas de serviço</a>
                    @endif
                @endif
                <a href="{{ route('nfse.central', ['aba'=>'servicos']) }}" class="text-blue-700 text-sm">Abrir cadastro de serviços</a>
            @endif
        @endif
    </section>
    @if($perfilPronto && $origemServico)
        @php
            $camposFormulario = ['nome', 'codigo', 'descricao', 'codigo_tributacao_nacional', 'codigo_tributacao_municipal', 'nbs'];
            $errosGerais = collect($errors->getMessages())->except($camposFormulario)->flatten()->unique();
            $notasFamilia = (int) ($familiaServico['quantidade'] ?? 0);
            $descricoesFamilia = (int) ($familiaServico['descricoes'] ?? 0);
            $municipaisNotas = $seletor['municipaisNotas'] ?? [];
            $nenhumMunicipalAceito = $municipaisNotas !== [] && ! collect($municipaisNotas)->contains('aceito', true);
        @endphp
        <x-nfse.modal-edicao titulo="Cadastrar serviço" identificador="nfse-onboarding-servico" fechar="fecharServico" largura="max-w-3xl" :confirmar="true">
            <form id="nfse-onboarding-servico-form" wire:submit="confirmarServico" class="space-y-6">
                <section class="rounded-lg border border-blue-100 bg-blue-50 p-4 space-y-2">
                    <p class="text-sm font-semibold text-blue-950">
                        {{ $notasFamilia }} {{ $notasFamilia === 1 ? 'nota emitida' : 'notas emitidas' }} com os mesmos códigos fiscais{{ $descricoesFamilia > 1 ? ' e '.$descricoesFamilia.' descrições diferentes' : '' }}
                    </p>
                    <p class="text-sm text-blue-900">Todas passam a usar este serviço, e a tributação dele será sugerida com base nelas no próximo passo.</p>
                    @if(!empty($familiaServico['itens']))
                        <ul class="flex flex-wrap gap-2 pt-1" aria-label="Serviços prestados nas notas">
                            @foreach($familiaServico['itens'] as $item)
                                <li class="rounded-full bg-white px-3 py-1 text-xs text-blue-900 ring-1 ring-blue-200">{{ \Illuminate\Support\Str::limit($item['texto'], 80) }} · {{ $item['notas'] }}</li>
                            @endforeach
                        </ul>
                    @endif
                </section>

                @if($errosGerais->isNotEmpty())
                    <div role="alert" class="rounded-md border border-red-200 bg-red-50 p-3 text-sm text-red-800">
                        @foreach($errosGerais as $erro)<p>{{ $erro }}</p>@endforeach
                    </div>
                @endif

                <section class="space-y-3">
                    <h3 class="font-semibold text-gray-900">Identificação</h3>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div class="md:col-span-2">
                            <label for="onboarding-servico-nome" class="block text-sm font-medium text-gray-700">Nome do serviço</label>
                            <input id="onboarding-servico-nome" type="text" wire:model="servicoForm.nome" required class="mt-1 block w-full rounded-md border-gray-300 @error('nome') border-red-400 @enderror">
                            @error('nome')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@else<p class="mt-1 text-xs text-gray-500">{{ $nomeSugeridoIa ? 'Sugerido pela IA a partir das notas. Você pode alterar.' : 'Como o serviço aparece nas listas e ao emitir.' }}</p>@enderror
                        </div>
                        <div>
                            <label for="onboarding-servico-codigo" class="block text-sm font-medium text-gray-700">Código interno</label>
                            <input id="onboarding-servico-codigo" type="text" wire:model="servicoForm.codigo" required class="mt-1 block w-full rounded-md border-gray-300 @error('codigo') border-red-400 @enderror">
                            @error('codigo')<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@else<p class="mt-1 text-xs text-gray-500">Para identificar o serviço em planilhas.</p>@enderror
                        </div>
                    </div>
                </section>

                <section class="space-y-4 border-t border-gray-200 pt-5">
                    <div>
                        <h3 class="font-semibold text-gray-900">Códigos fiscais</h3>
                        <p class="text-xs text-gray-500">São os códigos usados em todas as notas deste grupo. Confira a descrição de cada um.</p>
                    </div>
                    @foreach ([
                        'codigo_tributacao_nacional' => 'Código de tributação nacional',
                        'codigo_tributacao_municipal' => 'Código de tributação municipal (opcional)',
                        'nbs' => 'NBS (Nomenclatura Brasileira de Serviços)',
                    ] as $campo => $rotulo)
                        <div>
                            @php
                                $listaMunicipal = $seletor['codigosMunicipais'] ?? [];
                                $municipio = $seletor['municipioEmpresa'] ?: 'o município da empresa';
                                $foraDaLista = collect($municipaisNotas)->where('aceito', false)->pluck('codigo');
                                $semListaMunicipal = $campo === 'codigo_tributacao_municipal' && $listaMunicipal === [] && filled($servicoForm['codigo_tributacao_nacional'] ?? null);
                            @endphp
                            @if($semListaMunicipal)
                                <p class="block text-sm">{{ $rotulo }}</p>
                                <div class="mt-1 rounded-md border border-dashed border-gray-300 bg-gray-50 px-3 py-2 text-sm text-gray-600">
                                    {{ \Illuminate\Support\Str::ucfirst($municipio) }} ainda não tem códigos municipais carregados para este serviço. Pode seguir sem o código municipal.
                                </div>
                                @if($municipaisNotas !== [])
                                    <p class="mt-1 text-xs text-gray-500">Nas notas foram usados: {{ collect($municipaisNotas)->take(5)->pluck('codigo')->implode(', ') }}{{ count($municipaisNotas) > 5 ? ' e outros' : '' }}.</p>
                                @endif
                            @else
                                @include('livewire.nfse.partials.seletor-codigo-servico', ['form' => $servicoForm, 'cargaMunicipal' => false] + $seletor)
                                @if($campo === 'codigo_tributacao_municipal' && $municipaisNotas !== [])
                                    @if($nenhumMunicipalAceito)
                                        <p class="mt-1 text-xs text-amber-800">{{ $foraDaLista->count() === 1 ? 'O código usado nas notas' : 'Os códigos usados nas notas' }} ({{ $foraDaLista->take(5)->implode(', ') }}{{ $foraDaLista->count() > 5 ? ' e outros' : '' }}) não {{ $foraDaLista->count() === 1 ? 'consta' : 'constam' }} na lista de {{ $municipio }}. Escolha um da lista ou deixe em branco.</p>
                                    @else
                                        <p class="mt-1 text-xs text-gray-500">
                                            Usados nas notas: {{ collect($municipaisNotas)->take(5)->map(fn ($m) => $m['codigo'].' ('.$m['quantidade'].' '.($m['quantidade'] === 1 ? 'nota' : 'notas').')')->implode(', ') }}{{ count($municipaisNotas) > 5 ? ' e outros' : '' }}.
                                            @if($foraDaLista->isNotEmpty()) Fora da lista de {{ $municipio }}: {{ $foraDaLista->take(5)->implode(', ') }}. @endif
                                        </p>
                                    @endif
                                @endif
                            @endif
                            @error($campo)<p class="mt-1 text-xs text-red-700">{{ $message }}</p>@enderror
                        </div>
                    @endforeach
                </section>

                <section class="space-y-2 border-t border-gray-200 pt-5">
                    <label for="onboarding-servico-descricao" class="block font-semibold text-gray-900">Descrição padrão na nota</label>
                    <p class="text-xs text-gray-500">Texto que vem preenchido ao emitir. Veio da descrição mais usada nas notas; ajuste para servir aos próximos serviços.</p>
                    <textarea id="onboarding-servico-descricao" wire:model="servicoForm.descricao" rows="3" required class="block w-full rounded-md border-gray-300 @error('descricao') border-red-400 @enderror"></textarea>
                    @error('descricao')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    @include('livewire.nfse.partials.referencia-descricao-servico')
                </section>
            </form>
            <x-slot:rodape>
                <button type="button" wire:click="fecharServico" wire:confirm="Descartar alterações não salvas?" wire:loading.attr="disabled" wire:target="confirmarServico" class="rounded-md border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">Cancelar</button>
                <button type="submit" form="nfse-onboarding-servico-form" wire:loading.attr="disabled" wire:target="confirmarServico" class="rounded-md bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-60">
                    <span wire:loading.remove wire:target="confirmarServico">Cadastrar e configurar tributação</span>
                    <span wire:loading wire:target="confirmarServico">Cadastrando…</span>
                </button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif
</div>
