<div>
    <label class="text-sm">Município da prestação
        <input type="search" wire:model.live.debounce.300ms="busca" autocomplete="off" placeholder="Nome do município" class="block w-full rounded-md border-gray-300">
    </label>
    @if($resultados)
        <div class="mt-1 max-h-72 overflow-y-auto rounded-md border border-gray-200 bg-white">
            @foreach($resultados as $municipio)
                <button type="button" wire:key="municipio-{{ $municipio['codigo'] }}" wire:click="escolher('{{ $municipio['codigo'] }}')" class="block w-full px-3 py-2 text-left text-sm hover:bg-gray-50">{{ $municipio['nome'] }}/{{ $municipio['uf'] }}</button>
            @endforeach
        </div>
    @elseif(mb_strlen(trim($busca)) >= 2 && $codigo === '')
        <p class="mt-1 text-sm text-gray-600">Nenhum município encontrado.</p>
    @endif
</div>
