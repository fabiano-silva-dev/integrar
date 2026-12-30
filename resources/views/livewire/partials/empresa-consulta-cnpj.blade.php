<div class="space-y-2">
    <label for="empresa-consulta-cnpj" class="block text-sm font-medium text-gray-700">CNPJ</label>
    <div class="flex flex-wrap items-center gap-2">
        <input id="empresa-consulta-cnpj" type="text" wire:model.blur="cnpj" @readonly($modo_edicao)
               @unless($modo_edicao) x-data x-init="$nextTick(() => $el.focus())" inputmode="numeric" wire:loading.attr="readonly" wire:target="consultarCadastro,salvar" @endunless
               placeholder="00.000.000/0000-00" class="h-10 w-full max-w-xs border border-gray-300 {{ $modo_edicao ? 'bg-gray-50 text-gray-700' : 'bg-white' }} px-3 text-sm rounded-md shadow-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500">
        @if(($modo_edicao && ($podeGerenciar ?? true)) || (! $modo_edicao && $cnpjConsultado === ''))
        <button type="button" wire:click="consultarCadastro" wire:loading.attr="disabled" wire:target="consultarCadastro,cnpj" class="h-10 px-4 rounded-lg bg-indigo-600 text-white text-sm font-semibold disabled:opacity-50">Buscar dados</button>
        @endif
    </div>
    @error('cnpj') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
    @if($modo_edicao && ($podeGerenciar ?? true))
    <p class="text-xs text-gray-500">A consulta preenche os campos vazios.</p>
    @endif
    <p wire:loading wire:target="consultarCadastro" role="status" class="text-sm text-indigo-600">Buscando dados cadastrais…</p>
    @if($consultaCadastroMensagem)
        <p role="status" class="text-sm text-gray-700 {{ $modo_edicao ? 'border border-gray-200 rounded-lg p-3' : '' }}">{{ $consultaCadastroMensagem }}</p>
    @endif
</div>
