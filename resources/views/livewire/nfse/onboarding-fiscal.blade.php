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
                @if($avisoCadastro)
                    <div role="status" class="rounded-md bg-green-50 text-green-800 p-3 text-sm">{{ $avisoCadastro }}</div>
                @endif
                @if($pendentes->isNotEmpty())
                    <div>
                        <h2 class="font-semibold">Serviços que precisam de tributação</h2>
                        <p class="text-sm text-gray-600">A etapa Serviços fica pendente até a tributação destes serviços estar configurada.</p>
                    </div>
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
                        <p class="text-sm text-gray-600">{{ $familias->total() }} {{ $familias->total() === 1 ? 'grupo' : 'grupos' }} com {{ $totalDescricoes }} {{ $totalDescricoes === 1 ? 'descrição' : 'descrições' }} nas notas. Cada grupo reúne notas com os mesmos códigos nacional, municipal e NBS. Pode originar um ou vários serviços.</p>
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
                                    @if($vinculaveis->has($familia['codigo']))
                                        <button type="button" wire:click="abrirVinculo('{{ $familia['chave'] }}')" wire:loading.attr="disabled" class="border border-blue-300 bg-white text-blue-700 rounded-md px-3 py-2 text-sm hover:bg-blue-50">Usar serviço já cadastrado</button>
                                    @endif
                                    <button type="button" wire:click="abrirServico('{{ $familia['chave'] }}')" wire:loading.attr="disabled" class="bg-blue-600 text-white rounded-md px-3 py-2 text-sm">Revisar {{ ($resumo && count($resumo['itens']) > 1) ? count($resumo['itens']).' sugestões' : 'sugestão' }}</button>
                                </div>
                            </div>
                            @if($resumo)
                                <div>
                                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500">Serviços sugeridos <span class="normal-case font-normal">(IA)</span></p>
                                    <ul class="mt-1 max-w-3xl space-y-1 text-sm text-gray-800">
                                        @foreach($resumo['itens'] as $item)
                                            <li class="flex justify-between gap-3"><span class="break-words">• {{ $item['nome'] ?? $item['texto'] }}</span><span class="text-gray-500 whitespace-nowrap">{{ $item['notas'] }} {{ $item['notas'] === 1 ? 'nota' : 'notas' }}</span></li>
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
    @if($perfilPronto && $vinculoFamilia)
        <x-nfse.modal-edicao titulo="Usar serviço já cadastrado" identificador="nfse-onboarding-vinculo" fechar="fecharVinculo" largura="max-w-xl">
            <p class="text-sm text-gray-700">{{ $vinculoFamilia['quantidade'] === 1 ? 'A nota deste grupo passa' : 'As '.$vinculoFamilia['quantidade'].' notas deste grupo passam' }} a pertencer ao serviço escolhido e o grupo sai da lista. Nenhum serviço novo é cadastrado e nenhuma nota é alterada no Portal Nacional.</p>
            <dl class="rounded-md border border-gray-200 bg-gray-50 p-3 text-sm space-y-1">
                <div class="flex flex-wrap gap-x-3"><dt class="text-gray-500">Códigos das notas</dt><dd class="font-mono">Nacional {{ \App\Services\Nfse\CatalogoServicosNfse::pontuarNacional($vinculoFamilia['codigo']) }} · Municipal {{ $vinculoFamilia['municipal'] ?? '—' }} · NBS {{ $vinculoFamilia['nbs'] ?? '—' }}</dd></div>
                @if($vinculoFamilia['descricao'] !== '')<div><dt class="text-gray-500">Descrição</dt><dd class="break-words">{{ \Illuminate\Support\Str::limit($vinculoFamilia['descricao'], 200) }}</dd></div>@endif
            </dl>
            <fieldset class="space-y-2">
                <legend class="text-sm font-medium text-gray-900">Serviço que recebe as notas</legend>
                @foreach($servicosVinculo as $servico)
                    <label wire:key="vinculo-servico-{{ $servico->id }}" class="flex items-start gap-3 rounded-md border p-3 text-sm cursor-pointer {{ (string) $servico->id === $vinculoServicoId ? 'border-blue-400 bg-blue-50' : 'border-gray-200' }}">
                        <input type="radio" wire:model.live="vinculoServicoId" value="{{ $servico->id }}" class="mt-1">
                        <span><strong>{{ $servico->codigo }} - {{ $servico->nome }}</strong>
                            <span class="block text-gray-600">Municipal {{ $servico->codigo_tributacao_municipal ?: '—' }} · NBS {{ $servico->nbs ?: '—' }}@if(($servico->nbs ?: null) !== $vinculoFamilia['nbs'] || ($servico->codigo_tributacao_municipal ?: null) !== $vinculoFamilia['municipal']) <span class="text-amber-800">· difere das notas</span>@endif</span></span>
                    </label>
                @endforeach
                @error('vinculoServicoId')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                @error('servico')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
            </fieldset>
            <x-slot:rodape>
                <button type="button" wire:click="fecharVinculo" class="rounded-md border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Cancelar</button>
                <button type="button" wire:click="confirmarVinculo" wire:loading.attr="disabled" wire:target="confirmarVinculo" @disabled($vinculoServicoId === '') class="rounded-md bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Vincular {{ $vinculoFamilia['quantidade'] === 1 ? 'nota' : 'notas' }}</button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif
    @if($perfilPronto && $origemServico)
        @php
            $camposFormulario = ['nome', 'codigo', 'descricao', 'codigo_tributacao_nacional', 'codigo_tributacao_municipal', 'nbs'];
            $errosGerais = collect($errors->getMessages())->except($camposFormulario)->flatten()->unique();
            $notasFamilia = (int) ($familiaServico['quantidade'] ?? 0);
            $descricoesFamilia = (int) ($familiaServico['descricoes'] ?? 0);
            $multiplos = $descricoesFamilia > 1;
            $notasSelecionadas = collect($familiaServico['revisao'] ?? [])->filter(fn ($d, $i) => isset($atribuicoes[$i]) && $atribuicoes[$i] !== '' && isset($servicosSugeridos[$atribuicoes[$i]]))->sum('quantidade');
            $municipaisNotas = $seletor['municipaisNotas'] ?? [];
            $nenhumMunicipalAceito = $municipaisNotas !== [] && ! collect($municipaisNotas)->contains('aceito', true);
        @endphp
        <x-nfse.modal-edicao :titulo="$multiplos ? 'Revisar serviços sugeridos' : 'Cadastrar serviço'" identificador="nfse-onboarding-servico" fechar="fecharServico" largura="max-w-3xl" :confirmar="true">
            <form id="nfse-onboarding-servico-form" wire:submit="confirmarServico" class="space-y-6">
                <section class="rounded-lg border border-blue-100 bg-blue-50 p-4 space-y-2">
                    <p class="text-sm font-semibold text-blue-950">
                        {{ $notasFamilia }} {{ $notasFamilia === 1 ? 'nota emitida' : 'notas emitidas' }} com os mesmos códigos fiscais{{ $descricoesFamilia > 1 ? ' e '.$descricoesFamilia.' descrições diferentes' : '' }}
                    </p>
                    <p class="text-sm text-blue-900">{{ $multiplos ? 'Distribua as descrições entre os serviços. Os códigos fiscais abaixo são comuns ao lote; a tributação de cada serviço será revisada separadamente.' : 'Todas passam a usar este serviço, e a tributação dele será sugerida com base nelas no próximo passo.' }}</p>
                    @if(!$multiplos && !empty($familiaServico['itens']))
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

                @if($multiplos)
                    <section class="space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <h3 class="font-semibold text-gray-900">Serviços a cadastrar ou vincular</h3>
                                <p class="text-sm text-gray-600">{{ $nomeSugeridoIa ? 'Sugestões da IA, separadas pelo serviço prestado.' : 'IA indisponível; sugestões pelas descrições originais. Una as equivalentes antes de cadastrar.' }}</p>
                            </div>
                            <button type="button" wire:click="adicionarServicoSugerido" wire:loading.attr="disabled" @disabled(count($servicosSugeridos) >= 12) class="ie-list-action">Adicionar serviço</button>
                        </div>
                        @foreach($servicosSugeridos as $indice => $item)
                            @php $notasItem = collect($familiaServico['revisao'])->filter(fn ($d, $i) => (string) ($atribuicoes[$i] ?? '') === (string) $indice)->sum('quantidade'); @endphp
                            <div wire:key="onboarding-sugestao-{{ $indice }}" class="rounded-md border border-gray-200 p-3 space-y-3">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <strong class="text-sm text-gray-900">{{ $notasItem }} {{ $notasItem === 1 ? 'nota' : 'notas' }}{{ !$notasItem ? ' · sem vínculo, não será cadastrado' : '' }}</strong>
                                    <button type="button" wire:click="descartarServicoSugerido({{ $indice }})" wire:loading.attr="disabled" class="ie-list-action ie-list-action-danger">Descartar sugestão</button>
                                </div>
                                @if($existentes->isNotEmpty())
                                    <label class="block text-sm">Cadastro
                                        <select wire:model.live="servicosSugeridos.{{ $indice }}.existente_id" class="mt-1 block w-full rounded-md border-gray-300">
                                            <option value="">Criar novo serviço</option>
                                            @foreach($existentes as $existente)
                                                <option value="{{ $existente->id }}">Vincular a {{ $existente->nome }} ({{ $existente->codigo }})</option>
                                            @endforeach
                                        </select>
                                    </label>
                                @endif
                                @if(empty($item['existente_id']))
                                    <label class="block text-sm">Nome do serviço
                                        <input type="text" wire:model.live.debounce.500ms="servicosSugeridos.{{ $indice }}.nome" maxlength="255" class="mt-1 block w-full rounded-md border-gray-300">
                                    </label>
                                    <label class="block text-sm">Descrição padrão na nota
                                        <textarea wire:model="servicosSugeridos.{{ $indice }}.descricao" rows="2" maxlength="2000" class="mt-1 block w-full rounded-md border-gray-300"></textarea>
                                    </label>
                                @elseif($existente = $existentes->firstWhere('id', (int) $item['existente_id']))
                                    <p class="text-sm text-gray-600">O cadastro de {{ $existente->nome }} será preservado. Apenas as notas selecionadas serão vinculadas.</p>
                                @else
                                    <p class="text-sm text-red-700">O cadastro selecionado não corresponde aos códigos fiscais atuais. Escolha outro ou crie um novo.</p>
                                    <button type="button" wire:click="$set('servicosSugeridos.{{ $indice }}.existente_id', '')" class="ie-list-action">Criar novo serviço</button>
                                @endif
                            </div>
                        @endforeach
                    </section>
                    <section class="space-y-3 border-t border-gray-200 pt-5">
                        <div>
                            <h3 class="font-semibold text-gray-900">Distribuição das notas</h3>
                            <p class="text-sm text-gray-600">Para unir serviços, escolha o mesmo cadastro para suas descrições. Para separar, adicione um cadastro e altere a seleção. Notas deixadas pendentes não serão vinculadas.</p>
                        </div>
                        <p class="text-sm font-medium text-gray-900">{{ $notasSelecionadas }} de {{ $notasFamilia }} notas selecionadas para vínculo.</p>
                        @if($descricoesFamilia > 40)
                            <p class="text-sm text-gray-600">A IA analisa as 40 descrições mais frequentes nesta revisão. As demais podem ser distribuídas manualmente ou revisadas em outro lote.</p>
                        @endif
                        @foreach($familiaServico['revisao'] as $i => $d)
                            <div wire:key="onboarding-descricao-{{ $i }}" class="rounded-md border border-gray-200 p-3 space-y-2">
                                <label for="onboarding-atribuicao-{{ $i }}" class="block text-sm break-words">{{ $d['texto'] }} <span class="text-gray-500">({{ $d['quantidade'] }} {{ $d['quantidade'] === 1 ? 'nota' : 'notas' }})</span></label>
                                <select id="onboarding-atribuicao-{{ $i }}" wire:model.live="atribuicoes.{{ $i }}" class="block w-full rounded-md border-gray-300">
                                    <option value="">Deixar pendente</option>
                                    @foreach($servicosSugeridos as $indice => $item)
                                        @php $existente = $existentes->firstWhere('id', (int) ($item['existente_id'] ?? 0)); @endphp
                                        <option value="{{ $indice }}">{{ $existente?->nome ?? ($item['nome'] ?: 'Novo serviço') }}</option>
                                    @endforeach
                                </select>
                            </div>
                        @endforeach
                    </section>
                @else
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
                @endif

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

                @if(!$multiplos)
                <section class="space-y-2 border-t border-gray-200 pt-5">
                    <label for="onboarding-servico-descricao" class="block font-semibold text-gray-900">Descrição padrão na nota</label>
                    <p class="text-xs text-gray-500">Texto que vem preenchido ao emitir. Veio da descrição mais usada nas notas; ajuste para servir aos próximos serviços.</p>
                    <textarea id="onboarding-servico-descricao" wire:model="servicoForm.descricao" rows="3" required class="block w-full rounded-md border-gray-300 @error('descricao') border-red-400 @enderror"></textarea>
                    @error('descricao')<p class="text-xs text-red-700">{{ $message }}</p>@enderror
                    @include('livewire.nfse.partials.referencia-descricao-servico')
                </section>
                @endif
            </form>
            <x-slot:rodape>
                <button type="button" wire:click="fecharServico" wire:confirm="Descartar alterações não salvas?" wire:loading.attr="disabled" wire:target="confirmarServico" class="rounded-md border border-gray-300 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50">Cancelar</button>
                <button type="submit" form="nfse-onboarding-servico-form" wire:loading.attr="disabled" wire:target="confirmarServico" @disabled($multiplos && !$notasSelecionadas) class="rounded-md bg-blue-600 px-4 py-2 text-sm font-medium text-white hover:bg-blue-700 disabled:opacity-60">
                    <span wire:loading.remove wire:target="confirmarServico">{{ $multiplos ? 'Confirmar serviços selecionados' : 'Cadastrar e configurar tributação' }}</span>
                    <span wire:loading wire:target="confirmarServico">Cadastrando…</span>
                </button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif
</div>
