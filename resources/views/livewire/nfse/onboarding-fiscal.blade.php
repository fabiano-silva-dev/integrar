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
                        <p class="text-sm text-gray-600">{{ $familias->total() }} {{ $familias->total() === 1 ? 'código de serviço' : 'códigos de serviço' }} com {{ $totalDescricoes }} {{ $totalDescricoes === 1 ? 'descrição' : 'descrições' }} nas notas. Cada código vira um serviço cadastrado.</p>
                    </div>
                    @if($organizandoDescricoes)
                        <p wire:init="organizarDescricoes" role="status" class="text-sm text-gray-600">
                            <span wire:loading wire:target="organizarDescricoes">Organizando as descrições com IA…</span>
                        </p>
                    @endif
                    @foreach($familias as $familia)
                        @php($resumo = $resumos[$familia['codigo']] ?? null)
                        @php($oficial = $oficiais[$familia['codigo']] ?? null)
                        <div wire:key="familia-{{ $familia['codigo'] }}" class="rounded-md border border-gray-200 p-4 space-y-3">
                            <div class="flex flex-wrap items-start justify-between gap-3">
                                <div class="min-w-0 max-w-3xl">
                                    <p class="font-semibold text-gray-900">
                                        <span class="font-mono">{{ $familia['codigo'] }}</span>
                                        @if($resumo['nome'] ?? null) · {{ $resumo['nome'] }} @endif
                                    </p>
                                    @if($oficial)
                                        <p class="text-xs text-gray-500 break-words">{{ \Illuminate\Support\Str::limit($oficial, 160) }}</p>
                                    @endif
                                </div>
                                <div class="flex items-center gap-3">
                                    <span class="text-sm text-gray-600 whitespace-nowrap">{{ $familia['quantidade'] }} {{ $familia['quantidade'] === 1 ? 'nota' : 'notas' }}</span>
                                    <button type="button" wire:click="abrirServico('{{ $familia['codigo'] }}')" wire:loading.attr="disabled" class="bg-blue-600 text-white rounded-md px-3 py-2 text-sm">Revisar sugestão</button>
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
                            @php($descricoes = $familia['descricoes'])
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
        <x-nfse.modal-edicao titulo="Confirmar serviço" identificador="nfse-onboarding-servico" fechar="fecharServico" largura="max-w-3xl" :confirmar="true">
            <form wire:submit="confirmarServico" class="space-y-3">
                <p class="text-sm text-gray-600">Este serviço será vinculado a {{ $notasServico }} {{ $notasServico === 1 ? 'nota' : 'notas' }} do código {{ $servicoForm['codigo_tributacao_nacional'] ?? '' }}. {{ $nomeSugeridoIa ? 'Nome sugerido pela IA.' : '' }} Confira antes de cadastrar.</p>
                @if($variacoesServico > 1)
                    <p class="text-sm text-amber-800 bg-amber-50 rounded-md p-2">As notas usam {{ $variacoesServico }} combinações diferentes de código municipal e NBS. Os campos abaixo trazem a mais frequente.</p>
                @endif
                @if($errors->any())<div role="alert" class="text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif
                @foreach(['nome'=>'Nome do serviço', 'codigo'=>'Código interno','codigo_tributacao_nacional'=>'Código nacional','codigo_tributacao_municipal'=>'Código municipal','nbs'=>'NBS'] as $campo=>$rotulo)
                    <label class="block text-sm">{{ $rotulo }}<input type="text" wire:model="servicoForm.{{ $campo }}" class="block w-full rounded-md border-gray-300"></label>
                @endforeach
                <div>
                    <label class="block text-sm">Descrição padrão<textarea wire:model="servicoForm.descricao" rows="3" class="block w-full rounded-md border-gray-300"></textarea></label>
                    @include('livewire.nfse.partials.referencia-descricao-servico')
                </div>
                <button type="submit" wire:loading.attr="disabled" class="bg-blue-600 text-white rounded-md px-4 py-2">Confirmar e configurar tributação</button>
            </form>
        </x-nfse.modal-edicao>
    @endif
</div>
