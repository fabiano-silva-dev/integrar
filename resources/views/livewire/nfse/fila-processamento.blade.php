<div class="mx-auto max-w-7xl space-y-6 p-4 sm:p-6" wire:poll.5s>
    <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Fila de processamento</h1>
            <p class="mt-1 text-sm text-gray-600">Acompanhe as tarefas, a ordem de espera e as execuções em andamento.</p>
            <p class="mt-1 text-xs text-gray-500">{{ \App\Services\OperadoraContext::id() ? 'Escritório selecionado' : 'Todos os escritórios' }} · atualização automática a cada 5 segundos</p>
        </div>
        @if(auth()->user()->isSuperAdmin())
            <button type="button" wire:click="reiniciar" wire:loading.attr="disabled" wire:target="reiniciar"
                wire:confirm="Solicitar o reinício seguro dos processadores do servidor? As tarefas em execução serão concluídas antes do reinício."
                class="shrink-0 rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-800 hover:bg-gray-50 disabled:opacity-50">Reinício seguro</button>
        @endif
    </div>

    @if(session('fila_mensagem'))<div role="status" class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-900">{{ session('fila_mensagem') }}</div>@endif
    @error('fila')<div role="alert" class="rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800">{{ $message }}</div>@enderror

    <div class="grid gap-3 sm:grid-cols-3">
        <div class="rounded-xl border border-gray-200 bg-white p-5"><p class="text-sm text-gray-600">Aguardando na fila</p><p class="mt-2 text-3xl font-semibold text-gray-900">{{ $dados['totais']['aguardando'] }}</p><p class="mt-1 text-xs text-gray-500">Tarefas ainda não iniciadas</p></div>
        <div class="rounded-xl border border-indigo-200 bg-indigo-50 p-5"><p class="text-sm text-indigo-800">Em execução</p><p class="mt-2 text-3xl font-semibold text-indigo-900">{{ $dados['totais']['processando'] }}</p><p class="mt-1 text-xs text-indigo-700">Tarefas que já começaram</p></div>
        <div class="rounded-xl border border-gray-200 bg-white p-5"><p class="text-sm text-gray-600">Falhas recentes</p><p class="mt-2 text-3xl font-semibold text-gray-900">{{ $dados['totais']['falhas'] }}</p><p class="mt-1 text-xs text-gray-500">Registros dos últimos 7 dias</p></div>
    </div>

    @if(auth()->user()->isSuperAdmin())
        <div class="rounded-xl border border-gray-200 bg-white px-5 py-4">
            <h2 class="text-sm font-semibold text-gray-900">Processadores do servidor</h2>
            @forelse($dados['workers'] as $worker)
                <div class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-3 text-sm">
                    <span class="text-gray-700">{{ collect(explode(',', $worker['filas']))->map(fn ($f) => \App\Services\FilaProcessamento::nomeFila(trim($f)))->unique()->implode(' · ') }}</span>
                    <span class="text-gray-600">{{ $worker['ocupado'] ? 'Executando tarefa' : 'Disponível' }} · sinal {{ \Carbon\Carbon::createFromTimestamp($worker['sinal'])->diffForHumans() }}</span>
                </div>
            @empty
                <p class="mt-2 text-sm text-gray-600">Sem sinal recente dos processadores. Se o serviço estiver parado, será necessário iniciá-lo no servidor.</p>
            @endforelse
            @if($dados['reinicio'])<p class="mt-3 text-xs text-gray-500">Último reinício solicitado {{ \Carbon\Carbon::createFromTimestamp($dados['reinicio']['at'])->diffForHumans() }}. O reinício ocorre após a conclusão das tarefas atuais.</p>@endif
        </div>
    @endif

    <section class="overflow-hidden rounded-xl border border-gray-200 bg-white">
        <div class="space-y-4 border-b border-gray-200 p-5">
            <h2 class="font-semibold text-gray-900">Solicitações em andamento</h2>
            <div class="grid gap-3 sm:grid-cols-3">
                <label class="text-sm text-gray-600">Pesquisar<input type="search" wire:model.live.debounce.300ms="busca" maxlength="120" placeholder="Tarefa ou empresa" class="mt-1 block w-full rounded-lg border-gray-300 text-sm"></label>
                <label class="text-sm text-gray-600">Empresa<select wire:model.live="empresaFiltro" class="mt-1 block w-full rounded-lg border-gray-300 text-sm"><option value="">Todas as empresas</option>@foreach($dados['empresas'] as $empresa)<option value="{{ $empresa->id }}">{{ $empresa->razao_social ?: $empresa->nome }}</option>@endforeach</select></label>
                <label class="text-sm text-gray-600">Fila<select wire:model.live="filaFiltro" class="mt-1 block w-full rounded-lg border-gray-300 text-sm"><option value="">Todas as filas</option><option value="automacoes">Automações</option><option value="default">Notas e tarefas gerais</option><option value="documentos">Documentos</option></select></label>
            </div>
        </div>
        @if($monitor)
            <section wire:key="acervo-{{ (int) $empresaFiltro }}" class="space-y-3 border-b border-gray-200 p-4 text-sm text-gray-800">
                <h2 class="font-semibold text-gray-900">Histórico e XMLs de NFS-e da empresa</h2>
                <p>{{ $monitor['motivo'] }}</p>
                <div class="grid gap-3 sm:grid-cols-3">
                    <span>Aguardando despacho <strong>{{ $monitor['pendentes'] }}</strong></span>
                    <span>Na fila <strong>{{ $monitor['fila'] }}</strong></span>
                    <span>Em execução <strong>{{ $monitor['execucao'] }}</strong></span>
                    <span>XMLs conferidos <strong>{{ $monitor['totais']->get('xml_confirmado', 0) }}</strong></span>
                    <span>Detalhes parciais <strong>{{ $monitor['totais']->get('detalhes_portal', 0) }}</strong></span>
                    <span>Falhas ou acesso pendente <strong>{{ $monitor['falhas'] }}</strong></span>
                </div>
                <p>Último despacho de XML {{ $monitor['despacho'] ? date('d/m/Y H:i:s', $monitor['despacho']) : 'sem registro' }} · Próxima verificação prevista às {{ $monitor['proxima']->format('H:i') }}</p>
                <p>Processador de automações {{ str_replace('_', ' ', $monitor['sinais']['worker']) }} · Agendador {{ str_replace('_', ' ', $monitor['sinais']['agendador']) }}</p>
                @if($monitor['ultima'])
                    <p>Última consulta de documento #{{ $monitor['ultima']->id }} em {{ $monitor['ultima']->nfse_enriquecimento_em->format('d/m/Y H:i:s') }}</p>
                @endif
                @if($monitor['minutos'] !== null)
                    <p class="font-medium">{{ $monitor['minutos'] }} min desde o último resultado ou referência inicial.
                        @if($monitor['alerta']) Possível parada. Verifique a fila e os sinais dos processadores. @endif
                    </p>
                @endif
                <details>
                    <summary class="cursor-pointer font-medium">Períodos e tentativas recentes</summary>
                    @foreach($monitor['historico'] as $janela)
                        <p>{{ $janela->periodo_inicio?->format('d/m/Y') }} · {{ $janela->status }} · tentativa {{ $janela->tentativa }} · {{ $janela->updated_at?->format('d/m H:i') }}</p>
                    @endforeach
                    @forelse($monitor['eventos'] as $evento)
                        <p>{{ date('d/m H:i:s', $evento['em']) }} · #{{ $evento['id'] }} · {{ str_replace('_', ' ', $evento['evento']) }} {{ $evento['motivo'] }}</p>
                    @empty
                        <p>Sem eventos recentes de XML em cache.</p>
                    @endforelse
                </details>
                @if($monitor['pendentes'] || $monitor['falhas'])
                    @if((int) session('empresa_selecionada_id') === (int) $empresaFiltro && app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir())
                        <button type="button" wire:click="retomarXml({{ (int) $empresaFiltro }})" wire:loading.attr="disabled"
                            wire:confirm="Tentar novamente as falhas e pendências de acesso desta empresa? Os XMLs conferidos serão preservados."
                            class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-800 hover:bg-gray-50 disabled:opacity-50">Retomar XMLs pendentes</button>
                        <span wire:loading wire:target="retomarXml">Verificando despacho...</span>
                    @else
                        <p>Para retomar, selecione a empresa na Central com permissão de emissão.</p>
                    @endif
                @endif
            </section>
        @else
            <p class="p-4 text-sm text-gray-600">Filtre por empresa para acompanhar o histórico e o despacho dos XMLs de NFS-e.</p>
        @endif
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead class="border-b border-gray-200 bg-gray-50 text-xs uppercase text-gray-600"><tr><th class="px-5 py-3">Tarefa e empresa</th><th class="px-5 py-3">Situação</th><th class="px-5 py-3">Ordem de espera</th><th class="px-5 py-3">Criada</th><th class="px-5 py-3 text-right">Ação</th></tr></thead>
                <tbody class="divide-y divide-gray-100">
                    @forelse($tarefas as $tarefa)
                        <tr wire:key="fila-{{ $tarefa['acao'] }}-{{ $tarefa['alvo'] }}">
                            <td class="min-w-[240px] px-5 py-4 align-top">
                                <p class="font-medium text-gray-900">{{ $tarefa['titulo'] }}</p>
                                <p class="mt-1 text-gray-600">{{ $tarefa['empresa'] }}</p>
                                <p class="mt-1 text-xs text-gray-500">{{ \App\Services\FilaProcessamento::nomeFila($tarefa['fila']) }}
                                    @if($tarefa['total'] !== null)
                                        <span> · {{ $tarefa['concluidas'] }} de {{ $tarefa['total'] }} concluídas</span>
                                    @endif
                                </p>
                            </td>
                            <td class="min-w-[210px] px-5 py-4 align-top">
                                <span class="inline-flex rounded-full px-2.5 py-1 text-xs font-medium {{ $tarefa['processando'] ? 'bg-indigo-100 text-indigo-800' : 'bg-gray-100 text-gray-700' }}">{{ $tarefa['cancelado'] ? 'Finalizando cancelamento' : ($tarefa['processando'] ? 'Em execução' : 'Aguardando') }}</span>
                                <p class="mt-2 text-xs text-gray-500">{{ $tarefa['aguardando'] }} aguardando · {{ $tarefa['processando'] }} em execução</p>
                                @if($tarefa['etapa'])<p class="mt-1 max-w-xs text-xs text-gray-600">{{ $tarefa['etapa'] }}</p>@endif
                            </td>
                            <td class="px-5 py-4 align-top text-gray-600">@if($tarefa['processando']) Em execução @elseif($tarefa['posicao'] === 1) Próxima da fila @else {{ max(0, (int) $tarefa['posicao'] - 1) }} tarefa(s) antes @endif</td>
                            <td class="whitespace-nowrap px-5 py-4 align-top text-gray-600" title="{{ \Carbon\Carbon::createFromTimestamp($tarefa['criada'])->timezone(config('app.timezone'))->format('d/m/Y H:i:s') }}">{{ \Carbon\Carbon::createFromTimestamp($tarefa['criada'])->diffForHumans() }}</td>
                            <td class="whitespace-nowrap px-5 py-4 text-right align-top">
                                @if($tarefa['cancelavel'])
                                    <button type="button" wire:click="cancelar('{{ $tarefa['acao'] }}', '{{ $tarefa['alvo'] }}')" wire:loading.attr="disabled" wire:target="cancelar"
                                        wire:confirm="{{ $tarefa['acao'] === 'emissao' ? 'Interromper este lote? A nota atual será concluída antes de parar as seguintes.' : 'Cancelar esta solicitação? As tarefas já iniciadas poderão terminar.' }}"
                                        class="rounded-lg border border-red-200 px-3 py-2 text-xs font-medium text-red-700 hover:bg-red-50 disabled:opacity-50">{{ $tarefa['acao'] === 'emissao' ? 'Interromper lote' : ($tarefa['acao'] === 'enderecos' ? 'Cancelar busca' : 'Cancelar tarefa') }}</button>
                                @else<span class="text-gray-400">—</span>@endif
                            </td>
                        </tr>
                    @empty<tr><td colspan="5" class="px-5 py-10 text-center text-gray-500">Nenhuma tarefa em andamento para os filtros selecionados.</td></tr>@endforelse
                </tbody>
            </table>
        </div>
        @if($tarefas->hasPages())<div class="border-t border-gray-200 p-5">{{ $tarefas->links() }}</div>@endif
        <p class="border-t border-gray-100 px-5 py-3 text-xs text-gray-500">A ordem considera as tarefas visíveis na mesma fila. As solicitações podem reunir várias tarefas.</p>
    </section>

    @if($dados['falhas'])
        <section class="rounded-xl border border-gray-200 bg-white p-5">
            <h2 class="font-semibold text-gray-900">Falhas recentes</h2>
            <div class="mt-3 divide-y divide-gray-100">@foreach($dados['falhas'] as $falha)<div class="flex flex-col justify-between gap-2 py-3 text-sm sm:flex-row"><div><p class="font-medium text-gray-800">{{ $falha['titulo'] }} · {{ $falha['empresa'] }}</p><p class="mt-1 text-gray-600">{{ $falha['motivo'] }}</p></div><time class="shrink-0 text-xs text-gray-500">{{ \Carbon\Carbon::parse($falha['data'])->format('d/m/Y H:i') }}</time></div>@endforeach</div>
        </section>
    @endif
</div>
