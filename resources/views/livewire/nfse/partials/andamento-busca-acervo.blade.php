@php
    $alerta = in_array($andamento['estado'], ['simulacao','pausada','indisponivel','falha','parcial','procuracao_expirada','certificado_indisponivel','sem_acesso','pendente'], true);
    $travada = in_array($andamento['estado'], ['falha','parcial'], true) && !$andamento['nova_tentativa_em'];
    $rotulos = ['sucesso' => 'Concluído', 'sucesso_parcial' => 'Incompleto', 'falha' => 'Falha', 'falha_temporaria' => 'Instabilidade do portal, nova tentativa automática', 'pendente' => 'Aguardando', 'na_fila' => 'Na fila', 'executando' => 'Consultando'];
@endphp
<section aria-labelledby="andamento-busca-acervo" class="rounded-xl border p-4 text-sm {{ $alerta ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-blue-200 bg-blue-50 text-blue-900' }}"
    @if($andamento['em_curso'] && !$detalhe) wire:poll.visible.15s @endif>
    <div class="flex flex-wrap items-start justify-between gap-3">
        <div role="status">
            <h2 id="andamento-busca-acervo" class="font-semibold">Busca das notas dos últimos seis meses · {{ $andamento['titulo'] }}</h2>
            <p class="mt-1">
                @if($travada)
                    A consulta de um período não foi concluída e os períodos seguintes aguardam. Solicite ao suporte a retomada da busca; as notas já recuperadas continuam disponíveis.
                @else
                    {{ $andamento['mensagem'] }}
                @endif
            </p>
            @if($andamento['inicio'])<p class="mt-1">Período consultado: {{ $andamento['inicio'] }} a {{ $andamento['fim'] }}</p>@endif
        </div>
        <button type="button" wire:click="$refresh" wire:loading.attr="disabled" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-blue-700">Atualizar situação</button>
    </div>
    @if($andamento['total'])
        <p class="mt-3">{{ $andamento['prontas'] }} de {{ $andamento['total'] }} períodos completos</p>
        <progress aria-label="Períodos completos" class="w-full accent-blue-700" value="{{ $andamento['prontas'] }}" max="{{ $andamento['total'] }}">{{ $andamento['prontas'] }}/{{ $andamento['total'] }}</progress>
        <details class="mt-2">
            <summary class="cursor-pointer text-blue-700">Ver períodos</summary>
            <ul class="mt-1 space-y-1">
                @foreach($janelas as $janela)
                    <li>{{ $janela->periodo_inicio?->format('d/m/Y') }} a {{ $janela->periodo_fim?->format('d/m/Y') }} · {{ $rotulos[\App\Services\Nfse\CargaInicialNfse::proximaTentativa($janela) ? 'falha_temporaria' : $janela->status] ?? str_replace('_', ' ', $janela->status) }}</li>
                @endforeach
            </ul>
        </details>
    @else
        <p class="mt-3">A busca do histórico ainda não foi registrada para esta empresa.</p>
    @endif
    @if($andamento['atualizada_em'])<p class="mt-2 text-gray-600">Última atualização: {{ $andamento['atualizada_em'] }}</p>@endif
</section>
