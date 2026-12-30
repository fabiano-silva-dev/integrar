<div class="flex flex-wrap gap-1 sm:justify-end">
    @if($l['situacao'] === 'pausada')
        <button type="button" wire:click="pausar({{ $l['id'] }}, false)" class="ie-list-action">Retomar mês</button>
    @elseif($l['nota_id'] === null && in_array($l['grupo'], ['emitir', 'atencao'], true))
        @if($l['correcao'] === 'preco')
            <button type="button" wire:click="abrirReajuste({{ $l['id'] }})" class="ie-list-action ie-list-action-primary">Registrar valor</button>
        @elseif($l['correcao'] === 'tomador')
            <a href="{{ route('nfse.central', ['aba' => 'tomadores', 'mes' => $mes]) }}" class="ie-list-action ie-list-action-primary">Abrir tomadores</a>
        @elseif($l['correcao'] === 'servico')
            <a href="{{ route('nfse.central', ['aba' => 'servicos', 'mes' => $mes]) }}" class="ie-list-action ie-list-action-primary">Abrir serviços</a>
        @elseif($l['correcao'] === 'notas')
            <a href="{{ route('nfse.central', ['aba' => 'notas', 'mes' => $mes]) }}" class="ie-list-action ie-list-action-primary">Ver notas do mês</a>
        @elseif($l['correcao'] === 'contratos')
            <button type="button" wire:click="verContratosDoTomador({{ $l['id'] }})" class="ie-list-action ie-list-action-primary">Ver contratos</button>
        @endif
        <button type="button" wire:click="pausar({{ $l['id'] }}, true)" wire:confirm="Pausar {{ $l['referencia'] }} ({{ $l['tomador'] }}) em {{ $mesExibicao }}? Nenhuma nota deste contrato será emitida neste mês; os próximos meses continuam normais." data-confirm-rotulo="Pausar este mês" class="ie-list-action">Pausar mês</button>
    @elseif($l['nota_id'] !== null && $l['grupo'] !== 'emitir')
        <a href="{{ route('nfse.central', ['aba' => 'notas', 'mes' => $mes, 'nota' => $l['nota_id']]) }}" class="ie-list-action {{ $l['grupo'] === 'atencao' ? 'ie-list-action-primary' : '' }}">{{ $l['grupo'] === 'atencao' ? 'Abrir nota' : 'Ver nota' }}</a>
    @endif
</div>
