@include('livewire.partials.preencher-cadastro-ia', ['classes' => 'md:col-span-3'])
<label class="block text-sm">CPF/CNPJ <span class="text-red-500">*</span>
    <span class="mt-1 flex">
        <input type="text" x-mask:dynamic="$input.replace(/\D/g, '').length > 11 ? '99.999.999/9999-99' : '999.999.999-99'" wire:model.blur="form.documento" inputmode="numeric" maxlength="18" required autocomplete="off" class="min-w-0 flex-1 rounded-l-md rounded-r-none border-gray-300">
        <button type="button" wire:click="consultarDocumento" wire:loading.attr="disabled" wire:target="consultarDocumento" class="inline-flex shrink-0 items-center justify-center rounded-r-md border border-l-0 border-green-200 bg-green-50 px-3 text-green-700 hover:bg-green-100 disabled:opacity-50" aria-label="Buscar dados do CPF ou CNPJ">
            <svg class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8 4a4 4 0 100 8 4 4 0 000-8zM2 8a6 6 0 1110.89 3.476l4.817 4.817a1 1 0 01-1.414 1.414l-4.816-4.816A6 6 0 012 8z" clip-rule="evenodd" /></svg>
        </button>
    </span>
    <span wire:loading wire:target="consultarDocumento" class="text-xs text-gray-500">Buscando cadastro…</span>
</label>
<label class="block text-sm">Nome / Razão social
    <input type="text" wire:model="form.nome" maxlength="255" required class="w-full rounded-md border-gray-300">
</label>
<label class="block text-sm">E-mail
    <input type="email" wire:model.blur="form.email" maxlength="255" class="w-full rounded-md border-gray-300">
</label>
<label class="block text-sm">Telefone
    <input type="text" wire:model.live.debounce.200ms="form.telefone" inputmode="numeric" maxlength="15" autocomplete="off" class="w-full rounded-md border-gray-300">
</label>
<label class="block text-sm">CEP
    <input type="text" wire:model.live.debounce.400ms="form.cep" inputmode="numeric" maxlength="9" autocomplete="postal-code" class="w-full rounded-md border-gray-300">
    <span wire:loading wire:target="form.cep" class="text-xs text-gray-500">Consultando CEP…</span>
</label>
<label class="block text-sm">Logradouro
    <input type="text" wire:model="form.logradouro" maxlength="255" class="w-full rounded-md border-gray-300">
</label>
<label class="block text-sm">Número
    <input type="text" wire:model="form.numero" maxlength="30" class="w-full rounded-md border-gray-300">
</label>
<label class="block text-sm">Complemento
    <input type="text" wire:model="form.complemento" maxlength="255" class="w-full rounded-md border-gray-300">
</label>
<label class="block text-sm">Bairro
    <input type="text" wire:model="form.bairro" maxlength="255" class="w-full rounded-md border-gray-300">
</label>
@php $chaveMunicipio = 'municipio-tomador-'.($editandoId ?? 'novo').'-'.preg_replace('/\D/', '', (string) ($form['cep'] ?? '')).'-'.$revisaoCadastroIa; @endphp
<div wire:key="{{ $chaveMunicipio }}" class="block text-sm">
    <livewire:nfse.seletor-municipio wire:model="form.codigo_municipio_ibge" rotulo="Município" :key="$chaveMunicipio" />
</div>
<label class="block text-sm">UF
    <input type="text" wire:model="form.uf" maxlength="2" readonly tabindex="-1" class="w-full rounded-md border-gray-300 bg-gray-50">
</label>
<label class="flex items-center gap-2 text-sm md:col-span-3">
    <input type="checkbox" wire:model.live="retemIssqn"> Retenção de ISSQN
</label>
@if($retemIssqn)
    <label class="block text-sm">Inscrição municipal
        <input type="text" wire:model="form.inscricao_municipal" maxlength="50" class="w-full rounded-md border-gray-300">
    </label>
@endif
<label class="block text-sm">
    <span class="inline-flex items-center gap-1">Código externo
        <button type="button" class="inline-flex h-4 w-4 items-center justify-center rounded-full border border-gray-300 text-xs text-gray-600" title="Código do tomador no seu controle ou na planilha. Serve para localizar o cadastro quando a identificação não é o CPF ou o CNPJ." aria-label="O que é o código externo">?</button>
    </span>
    <input type="text" wire:model="form.codigo_externo" maxlength="100" class="w-full rounded-md border-gray-300">
</label>
