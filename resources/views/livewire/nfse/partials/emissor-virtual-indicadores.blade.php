@php
    $pct = fn ($v) => $v === null ? 'não disponível' : number_format($v * 100, 1, ',', '.').'%';
    $dur = fn ($v) => \App\Services\EmissorVirtual\IndicadoresEmissorVirtual::duracao($v);
    $num = fn ($v) => number_format((int) $v, 0, ',', '.');
    $tempos = [
        'ate_resumo' => 'Do pedido ao resumo',
        'confirmacao_ate_nota' => 'Da confirmação à nota',
        'nota_ate_entrega' => 'Da nota à entrega do PDF',
    ];
@endphp
<div id="ev-indicadores" class="mt-4 space-y-3" wire:loading.class="opacity-60" data-ev-indicadores>
    <p class="text-xs text-gray-500">Pedidos recebidos no período e filtros acima (situação não se aplica). Simulações não entram.@if($i['truncado']) Período com muitos pedidos: reduza o período para números exatos.@endif</p>
    <div class="grid grid-cols-2 md:grid-cols-4 gap-3">
        <div class="rounded-lg border p-3"><div class="text-xs text-gray-500">Pedidos recebidos</div><div class="text-xl font-semibold" data-indicador="recebidas">{{ $num($i['recebidas']) }}</div><div class="text-xs text-gray-500">{{ $num($i['andamento']) }} em andamento</div></div>
        <div class="rounded-lg border p-3"><div class="text-xs text-gray-500">Concluídos</div><div class="text-xl font-semibold text-green-700" data-indicador="concluidas">{{ $num($i['concluidas']) }}</div><div class="text-xs text-gray-500">{{ $num($i['emitidas']) }} emitidas · {{ $num($i['rascunhos']) }} rascunhos</div></div>
        <div class="rounded-lg border p-3"><div class="text-xs text-gray-500">Conversão</div><div class="text-xl font-semibold" data-indicador="conversao">{{ $pct($i['conversao']) }}</div><div class="text-xs text-gray-500">concluídos ÷ recebidos</div></div>
        <div class="rounded-lg border p-3"><div class="text-xs text-gray-500">Precisam de atenção</div><div class="text-xl font-semibold {{ ($i['pendentes'] + $i['rejeitadas'] + $i['incertas'] + $i['falhas']) ? 'text-amber-700' : '' }}" data-indicador="atencao">{{ $num($i['pendentes'] + $i['rejeitadas'] + $i['incertas'] + $i['falhas']) }}</div><div class="text-xs text-gray-500">{{ $num($i['pendentes']) }} pendentes · {{ $num($i['rejeitadas']) }} rejeitadas · {{ $num($i['incertas']) }} a conferir · {{ $num($i['falhas']) }} falhas</div></div>
        <div class="rounded-lg border p-3"><div class="text-xs text-gray-500">Falhas de entrega</div><div class="text-xl font-semibold {{ $i['falhas_entrega'] ? 'text-amber-700' : '' }}" data-indicador="falhas_entrega">{{ $num($i['falhas_entrega']) }}</div><div class="text-xs text-gray-500">notas emitidas com envio sem sucesso</div></div>
        <div class="rounded-lg border p-3"><div class="text-xs text-gray-500">Sem perguntas adicionais</div><div class="text-xl font-semibold" data-indicador="sem_perguntas">{{ $pct($i['sem_perguntas']) }}</div><div class="text-xs text-gray-500">dos {{ $num($i['com_resumo']) }} que chegaram ao resumo</div></div>
        <div class="rounded-lg border p-3"><div class="text-xs text-gray-500">Perguntas por pedido</div><div class="text-xl font-semibold" data-indicador="perguntas_media">{{ $i['perguntas_media'] === null ? 'não disponível' : number_format($i['perguntas_media'], 1, ',', '.') }}</div><div class="text-xs text-gray-500">média no período</div></div>
        <div class="rounded-lg border p-3"><div class="text-xs text-gray-500">Encerrados sem nota</div><div class="text-xl font-semibold" data-indicador="encerrados">{{ $num($i['canceladas'] + $i['expiradas']) }}</div><div class="text-xs text-gray-500">{{ $num($i['canceladas']) }} cancelados · {{ $num($i['expiradas']) }} expirados</div></div>
    </div>
    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
        <div class="rounded-lg border p-3">
            <h3 class="text-sm font-semibold">Tempo do fluxo</h3>
            <table class="mt-2 w-full text-sm">
                <thead class="text-left text-xs text-gray-500"><tr><th class="py-1 font-normal">Etapa</th><th class="py-1 font-normal">Mediana</th><th class="py-1 font-normal">90% até</th><th class="py-1 font-normal text-right">Pedidos</th></tr></thead>
                <tbody>
                    @foreach($tempos as $chave => $rotulo)
                        <tr class="border-t" data-tempo="{{ $chave }}"><td class="py-1">{{ $rotulo }}</td><td class="py-1">{{ $dur($i['tempos'][$chave]['mediana']) }}</td><td class="py-1">{{ $dur($i['tempos'][$chave]['p90']) }}</td><td class="py-1 text-right">{{ $num($i['tempos'][$chave]['n']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <p class="mt-2 text-xs text-gray-500">Economia de trabalho: não disponível até medirmos o tempo da emissão manual no piloto.</p>
        </div>
        <div class="rounded-lg border p-3">
            <h3 class="text-sm font-semibold">Uso de IA</h3>
            <p class="mt-2 text-sm" data-indicador="ia_chamadas">{{ $num($i['ia']['chamadas']) }} leituras · {{ $num($i['ia']['concluidas']) }} com sucesso · {{ $num($i['ia']['falhas']) }} sem sucesso</p>
            @if($i['ia']['chamadas'])
                <p class="mt-1 text-xs text-gray-600">Por tipo: @foreach($i['ia']['por_modalidade'] as $m => $q){{ ['texto' => 'texto', 'audio' => 'áudio', 'imagem' => 'imagem', 'pdf' => 'PDF', 'decisao' => 'decisão do caminho', 'cliente' => 'identificação do cliente', 'resposta' => 'conferência de resposta', 'conferir' => 'conferência do resumo', 'lista' => 'leitura de lista', 'onboarding' => 'configuração'][$m] ?? $m }} {{ $num($q) }}@if(! $loop->last) · @endif @endforeach</p>
                <p class="mt-1 text-xs text-gray-600">Por provedor: @foreach($i['ia']['por_provedor'] as $p => $q){{ ucfirst($p) }} {{ $num($q) }}@if(! $loop->last) · @endif @endforeach</p>
                <p class="mt-1 text-xs text-gray-600">Volume: {{ $num($i['ia']['unidades_entrada']) }} unidades enviadas e {{ $num($i['ia']['unidades_saida']) }} recebidas.</p>
            @endif
            <h3 class="mt-2 text-sm font-semibold">Modo sombra</h3>
            <p class="mt-1 text-sm" data-indicador="ia_sombra">{{ $num($i['sombra']['comparadas']) }} {{ $i['sombra']['comparadas'] === 1 ? 'comparação' : 'comparações' }} · {{ $num($i['sombra']['divergem']) }} {{ $i['sombra']['divergem'] === 1 ? 'divergência' : 'divergências' }} · {{ $pct($i['sombra']['concordancia']) }} de concordância</p>
            <p class="mt-1 text-xs text-gray-500">Mensagens do período e da empresa selecionada, inclusive sem pedido. Concordância não mede a exatidão da IA.</p>
            <p class="mt-2 text-xs text-gray-500">Custo em reais: não disponível até definirmos a tabela de preços no piloto.</p>
        </div>
    </div>
</div>
