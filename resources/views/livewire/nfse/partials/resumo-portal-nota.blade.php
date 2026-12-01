@php
    $secoesResumo = \App\Services\Nfse\ResumoPortalNotaNfse::organizar((string) $textoResumoPortal);
    $totaisResumo = \App\Services\Nfse\ResumoPortalNotaNfse::totais($secoesResumo);
@endphp
<section class="rounded-xl border border-gray-200 bg-white p-4 md:p-5" aria-label="Resumo para conferência">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <div>
            <h3 class="text-base font-semibold text-gray-900">Resumo para conferência</h3>
            <p class="mt-1 text-xs text-gray-500">Dados do resumo registrado no Portal Nacional. Não substitui a NFS-e autorizada.</p>
        </div>
    </div>
    @if($totaisResumo)
        <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-5">
            @foreach($totaisResumo as $rotulo => $valor)
                <div class="rounded-xl border border-gray-200 bg-gray-50 p-3">
                    <p class="text-xs font-medium text-gray-600">{{ $rotulo }}</p>
                    <p class="mt-2 text-lg font-semibold tabular-nums text-gray-900">{{ $valor }}</p>
                </div>
            @endforeach
        </div>
    @endif
    <div class="mt-4 grid grid-cols-1 items-start gap-3 lg:grid-cols-2">
        @foreach($secoesResumo as $secao)
            <details class="min-w-0 rounded-lg border border-gray-200 bg-white" @if($resumoExpandido ?? false) open @endif>
                <summary class="cursor-pointer rounded-lg bg-gray-50 px-4 py-3 text-sm font-semibold text-gray-800">{{ $secao['titulo'] }}</summary>
                <dl class="grid grid-cols-1 gap-x-5 gap-y-3 p-4 sm:grid-cols-2">
                    @foreach($secao['itens'] as $item)
                        <div class="min-w-0 {{ !$item['rotulo'] || mb_strlen($item['valor']) > 60 || mb_strlen($item['rotulo']) > 50 ? 'sm:col-span-2' : '' }}">
                            @if($item['rotulo'])<dt class="text-xs leading-relaxed text-gray-500">{{ $item['rotulo'] }}</dt>@endif
                            <dd class="mt-0.5 whitespace-pre-wrap break-words text-sm font-medium text-gray-900">{{ $item['valor'] }}</dd>
                        </div>
                    @endforeach
                </dl>
            </details>
        @endforeach
    </div>
    <details class="mt-4 rounded-lg border border-gray-200 p-3">
        <summary class="cursor-pointer text-sm font-medium text-gray-700">Ver texto original do Portal Nacional</summary>
        <pre class="mt-3 whitespace-pre-wrap break-words text-xs leading-relaxed text-gray-700">{{ $textoResumoPortal }}</pre>
    </details>
</section>
