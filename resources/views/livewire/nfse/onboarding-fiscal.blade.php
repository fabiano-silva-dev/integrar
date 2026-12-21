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
                @if($grupos->isNotEmpty())
                    <h2 class="font-semibold">Serviços encontrados nas notas</h2>
                    @foreach($grupos as $grupo)
                        @if($nota = $origens->get($grupo->origem))
                            <div wire:key="grupo-{{ $grupo->origem }}" class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-gray-200 p-3">
                                <div class="max-w-2xl"><strong>{{ data_get($nota->nfse_evidencia, 'servico.codigo_tributacao_nacional') }}</strong><p class="text-sm text-gray-700 break-words">{{ \Illuminate\Support\Str::limit(data_get($nota->nfse_evidencia, 'servico.descricao', ''), 180) }}</p></div>
                                <button type="button" wire:click="abrirServico({{ $grupo->origem }})" wire:loading.attr="disabled" class="bg-blue-600 text-white rounded-md px-3 py-2 text-sm">Revisar sugestão</button>
                            </div>
                        @endif
                    @endforeach
                    {{ $grupos->links() }}
                    <p wire:loading wire:target="abrirServico" class="text-sm text-gray-600">Preparando sugestão de serviço…</p>
                @endif
                @if($pendentes->isEmpty() && $grupos->isEmpty())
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
                <p class="text-sm text-gray-600">{{ $nomeSugeridoIa ? 'Nome sugerido pela IA a partir do código oficial.' : 'Dados encontrados nas notas.' }} Confira antes de cadastrar.</p>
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
