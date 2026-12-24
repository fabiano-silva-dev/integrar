@props(['titulo', 'identificador', 'fechar', 'largura' => 'max-w-5xl', 'confirmar' => false, 'confirmarSeAlterado' => null, 'escapeHabilitado' => true])

<div wire:key="{{ $identificador }}" x-data x-trap.noscroll="true"
     x-on:keydown.escape.prevent.stop="if (@js($escapeHabilitado)) $refs.fecharModal.click()"
     class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-3 md:p-4"
     role="dialog" aria-modal="true" aria-labelledby="{{ $identificador }}-titulo">
    <div class="bg-white rounded-xl shadow-2xl w-full {{ $largura }} max-h-[90vh] flex flex-col overflow-hidden">
        <header class="flex items-center justify-between gap-3 border-b border-gray-200 px-5 py-4 shrink-0">
            <h2 id="{{ $identificador }}-titulo" class="text-lg font-semibold text-gray-900">{{ $titulo }}</h2>
            {{-- A chave recria o botão quando a confirmação liga ou desliga, para não herdar a regra anterior. --}}
            <button type="button" x-ref="fecharModal" wire:click="{{ $fechar }}" wire:loading.attr="disabled"
                    wire:key="{{ $identificador }}-fechar-{{ $confirmar ? 'confirma' : 'direto' }}"
                    @if($confirmar) wire:confirm="Descartar alterações não salvas?" data-confirm-rotulo="Descartar alterações" @if($confirmarSeAlterado) data-confirm-se-alterado="{{ $confirmarSeAlterado }}" @endif @endif
                    aria-label="Fechar" class="rounded-md p-2 text-gray-600 hover:bg-gray-100 disabled:opacity-50">
                <svg aria-hidden="true" class="w-5 h-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 6 12 12M18 6 6 18"/></svg>
            </button>
        </header>
        <div class="min-h-0 overflow-y-auto p-5 space-y-3">
            {{ $slot }}
        </div>
        @isset($rodape)
            <footer class="flex flex-wrap justify-end gap-2 border-t border-gray-200 px-5 py-4 shrink-0 bg-white">
                {{ $rodape }}
            </footer>
        @endisset
    </div>
</div>
