@props([
    'selecionado' => false,
    'rotulo' => '',
    'buscaModel' => '',
    'buscaValor' => '',
    'resultados' => [],
    'selecionarMethod' => '',
    'limparMethod' => '',
    'placeholder' => 'Digite para buscar',
    'vazio' => 'Nenhum resultado.',
    'semResultados' => false,
    'novoMethod' => '',
    'novoRotulo' => 'Cadastrar novo',
    'fechar' => true,
    'bloqueado' => false,
    'largo' => false,
])

<div class="relative" x-data="{
    aberto: false,
    mover(direcao) {
        this.aberto = true
        this.$nextTick(() => {
            const opcoes = Array.from(this.$refs.lista?.querySelectorAll('button') || [])
            if (!opcoes.length) return
            const atual = opcoes.indexOf(document.activeElement)
            const proxima = atual < 0 ? (direcao > 0 ? 0 : opcoes.length - 1) : (atual + direcao + opcoes.length) % opcoes.length
            opcoes[proxima].focus()
        })
    }
}" @click.outside="aberto = false" @keydown.arrow-down.prevent="mover(1)" @keydown.arrow-up.prevent="mover(-1)" @keydown.escape.stop.prevent="aberto = false; $refs.busca?.focus()">
    @if($selecionado || $bloqueado)
        <div class="flex min-h-[42px] items-center {{ $largo ? 'w-full rounded-md border border-gray-300 bg-white px-3' : '' }}">
            <span class="{{ $largo ? 'flex min-w-0 flex-1 items-center gap-1 text-sm text-gray-900' : 'inline-flex max-w-full items-center gap-1 rounded-full border border-indigo-200 bg-indigo-50 py-1 pl-3 '.($bloqueado || $limparMethod === '' ? 'pr-3' : 'pr-1').' text-sm font-medium text-indigo-900' }}">
                <span class="{{ $largo ? 'min-w-0 flex-1' : 'truncate' }}" title="{{ $rotulo }}">{{ $rotulo !== '' ? $rotulo : 'Selecione' }}</span>
                @if(! $bloqueado && $limparMethod !== '')
                    <button type="button" wire:click="{{ $limparMethod }}" class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-full text-indigo-600 hover:bg-indigo-200 hover:text-indigo-900" aria-label="Limpar seleção">
                        <svg class="h-4 w-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M4.293 4.293a1 1 0 011.414 0L10 8.586l4.293-4.293a1 1 0 111.414 1.414L11.414 10l4.293 4.293a1 1 0 01-1.414 1.414L10 11.414l-4.293 4.293a1 1 0 01-1.414-1.414L8.586 10 4.293 5.707a1 1 0 010-1.414z" clip-rule="evenodd" /></svg>
                    </button>
                @endif
            </span>
        </div>
    @else
        <input x-ref="busca" :aria-expanded="aberto" aria-autocomplete="list" aria-label="{{ $placeholder }}" type="search" wire:model.live.debounce.250ms="{{ $buscaModel }}" @focus="aberto = true" @input="aberto = true" placeholder="{{ $placeholder }}" autocomplete="off" role="combobox" class="w-full rounded-md border-gray-300 shadow-sm">
        @if(count($resultados) > 0)
            <ul x-ref="lista" role="listbox" x-show="aberto" x-cloak class="absolute z-20 mt-1 max-h-56 w-full overflow-auto rounded-md border border-gray-200 bg-white py-1 shadow-lg">
                @foreach($resultados as $item)
                    <li wire:key="opcao-{{ $buscaModel }}-{{ $item['valor'] }}">
                        <button type="button" wire:click="{{ $selecionarMethod }}('{{ $item['valor'] }}')" @click="aberto = {{ $fechar ? 'false' : 'true' }}" class="flex w-full flex-col px-3 py-2 text-left hover:bg-indigo-50">
                            <span class="text-sm font-medium text-gray-900">{{ $item['titulo'] }}</span>
                            @if(($item['detalhe'] ?? '') !== '')<span class="text-xs text-gray-500">{{ $item['detalhe'] }}</span>@endif
                        </button>
                    </li>
                @endforeach
            </ul>
        @elseif($semResultados)
            <div x-ref="lista" x-show="aberto" x-cloak class="absolute z-20 mt-1 flex w-full flex-wrap items-center justify-between gap-2 rounded-md border border-gray-200 bg-white px-3 py-2 text-sm text-gray-500 shadow-lg">
                <p role="status">{{ $vazio }}</p>
                @if($novoMethod !== '')
                    <button type="button" wire:click="{{ $novoMethod }}" wire:loading.attr="disabled" class="ie-list-action ie-list-action-primary"><span aria-hidden="true">+</span> {{ $novoRotulo }}</button>
                @endif
            </div>
        @endif
    @endif
</div>
