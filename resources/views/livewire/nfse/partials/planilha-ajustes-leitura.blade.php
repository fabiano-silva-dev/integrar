<div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mt-2">
    <label class="block text-sm">Linha do cabeçalho
        <input type="number" min="1" max="20" wire:model="config.cabecalho" class="w-full rounded-md border-gray-300">
    </label>
    @if($tipoArquivo === 'csv')
        <label class="block text-sm">Separador das colunas
            <select wire:model="config.delimitador" class="w-full rounded-md border-gray-300">
                <option value="ponto_virgula">Ponto e vírgula</option><option value="virgula">Vírgula</option><option value="tab">Tabulação</option>
            </select>
        </label>
    @endif
    <div class="flex flex-wrap items-end gap-2">
        <button type="button" wire:click="lerCabecalho" wire:loading.attr="disabled" class="border border-gray-300 bg-white rounded-md px-3 py-2 text-sm">Ler de novo</button>
        <button type="button" wire:click="detectarColunas" wire:loading.attr="disabled" class="text-blue-700 text-sm px-2 py-2">Reconhecer automaticamente</button>
    </div>
</div>
<p class="text-xs text-gray-600 mt-2">Ler a planilha de novo descarta os ajustes feitos nas linhas.</p>
