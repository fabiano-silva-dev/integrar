@if($emissaoRascunhoId)
    @php
        $notaEmissao = \App\Models\Nfse\Nota::daEmpresa($empresa)->find($emissaoRascunhoId);
        $loteEmissao = $notaEmissao?->lote_id ? \App\Models\Nfse\Lote::daEmpresa($empresa)->find($notaEmissao->lote_id) : null;
        $itemEmissao = $loteEmissao?->emissao['itens'][$notaEmissao->id] ?? [];
        $portalEmissao = $notaEmissao?->portal ?? [];
        $viaApi = \App\Services\Nfse\EmissaoApiNfse::canalApi($empresa);
        $aoDestino = $viaApi ? 'à SEFIN Nacional' : 'ao Portal Nacional';
        $oDestino = $viaApi ? 'A SEFIN Nacional' : 'O Portal Nacional';
        $doDestino = $viaApi ? 'da SEFIN Nacional' : 'do Portal Nacional';
        $fase = match (true) {
            ! $notaEmissao => 'indisponivel',
            ! $emissaoRascunhoEnviada => 'confirmar',
            $notaEmissao->status === 'emitida' => 'emitida',
            ($itemEmissao['status'] ?? '') === 'incerta' || ($portalEmissao['estado'] ?? '') === 'incerta' => 'incerta',
            ($itemEmissao['status'] ?? '') === 'erro' || ($portalEmissao['estado'] ?? '') === 'erro'
                || in_array($loteEmissao?->status, ['com_pendencias', 'interrompido'], true) => 'pendencia',
            default => 'processando',
        };
        $alertasEmissao = $fase === 'confirmar' ? app(\App\Services\Nfse\ConferenciaNfse::class)->alertas($empresa, $notaEmissao) : [];
        $transmitindo = ($itemEmissao['status'] ?? '') === 'processando' || in_array($portalEmissao['estado'] ?? '', ['salvando', 'emitindo'], true);
        $chaveEmissao = $portalEmissao['chave'] ?? null;
        $temDocumentoEmissao = $fase === 'emitida' && is_string($chaveEmissao) && preg_match('/^[A-Za-z0-9]{50}$/D', $chaveEmissao);
        $mensagemEmissao = $itemEmissao['mensagem'] ?? ($portalEmissao['mensagem'] ?? null);
        $urlCorrecao = $loteEmissao ? route('nfse.central', ['aba' => 'conferencia', 'mes' => $loteEmissao->competencia->format('Y-m'), 'situacao' => 'em_lote', 'lote' => $loteEmissao->id, 'registro' => $notaEmissao->id]) : null;
        $spinner = '<svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>';
    @endphp
    <div wire:key="modal-emissao-rascunho-{{ $emissaoRascunhoId }}" class="fixed inset-0 z-50 flex items-center justify-center bg-gray-900/50 p-4"
         role="dialog" aria-modal="true" aria-labelledby="titulo-emissao-rascunho" wire:keydown.escape="fecharEmissaoRascunho"
         @if($fase === 'processando') wire:poll.2s @endif>
        <div x-data x-init="$nextTick(() => $el.querySelector('[data-foco]')?.focus())" class="flex max-h-[90vh] w-full max-w-lg flex-col overflow-hidden rounded-xl bg-white shadow-2xl">
            <div class="flex items-start justify-between gap-3 border-b border-gray-100 px-6 py-4">
                <div>
                    <h2 id="titulo-emissao-rascunho" class="text-lg font-semibold text-gray-900">{{ match ($fase) {
                        'confirmar' => 'Emitir NFS-e',
                        'processando' => 'Emitindo NFS-e',
                        'emitida' => 'NFS-e emitida',
                        'incerta' => 'Aguardando confirmação '.$doDestino,
                        'pendencia' => 'Emissão não concluída',
                        default => 'Nota indisponível',
                    } }}</h2>
                    @if($notaEmissao)<p class="text-sm text-gray-500">Nota #{{ $notaEmissao->id }} · avulsa</p>@endif
                </div>
                <button type="button" wire:click="fecharEmissaoRascunho" class="text-xl leading-none text-gray-400 hover:text-gray-600" aria-label="Fechar">&times;</button>
            </div>

            <div class="space-y-4 overflow-y-auto px-6 py-5 text-sm">
                @if($notaEmissao)
                    <dl class="grid grid-cols-1 gap-3 rounded-lg border border-gray-200 bg-gray-50 p-4 sm:grid-cols-2">
                        <div class="sm:col-span-2"><dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Tomador</dt>
                            <dd class="mt-1 font-medium text-gray-900">{{ data_get($notaEmissao->snapshot, 'tomador.nome') ?: 'Não informado' }}</dd>
                            <dd class="text-xs text-gray-500">{{ \App\Rules\CnpjOuCpfValido::format(data_get($notaEmissao->snapshot, 'tomador.documento')) }}</dd></div>
                        <div class="sm:col-span-2"><dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Serviço</dt>
                            <dd class="mt-1 text-gray-900">{{ data_get($notaEmissao->snapshot, 'servico.nome') ?: '—' }}</dd>
                            @if(filled($notaEmissao->descricao))<dd class="mt-1 line-clamp-3 whitespace-pre-line text-xs text-gray-500">{{ $notaEmissao->descricao }}</dd>@endif</div>
                        <div><dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Competência</dt><dd class="mt-1 tabular-nums text-gray-900">{{ $notaEmissao->competencia->format('d/m/Y') }}</dd></div>
                        <div><dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Valor do serviço</dt><dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900">R$ {{ number_format($notaEmissao->valor, 2, ',', '.') }}</dd></div>
                    </dl>
                @endif

                @if($fase === 'confirmar')
                    @foreach($alertasEmissao as $alerta)
                        <p role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900"><strong>Atenção:</strong> {{ $alerta }}. Já existe outra nota com o mesmo tomador, serviço, valor e descrição neste mês. Confirme somente se a nova emissão for intencional.</p>
                    @endforeach
                    <p class="text-gray-600">A nota será transmitida {{ $aoDestino }}{{ $viaApi ? ' pela API' : '' }}. Depois de autorizada, a NFS-e não pode ser editada, somente cancelada.</p>
                    @if($errors->any())
                        <div role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-red-800">
                            @foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach
                        </div>
                    @endif
                @elseif($fase === 'processando')
                    <ol class="space-y-3" aria-label="Andamento da emissão">
                        <li class="flex items-center gap-3 text-gray-700"><span class="flex h-6 w-6 items-center justify-center rounded-full bg-emerald-100 text-emerald-700" aria-hidden="true">✓</span>Nota preparada para emissão</li>
                        <li class="flex items-center gap-3 {{ $transmitindo ? 'font-medium text-gray-900' : 'text-gray-700' }}">
                            <span class="flex h-6 w-6 items-center justify-center rounded-full bg-blue-100 text-blue-700">{!! $spinner !!}</span>
                            {{ $transmitindo ? 'Transmitindo '.$aoDestino : 'Na fila de transmissão' }}
                        </li>
                        <li class="flex items-center gap-3 text-gray-400"><span class="flex h-6 w-6 items-center justify-center rounded-full border border-gray-300" aria-hidden="true"></span>Autorização da NFS-e</li>
                    </ol>
                    <p role="status" aria-live="polite" class="rounded-lg bg-gray-50 p-3 text-gray-600">A situação é atualizada automaticamente. Você pode fechar esta janela: a emissão continua e o resultado aparece na listagem.</p>
                @elseif($fase === 'emitida')
                    <div role="status" class="flex items-start gap-3 rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-emerald-900">
                        <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-emerald-600 text-white" aria-hidden="true">✓</span>
                        <div>
                            <p class="font-semibold">NFS-e autorizada{{ filled($portalEmissao['numero_nfse'] ?? null) ? ' · nº '.$portalEmissao['numero_nfse'] : '' }}</p>
                            @if($temDocumentoEmissao)<p class="mt-1 break-all text-xs">Chave de acesso: {{ $chaveEmissao }}</p>@endif
                        </div>
                    </div>
                @elseif($fase === 'incerta')
                    <div role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-amber-900">
                        <p class="font-semibold">{{ $oDestino }} ainda não confirmou o resultado.</p>
                        <p class="mt-1">{{ $mensagemEmissao ?: 'Consulte a situação antes de qualquer nova tentativa.' }}</p>
                        <p class="mt-2 font-medium">Não emita esta nota novamente.</p>
                    </div>
                @elseif($fase === 'pendencia')
                    <div role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-amber-900">
                        <p class="font-semibold">Nenhuma NFS-e foi emitida.</p>
                        <p class="mt-1 whitespace-pre-line break-words">{{ $mensagemEmissao ?: 'Confira os dados da nota e tente novamente.' }}</p>
                    </div>
                @else
                    <p class="text-gray-600">Esta nota foi alterada ou removida. Atualize a listagem.</p>
                @endif
            </div>

            <div class="flex flex-col-reverse gap-2 border-t border-gray-100 bg-gray-50 px-6 py-4 sm:flex-row sm:items-center sm:justify-end">
                @if($fase === 'confirmar')
                    <button type="button" wire:click="fecharEmissaoRascunho" wire:loading.attr="disabled" wire:target="confirmarEmissaoRascunho" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50">Cancelar</button>
                    <button type="button" data-foco wire:click="confirmarEmissaoRascunho" wire:loading.attr="disabled" wire:target="confirmarEmissaoRascunho" class="inline-flex items-center justify-center gap-2 rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700 disabled:opacity-60">
                        <span wire:loading wire:target="confirmarEmissaoRascunho">{!! $spinner !!}</span>
                        <span wire:loading.remove wire:target="confirmarEmissaoRascunho">Emitir NFS-e</span>
                        <span wire:loading wire:target="confirmarEmissaoRascunho">Enviando…</span>
                    </button>
                @elseif($fase === 'emitida')
                    @if($temDocumentoEmissao)
                        <a href="{{ route('nfse.notas.xml', ['empresa' => $empresa->id, 'nota' => $notaEmissao->id]) }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-center font-medium text-gray-700 hover:bg-gray-50">Baixar XML</a>
                        <a href="{{ route('nfse.notas.danfse', ['empresa' => $empresa->id, 'nota' => $notaEmissao->id, 'download' => 1]) }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-center font-medium text-gray-700 hover:bg-gray-50">Baixar PDF</a>
                    @endif
                    <button type="button" data-foco wire:click="fecharEmissaoRascunho" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700">Concluir</button>
                @elseif($fase === 'incerta')
                    @if($viaApi)<button type="button" wire:click="consultarEmissaoApi({{ $notaEmissao->id }})" wire:loading.attr="disabled" class="rounded-lg border border-blue-300 bg-white px-4 py-2 font-medium text-blue-700 hover:bg-blue-50 disabled:opacity-50">Consultar na SEFIN</button>@endif
                    <button type="button" data-foco wire:click="fecharEmissaoRascunho" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700">Fechar</button>
                @elseif($fase === 'pendencia')
                    <button type="button" wire:click="fecharEmissaoRascunho" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">Fechar</button>
                    @if($urlCorrecao)<a href="{{ $urlCorrecao }}" data-foco class="rounded-lg bg-blue-600 px-4 py-2 text-center font-semibold text-white hover:bg-blue-700">Corrigir pendência</a>@endif
                @else
                    <button type="button" data-foco wire:click="fecharEmissaoRascunho" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">Fechar</button>
                @endif
            </div>
        </div>
    </div>
@endif
