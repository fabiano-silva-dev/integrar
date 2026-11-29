@php
    $campo = 'mt-1 block w-full h-10 px-3 text-sm border border-gray-300 bg-white rounded-md shadow-sm focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500';
@endphp
<div class="border-t border-gray-200 pt-4 space-y-4">
    <h3 class="font-semibold text-gray-900">Endereço e contato</h3>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-x-4 gap-y-4">
        <div class="lg:col-span-2">
            <label class="block text-sm font-medium text-gray-700">CEP</label>
            <input type="text" wire:model="cep" class="{{ $campo }}">
            @error('cep') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
        <div class="sm:col-span-2 lg:col-span-5">
            <label class="block text-sm font-medium text-gray-700">Logradouro</label>
            <input type="text" wire:model="logradouro" class="{{ $campo }}">
            @error('logradouro') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
        <div class="lg:col-span-2">
            <label class="block text-sm font-medium text-gray-700">Número</label>
            <input type="text" wire:model="numero" class="{{ $campo }}">
            @error('numero') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
        <div class="lg:col-span-3">
            <label class="block text-sm font-medium text-gray-700">Complemento</label>
            <input type="text" wire:model="complemento" class="{{ $campo }}">
            @error('complemento') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
        <div class="lg:col-span-4">
            <label class="block text-sm font-medium text-gray-700">Bairro</label>
            <input type="text" wire:model="bairro" class="{{ $campo }}">
            @error('bairro') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
        <div class="lg:col-span-5">
            <label class="block text-sm font-medium text-gray-700">E-mail</label>
            <input type="email" wire:model="email" class="{{ $campo }}">
            @error('email') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
        <div class="lg:col-span-3">
            <label class="block text-sm font-medium text-gray-700">Telefone</label>
            <input type="text" wire:model="telefone" class="{{ $campo }}">
            @error('telefone') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
    </div>
    <h3 class="font-semibold text-gray-900">Informações fiscais</h3>
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-12 gap-x-4 gap-y-4">
        <div class="lg:col-span-3">
            <label class="block text-sm font-medium text-gray-700">Situação cadastral</label>
            <input type="text" wire:model="situacao_cadastral" class="{{ $campo }}">
            @error('situacao_cadastral') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
        <div class="lg:col-span-2">
            <label class="block text-sm font-medium text-gray-700">CNAE principal</label>
            <input type="text" wire:model="cnae_principal" class="{{ $campo }}">
            @error('cnae_principal') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
        <div class="sm:col-span-2 lg:col-span-4">
            <label class="block text-sm font-medium text-gray-700">Descrição do CNAE</label>
            <input type="text" wire:model="descricao_cnae" class="{{ $campo }}">
            @error('descricao_cnae') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
        <div class="lg:col-span-3">
            <label class="block text-sm font-medium text-gray-700">Enquadramento cadastral</label>
            <input type="text" wire:model="enquadramento_cadastral" class="{{ $campo }}">
            @error('enquadramento_cadastral') <span class="text-red-500 text-sm">{{ $message }}</span> @enderror
        </div>
    </div>
</div>
