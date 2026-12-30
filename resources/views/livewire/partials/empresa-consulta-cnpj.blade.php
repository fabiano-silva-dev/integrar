<div class="space-y-2">
    <label for="empresa-consulta-cnpj" class="block text-sm font-medium text-gray-700">CNPJ</label>
    <div class="flex flex-wrap items-center gap-2">
        <input id="empresa-consulta-cnpj" type="text" wire:model="cnpj" @readonly($modo_edicao || $cnpjConsultado !== '')
               @if(! $modo_edicao && $cnpjConsultado === '') x-data x-init="$nextTick(() => $el.focus())" inputmode="numeric" @endif
               placeholder="00.000.000/0000-00" class="h-10 w-full max-w-xs border border-gray-300 {{ $modo_edicao || $cnpjConsultado !== '' ? 'bg-gray-50 text-gray-700' : 'bg-white' }} px-3 text-sm rounded-md shadow-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500">
        @if(($modo_edicao && ($podeGerenciar ?? true)) || (! $modo_edicao && $cnpjConsultado === ''))
            <button @if($modo_edicao) type="button" wire:click="consultarCadastro" @else type="submit" @endif
                    wire:loading.attr="disabled" wire:target="consultarCadastro" class="h-10 px-4 rounded-lg bg-indigo-600 text-white text-sm font-semibold disabled:opacity-50">Buscar dados</button>
        @elseif(! $modo_edicao)
            <button type="button" wire:click="trocarCnpjDoCadastro" wire:loading.attr="disabled"
                    class="h-10 px-4 rounded-lg border border-indigo-200 text-indigo-700 text-sm font-semibold disabled:opacity-50">Trocar CNPJ</button>
        @endif
    </div>
    @error('cnpj') <p role="alert" class="text-red-500 text-sm">{{ $message }}</p> @enderror
    @if($modo_edicao && ($podeGerenciar ?? true))
    <p class="text-xs text-gray-500">A consulta preenche os campos vazios.</p>
    @endif
    <p wire:loading wire:target="consultarCadastro" role="status" class="text-sm text-indigo-600">Buscando dados cadastrais…</p>
    @if($consultaCadastroMensagem)
        <p role="status" class="text-sm text-gray-700 {{ $modo_edicao ? 'border border-gray-200 rounded-lg p-3' : '' }}">{{ $consultaCadastroMensagem }}</p>
    @endif
</div>
