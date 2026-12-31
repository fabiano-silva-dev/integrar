@php
    $moeda = fn ($valor) => $valor === null ? '—' : 'R$ '.\App\Services\Nfse\ConferenciaNfse::formatarValor((string) $valor);
    $mesExibicao = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $mes)->format('m/Y');
    $coresGrupo = ['emitir' => 'bg-blue-50 text-blue-800 ring-blue-200', 'atencao' => 'bg-amber-50 text-amber-900 ring-amber-200',
        'andamento' => 'bg-indigo-50 text-indigo-800 ring-indigo-200', 'faturado' => 'bg-emerald-50 text-emerald-800 ring-emerald-200',
        'fora' => 'bg-gray-100 text-gray-700 ring-gray-200'];
    $grupos = \App\Services\Nfse\RecorrenciasNfse::GRUPOS;
    $spinner = '<svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>';
@endphp
<div class="mt-4 space-y-4" @if($aba === 'faturamento' && $acompanhamento === [] && (($faturamentoBlocos['status'] ?? null) === 'andamento' && $faturamentoBlocos['emitindo'])) wire:poll.5s="acompanharFaturamento" @elseif($aba === 'faturamento' && ($emissaoEmAndamento ?? false) && $acompanhamento === []) wire:poll.5s @endif>
    <div class="space-y-3">
        @php
            $mesPorExtenso = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $mes)->locale('pt_BR')->translatedFormat('F/Y');
            $abas = [
                'faturamento' => ['rotulo' => 'Cobrar em '.$mesPorExtenso, 'numero' => $aEmitir > 0 ? $aEmitir : null, 'sufixo' => ' a emitir',
                    'icone' => '<path d="M14 3v4a1 1 0 0 0 1 1h4"/><path d="M17 21H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h7l5 5v11a2 2 0 0 1-2 2Z"/><path d="M9 13h6M9 17h4"/>'],
                'contratos' => ['rotulo' => 'Contratos mensais', 'numero' => $contratosMensais, 'sufixo' => '',
                    'icone' => '<path d="M8 2v4M16 2v4"/><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M3 10h18M8 14h.01M12 14h.01M16 14h.01M8 18h.01M12 18h.01"/>'],
            ];
        @endphp
        <div role="tablist" aria-label="Recorrências" class="flex gap-4 border-b border-gray-200 text-sm sm:gap-6">
            @foreach($abas as $chave => $a)
                <button type="button" role="tab" aria-selected="{{ $aba === $chave ? 'true' : 'false' }}" wire:click="mudarAba('{{ $chave }}')"
                        class="-mb-px inline-flex min-w-0 items-center gap-2 border-b-2 px-1 py-2.5 text-left {{ $aba === $chave ? 'border-blue-600 font-semibold text-blue-700' : 'border-transparent font-medium text-gray-600 hover:border-gray-300 hover:text-gray-900' }}">
                    <svg aria-hidden="true" class="hidden h-[18px] w-[18px] shrink-0 sm:block" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round">{!! $a['icone'] !!}</svg>
                    {{ $a['rotulo'] }}
                    @if($a['numero'] !== null)<span class="rounded-full px-2 py-0.5 text-xs font-medium tabular-nums {{ $aba === $chave ? 'bg-blue-50 text-blue-700' : 'bg-gray-100 text-gray-600' }}">{{ $a['numero'] }}<span class="hidden sm:inline">{{ $a['sufixo'] }}</span></span>@endif
                </button>
            @endforeach
        </div>
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
    <p class="text-sm text-gray-600">
        @if($aba === 'faturamento')
            Emita aqui as notas dos contratos mensais de {{ $mesPorExtenso }}. Para incluir ou alterar quem paga todo mês, use <button type="button" wire:click="mudarAba('contratos')" class="font-medium text-blue-700 hover:underline">Contratos mensais</button>.
        @else
            Cadastre aqui quem paga todo mês, quanto e em que dia. As notas de cada mês são emitidas em <button type="button" wire:click="mudarAba('faturamento')" class="font-medium text-blue-700 hover:underline">Cobrar em {{ $mesPorExtenso }}</button>.
        @endif
    </p>
            <div class="flex shrink-0 items-center gap-1">
                <button type="button" wire:click="navegarMes(-1)" class="ie-list-action" aria-label="Competência anterior">‹</button>
                <input type="month" wire:model.live="mes" aria-label="Competência" class="rounded-md border-gray-300 text-sm">
                <button type="button" wire:click="navegarMes(1)" class="ie-list-action" aria-label="Próxima competência">›</button>
            </div>
        </div>
    </div>

    @if($sugestoesAcervo['quantidade'] > 0 && ! $assistenteAberto)
        <div class="flex flex-col gap-2 rounded-lg border border-indigo-200 bg-indigo-50 p-3 text-sm text-indigo-900 sm:flex-row sm:items-center sm:justify-between">
            <p>As notas já emitidas indicam <strong>{{ $sugestoesAcervo['quantidade'] }} {{ $sugestoesAcervo['quantidade'] === 1 ? 'cobrança mensal' : 'cobranças mensais' }}</strong> ainda sem contrato, somando {{ $moeda($sugestoesAcervo['valor']) }} por mês.</p>
            <button type="button" wire:click="abrirAssistente" class="ie-list-action ie-list-action-primary self-start sm:self-auto">Ver sugestões</button>
        </div>
    @endif
    @if(session('nfse_rec_mensagem') && ! $errors->any())<p role="status" class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">{{ session('nfse_rec_mensagem') }}</p>@endif
    @if($errors->any() && ! $formularioAberto && ! $reajustando && ! $ajustando && ! $conferindoAcervo && $confirmacao === [])
        <div role="alert" class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>
    @endif

    @if($aba === 'faturamento')
        @if($erroPrevia)
            <p role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{{ $erroPrevia }}</p>
        @endif

        <div class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-5">
            @foreach($grupos as $chave => $rotulo)
                <button type="button" wire:click="$set('grupo', '{{ $chave }}')" aria-pressed="{{ $grupo === $chave ? 'true' : 'false' }}"
                        class="rounded-lg px-3 py-2 text-left ring-1 {{ $coresGrupo[$chave] }} {{ $grupo === $chave ? 'ring-2' : '' }}">
                    <span class="block text-xs font-medium">{{ $rotulo }}</span>
                    <span class="block text-xl font-semibold tabular-nums">{{ $contagem[$chave] }}</span>
                </button>
            @endforeach
        </div>

        <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
            <select wire:model.live="grupo" aria-label="Mostrar" class="rounded-md border-gray-300 text-sm">
                <option value="pendentes">Para emitir e precisa de atenção</option>
                @foreach($grupos as $chave => $rotulo)<option value="{{ $chave }}">{{ $rotulo }}</option>@endforeach
                <option value="todos">Todos os contratos do mês</option>
            </select>
            <input type="search" wire:model.live.debounce.300ms="buscaFaturamento" placeholder="Pesquisar tomador, CPF/CNPJ, serviço ou referência" aria-label="Pesquisar no faturamento" class="w-full rounded-md border-gray-300 text-sm sm:flex-1">
            @if($aptasFiltro > 0)
                <button type="button" wire:click="alternarTodas" class="ie-list-action inline-flex h-[38px] shrink-0 items-center justify-center gap-2">
                    <svg aria-hidden="true" class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">@if($aptasSemMarca > 0)<rect x="3" y="3" width="18" height="18" rx="3"/><path d="m8 12 3 3 5-6"/>@else<rect x="3" y="3" width="18" height="18" rx="3"/>@endif</svg>
                    {{ $aptasSemMarca > 0 ? 'Marcar todas ('.$aptasFiltro.')' : 'Desmarcar todas' }}
                </button>
            @endif
        </div>

        @if($faturamentoBlocos && $acompanhamento === [])
            @php $mesBlocos = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $faturamentoBlocos['competencia'])->format('m/Y'); @endphp
            <div role="status" class="space-y-2 rounded-lg border {{ $faturamentoBlocos['status'] === 'interrompido' ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-indigo-200 bg-indigo-50 text-indigo-900' }} p-3 text-sm">
                <p class="flex items-start gap-2">
                    @if($faturamentoBlocos['emitindo']){!! $spinner !!}@endif
                    <span>Faturamento de {{ $mesBlocos }} em {{ $faturamentoBlocos['blocos'] }} blocos ({{ $faturamentoBlocos['quantidade'] }} notas):
                        @if($faturamentoBlocos['status'] === 'interrompido')
                            a emissão foi interrompida no bloco {{ $faturamentoBlocos['bloco_atual'] }}{{ $faturamentoBlocos['motivo'] ? ' ('.$faturamentoBlocos['motivo'].')' : '' }}. Confira as notas desse bloco; {{ $faturamentoBlocos['restantes'] }} {{ $faturamentoBlocos['restantes'] === 1 ? 'nota ainda não foi enviada' : 'notas ainda não foram enviadas' }}.
                        @elseif($faturamentoBlocos['emitindo'])
                            emitindo o bloco {{ $faturamentoBlocos['bloco_atual'] }}; os seguintes começam sozinhos enquanto esta tela estiver aberta.
                        @else
                            {{ $faturamentoBlocos['restantes'] }} {{ $faturamentoBlocos['restantes'] === 1 ? 'nota aguarda' : 'notas aguardam' }} o próximo bloco.
                        @endif
                        @if($faturamentoBlocos['pendencias'] > 0) {{ $faturamentoBlocos['pendencias'] }} {{ $faturamentoBlocos['pendencias'] === 1 ? 'nota mudou e ficou de fora' : 'notas mudaram e ficaram de fora' }}. @endif
                    </span>
                </p>
                @if(! $faturamentoBlocos['emitindo'] && $podeEmitir)
                    <div class="flex flex-wrap gap-2">
                        <button type="button" wire:click="continuarEmissao" wire:confirm="Continuar o faturamento de {{ $mesBlocos }} com as {{ $faturamentoBlocos['restantes'] }} notas que ainda não foram enviadas? Elas são conferidas de novo antes de cada bloco." data-confirm-rotulo="Continuar emissão" class="ie-list-action ie-list-action-primary">Continuar emissão</button>
                        <button type="button" wire:click="encerrarFaturamento" wire:confirm="Encerrar o faturamento de {{ $mesBlocos }}? As {{ $faturamentoBlocos['restantes'] }} notas que ainda não foram enviadas não serão emitidas agora e voltam para a lista." data-confirm-rotulo="Encerrar faturamento" data-confirm-perigo class="ie-list-action ie-list-action-danger">Encerrar faturamento</button>
                    </div>
                @endif
            </div>
        @elseif($emissaoEmAndamento)
            <p role="status" class="flex items-center gap-2 rounded-lg border border-indigo-200 bg-indigo-50 p-3 text-sm text-indigo-900">{!! $spinner !!} Há uma emissão em andamento nesta empresa. A lista é atualizada automaticamente; novas emissões ficam disponíveis quando ela terminar.</p>
        @endif

        <div class="overflow-x-auto rounded-lg border border-gray-200">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
                    <tr>
                        <th class="w-10 p-3">
                            @if($aptasFiltro > 0)
                                @php $estadoTodas = $aptasSemMarca === 0 ? 'todas' : ($aptasSemMarca < $aptasFiltro ? 'algumas' : 'nenhuma'); @endphp
                                <input type="checkbox" wire:key="marcar-todas-{{ $estadoTodas }}" wire:click="alternarTodas" @checked($estadoTodas === 'todas')
                                       @if($estadoTodas === 'algumas') x-init="$el.indeterminate = true" @endif
                                       aria-label="{{ $estadoTodas === 'todas' ? 'Desmarcar todas as notas para emitir' : 'Marcar todas as notas para emitir ('.$aptasFiltro.')' }}"
                                       title="{{ $estadoTodas === 'todas' ? 'Desmarcar todas' : 'Marcar todas' }}" class="h-4 w-4 rounded border-gray-300 text-blue-600">
                            @else
                                <span class="sr-only">Selecionar</span>
                            @endif
                        </th>
                        <th class="p-3">Tomador</th>
                        <th class="hidden p-3 xl:table-cell">Serviço</th>
                        <th class="hidden whitespace-nowrap p-3 xl:table-cell">Previsto</th>
                        <th class="hidden p-3 text-right sm:table-cell">Valor</th>
                        <th class="hidden p-3 sm:table-cell">Situação</th>
                        <th class="hidden p-3 sm:table-cell"><span class="sr-only">Ações</span></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 bg-white">
                    @forelse($linhasPagina as $l)
                        @php
                            $marcada = ($selecionados[$l['id']] ?? null) === $l['hash'];
                            $referenciaPropria = ! str_starts_with($l['referencia'], $l['tomador'].' — '.$l['servico']);
                        @endphp
                        <tr wire:key="fat-{{ $l['id'] }}-{{ $l['hash'] }}" class="{{ $marcada ? 'bg-blue-50/40' : '' }}">
                            <td class="p-3 align-top">
                                @if($l['grupo'] === 'emitir')
                                    <input type="checkbox" @checked($marcada) wire:click="alternarSelecao({{ $l['id'] }}, '{{ $l['hash'] }}')"
                                           aria-label="Emitir para {{ $l['tomador'] }}" class="h-4 w-4 rounded border-gray-300 text-blue-600">
                                @endif
                            </td>
                            <td class="p-3 align-top">
                                <p class="font-medium text-gray-900">{{ $l['tomador'] }}</p>
                                @if($referenciaPropria)<p class="text-xs text-gray-500">{{ $l['referencia'] }}</p>@endif
                                <p class="text-xs text-gray-500 xl:hidden">{{ $l['servico'] }} · dia {{ \Carbon\Carbon::parse($l['data'])->format('d/m') }}</p>
                                <div class="mt-2 space-y-2 sm:hidden">
                                    <p class="flex flex-wrap items-center gap-2"><span class="font-semibold tabular-nums">{{ $moeda($l['valor']) }}</span>
                                        <span class="inline-flex whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium ring-1 {{ $coresGrupo[$l['grupo']] }}">{{ $grupos[$l['grupo']] }}</span></p>
                                    @if($l['detalhe'])<p class="text-xs text-gray-600">{{ $l['detalhe'] }}</p>@endif
                                    @include('livewire.nfse.partials.recorrencia-acoes-faturamento')
                                </div>
                            </td>
                            <td class="hidden p-3 align-top xl:table-cell">
                                <p class="text-gray-900">{{ $l['servico'] }}</p>
                                <p class="line-clamp-1 text-xs text-gray-500" title="{{ $l['descricao'] }}">{{ $l['descricao'] }}</p>
                            </td>
                            <td class="hidden whitespace-nowrap p-3 align-top tabular-nums xl:table-cell">{{ \Carbon\Carbon::parse($l['data'])->format('d/m') }}</td>
                            <td class="hidden whitespace-nowrap p-3 text-right align-top font-medium tabular-nums sm:table-cell">{{ $moeda($l['valor']) }}</td>
                            <td class="hidden p-3 align-top sm:table-cell">
                                <span class="inline-flex whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium ring-1 {{ $coresGrupo[$l['grupo']] }}">{{ $grupos[$l['grupo']] }}</span>
                                @if($l['detalhe'])<p class="mt-1 max-w-xs text-xs text-gray-600">{{ $l['detalhe'] }}</p>@endif
                            </td>
                            <td class="hidden p-3 text-right align-top sm:table-cell">
                                @include('livewire.nfse.partials.recorrencia-acoes-faturamento')
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="7" class="p-6 text-center text-gray-600">
                            @if(array_sum($contagem) === 0)
                                Nenhum contrato vigente em {{ $mesExibicao }}.
                                <button type="button" wire:click="abrirAssistente" class="font-medium text-blue-700 underline">Sugerir contratos pelas notas já emitidas</button>
                                ou <button type="button" wire:click="novoContrato" class="font-medium text-blue-700 underline">cadastrar um contrato</button>.
                            @else
                                Nada neste filtro. <button type="button" wire:click="$set('grupo', 'todos')" class="font-medium text-blue-700 underline">Ver todos os contratos do mês</button>
                            @endif
                        </td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $linhasPagina->links() }}

        @if($contagem['emitir'] > 0)
            <div class="sticky bottom-0 z-10 flex flex-col gap-3 rounded-lg border border-gray-200 bg-white p-3 shadow-lg sm:flex-row sm:items-center sm:justify-between">
                <div class="text-sm">
                    <p class="font-semibold text-gray-900">{{ $quantidadeSelecionada }} {{ $quantidadeSelecionada === 1 ? 'nota marcada' : 'notas marcadas' }} · {{ $moeda($totalSelecionado) }}</p>
                    @php $limiteFaturamento = \App\Services\Nfse\RecorrenciasNfse::LIMITE_FATURAMENTO; @endphp
                    @if($quantidadeSelecionada > $limiteFaturamento)<p role="alert" class="text-xs font-medium text-red-700">Emita até {{ number_format($limiteFaturamento, 0, ',', '.') }} notas por vez: desmarque {{ $quantidadeSelecionada - $limiteFaturamento }} e emita o restante depois.</p>@endif
                    @if($selecionadasForaDaPagina > 0)<p class="text-xs text-gray-500">{{ $selecionadasForaDaPagina }} {{ $selecionadasForaDaPagina === 1 ? 'está' : 'estão' }} em outra página ou fora do filtro atual.</p>@endif
                    <div class="mt-1 flex flex-wrap gap-3 text-xs">
                        @if($aptasSemMarca > 0)<button type="button" wire:click="marcarTodos" class="font-medium text-blue-700 hover:underline">Marcar todas para emitir ({{ $aptasFiltro }})</button>@endif
                        @if($quantidadeSelecionada > 0)<button type="button" wire:click="desmarcarTodos" class="font-medium text-gray-600 hover:underline">Desmarcar todas</button>@endif
                    </div>
                </div>
                <button type="button" wire:click="abrirConfirmacao" wire:loading.attr="disabled" wire:target="abrirConfirmacao"
                        @disabled($quantidadeSelecionada === 0 || $quantidadeSelecionada > $limiteFaturamento || $emissaoEmAndamento || $faturamentoBlocos || ! $podeEmitir)
                        class="inline-flex h-11 items-center justify-center gap-2 rounded-lg bg-blue-600 px-5 font-semibold text-white hover:bg-blue-700 disabled:opacity-50">
                    <span wire:loading wire:target="abrirConfirmacao">{!! $spinner !!}</span>
                    Emitir {{ $quantidadeSelecionada }} {{ $quantidadeSelecionada === 1 ? 'nota' : 'notas' }} · {{ $moeda($totalSelecionado) }}
                </button>
            </div>
        @endif
    @else
        <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
            <input type="search" wire:model.live.debounce.300ms="busca" placeholder="Pesquisar referência, tomador ou serviço" aria-label="Pesquisar contratos" class="w-full rounded-md border-gray-300 text-sm sm:flex-1">
            <button type="button" wire:click="abrirAssistente" class="inline-flex h-10 items-center justify-center rounded-lg border border-blue-200 bg-white px-4 font-semibold text-blue-700 hover:bg-blue-50">Sugerir pelo acervo</button>
            <button type="button" wire:click="novoContrato" class="inline-flex h-10 items-center justify-center rounded-lg bg-blue-600 px-4 font-semibold text-white hover:bg-blue-700">+ Novo contrato</button>
        </div>
        <div class="overflow-x-auto rounded-lg border border-gray-200">
            <table class="min-w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
                    <tr><th class="p-3">Contrato</th><th class="hidden p-3 md:table-cell">Serviço</th><th class="p-3">Vigência</th><th class="p-3 text-right">Valor em {{ $mesExibicao }}</th><th class="p-3"><span class="sr-only">Ações</span></th></tr>
                </thead>
                <tbody class="divide-y divide-gray-100 bg-white">
                    @forelse($contratos as $r)
                        <tr wire:key="rec-{{ $r->id }}">
                            <td class="p-3"><p class="font-medium text-gray-900">{{ $nomesTomador[$r->tomador_id] ?? 'Tomador indisponível' }}</p>
                                @if(! str_starts_with($r->referencia, ($nomesTomador[$r->tomador_id] ?? '').' — '.($nomesServico[$r->servico_id] ?? '')))<p class="text-xs text-gray-500">{{ $r->referencia }}</p>@endif
                                <p class="text-xs text-gray-500 md:hidden">{{ $nomesServico[$r->servico_id] ?? '' }}</p></td>
                            <td class="hidden p-3 md:table-cell">{{ $nomesServico[$r->servico_id] ?? 'Serviço indisponível' }}</td>
                            <td class="p-3">{{ $r->inicio->format('m/Y') }} até {{ $r->fim?->format('m/Y') ?? 'sem fim' }}<p class="text-xs text-gray-500">dia {{ $r->dia }}</p></td>
                            <td class="p-3 text-right tabular-nums">{{ $moeda($valoresAtuais[$r->id] ?? null) }}</td>
                            <td class="p-3 text-right">
                                <div class="flex flex-wrap justify-end gap-1">
                                    <button type="button" wire:click="abrirReajuste({{ $r->id }})" class="ie-list-action">Alterar valor</button>
                                    <button type="button" wire:click="encerrar({{ $r->id }})" wire:confirm="Encerrar o contrato {{ $r->referencia }} ({{ $nomesTomador[$r->tomador_id] ?? 'tomador' }}) ao final de {{ $mesExibicao }}? Ele não aparecerá nos meses seguintes. Nenhuma nota é apagada ou cancelada." data-confirm-rotulo="Encerrar contrato" data-confirm-perigo class="ie-list-action ie-list-action-danger">Encerrar</button>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="p-6 text-center text-gray-600">Nenhum contrato cadastrado. <button type="button" wire:click="abrirAssistente" class="font-medium text-blue-700 underline">Sugerir contratos pelas notas já emitidas</button></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $contratos->links() }}
    @endif

    @if($assistenteAberto)
        <livewire:nfse.assistente-recorrencias :empresa-id="$empresaId" :key="'assistente-'.$empresaId" />
    @endif

    @if($formularioAberto)
        <x-nfse.modal-edicao titulo="Novo contrato" identificador="rec-novo-contrato" fechar="voltarListagem" largura="max-w-3xl">
            @if($errors->any())<div role="alert" class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif
            <form id="form-rec-contrato" wire:submit="cadastrar" class="grid grid-cols-1 gap-4 text-sm md:grid-cols-2">
                <div class="block">Tomador
                    <x-nfse.combobox :selecionado="filled($form['tomador_id'] ?? null)" :rotulo="$tomadorContrato ? $tomadorContrato->nome.' — '.$tomadorContrato->documento : ''" busca-model="buscaTomador" :busca-valor="$buscaTomador" :resultados="$opcoesTomador" selecionar-method="escolherTomador" limpar-method="limparTomador" placeholder="Busque pelo nome ou documento" vazio="Nenhum tomador encontrado." :sem-resultados="blank($form['tomador_id'] ?? null) && $opcoesTomador === []" />
                </div>
                <div class="block">Serviço
                    <x-nfse.combobox :selecionado="filled($form['servico_id'] ?? null)" :rotulo="$servicoContrato->nome ?? ''" busca-model="buscaServico" :busca-valor="$buscaServico" :resultados="$opcoesServico" selecionar-method="escolherServico" limpar-method="limparServico" placeholder="Busque pelo nome do serviço" vazio="Nenhum serviço encontrado." :sem-resultados="blank($form['servico_id'] ?? null) && $opcoesServico === []" />
                </div>
                <label class="block">Valor mensal (R$)<x-nfse.input-moeda wire:model="form.valor" required class="w-full rounded-md border-gray-300" /></label>
                <label class="block">Dia previsto para emitir (1–31)<input type="number" wire:model="form.dia" min="1" max="31" required class="w-full rounded-md border-gray-300"></label>
                <label class="block md:col-span-2">Descrição da nota<textarea wire:model="form.descricao" rows="2" maxlength="2000" required class="w-full rounded-md border-gray-300"></textarea>
                    <span class="text-xs text-gray-500">Use {mes} e {ano} para o mês e o ano de cada nota.</span></label>
                <label class="block">Primeiro mês<input type="month" wire:model="form.inicio" required class="w-full rounded-md border-gray-300"></label>
                <label class="block">Último mês (opcional)<input type="month" wire:model="form.fim" class="w-full rounded-md border-gray-300"></label>
                <label class="block md:col-span-2">Referência (opcional)<input wire:model="form.referencia" maxlength="100" placeholder="Se ficar em branco: Tomador — Serviço" class="w-full rounded-md border-gray-300"></label>
            </form>
            <x-slot:rodape>
                <button type="button" wire:click="voltarListagem" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">Cancelar</button>
                <button type="submit" form="form-rec-contrato" wire:loading.attr="disabled" wire:target="cadastrar" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Cadastrar contrato</button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif

    @if($reajustando)
        <x-nfse.modal-edicao :titulo="'Alterar valor · '.($contratoReajuste->referencia ?? '')" identificador="rec-reajuste" fechar="cancelarReajuste" largura="max-w-xl">
            @if($errors->any())<div role="alert" class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif
            <form id="form-rec-reajuste" wire:submit="salvarReajuste" class="grid grid-cols-1 gap-4 text-sm">
                <label class="block">A partir de<input type="month" wire:model="reajuste.mes" required class="w-full rounded-md border-gray-300"></label>
                <label class="block">Novo valor mensal (R$)<x-nfse.input-moeda wire:model="reajuste.valor" required class="w-full rounded-md border-gray-300" /></label>
                <label class="block">Descrição da nota<textarea wire:model="reajuste.descricao" rows="3" required maxlength="2000" class="w-full rounded-md border-gray-300"></textarea></label>
                <p class="text-xs text-gray-500">Vale do mês informado em diante. Notas já criadas não mudam.</p>
            </form>
            <x-slot:rodape>
                <button type="button" wire:click="cancelarReajuste" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">Cancelar</button>
                <button type="submit" form="form-rec-reajuste" wire:loading.attr="disabled" wire:target="salvarReajuste" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Salvar novo valor</button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif

    @if($ajustando && $linhaModal)
        <x-nfse.modal-edicao :titulo="'Ajustar nota de '.$mesExibicao.' · '.$linhaModal['tomador']" identificador="rec-ajuste" fechar="voltarListagem" largura="max-w-xl">
            @if($errors->any())<div role="alert" class="rounded-md border border-red-300 bg-red-50 p-3 text-sm text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif
            <form id="form-rec-ajuste" wire:submit="salvarAjuste" class="grid grid-cols-1 gap-4 text-sm">
                <fieldset class="space-y-2">
                    <legend class="font-medium text-gray-900">O que você quer mudar?</legend>
                    <label class="flex cursor-pointer gap-3 rounded-lg border p-3 {{ ($ajuste['escopo'] ?? 'mes') === 'mes' ? 'border-blue-300 bg-blue-50' : 'border-gray-200' }}">
                        <input type="radio" wire:model.live="ajuste.escopo" value="mes" class="mt-0.5">
                        <span><span class="block font-medium text-gray-900">Somente a nota de {{ $mesExibicao }}</span><span class="block text-xs text-gray-600">O contrato continua igual nos outros meses.</span></span>
                    </label>
                    <label class="flex cursor-pointer gap-3 rounded-lg border p-3 {{ ($ajuste['escopo'] ?? 'mes') === 'contrato' ? 'border-blue-300 bg-blue-50' : 'border-gray-200' }}">
                        <input type="radio" wire:model.live="ajuste.escopo" value="contrato" class="mt-0.5">
                        <span><span class="block font-medium text-gray-900">O contrato, de {{ $mesExibicao }} em diante</span><span class="block text-xs text-gray-600">Os meses anteriores e as notas já emitidas não mudam.</span></span>
                    </label>
                </fieldset>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <label class="block">Valor (R$)<x-nfse.input-moeda wire:model="ajuste.valor" required class="w-full rounded-md border-gray-300" /></label>
                    @if(($ajuste['escopo'] ?? 'mes') === 'mes')
                        @php $inicioMes = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $mes); @endphp
                        <label class="block">Data da nota<input type="date" wire:model="ajuste.data" min="{{ $inicioMes->toDateString() }}" max="{{ $inicioMes->endOfMonth()->toDateString() }}" required class="w-full rounded-md border-gray-300"></label>
                    @endif
                </div>
                <label class="block">Descrição da nota<textarea wire:model="ajuste.descricao" rows="3" required maxlength="2000" class="w-full rounded-md border-gray-300"></textarea>
                    @if(($ajuste['escopo'] ?? 'mes') === 'contrato')<span class="text-xs text-gray-500">Use {mes} e {ano} para que cada mês mostre a própria data.</span>@endif</label>
            </form>
            <x-slot:rodape>
                <button type="button" wire:click="voltarListagem" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">Cancelar</button>
                <button type="submit" form="form-rec-ajuste" wire:loading.attr="disabled" wire:target="salvarAjuste" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700 disabled:opacity-50">{{ ($ajuste['escopo'] ?? 'mes') === 'mes' ? 'Ajustar nota do mês' : 'Alterar contrato' }}</button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif

    @if($conferindoAcervo && $linhaModal)
        @php
            $vinculada = $linhaModal['conciliacao'] === \App\Models\Nfse\RecorrenciaConciliacao::FATURADA;
            $automatica = $linhaModal['situacao'] === 'faturada_fora' && ! $vinculada;
            $temRascunho = $linhaModal['nota_id'] !== null && $linhaModal['nota_status'] === 'rascunho';
            $umaNota = count($linhaModal['acervo']) === 1;
        @endphp
        <x-nfse.modal-edicao titulo="Nota emitida fora do IntegraExpert" identificador="rec-acervo" fechar="voltarListagem" largura="max-w-2xl">
            <div class="space-y-4 text-sm">
                <div class="rounded-lg border border-gray-200 bg-gray-50 p-3">
                    <p class="font-medium text-gray-900">{{ $linhaModal['tomador'] }} · {{ $linhaModal['servico'] }}</p>
                    <p class="text-gray-600">Contrato em {{ $mesExibicao }}: {{ $moeda($linhaModal['valor']) }}</p>
                </div>
                @if($vinculada)
                    <p class="text-gray-700">Este contrato está marcado como faturado em {{ $mesExibicao }} pela nota abaixo, emitida fora do IntegraExpert.</p>
                @elseif($automatica)
                    <p class="text-gray-700">Encontramos no acervo uma nota deste tomador com o mesmo valor. Por isso o contrato aparece como faturado e nenhuma nota será emitida para ele neste mês.</p>
                @else
                    <p class="text-gray-700">O acervo tem {{ $umaNota ? 'uma nota' : count($linhaModal['acervo']).' notas' }} deste tomador em {{ $mesExibicao }}, {{ $umaNota ? 'emitida' : 'emitidas' }} pelo portal ou por outro sistema. Confira se {{ $umaNota ? 'é' : 'alguma é' }} a cobrança deste contrato.</p>
                @endif
                <ul class="divide-y divide-gray-100 rounded-lg border border-gray-200">
                    @foreach($linhaModal['acervo'] as $doc)
                        <li class="flex flex-col gap-2 px-3 py-2 sm:flex-row sm:items-center sm:justify-between">
                            <span><span class="font-medium text-gray-900">NFS-e nº {{ $doc['numero'] }}</span>
                                <span class="block text-xs text-gray-600">Emitida em {{ $doc['data'] ? \Carbon\Carbon::parse($doc['data'])->format('d/m/Y') : '—' }} · <span class="whitespace-nowrap tabular-nums">{{ $moeda($doc['valor']) }}</span></span></span>
                            @if(! $vinculada)
                                <button type="button" wire:click="decidirAcervo('faturada', {{ $doc['id'] }})" wire:confirm="Marcar {{ $linhaModal['tomador'] }} como faturado em {{ $mesExibicao }} pela NFS-e nº {{ $doc['numero'] }}? Nenhuma nota será emitida para este contrato neste mês.{{ $temRascunho ? ' O rascunho criado para este mês será descartado.' : '' }}" data-confirm-rotulo="Marcar como faturado" class="ie-list-action ie-list-action-primary shrink-0">{{ $automatica ? 'Confirmar' : 'É esta cobrança' }}</button>
                            @endif
                        </li>
                    @endforeach
                </ul>
                @error('acervo')<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-red-800">{{ $message }}</p>@enderror
            </div>
            <x-slot:rodape>
                @if($vinculada)
                    @if($linhaModal['nota_id'] === null)
                        <button type="button" wire:click="desfazerAcervo" wire:confirm="Desfazer o vínculo de {{ $linhaModal['tomador'] }} com a nota do acervo? O contrato volta a ser comparado com o acervo em {{ $mesExibicao }}." data-confirm-rotulo="Desfazer vínculo" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">Desfazer vínculo</button>
                    @endif
                @else
                    <button type="button" wire:click="decidirAcervo('liberada')" wire:confirm="Emitir a nota de {{ $linhaModal['tomador'] }} em {{ $mesExibicao }} mesmo assim? Confirme que {{ $umaNota ? 'a nota listada é de outra cobrança' : 'as notas listadas são de outras cobranças' }}." data-confirm-rotulo="Liberar para emitir" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">{{ $umaNota ? 'Não é esta cobrança' : 'Nenhuma é esta cobrança' }}</button>
                @endif
                <button type="button" wire:click="voltarListagem" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700">Fechar</button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif

    @if($confirmacao !== [])
        @php
            $viaApi = \App\Services\Nfse\EmissaoApiNfse::canalApi($empresa);
            $itensConfirmacao = $confirmacao['itens'];
            $mesConfirmacao = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $confirmacao['mes'])->format('m/Y');
            if ($acompanhamento !== []) {
                $contagemAndamento = collect($andamento)->countBy('grupo');
                // Em blocos, notas ainda não enviadas só contam enquanto o faturamento segue; parado ou com notas que ficaram de fora, não.
                $aguardamBloco = count($acompanhamento) <= \App\Services\Nfse\RecorrenciasNfse::BLOCO || ($faturamentoBlocos['status'] ?? null) === 'andamento';
                $emCurso = ($contagemAndamento['andamento'] ?? 0) + ($aguardamBloco ? ($contagemAndamento['emitir'] ?? 0) : 0);
                $tituloModal = $emCurso > 0 ? 'Emitindo NFS-e de '.$mesConfirmacao : (($contagemAndamento['atencao'] ?? 0) > 0 ? 'Emissão concluída com pendências' : 'NFS-e emitidas');
            } else {
                $tituloModal = $itensConfirmacao === [] ? 'Nenhuma nota pode ser emitida agora' : 'Emitir NFS-e de '.$mesConfirmacao;
            }
        @endphp
        <x-nfse.modal-edicao :titulo="$tituloModal" identificador="rec-faturamento" fechar="fecharFaturamento" largura="max-w-2xl">
            <div class="space-y-4 text-sm" @if($acompanhamento !== [] && $emCurso > 0) wire:poll.2s="acompanharFaturamento" @endif>
                @if($acompanhamento === [])
                    @if($itensConfirmacao !== [])
                        <dl class="grid grid-cols-2 gap-3 rounded-lg border border-gray-200 bg-gray-50 p-4 sm:grid-cols-4">
                            <div class="col-span-2"><dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Empresa</dt><dd class="mt-1 font-medium text-gray-900">{{ $empresa->razao_social ?: $empresa->nome }}</dd></div>
                            <div><dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Notas</dt><dd class="mt-1 text-lg font-semibold tabular-nums">{{ count($itensConfirmacao) }}</dd></div>
                            <div><dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Total</dt><dd class="mt-1 text-lg font-semibold tabular-nums">{{ $moeda($confirmacao['total']) }}</dd></div>
                        </dl>
                        <ul class="max-h-60 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200">
                            @foreach($itensConfirmacao as $item)
                                <li class="flex items-center justify-between gap-3 px-3 py-2"><span><span class="font-medium text-gray-900">{{ $item['tomador'] }}</span> <span class="text-xs text-gray-500">{{ $item['servico'] }}</span></span><span class="whitespace-nowrap tabular-nums">{{ $moeda($item['valor']) }}</span></li>
                            @endforeach
                        </ul>
                    @endif
                    @if($confirmacao['pendencias'] !== [])
                        <div role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900">
                            <p class="font-semibold">{{ count($confirmacao['pendencias']) }} {{ count($confirmacao['pendencias']) === 1 ? 'contrato não será emitido' : 'contratos não serão emitidos' }} agora:</p>
                            <ul class="mt-1 list-disc space-y-1 pl-5">@foreach($confirmacao['pendencias'] as $p)<li><strong>{{ $p['tomador'] }}</strong> ({{ $p['servico'] }}): {{ $p['motivo'] }}</li>@endforeach</ul>
                        </div>
                    @endif
                    @if(count($itensConfirmacao) > \App\Services\Nfse\RecorrenciasNfse::BLOCO)
                        @php $nBlocos = (int) ceil(count($itensConfirmacao) / \App\Services\Nfse\RecorrenciasNfse::BLOCO); @endphp
                        <p class="rounded-lg border border-indigo-200 bg-indigo-50 p-3 text-indigo-900">São mais de {{ \App\Services\Nfse\RecorrenciasNfse::BLOCO }} notas: a emissão acontece em {{ $nBlocos }} blocos, um depois do outro, sem nova confirmação. Cada bloco é conferido de novo antes de começar. Se você sair da tela de Recorrências, os blocos seguintes esperam até você voltar e continuar.</p>
                    @endif
                    @if($itensConfirmacao !== [])
                        <p class="text-gray-600">As notas serão transmitidas {{ $viaApi ? 'à SEFIN Nacional' : 'ao Portal Nacional' }}. Depois de autorizada, uma NFS-e não pode ser editada, somente cancelada.</p>
                        @if($acervoAtualizadoEm ?? null)
                            <p class="text-xs text-gray-500">Conferido com o acervo de notas da empresa, atualizado em {{ $acervoAtualizadoEm->format('d/m/Y \à\s H:i') }}. Notas emitidas fora do IntegraExpert depois disso ainda não aparecem aqui.</p>
                        @else
                            <p class="text-xs text-amber-800">O acervo de notas desta empresa ainda não foi consultado, então notas emitidas fora do IntegraExpert não puderam ser conferidas. Se algum destes clientes já foi faturado por fora neste mês, desmarque-o antes de emitir.</p>
                        @endif
                    @endif
                    @error('confirmacao')<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-red-800">{{ $message }}</p>@enderror
                @else
                    @php $totalAndamento = count($andamento); @endphp
                    <p role="status" aria-live="polite" class="flex items-center gap-2 rounded-lg bg-gray-50 p-3 text-gray-700">
                        @if($emCurso > 0){!! $spinner !!}@endif
                        {{ $contagemAndamento['faturado'] ?? 0 }} de {{ $totalAndamento }} emitidas
                        @if(($contagemAndamento['atencao'] ?? 0) > 0) · {{ $contagemAndamento['atencao'] }} {{ $contagemAndamento['atencao'] === 1 ? 'precisa' : 'precisam' }} de atenção @endif
                        @if($emCurso > 0) · {{ $emCurso }} em andamento @endif
                        @if($faturamentoBlocos) · bloco {{ $faturamentoBlocos['bloco_atual'] }} de {{ $faturamentoBlocos['blocos'] }} @endif
                    </p>
                    @if(($faturamentoBlocos['status'] ?? null) === 'interrompido')
                        <p role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900">A emissão foi interrompida no bloco {{ $faturamentoBlocos['bloco_atual'] }}{{ $faturamentoBlocos['motivo'] ? ' ('.$faturamentoBlocos['motivo'].')' : '' }}. Os próximos blocos não foram enviados. Feche esta janela para conferir e decidir se continua.</p>
                    @endif
                    <ul class="max-h-72 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200">
                        @foreach($andamento as $notaId => $item)
                            <li class="flex flex-col gap-1 px-3 py-2 sm:flex-row sm:items-center sm:justify-between">
                                <span><span class="font-medium text-gray-900">{{ $item['tomador'] }}</span> <span class="whitespace-nowrap tabular-nums text-gray-600">{{ $moeda($item['valor']) }}</span>
                                    <span class="block text-xs {{ $item['grupo'] === 'atencao' ? 'text-amber-800' : 'text-gray-500' }}">{{ $item['detalhe'] }}</span></span>
                                <span class="flex shrink-0 flex-wrap gap-1">
                                    @if($item['grupo'] === 'faturado' && is_string($item['chave']) && preg_match('/^[A-Za-z0-9]{50}$/D', $item['chave']))
                                        <a href="{{ route('nfse.notas.xml', ['empresa' => $empresa->id, 'nota' => $notaId]) }}" target="_blank" rel="noopener noreferrer" class="ie-list-action">XML</a>
                                        <a href="{{ route('nfse.notas.danfse', ['empresa' => $empresa->id, 'nota' => $notaId, 'download' => 1]) }}" target="_blank" rel="noopener noreferrer" class="ie-list-action">PDF</a>
                                    @elseif($item['grupo'] === 'atencao')
                                        <a href="{{ route('nfse.central', ['aba' => 'notas', 'mes' => $confirmacao['mes'], 'nota' => $notaId]) }}" class="ie-list-action ie-list-action-primary">Abrir nota</a>
                                    @elseif($item['grupo'] === 'andamento')
                                        <span class="text-blue-700">{!! $spinner !!}</span>
                                    @endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    @if(collect($andamento)->contains('situacao', 'incerta'))
                        <p role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900">Há notas aguardando confirmação {{ $viaApi ? 'da SEFIN Nacional' : 'do Portal Nacional' }}. Não emita essas notas novamente; consulte a situação pela nota.</p>
                    @endif
                    @if($emCurso > 0)<p class="text-gray-600">Você pode fechar esta janela: a emissão continua e o resultado aparece na lista.@if($faturamentoBlocos) Os próximos blocos começam enquanto a tela de Recorrências estiver aberta; se sair, continue ao voltar.@endif</p>@endif
                @endif
            </div>
            <x-slot:rodape>
                @if($acompanhamento === [] && $itensConfirmacao !== [])
                    <button type="button" wire:click="fecharFaturamento" wire:loading.attr="disabled" wire:target="confirmarFaturamento" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50">Cancelar</button>
                    <button type="button" wire:click="confirmarFaturamento" wire:loading.attr="disabled" wire:target="confirmarFaturamento" class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700 disabled:opacity-60">
                        <span wire:loading wire:target="confirmarFaturamento">{!! $spinner !!}</span>
                        Emitir {{ count($itensConfirmacao) }} {{ count($itensConfirmacao) === 1 ? 'nota' : 'notas' }}
                    </button>
                @else
                    <button type="button" wire:click="fecharFaturamento" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700">{{ $acompanhamento !== [] && $emCurso === 0 ? 'Concluir' : 'Fechar' }}</button>
                @endif
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif
</div>
