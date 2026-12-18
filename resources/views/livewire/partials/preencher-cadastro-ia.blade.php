<div class="border border-gray-300 rounded-md bg-gray-50 p-3 space-y-2 {{ $classes ?? '' }}">
    <label class="block text-sm font-medium text-gray-700">
        {{ ($somenteEndereco ?? false) ? 'Cole os dados do endereço' : 'Cole os dados completos do cadastro' }}
        <textarea wire:model="textoCadastroIa" rows="3" maxlength="4000" class="mt-1 block w-full rounded-md border-gray-300 text-sm" placeholder="{{ ($somenteEndereco ?? false) ? 'Rua, número, complemento, bairro, cidade/UF e CEP' : 'Nome ou razão social, CPF/CNPJ, endereço, telefone, e-mail...' }}"></textarea>
    </label>
    <p class="text-xs text-gray-500">O texto será enviado ao provedor de IA configurado. Cole somente os dados cadastrais necessários.</p>
    <div class="flex flex-wrap items-center gap-2">
        <button type="button" wire:click="preencherCadastroIa" wire:loading.attr="disabled" class="bg-indigo-600 text-white rounded-md px-3 py-2 text-sm disabled:opacity-50">
            <span wire:loading.remove wire:target="preencherCadastroIa">Preencher com IA</span>
            <span wire:loading wire:target="preencherCadastroIa">Interpretando dados...</span>
        </button>
    </div>
    @error('textoCadastroIa') <p role="alert" class="text-sm text-red-700">{{ $message }}</p> @enderror
    @if($mensagemCadastroIa)
        <p role="status" class="text-sm text-gray-700">{{ $mensagemCadastroIa }}</p>
    @endif
</div>
