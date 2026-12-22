<div class="space-y-2">
    <label class="block text-sm font-medium text-gray-700">{{ ($contextoNfse ?? false) && ! $modo_edicao ? 'CNPJ ou CPF' : 'CNPJ' }}</label>
    <div class="flex flex-wrap items-center gap-2">
        <input type="text" wire:model.blur="cnpj" @readonly($modo_edicao) placeholder="{{ ($contextoNfse ?? false) && ! $modo_edicao ? 'CNPJ ou CPF' : '00.000.000/0000-00' }}" class="h-10 w-full max-w-xs border border-gray-300 {{ $modo_edicao ? 'bg-gray-50 text-gray-700' : 'bg-white' }} px-3 text-sm rounded-md shadow-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500">
        @if($podeGerenciar ?? true)
        <button type="button" wire:click="consultarCadastro" wire:loading.attr="disabled" wire:target="consultarCadastro,cnpj" class="h-10 px-4 rounded-lg bg-indigo-600 text-white text-sm font-semibold disabled:opacity-50">{{ ($contextoNfse ?? false) && ! $modo_edicao ? 'Consultar cadastro' : 'Consultar CNPJ' }}</button>
        @endif
    </div>
    @error('cnpj') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
    @if($podeGerenciar ?? true)
    <p class="text-xs text-gray-500">Usa o certificado do escritório ou da empresa nas consultas estaduais disponíveis. Preenche apenas os campos vazios.{{ $modo_edicao ? ' O CNPJ não pode ser alterado depois do cadastro.' : ' Ao trocar o CNPJ de um novo cadastro, confira novamente os dados.' }}</p>
    @endif
    <p wire:loading wire:target="consultarCadastro,cnpj" class="text-sm text-indigo-600">Buscando dados cadastrais...</p>
    @if($consultaCadastroMensagem)
        <p class="text-sm text-gray-700 border border-gray-200 rounded-lg p-3">{{ $consultaCadastroMensagem }} Confira os dados antes de salvar.</p>
    @endif
</div>