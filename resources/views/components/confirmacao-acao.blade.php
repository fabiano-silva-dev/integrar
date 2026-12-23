{{-- Modal de confirmação do sistema. Substitui o confirm() do navegador (ver resources/js/confirmacao.js). --}}
<div x-data="confirmacaoAcao"
     x-on:ie-confirmacao:abrir.window="abrir($event.detail)"
     x-on:ie-confirmacao:concluir.window="concluir()"
     x-on:keydown.escape.window="aberto && cancelar()"
     x-show="aberto" x-cloak
     class="fixed inset-0 z-[70] flex items-center justify-center bg-gray-900/50 p-4"
     role="dialog" aria-modal="true" aria-labelledby="ie-confirmacao-titulo" aria-describedby="ie-confirmacao-mensagem">
    <div x-show="aberto" x-trap.noscroll="aberto" x-on:click.outside="cancelar()"
         x-transition:enter="transition ease-out duration-150" x-transition:enter-start="opacity-0 scale-95" x-transition:enter-end="opacity-100 scale-100"
         class="w-full max-w-md overflow-hidden rounded-xl bg-white shadow-2xl">
        <div class="flex gap-4 px-6 pt-6">
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-full" :class="perigo ? 'bg-red-50 text-red-600' : 'bg-blue-50 text-blue-600'" aria-hidden="true">
                <svg x-show="perigo" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4m0 4h.01M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/></svg>
                <svg x-show="!perigo" class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4m0-4h.01"/></svg>
            </span>
            <div class="min-w-0 flex-1">
                <h2 id="ie-confirmacao-titulo" class="text-base font-semibold text-gray-900" x-text="titulo"></h2>
                <p id="ie-confirmacao-mensagem" class="mt-2 whitespace-pre-line text-sm leading-relaxed text-gray-600" x-text="mensagem"></p>
                <p x-show="processando" role="status" aria-live="polite" class="mt-4 flex items-center gap-2 rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700">
                    <svg class="h-4 w-4 animate-spin text-blue-600" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                    Processando. Aguarde a conclusão.
                </p>
            </div>
        </div>
        <div class="mt-6 flex flex-col-reverse gap-2 border-t border-gray-100 bg-gray-50 px-6 py-4 sm:flex-row sm:justify-end">
            <button type="button" x-ref="cancelar" x-on:click="cancelar()" :disabled="processando"
                    class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50">Cancelar</button>
            <button type="button" x-ref="confirmar" x-on:click="confirmar()" :disabled="processando"
                    :class="perigo ? 'bg-red-600 hover:bg-red-700 focus-visible:ring-red-500' : 'bg-blue-600 hover:bg-blue-700 focus-visible:ring-blue-500'"
                    class="inline-flex items-center justify-center gap-2 rounded-lg px-4 py-2 text-sm font-semibold text-white focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-offset-2 disabled:opacity-60">
                <svg x-show="processando" class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                <span x-text="rotulo"></span>
            </button>
        </div>
    </div>
</div>
