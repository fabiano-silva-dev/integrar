<div class="mt-6">
    <div wire:loading.flex wire:target="emitirLote,corrigirCepEReenviar" role="dialog" aria-modal="true" aria-label="Preparando emissão" class="fixed inset-0 z-50 items-center justify-center bg-black/40 p-4">
        <div class="bg-white rounded-lg shadow-md p-6 w-full max-w-lg space-y-3">
            <h3 class="text-xl font-bold">Preparando emissão das notas</h3>
            <p role="status">Conferindo os dados e organizando as notas para envio.</p>
            <p class="text-sm text-gray-600">Aguarde. O processamento será iniciado em seguida.</p>
        </div>
    </div>
    @if($loteAndamento)
        @php
            $contagemAndamento = collect($loteAndamento->emissao['itens'] ?? [])->countBy('status');
            $finalizadas = ($contagemAndamento['emitida'] ?? 0) + ($contagemAndamento['erro'] ?? 0) + ($contagemAndamento['incerta'] ?? 0) + ($contagemAndamento['liberada'] ?? 0);
            $emAndamento = $loteAndamento->status === 'emitindo';
            $etapaAtual = $notaAndamento?->portal['progresso'] ?? null;
            $textoEtapa = $notaAndamento ? (\App\Services\Nfse\AndamentoNfse::ETAPAS_NOTA[$etapaAtual] ?? 'Conferindo as informações da nota') : 'Aguardando o processamento das próximas notas';
        @endphp
        <div wire:key="andamento-lote-{{ $loteAndamento->id }}" @if($emAndamento) wire:poll.2s @endif role="dialog" aria-modal="true" aria-label="Acompanhar emissão" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
            <div class="bg-white rounded-lg shadow-md p-6 w-full max-w-lg space-y-4">
                <div class="flex items-center justify-between gap-3">
                    <h3 class="text-xl font-bold">{{ $emAndamento ? 'Emitindo notas fiscais' : ($loteAndamento->status === 'concluido' ? 'Emissão concluída' : 'Processamento finalizado — confira o resultado') }}</h3>
                    <button type="button" wire:click="fecharAndamentoLote" class="text-blue-700">{{ $emAndamento ? 'Minimizar' : 'Fechar' }}</button>
                </div>
                <p class="text-sm text-gray-600">Lote #{{ $loteAndamento->id }} · {{ $finalizadas }} de {{ $loteAndamento->quantidade }} notas analisadas</p>
                <progress class="w-full" value="{{ $finalizadas }}" max="{{ max(1, $loteAndamento->quantidade) }}"></progress>
                @if($emAndamento)
                    <p class="font-medium" role="status" aria-live="polite">{{ $textoEtapa }}</p>
                    @if($notaAndamento)<p class="text-sm">{{ data_get($notaAndamento->snapshot, 'tomador.nome') }}</p>@endif
                @endif
                <div class="grid grid-cols-2 gap-3 text-sm">
                    <div class="bg-gray-50 rounded-md p-3"><strong>{{ $contagemAndamento['emitida'] ?? 0 }}</strong> emitidas</div>
                    <div class="bg-gray-50 rounded-md p-3"><strong>{{ $contagemAndamento['erro'] ?? 0 }}</strong> com pendências</div>
                    <div class="bg-gray-50 rounded-md p-3"><strong>{{ $contagemAndamento['incerta'] ?? 0 }}</strong> a confirmar</div>
                    <div class="bg-gray-50 rounded-md p-3"><strong>{{ $contagemAndamento['pendente'] ?? 0 }}</strong> aguardando</div>
                </div>
                <p class="text-sm text-gray-600">{{ $emAndamento ? 'Você pode minimizar esta janela. A emissão continuará.' : 'Confira as notas e eventuais pendências no lote. Notas sem confirmação não devem ser reenviadas.' }}</p>
                @unless($emAndamento)<button type="button" wire:click="conferirAndamentoLote" class="text-blue-700">Conferir resultado</button>@endunless
            </div>
        </div>
    @endif
    <h2 class="text-xl font-bold text-gray-800">Conferência e lotes <span class="ml-1 align-middle rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600">Ferramenta avançada</span></h2>
    <p class="text-sm text-gray-600 mt-1">Revise rascunhos de todas as origens. Após preparar o lote, utilize Emitir notas do lote na lista abaixo para iniciar a emissão real.</p>
    <p class="text-sm text-gray-600 mt-1">Para o dia a dia, emita pela <a href="{{ route('nfse.central', ['aba' => 'importar']) }}" class="font-medium text-blue-700 hover:underline">Importar planilha</a> (botão Emitir notas na lista de importações), pelas <a href="{{ route('nfse.central', ['aba' => 'recorrencias']) }}" class="font-medium text-blue-700 hover:underline">Recorrências</a> ou pela própria nota em Notas de serviço.</p>
    @if(session('nfse_conferencia_mensagem') && ! $errors->any())<p role="status" class="mt-3 text-gray-800">{{ session('nfse_conferencia_mensagem') }}</p>@endif
    @if($errors->any())<div role="alert" class="mt-3 border border-red-300 rounded-md bg-red-50 p-3 text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-4">
        <label class="block text-sm">Competência<input type="month" wire:model.live="mes" class="w-full rounded-md border-gray-300"></label>
        <label class="block text-sm">Situação<select wire:model.live="status" class="w-full rounded-md border-gray-300"><option value="rascunho">Rascunhos</option><option value="em_lote">Em lote</option><option value="emitida">Emitidas</option><option value="descartada">Descartadas</option><option value="">Todas</option></select></label>
        <label class="block text-sm">Buscar<input type="search" wire:model.live.debounce.300ms="busca" placeholder="Tomador, documento ou serviço" class="w-full rounded-md border-gray-300"></label>
    </div>
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mt-4">
        <div class="bg-gray-50 rounded-md p-3"><p class="text-sm text-gray-600">Notas no filtro</p><p class="text-xl font-bold">{{ $notas->total() }}</p></div>
        <div class="bg-gray-50 rounded-md p-3"><p class="text-sm text-gray-600">Selecionadas</p><p class="text-xl font-bold">{{ count($selecionadas) }}</p></div>
        <div class="bg-gray-50 rounded-md p-3"><p class="text-sm text-gray-600">Valor selecionado</p><p class="text-xl font-bold">{{ $selecaoValida ? 'R$ '.\App\Services\Nfse\ConferenciaNfse::formatarValor($total) : 'Seleção desatualizada' }}</p></div>
    </div>
    <div class="flex flex-wrap items-center gap-3 mt-4">
        <label class="flex items-center gap-2 border border-gray-300 rounded-lg px-4 py-2 font-medium cursor-pointer">
            <input type="checkbox" class="rounded border-gray-300 text-blue-600"
                data-selecao-geral wire:key="conf-selecao-geral-{{ $todasSelecionadas ? 'todas' : ($selecionadas === [] ? 'nenhuma' : 'parcial') }}"
                x-data x-init="$el.indeterminate = {{ !$todasSelecionadas && $selecionadas !== [] ? 'true' : 'false' }}"
                wire:click.prevent="{{ $todasSelecionadas ? 'limparSelecao' : 'selecionarTodas' }}"
                wire:loading.attr="disabled" @checked($todasSelecionadas)
                @disabled(!$selecaoValida || $quantidadeSelecionavel === 0 || $quantidadeSelecionavel > \App\Services\Nfse\ConferenciaNfse::LIMITE)>
            Selecionar todas ({{ $quantidadeSelecionavel }})
        </label>
        <button type="button" wire:click="limparSelecao" wire:loading.attr="disabled" @disabled($selecionadas === []) class="border border-gray-300 px-4 py-2 rounded-lg">Limpar seleção</button>
        @if($podeExcluir && $selecionadas !== [])
            <button type="button" wire:click="descartar" wire:confirm="Excluir {{ count($selecionadas) }} rascunhos do IntegraExpert? O histórico será preservado. Rascunhos no Portal Nacional continuarão lá. Nenhuma NFS-e será cancelada." wire:loading.attr="disabled" @disabled(!$podeExcluirSelecao) class="border border-red-300 text-red-700 px-4 py-2 rounded-lg disabled:opacity-50">Excluir selecionadas ({{ count($selecionadas) }})</button>
            @if(!$podeExcluirSelecao && $selecaoValida)<p class="text-sm text-red-700">A seleção contém rascunhos que não podem ser excluídos com segurança.</p>@endif
        @endif
    </div>
    @if($quantidadeSelecionavel > \App\Services\Nfse\ConferenciaNfse::LIMITE)
        <p class="text-sm text-gray-600 mt-2">Há mais de 200 rascunhos. Restrinja os filtros antes de selecionar todos.</p>
    @endif
    @unless($selecaoValida)<p class="text-red-700 mt-3">Há notas alteradas por outro operador. Limpe a seleção e selecione novamente.</p>@endunless
    <div class="overflow-x-auto mt-3">
        <table class="min-w-full divide-y divide-gray-200 text-sm">
            <thead><tr><th class="p-3">Sel.</th><th class="text-left p-3">Tomador</th><th class="text-left p-3">Serviço / descrição</th><th class="text-left p-3">Competência / origem</th><th class="text-right p-3">Valor</th><th class="text-right p-3">Mês anterior*</th><th class="text-left p-3">Situação / alertas</th><th class="text-left p-3">Ação</th></tr></thead>
            <tbody>
            @forelse($notas as $nota)
                <tr wire:key="conf-nota-{{ $nota->id }}" class="{{ isset($selecionadas[$nota->id]) ? 'bg-gray-50' : '' }}">
                    <td class="p-3 text-center">@if($nota->status === 'rascunho')<input type="checkbox" wire:click="alternar({{ $nota->id }})" @checked(isset($selecionadas[$nota->id])) aria-label="Selecionar nota {{ $nota->id }}" wire:loading.attr="disabled">@endif</td>
                    <td class="p-3">{{ data_get($nota->snapshot, 'tomador.nome') }}<p class="text-gray-600">{{ data_get($nota->snapshot, 'tomador.documento') }}</p></td>
                    <td class="p-3">{{ data_get($nota->snapshot, 'servico.nome') }}<p class="text-gray-600">{{ $nota->descricao }}</p></td>
                    <td class="p-3">{{ $nota->competencia->format('d/m/Y') }}<p class="text-gray-600">Nota interna #{{ $nota->id }}</p><p class="text-gray-600">{{ $nota->recorrencia_id ? 'Recorrência #'.$nota->recorrencia_id : ($nota->importacao_id ? 'Planilha #'.$nota->importacao_id.' · linha '.$nota->linha_importacao : 'Avulsa') }}</p></td>
                    <td class="p-3 text-right">R$ {{ \App\Services\Nfse\ConferenciaNfse::formatarValor($nota->valor) }}</td>
                    <td class="p-3 text-right">@if($detalhes[$nota->id]['anterior'] !== null)R$ {{ \App\Services\Nfse\ConferenciaNfse::formatarValor($detalhes[$nota->id]['anterior']) }} @if($detalhes[$nota->id]['anterior'] !== $nota->valor)<p class="text-gray-600">Valor diferente</p>@endif @else — @endif</td>
                    <td class="p-3">{{ match($nota->status) {'rascunho'=>'Rascunho','em_lote'=>$nota->situacaoOperacional(), 'emitida'=>'Emitida','descartada'=>'Descartada',default=>$nota->status} }}@foreach($detalhes[$nota->id]['alertas'] as $alerta)<p class="text-red-700">{{ $alerta }}</p>@endforeach</td>
                    <td class="p-3"><button wire:loading.attr="disabled" type="button" wire:click="visualizarNota({{ $nota->id }})" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>Visualizar nota</button> @if($nota->status === 'rascunho')<button wire:loading.attr="disabled" type="button" wire:click="abrirEdicao({{ $nota->id }})" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m15 5 4 4M4 20l4-1 13-13-4-4L4 15Z"/></svg>Editar</button>@endif
                        @if($podeExcluir && app(\App\Services\Nfse\ConferenciaNfse::class)->podeDescartar($nota))
                            <button type="button" wire:click="excluirRascunho({{ $nota->id }}, {{ $nota->versao }})" wire:confirm="Excluir este rascunho do IntegraExpert? O histórico será preservado. Rascunhos no Portal Nacional continuarão lá. Nenhuma NFS-e será cancelada." wire:loading.attr="disabled" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-red-300 bg-white text-red-700 hover:bg-red-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18M8 6V4h8v2M5 6l1 15h12l1-15M10 10v7M14 10v7"/></svg>Excluir</button>
                        @endif
                    </td>
                </tr>
                @if(isset($versaoEdicao[$nota->id]))
                    <tr wire:key="conf-editar-{{ $nota->id }}"><td colspan="8" class="p-3 bg-gray-50">
                        <form wire:submit="salvarEdicao" class="grid grid-cols-1 md:grid-cols-2 gap-4">
                            <div class="block text-sm">Tomador
                                @php $tomadorEdicao = $tomadores->firstWhere('id', (int) ($edicao['tomador_id'] ?? 0)); @endphp
                                <x-nfse.combobox :bloqueado="(bool) $nota->recorrencia_id" :selecionado="filled($edicao['tomador_id'] ?? null)" :rotulo="$tomadorEdicao ? $tomadorEdicao->nome.' — '.$tomadorEdicao->documento : ''" busca-model="buscaTomadorEdicao" :busca-valor="$buscaTomadorEdicao" :resultados="$opcoesTomadorEdicao" selecionar-method="escolherTomadorEdicao" limpar-method="limparTomadorEdicao" placeholder="Busque pelo nome ou documento" vazio="Nenhum tomador encontrado." :sem-resultados="blank($edicao['tomador_id'] ?? null) && $opcoesTomadorEdicao === []" />
                            </div>
                            <label class="block text-sm">Competência<input type="date" wire:model="edicao.competencia" required class="w-full rounded-md border-gray-300"></label>
                            <div class="block text-sm">Serviço
                                @php $servicoEdicao = $servicos->firstWhere('id', (int) ($edicao['servico_id'] ?? 0)); @endphp
                                <x-nfse.combobox :bloqueado="(bool) $nota->recorrencia_id" :selecionado="filled($edicao['servico_id'] ?? null)" :rotulo="$servicoEdicao->nome ?? ''" busca-model="buscaServicoEdicao" :busca-valor="$buscaServicoEdicao" :resultados="$opcoesServicoEdicao" selecionar-method="escolherServicoEdicao" limpar-method="limparServicoEdicao" placeholder="Busque pelo nome do serviço" vazio="Nenhum serviço encontrado." :sem-resultados="blank($edicao['servico_id'] ?? null) && $opcoesServicoEdicao === []" />
                            </div>
                            <label class="block text-sm">Valor
                                <x-nfse.input-moeda wire:model="edicao.valor" required class="w-full rounded-md border-gray-300" />
                            </label>
                            <label class="block text-sm md:col-span-2">Descrição<textarea wire:model="edicao.descricao" required rows="3" class="w-full rounded-md border-gray-300"></textarea></label>
                            <div class="flex gap-2 md:col-span-2"><button type="submit" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg">Salvar revisão</button><button type="button" wire:click="cancelarEdicao" class="bg-white px-4 py-2 rounded-lg">Cancelar</button></div>
                        </form>
                    </td></tr>
                @endif
            @empty <tr><td colspan="8" class="p-3 text-gray-600">Nenhuma nota encontrada.</td></tr> @endforelse
            </tbody>
        </table>
    </div>
    <p class="text-sm text-gray-600 mt-2">* Comparação com o único registro não descartado do mesmo tomador e serviço no mês anterior, quando existir. Não representa necessariamente nota autorizada.</p>
    {{ $notas->links() }}
    @if($selecionadas !== [] && $selecaoValida)
        <div class="mt-6 border border-gray-200 rounded-md p-4">
            <h3 class="font-bold text-gray-800">Alterar selecionadas</h3>
            <p class="text-sm text-gray-600">Somente os campos preenchidos serão alterados; a descrição não muda automaticamente ao trocar o serviço.</p>
            <form wire:submit="alterarMassa" class="grid grid-cols-1 md:grid-cols-2 gap-4 mt-3">
                <div class="block text-sm">Serviço
                    @php $servicoMassa = $servicos->firstWhere('id', (int) ($massa['servico_id'] ?? 0)); @endphp
                    <x-nfse.combobox :selecionado="filled($massa['servico_id'] ?? null)" :rotulo="$servicoMassa->nome ?? ''" busca-model="buscaServicoMassa" :busca-valor="$buscaServicoMassa" :resultados="$opcoesServicoMassa" selecionar-method="escolherServicoMassa" limpar-method="limparServicoMassa" placeholder="Manter atual — busque para trocar" vazio="Nenhum serviço encontrado." :sem-resultados="blank($massa['servico_id'] ?? null) && $opcoesServicoMassa === [] && $buscaServicoMassa !== ''" />
                </div>
                <label class="block text-sm">Valor
                    <x-nfse.input-moeda wire:model="massa.valor" placeholder="Manter atual" class="w-full rounded-md border-gray-300" />
                </label>
                <label class="block text-sm md:col-span-2">Descrição<textarea wire:model="massa.descricao" rows="2" placeholder="Manter atual" class="w-full rounded-md border-gray-300"></textarea></label>
                <div><button type="submit" wire:confirm="Aplicar os campos preenchidos a todas as notas selecionadas?" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg">Aplicar alterações</button></div>
            </form>
            @if($alertasSelecionados !== [])<p class="text-red-700 mt-4">{{ count($alertasSelecionados) }} selecionadas com possível duplicidade. Notas internas: {{ implode(', #', array_slice($alertasSelecionados, 0, 20)) }}{{ count($alertasSelecionados) > 20 ? '…' : '' }}. Revise antes de preparar.</p>@endif
            <label class="block text-sm mt-4">Justificativa para possíveis duplicidades (quando houver)<textarea wire:model="justificativa" maxlength="1000" rows="2" placeholder="Explique por que as notas semelhantes são legítimas." class="w-full rounded-md border-gray-300"></textarea></label>
            <div class="flex flex-wrap gap-2 mt-3">
                <button type="button" wire:click="prepararLote" wire:confirm="Preparar {{ count($selecionadas) }} notas no valor total de R$ {{ \App\Services\Nfse\ConferenciaNfse::formatarValor($total) }}? Não haverá transmissão fiscal." wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg">Preparar lote</button>
            </div>
        </div>
    @endif
    <h3 class="text-xl font-bold text-gray-800 mt-6">Lotes da competência</h3>
    <div class="overflow-x-auto mt-3"><table class="min-w-full divide-y divide-gray-200 text-sm"><thead><tr><th class="text-left p-3">Lote</th><th class="text-left p-3">Preparado em</th><th class="text-right p-3">Notas</th><th class="text-right p-3">Valor</th><th class="text-left p-3">Situação</th><th class="text-left p-3">Ação</th></tr></thead><tbody>
        @forelse($lotes as $lote)
            <tr wire:key="conf-lote-{{ $lote->id }}">
                @php
                    $contagem = collect($lote->emissao['itens'] ?? [])->countBy('status');
                @endphp
                <td class="p-3">#{{ $lote->id }}</td><td class="p-3">{{ $lote->created_at->format('d/m/Y H:i') }}</td><td class="p-3 text-right">{{ $lote->quantidade }}</td><td class="p-3 text-right">R$ {{ \App\Services\Nfse\ConferenciaNfse::formatarValor($lote->valor_total) }}</td>
                <td class="p-3">{{ match($lote->status) {'preparado'=>'Preparado — não transmitido','emitindo'=>'Em processamento','concluido'=>'Concluído','com_pendencias'=>'Concluído com pendências','interrompido'=>'Interrompido',default=>'Desfeito'} }}
                    @if($lote->emissao)<p class="text-sm">{{ $contagem['emitida'] ?? 0 }} emitidas · {{ $contagem['erro'] ?? 0 }} erros · {{ $contagem['incerta'] ?? 0 }} a confirmar · {{ $contagem['liberada'] ?? 0 }} liberadas</p>@endif
                </td>
                <td class="p-3">
                    @if($lote->status === 'emitindo' && !$loteAndamento)<p wire:poll.5s class="text-sm mb-2">Atualizando andamento...</p>@endif
                    <div class="flex flex-wrap items-center gap-2">
                    @if(in_array($lote->status, ['emitindo','concluido','com_pendencias','interrompido'],true))<button wire:loading.attr="disabled" type="button" wire:click="acompanharLote({{ $lote->id }})" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12h4l3-8 4 16 3-8h4"/></svg>Acompanhar emissão</button>@endif
                    <button wire:loading.attr="disabled" type="button" wire:click="visualizarLote({{ $lote->id }})" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>Visualizar notas</button>
                    @if(app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir() && ($lote->status === 'preparado' || (in_array($lote->status,['com_pendencias','interrompido'],true) && (($contagem['erro'] ?? 0) + ($contagem['pendente'] ?? 0) > 0))))
                        <button type="button" wire:click="emitirLote({{ $lote->id }})" wire:confirm="Confirma a emissão REAL das NFS-e disponíveis deste lote? Os parâmetros faltantes serão completados pelo perfil vigente; notas importadas ou recorrentes receberão os parâmetros atuais do serviço e perfil. Notas com resultado incerto não serão reenviadas." wire:loading.attr="disabled" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-blue-600 bg-blue-600 text-white hover:bg-blue-700"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m22 2-7 20-4-9-9-4 20-7ZM22 2 11 13"/></svg>{{ $lote->status === 'preparado' ? 'Emitir notas do lote' : 'Reprocessar pendências seguras' }}</button>
                    @endif
                    @if($lote->status === 'preparado')<button type="button" wire:click="desfazerLote({{ $lote->id }})" wire:confirm="Desfazer lote e liberar os rascunhos?" wire:loading.attr="disabled" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-red-300 bg-white text-red-700 hover:bg-red-50 focus-visible:ring-red-500"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m9 5-6 6 6 6M3 11h10a7 7 0 0 1 7 7"/></svg>Desfazer lote</button>@endif
                    </div>
                </td>
            </tr>
        @empty <tr><td colspan="6" class="p-3 text-gray-600">Nenhum lote nesta competência.</td></tr> @endforelse
    </tbody></table></div>
    {{ $lotes->links() }}
    @if($loteDetalhes)
        <div class="mt-4 border border-gray-300 rounded-lg p-4" wire:key="lote-detalhes-{{ $loteDetalhes->id }}" x-data x-init="$nextTick(() => $el.scrollIntoView({block: 'nearest'}))">
            <div class="flex flex-wrap justify-between gap-2"><h3 class="font-bold text-xl">Notas do lote #{{ $loteDetalhes->id }}</h3><button type="button" wire:click="fecharLote" class="text-blue-600">Fechar</button></div>
            @php
                $contagemDetalhes = collect($loteDetalhes->emissao['itens'] ?? [])->countBy('status');
            @endphp
            <p class="mt-2 text-sm">{{ $contagemDetalhes['emitida'] ?? 0 }} emitidas de {{ $loteDetalhes->quantidade }} · {{ $contagemDetalhes['erro'] ?? 0 }} erros · {{ $contagemDetalhes['incerta'] ?? 0 }} a confirmar · {{ $contagemDetalhes['pendente'] ?? 0 }} aguardando · {{ $contagemDetalhes['liberada'] ?? 0 }} liberadas para correção</p>
            <p class="text-sm text-gray-600 mt-2">Emissões sem confirmação exigem consulta ao Portal Nacional. Não são reenviadas automaticamente.</p>
            <div class="overflow-x-auto mt-3"><table class="min-w-full text-sm"><thead><tr><th class="text-left p-2">Tomador</th><th class="text-right p-2">Valor</th><th class="text-left p-2">Resultado</th><th class="text-left p-2">Documentos</th></tr></thead><tbody>
                @foreach($notasLote as $n)
                    @php
                        $item = $loteDetalhes->emissao['itens'][$n->id] ?? [];
                        $recuperavel = \App\Services\Nfse\DiagnosticoEmissaoNfse::recuperavel($n) && ($item['status'] ?? '') === 'incerta';
                    @endphp
                    <tr class="border-b" wire:key="emissao-item-{{ $n->id }}">
                        <td class="p-2">{{ $n->snapshot['tomador']['nome'] ?? '' }}</td><td class="p-2 text-right">R$ {{ \App\Services\Nfse\ConferenciaNfse::formatarValor($n->valor) }}</td>
                        <td class="p-2">{{ $recuperavel ? 'Falha antes da transmissão' : match($item['status'] ?? '') {'emitida'=>'Emitida','erro'=>'Erro','incerta'=>'A confirmar no portal','processando'=>'Processando','pendente'=>'Aguardando',default=>$n->situacaoOperacional()} }}<p class="text-sm text-gray-600">{{ $recuperavel ? 'O portal rejeitou o salvamento da nota. Libere para correção.' : ($item['mensagem'] ?? '') }}</p>@if(filled($item['etapa'] ?? null))<p class="text-sm">{{ \App\Services\Nfse\DiagnosticoEmissaoNfse::etapa($item['etapa']) }} @if(filled($item['campo'] ?? null)) · {{ $item['campo'] }}@endif</p>@endif @if(!empty($item['cep']) && ($item['status'] ?? '') === 'erro')<p class="mt-1 rounded-md bg-amber-50 p-2 text-sm text-amber-900">{{ \App\Services\Nfse\CepRejeitadoNfse::texto($item['cep']) }}</p>@endif</td>
                        <td class="p-2">
                            <button wire:loading.attr="disabled" type="button" wire:click="visualizarNota({{ $n->id }}, {{ $loteDetalhes->id }})" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>Visualizar nota</button>
                            @if(in_array($loteDetalhes->status, ['com_pendencias','interrompido'], true) && ($recuperavel || (in_array($item['status'] ?? '', ['erro','pendente'], true) && empty($n->portal['tentativa_emissao']) && !in_array($n->portal['estado'] ?? '', ['salvando','emitindo','emitida','incerta'], true))))
                                <button wire:loading.attr="disabled" type="button" wire:click="liberarNotaLote({{ $loteDetalhes->id }}, {{ $n->id }})" wire:confirm="Liberar esta nota para correção? As demais notas permanecem no lote." class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m9 5-6 6 6 6M3 11h10a7 7 0 0 1 7 7"/></svg>Liberar para correção</button>
                            @endif
                            @if($podeExcluir && ($item['status'] ?? '') === 'erro' && filled($item['cep']['sugestao'] ?? null) && \App\Services\Nfse\EmissaoLoteNfse::podeEmitirNota($loteDetalhes, $n))
                                <button wire:loading.attr="disabled" type="button" wire:click="corrigirCepEReenviar({{ $loteDetalhes->id }}, {{ $n->id }}, {{ $n->versao }})" wire:confirm="O CEP de {{ $n->snapshot['tomador']['nome'] ?? 'tomador' }} passa de {{ \App\Services\Nfse\CepRejeitadoNfse::formatar($item['cep']['enviado']) }} para {{ \App\Services\Nfse\CepRejeitadoNfse::formatar($item['cep']['sugestao']) }} no cadastro do tomador, e a nota de R$ {{ \App\Services\Nfse\ConferenciaNfse::formatarValor($n->valor) }} é enviada de novo à SEFIN. As próximas notas deste tomador também usarão o novo CEP. As demais notas do lote não são transmitidas." data-confirm-titulo="Corrigir CEP e reenviar" data-confirm-rotulo="Corrigir CEP e reenviar" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-blue-600 bg-blue-600 text-white hover:bg-blue-700"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m22 2-7 20-4-9-9-4 20-7ZM22 2 11 13"/></svg>Corrigir CEP e reenviar</button>
                            @endif
                            @if(($item['status'] ?? '') === 'incerta' && !$recuperavel)
                                <a target="_blank" rel="noopener" href="https://www.nfse.gov.br/EmissorNacional" class="text-blue-600 ie-list-action">Consultar no Portal Nacional</a>
                            @endif
                            @if($n->status === 'emitida' && preg_match('/^[A-Za-z0-9]{50}$/D', $n->portal['chave'] ?? ''))
                                <a target="_blank" rel="noopener" href="https://www.nfse.gov.br/EmissorNacional/Notas/Visualizar/Index/{{ $n->portal['chave'] }}" class="text-blue-600 ie-list-action">Visualizar no portal</a>
                                <a target="_blank" rel="noopener" href="https://www.nfse.gov.br/EmissorNacional/Notas/Download/NFSe/{{ $n->portal['chave'] }}" class="text-blue-600 ie-list-action">XML</a>
                                <a target="_blank" rel="noopener" href="{{ route('nfse.notas.danfse', ['empresa' => $n->empresa_id, 'nota' => $n->id]) }}" class="text-blue-600 ie-list-action">PDF</a>
                            @endif
                        </td>
                    </tr>
                @endforeach
                @foreach($loteDetalhes->snapshot as $original)
                    @if(($loteDetalhes->emissao['itens'][$original['id']]['status'] ?? '') === 'liberada' || $loteDetalhes->status === 'desfeito')
                        <tr class="border-b" wire:key="emissao-liberada-{{ $original['id'] }}"><td class="p-2">{{ $original['snapshot']['tomador']['nome'] ?? '' }}</td><td class="p-2 text-right">R$ {{ \App\Services\Nfse\ConferenciaNfse::formatarValor($original['valor']) }}</td><td class="p-2">{{ $loteDetalhes->status === 'desfeito' ? 'Lote desfeito' : 'Liberada para correção' }}</td><td class="p-2"><button wire:loading.attr="disabled" type="button" wire:click="visualizarNota({{ $original['id'] }}, {{ $loteDetalhes->id }})" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>Visualizar nota</button></td></tr>
                    @endif
                @endforeach
            </tbody></table></div>
        </div>
    @endif
    @if($dadosNota)
        @include('livewire.nfse.partials.detalhes-nota-lote')
    @endif
</div>
