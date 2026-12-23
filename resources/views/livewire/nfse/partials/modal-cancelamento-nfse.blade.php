@if($cancelamentoNotaId)
    @php
        $notaCancelamento = \App\Models\Nfse\Nota::daEmpresa($empresa)->find($cancelamentoNotaId);
        $ultimaTentativa = $notaCancelamento?->portal['cancelamento'] ?? null;
    @endphp
    <div wire:key="modal-cancelamento-nfse-{{ $cancelamentoNotaId }}" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true" aria-labelledby="titulo-cancelamento-nfse" wire:keydown.escape="fecharCancelamentoNfse">
        <form wire:submit="cancelarNfseApi" wire:confirm="Confirma o cancelamento desta NFS-e na SEFIN Nacional? Esta ação não pode ser desfeita." class="flex max-h-[90vh] w-full max-w-lg flex-col overflow-hidden rounded-xl bg-white shadow-2xl">
            <div class="flex items-start justify-between gap-3 border-b border-gray-100 px-5 py-4">
                <div>
                    <h2 id="titulo-cancelamento-nfse" class="text-lg font-semibold text-gray-900">Cancelar NFS-e</h2>
                    @if($notaCancelamento)
                        <p class="text-sm text-gray-500">Nota #{{ $notaCancelamento->id }} · NFS-e nº {{ $notaCancelamento->portal['numero_nfse'] ?? '—' }} · R$ {{ number_format($notaCancelamento->valor, 2, ',', '.') }}</p>
                        <p class="text-sm text-gray-500">{{ data_get($notaCancelamento->snapshot, 'tomador.nome') }}</p>
                    @endif
                </div>
                <button type="button" wire:click="fecharCancelamentoNfse" class="text-xl leading-none text-gray-400 hover:text-gray-600" aria-label="Fechar">&times;</button>
            </div>
            <div class="space-y-4 overflow-y-auto px-5 py-4">
                <p class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">O cancelamento é enviado à SEFIN Nacional e não pode ser desfeito. A prefeitura pode recusar o pedido conforme o prazo ou a situação da nota.</p>
                @if(($ultimaTentativa['estado'] ?? null) === 'rejeitado' && filled($ultimaTentativa['mensagem'] ?? null))
                    <p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">Último pedido: {{ $ultimaTentativa['mensagem'] }}</p>
                @endif
                <div>
                    <label for="cancelamento-motivo" class="block text-sm font-medium text-gray-700">Motivo</label>
                    <select id="cancelamento-motivo" wire:model="cancelamentoMotivo" class="mt-1 w-full rounded-lg border-gray-300 text-sm">
                        @foreach(\App\Services\Nfse\CancelamentoApiNfse::MOTIVOS as $codigo => $rotulo)
                            <option value="{{ $codigo }}">{{ $rotulo }}</option>
                        @endforeach
                    </select>
                    @error('cancelamentoMotivo')<p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
                <div>
                    <label for="cancelamento-justificativa" class="block text-sm font-medium text-gray-700">Justificativa</label>
                    <textarea id="cancelamento-justificativa" wire:model="cancelamentoJustificativa" rows="3" maxlength="255" required minlength="15" class="mt-1 w-full rounded-lg border-gray-300 text-sm" aria-describedby="cancelamento-justificativa-ajuda"></textarea>
                    <p id="cancelamento-justificativa-ajuda" class="mt-1 text-xs text-gray-500">De 15 a 255 caracteres. Fica registrada no evento oficial.</p>
                    @error('cancelamentoJustificativa')<p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                    @error('cancelamento')<p role="alert" class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                </div>
            </div>
            <div class="flex flex-wrap items-center justify-end gap-3 border-t border-gray-100 px-5 py-4">
                <span wire:loading wire:target="cancelarNfseApi" role="status" class="text-sm text-gray-600">Enviando à SEFIN…</span>
                <button type="button" wire:click="fecharCancelamentoNfse" class="rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Voltar</button>
                <button type="submit" wire:loading.attr="disabled" wire:target="cancelarNfseApi"
                    class="rounded-lg bg-red-600 px-4 py-2 text-sm font-semibold text-white hover:bg-red-700 disabled:opacity-50">Cancelar NFS-e</button>
            </div>
        </form>
    </div>
@endif
