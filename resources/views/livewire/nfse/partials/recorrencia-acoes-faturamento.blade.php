@php
    $semNota = $l['nota_id'] === null;
    $cadastroInativo = $l['correcao'] === 'tomador' ? 'tomador '.$l['tomador'] : 'serviço '.$l['servico'];
@endphp
<div class="flex flex-wrap gap-1 sm:justify-end">
    @if($l['situacao'] === 'pausada')
        <button type="button" wire:click="pausar({{ $l['id'] }}, false)" class="ie-list-action">Retomar mês</button>
    @else
        @if($l['correcao'] === 'acervo')
            <button type="button" wire:click="abrirAcervo({{ $l['id'] }})" class="ie-list-action {{ $l['grupo'] === 'atencao' ? 'ie-list-action-primary' : '' }}">{{ $l['grupo'] === 'atencao' ? 'Conferir nota do acervo' : 'Ver nota do acervo' }}</button>
        @elseif($l['correcao'] === 'preco')
            <button type="button" wire:click="abrirReajuste({{ $l['id'] }})" class="ie-list-action ie-list-action-primary">Registrar valor</button>
        @elseif(in_array($l['correcao'], ['tomador', 'servico'], true))
            <button type="button" wire:click="reativarCadastro({{ $l['id'] }})" wire:confirm="Reativar o {{ $cadastroInativo }}? Ele volta a aparecer nas listas e pode receber notas de novo, inclusive as deste contrato." data-confirm-rotulo="Reativar {{ $l['correcao'] === 'tomador' ? 'tomador' : 'serviço' }}" class="ie-list-action ie-list-action-primary">Reativar {{ $l['correcao'] === 'tomador' ? 'tomador' : 'serviço' }}</button>
        @elseif($l['correcao'] === 'notas')
            <a href="{{ route('nfse.central', ['aba' => 'notas', 'mes' => $mes]) }}" class="ie-list-action ie-list-action-primary">Ver notas do mês</a>
        @elseif($l['correcao'] === 'contratos')
            <button type="button" wire:click="verContratosDoTomador({{ $l['id'] }})" class="ie-list-action ie-list-action-primary">Ver contratos</button>
        @endif
        @if($l['situacao'] === 'erro' && ! $semNota)
            <button type="button" wire:click="liberarParaCorrecao({{ $l['id'] }})" wire:confirm="Liberar a nota de {{ $l['tomador'] }} ({{ $mesExibicao }}) para corrigir e emitir de novo? Ela volta para Para emitir junto com as demais; nada é transmitido agora." data-confirm-rotulo="Liberar para corrigir" class="ie-list-action ie-list-action-primary">Corrigir e emitir de novo</button>
        @endif
        @if($l['grupo'] === 'emitir' && in_array($l['situacao'], ['pendente', 'rascunho'], true))
            <button type="button" wire:click="abrirAjuste({{ $l['id'] }})" class="ie-list-action">Ajustar este mês</button>
        @endif
        @if($semNota && in_array($l['grupo'], ['emitir', 'atencao'], true))
            <button type="button" wire:click="pausar({{ $l['id'] }}, true)" wire:confirm="Pausar {{ $l['referencia'] }} ({{ $l['tomador'] }}) em {{ $mesExibicao }}? Nenhuma nota deste contrato será emitida neste mês; os próximos meses continuam normais." data-confirm-rotulo="Pausar este mês" class="ie-list-action">Pausar mês</button>
        @endif
        @if(! $semNota && $l['grupo'] !== 'emitir' && $l['correcao'] !== 'acervo' && $l['situacao'] !== 'faturada_fora')
            <a href="{{ route('nfse.central', ['aba' => 'notas', 'mes' => $mes, 'nota' => $l['nota_id']]) }}" class="ie-list-action {{ $l['grupo'] === 'atencao' && $l['situacao'] !== 'erro' ? 'ie-list-action-primary' : '' }}">{{ $l['grupo'] === 'atencao' ? 'Abrir nota' : 'Ver nota' }}</a>
        @endif
    @endif
</div>
