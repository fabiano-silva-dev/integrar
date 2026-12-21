<label class="block text-sm">Código interno
    <input type="text" wire:model="form.codigo" required class="w-full rounded-md border-gray-300">
</label>
<label class="block text-sm md:col-span-2">Nome do serviço
    <input type="text" wire:model="form.nome" required class="w-full rounded-md border-gray-300">
</label>
<div class="md:col-span-3">
    <label class="block text-sm">Descrição padrão
        <textarea wire:model="form.descricao" rows="3" required class="w-full rounded-md border-gray-300"></textarea>
    </label>
    @include('livewire.nfse.partials.referencia-descricao-servico')
</div>
<label class="block text-sm">Valor padrão (R$)
    <x-nfse.input-moeda wire:model="form.valor_padrao" class="w-full rounded-md border-gray-300" />
</label>
<div class="md:col-span-3 border-t border-gray-200 pt-4 space-y-4">
    <h3 class="font-semibold text-gray-800">Serviço prestado</h3>
    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
        <label class="block text-sm">País
            <input type="text" value="{{ $paisEmitente }}" readonly tabindex="-1" class="w-full rounded-md border-gray-300 bg-gray-50">
        </label>
        <label class="block text-sm">Município
            <input type="text" value="{{ $localEmitente }}" readonly tabindex="-1" class="w-full rounded-md border-gray-300 bg-gray-50">
        </label>
    </div>
    @foreach ([
        'codigo_tributacao_nacional' => 'Código de Tributação Nacional',
        'codigo_tributacao_municipal' => 'Código de Tributação Municipal',
        'nbs' => 'Item da NBS correspondente ao serviço prestado',
    ] as $campo => $rotulo)
        @include('livewire.nfse.partials.seletor-codigo-servico')
    @endforeach
</div>
