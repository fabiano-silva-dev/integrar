{{-- A leitura do progresso é independente da requisição que está executando a operação. --}}
<div wire:loading.flex wire:target="{{ $alvos }}" role="dialog" aria-modal="true" aria-label="{{ $titulo }}" class="fixed inset-0 z-[70] items-center justify-center bg-black/40 p-4">
    <div class="bg-white rounded-lg shadow-md p-6 w-full max-w-lg">
        <div class="flex items-center gap-3">
            <svg class="animate-spin h-6 w-6 text-blue-600" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="3" opacity=".2"/><path d="M12 3a9 9 0 0 1 9 9" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
            <h3 class="text-xl font-bold">{{ $titulo }}</h3>
        </div>
        <div wire:ignore x-data="{
            etapa: @js($inicial), concluidos: null, total: null, timer: null, ativo: false,
            init() { this.timer = setInterval(() => this.consultar(), 1000); },
            destroy() { clearInterval(this.timer); },
            async consultar() {
                if (!this.$el.getClientRects().length) { this.etapa = @js($inicial); this.concluidos = null; this.total = null; return; }
                if (this.ativo) return;
                this.ativo = true;
                try {
                    const r = await fetch(@js(route('nfse.andamento', ['empresa'=>$empresaProgresso, 'token'=>$this->getId()])), {headers: {'Accept':'application/json'}, cache:'no-store', credentials:'same-origin'});
                    if (!r.ok) return;
                    const d = await r.json();
                    if (typeof d.etapa === 'string') {
                        this.etapa = d.etapa; this.concluidos = d.concluidos; this.total = d.total;
                    }
                } catch (_) {} finally { this.ativo = false; }
            }
        }" class="mt-4 space-y-3">
            <p class="font-medium" role="status" aria-live="polite" x-text="etapa">{{ $inicial }}</p>
            <template x-if="total > 0">
                <div>
                    <p class="text-sm text-gray-600" x-text="concluidos + ' de ' + total + ' endereços analisados'"></p>
                    <progress class="w-full" :value="concluidos" :max="total"></progress>
                </div>
            </template>
            <p class="text-sm text-gray-600">{{ $orientacao }}</p>
        </div>
    </div>
</div>
