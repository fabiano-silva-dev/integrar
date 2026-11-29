<div class="relative" x-data="{ aberto: false }" @click.outside="aberto = false">
    <p class="text-sm">{{ $rotulo }}</p>
    <input type="search" wire:model.live.debounce.300ms="busca" @focus="aberto = true" @input="aberto = true" placeholder="Nome do município" autocomplete="off" role="combobox" aria-label="{{ $rotulo }}" class="w-full rounded-md border-gray-300 shadow-sm">
    @if($opcoes !== [])
        <ul x-show="aberto" x-cloak class="absolute z-20 mt-1 max-h-56 w-full overflow-auto rounded-md border border-gray-200 bg-white py-1 shadow-lg">
            @foreach($opcoes as $municipio)
                <li wire:key="municipio-{{ $municipio['valor'] }}">
                    <button type="button" wire:click="escolher('{{ $municipio['valor'] }}')" @click="aberto = false" class="flex w-full px-3 py-2 text-left text-sm text-gray-900 hover:bg-indigo-50">{{ $municipio['titulo'] }}</button>
                </li>
            @endforeach
        </ul>
    @elseif($codigo === '' && mb_strlen(trim($busca)) >= 2)
        <p x-show="aberto" x-cloak class="absolute z-20 mt-1 w-full rounded-md border border-gray-200 bg-white px-3 py-2 text-sm text-gray-500 shadow-lg">Nenhum município encontrado.</p>
    @endif
</div>
