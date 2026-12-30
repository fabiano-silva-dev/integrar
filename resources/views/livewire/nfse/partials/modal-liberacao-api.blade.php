{{-- Liberação da emissão pela API: andamento enquanto consulta a SEFIN e resultado final. --}}
@php
    $spinnerLiberacao = '<svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>';
    $situacaoLiberacao = $liberacao['situacao'] ?? null;
    $podeInformarNumero = app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurar();
@endphp

<div wire:loading.flex wire:target="liberarApi" class="fixed inset-0 z-50 items-center justify-center bg-gray-900/50 p-4" role="dialog" aria-modal="true" aria-labelledby="titulo-liberando-api">
    <div class="w-full max-w-lg overflow-hidden rounded-xl bg-white shadow-2xl">
        <div class="border-b border-gray-100 px-6 py-4">
            <h2 id="titulo-liberando-api" class="text-lg font-semibold text-gray-900">Liberando a emissão pela API</h2>
            <p class="text-sm text-gray-500">{{ $empresa->razao_social ?: $empresa->nome }} · {{ $empresa->cnpj }}</p>
        </div>
        <div class="space-y-4 px-6 py-5 text-sm">
            <ol class="space-y-3" aria-label="Andamento da liberação">
                <li class="flex items-center gap-3 text-gray-700"><span class="flex h-6 w-6 items-center justify-center rounded-full bg-emerald-100 text-emerald-700" aria-hidden="true">✓</span>Acesso da empresa salvo</li>
                <li class="flex items-center gap-3 font-medium text-gray-900"><span class="flex h-6 w-6 items-center justify-center rounded-full bg-blue-100 text-blue-700">{!! $spinnerLiberacao !!}</span>Consultando na SEFIN a última DPS usada por este CNPJ</li>
                <li class="flex items-center gap-3 text-gray-400"><span class="flex h-6 w-6 items-center justify-center rounded-full border border-gray-300" aria-hidden="true"></span>Liberação da emissão</li>
            </ol>
            <p role="status" aria-live="polite" class="rounded-lg bg-gray-50 p-3 text-gray-600">Pode levar alguns segundos. Nenhuma nota é emitida agora.</p>
        </div>
    </div>
</div>

@if($situacaoLiberacao)
    <div wire:key="modal-liberacao-api-{{ $situacaoLiberacao }}" wire:loading.remove wire:target="liberarApi"
         class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/50 p-4"
         role="dialog" aria-modal="true" aria-labelledby="titulo-liberacao-api" wire:keydown.escape="fecharLiberacao">
        <div x-data x-init="$nextTick(() => $el.querySelector('[data-foco]')?.focus())" class="flex max-h-[90vh] w-full max-w-lg flex-col overflow-hidden rounded-xl bg-white shadow-2xl">
            <div class="flex items-start justify-between gap-3 border-b border-gray-100 px-6 py-4">
                <div>
                    <h2 id="titulo-liberacao-api" class="text-lg font-semibold text-gray-900">{{ match ($situacaoLiberacao) {
                        'liberada' => 'Emissão pela API liberada',
                        'sem_resposta' => 'Numeração não confirmada pela SEFIN',
                        default => 'Emissão pela API não liberada',
                    } }}</h2>
                    <p class="text-sm text-gray-500">{{ $empresa->razao_social ?: $empresa->nome }} · {{ $empresa->cnpj }}</p>
                </div>
                <button type="button" wire:click="fecharLiberacao" class="text-xl leading-none text-gray-400 hover:text-gray-600" aria-label="Fechar">&times;</button>
            </div>

            <div class="space-y-4 overflow-y-auto px-6 py-5 text-sm">
                @if($situacaoLiberacao === 'liberada')
                    <div role="status" class="flex items-start gap-3 rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-emerald-900">
                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-white" aria-hidden="true">✓</span>
                        <div>
                            <p class="font-semibold">Pronta para emitir pela API</p>
                            <p class="mt-1">{{ $liberacao['ultimo'] === 0 ? 'A SEFIN não registra nenhuma DPS na série '.$liberacao['serie'].' deste CNPJ.' : 'A última DPS da série '.$liberacao['serie'].' registrada na SEFIN é a de número '.$liberacao['ultimo'].'.' }}
                                A próxima nota usará o número {{ $liberacao['ultimo'] + 1 }}.</p>
                        </div>
                    </div>
                    <p class="text-gray-600">As notas emitidas na Central passam a ser transmitidas direto à SEFIN Nacional.</p>
                @else
                    <div role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-amber-900">
                        @foreach($liberacao['mensagens'] as $mensagem)<p>{{ $mensagem }}</p>@endforeach
                        <p class="mt-2">{{ $situacaoLiberacao === 'sem_resposta' ? 'A numeração da DPS ainda não foi inicializada. Tente novamente em alguns minutos.' : 'Corrija o item acima e salve a configuração novamente: a liberação é refeita automaticamente.' }}</p>
                    </div>
                    @if($situacaoLiberacao === 'sem_resposta')
                        @if($podeInformarNumero)
                            <form x-data x-on:submit.prevent="const n=String($wire.ultimoNumeroApi).trim(); if(await window.confirmarAcao({ titulo: 'Liberar emissão pela API', mensagem: 'Liberar a emissão pela API com o último número de DPS usado ' + n + ' na série {{ $liberacao['serie'] }}? A próxima nota usará o número seguinte. A numeração não pode ser reiniciada depois. Nenhuma nota é emitida agora.', rotulo: 'Liberar emissão pela API' })) $wire.informarNumeracaoApi()" class="space-y-2 rounded-lg border border-gray-200 p-4">
                                <p class="font-medium text-gray-900">Se souber o número, informe para liberar agora</p>
                                <label class="block">Último número de DPS usado na série {{ $liberacao['serie'] }} pela API<input type="text" wire:model="ultimoNumeroApi" inputmode="numeric" required class="mt-1 w-full rounded-md border-gray-300"></label>
                                <p class="text-gray-600">Informe 0 somente se esta série nunca foi usada por outro sistema emissor. O Emissor Web usa outra série e não conta aqui.</p>
                                @error('ultimoNumeroApi')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror
                                @error('ultimo_numero')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror
                                @error('emissao_api')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror
                                <button type="submit" wire:loading.attr="disabled" wire:target="informarNumeracaoApi" class="rounded-lg border border-blue-300 bg-white px-4 py-2 font-medium text-blue-700 hover:bg-blue-50 disabled:opacity-50">Liberar com este número</button>
                            </form>
                        @else
                            <p class="text-gray-600">Se continuar sem resposta, um administrador ou gerente pode liberar informando o último número de DPS usado.</p>
                        @endif
                    @endif
                @endif
            </div>

            <div class="flex flex-col-reverse gap-2 border-t border-gray-100 bg-gray-50 px-6 py-4 sm:flex-row sm:items-center sm:justify-end">
                @if($situacaoLiberacao === 'sem_resposta')
                    <button type="button" wire:click="fecharLiberacao" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">Fechar</button>
                    <button type="button" data-foco wire:click="liberarApi" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700">Tentar novamente</button>
                @else
                    <button type="button" data-foco wire:click="fecharLiberacao" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700">{{ $situacaoLiberacao === 'liberada' ? 'Concluir' : 'Fechar' }}</button>
                @endif
            </div>
        </div>
    </div>
@endif
