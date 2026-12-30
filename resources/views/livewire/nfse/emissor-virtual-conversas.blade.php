@php
    $mascarar = fn ($n) => \App\Services\EmissorVirtual\NumeroWhatsapp::mascarar($n);
    $textoDe = fn ($m) => \App\Services\EmissorVirtual\ConversasEmissorVirtual::texto($m);
@endphp
<div class="max-w-6xl mx-auto p-4 sm:p-6">
    <div class="bg-white rounded-lg shadow-md p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold">Emissor Virtual · conversas</h1>
            <a href="{{ route('nfse.emissor-virtual') }}" class="ie-list-action">Solicitações</a>
        </div>
        <p class="text-gray-600 mt-2">Tudo o que os números autorizados escreveram e o que o Emissor Virtual respondeu, inclusive conversas que não viraram pedido de nota. O texto fica disponível por {{ $retencaoDias }} dias.</p>
        @if($restrito)
            <p class="mt-3 rounded-md bg-gray-50 p-3 text-sm text-gray-700">Você vê as mensagens das empresas a que tem acesso. As que não têm empresa identificada aparecem só para quem acessa todas as empresas do escritório.</p>
        @endif

        <div class="mt-5 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
            <label class="block text-sm">Mostrar
                <select wire:model.live="filtroTipo" class="mt-1 w-full rounded-md border-gray-300">
                    <option value="">Todas as conversas</option>
                    @foreach(\App\Services\EmissorVirtual\ConversasEmissorVirtual::FILTROS as $valor => $rotulo)
                        <option value="{{ $valor }}">{{ $rotulo }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block text-sm">Empresa
                <select wire:model.live="filtroEmpresa" class="mt-1 w-full rounded-md border-gray-300">
                    <option value="">Todas</option>
                    @foreach($empresas as $empresa)
                        <option value="{{ $empresa->id }}">{{ $empresa->razao_social ?: $empresa->nome }}</option>
                    @endforeach
                </select>
            </label>
            <label class="block text-sm">Período
                <select wire:model.live="filtroDias" class="mt-1 w-full rounded-md border-gray-300">
                    <option value="7">Últimos 7 dias</option>
                    <option value="30">Últimos 30 dias</option>
                    <option value="90">Últimos 90 dias</option>
                </select>
            </label>
            <label class="block text-sm">Solicitante
                <input type="search" wire:model.live.debounce.500ms="filtroSolicitante" placeholder="Nome ou 4 últimos dígitos" class="mt-1 w-full rounded-md border-gray-300">
            </label>
        </div>

        <div class="relative mt-3 overflow-x-auto" wire:loading.class="opacity-60">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 text-left"><tr><th class="p-3">Última mensagem</th><th class="p-3">Solicitante</th><th class="p-3">Empresa</th><th class="p-3">Conteúdo</th><th class="p-3">Mensagens</th><th class="p-3">Situação</th><th class="p-3"><span class="sr-only">Ações</span></th></tr></thead>
                <tbody>
                    @forelse($conversas as $c)
                        @php($quem = $identificacao[$c->remetente_numero])
                        <tr wire:key="ev-conv-{{ $c->ultima_id }}" class="border-t align-top">
                            <td class="p-3 whitespace-nowrap">{{ $c->ultima->created_at->format('d/m/Y H:i') }}</td>
                            <td class="p-3">{{ $quem['nome'] ?: 'Sem nome cadastrado' }}<span class="block text-xs text-gray-600 whitespace-nowrap">{{ $mascarar($c->remetente_numero) }}</span></td>
                            <td class="p-3">{{ $quem['empresas'][0] ?? '—' }}@if(count($quem['empresas']) > 1)<span class="block text-xs text-gray-600" title="{{ implode(', ', $quem['empresas']) }}">e mais {{ count($quem['empresas']) - 1 }}</span>@endif</td>
                            <td class="p-3 min-w-[14rem] break-words"><span class="text-gray-600">{{ $c->ultima->direcao === 'entrada' ? 'Solicitante:' : 'Emissor Virtual:' }}</span> {{ \Illuminate\Support\Str::limit($textoDe($c->ultima), 90) }}</td>
                            <td class="p-3">{{ $c->total }}</td>
                            <td class="p-3">
                                @if($emAtendimento->has($c->remetente_numero))<span class="block text-amber-900">Em atendimento pela equipe</span>@endif
                                @if($c->nao_entendidas)<span class="block text-amber-900">{{ $c->nao_entendidas }} não {{ $c->nao_entendidas == 1 ? 'entendida' : 'entendidas' }}</span>@endif
                                @if($c->falhas > 0)<span class="block text-red-700">{{ $c->falhas }} com falha</span>@endif
                                @if(! $emAtendimento->has($c->remetente_numero) && ! $c->nao_entendidas && ! ($c->falhas > 0))<span class="text-gray-600">Sem ocorrências</span>@endif
                            </td>
                            <td class="p-3"><button type="button" wire:click="abrirConversa({{ $c->ultima_id }})" class="ie-list-action whitespace-nowrap">Ver conversa</button></td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-4 text-gray-600">Nenhuma conversa encontrada com esses filtros.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-3">{{ $conversas->links() }}</div>
    </div>

    @if($conversa)
        @php($quem = $identificacao[$conversa['numero']])
        @php($dia = null)
        @php($pedidosMostrados = [])
        <x-nfse.modal-edicao :titulo="'Conversa com '.($quem['nome'] ?: $mascarar($conversa['numero']))" identificador="ev-conversa" fechar="fecharConversa" largura="max-w-3xl">
            <p x-ref="inicioConversa" tabindex="-1" class="text-sm text-gray-700 focus:outline-none">{{ $mascarar($conversa['numero']) }}@if($quem['empresas']) · {{ implode(', ', $quem['empresas']) }}@endif</p>
            <p class="text-xs text-gray-600">O que a equipe responde direto pelo WhatsApp do escritório não é gravado e não aparece aqui.</p>
            @if($conversa['ha_anteriores'])
                {{-- O botão some no fim da conversa: o foco passa antes para o início, para o Esc continuar valendo. --}}
                <div class="text-center"><button type="button" wire:click="carregarAnteriores" wire:loading.attr="disabled" x-on:click="$refs.inicioConversa.focus()" class="ie-list-action">Carregar mensagens anteriores</button></div>
            @endif
            @foreach($conversa['mensagens'] as $m)
                @if($dia !== $m->created_at->format('d/m/Y'))
                    @php($dia = $m->created_at->format('d/m/Y'))
                    <p wire:key="ev-dia-{{ $dia }}" class="text-center text-xs font-semibold text-gray-600 pt-2">{{ $dia }}</p>
                @endif
                @php($pedido = $m->solicitacao_id ? $conversa['solicitacoes']->get($m->solicitacao_id) : null)
                @if($pedido && ! in_array($pedido->id, $pedidosMostrados, true))
                    @php($pedidosMostrados[] = $pedido->id)
                    <div wire:key="ev-conv-ped-{{ $pedido->id }}" class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-gray-200 px-3 py-2 text-sm">
                        <span>Pedido de nota · {{ $pedido->rotuloEstado() }}@if($pedido->resumo) · {{ $pedido->resumo['tomador'] ?? '' }} · R$ {{ number_format((float) ($pedido->resumo['valor'] ?? 0), 2, ',', '.') }}@endif</span>
                        <a href="{{ route('nfse.emissor-virtual', ['solicitacao' => $pedido->id]) }}" target="_blank" rel="noopener" class="ie-list-action">Abrir pedido<span class="sr-only"> em nova aba</span></a>
                    </div>
                @endif
                <div wire:key="ev-conv-msg-{{ $m->id }}" class="rounded-lg p-3 text-sm {{ $m->direcao === 'entrada' ? 'bg-green-50 mr-8' : 'bg-blue-50 ml-8' }}">
                    <p class="text-xs text-gray-600">{{ $m->created_at->format('H:i') }} · {{ $m->direcao === 'entrada' ? 'Solicitante' : 'Emissor Virtual' }}
                        @if($m->status === 'falha')<span class="font-semibold text-red-700">· {{ $m->direcao === 'entrada' ? 'falha ao processar' : 'não entregue' }}</span>@endif
                        @if($conversa['nao_entendidas']->contains($m->id))<span class="font-semibold text-amber-900">· não entendida</span>@endif
                    </p>
                    <p class="whitespace-pre-line break-words">{{ $textoDe($m) }}</p>
                </div>
            @endforeach
            <div wire:key="ev-conv-fim-{{ $conversaId }}" x-data x-init="$nextTick(() => $el.scrollIntoView({ block: 'end' }))"></div>
            <x-slot:rodape>
                <button type="button" wire:click="fecharConversa" class="ie-list-action">Fechar</button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif
</div>
