<div class="mt-5 space-y-4" @if($emissaoEmAndamento) wire:poll.5s @endif>
    @unless($configuracao?->habilitado_preparo)
        <div role="status" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">A emissão desta empresa ainda não foi habilitada no cadastro.</div>
    @endunless
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h2 class="text-sm font-semibold text-gray-800">{{ $modoPeriodoNota === 'mensal' ? 'Resumo da competência' : 'Resumo do período' }}</h2>
            <p class="mt-1 text-xs text-gray-500">Indicadores de todas as notas do período selecionado.</p>
        </div>
        <div class="flex flex-wrap items-end gap-3">
            <div role="group" aria-label="Tipo de período" class="inline-flex rounded-lg border border-gray-300 bg-gray-50 p-1 text-sm">
                @foreach(['mensal' => 'Competência', 'personalizado' => 'Período personalizado'] as $modo => $rotulo)
                    <button type="button" wire:click="selecionarPeriodoNotas('{{ $modo }}')" aria-pressed="{{ $modoPeriodoNota === $modo ? 'true' : 'false' }}" class="rounded-md px-3 py-2 font-medium {{ $modoPeriodoNota === $modo ? 'bg-white text-blue-700 shadow-sm' : 'text-gray-600 hover:text-gray-900' }}">{{ $rotulo }}</button>
                @endforeach
            </div>
            @if($modoPeriodoNota === 'mensal')
                <div class="flex items-end gap-1">
                    <button type="button" wire:click="navegarCompetencia(-1)" wire:loading.attr="disabled" wire:target="navegarCompetencia" aria-label="Mês anterior" title="Mês anterior" class="rounded-lg border border-gray-300 p-2 text-gray-700 hover:bg-gray-50 disabled:opacity-50">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m15 18-6-6 6-6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>
                    <label class="block text-xs font-medium text-gray-600">Competência
                        <input type="month" wire:model.live="competencia" class="mt-1 block rounded-lg border-gray-300 text-sm">
                    </label>
                    <button type="button" wire:click="navegarCompetencia(1)" wire:loading.attr="disabled" wire:target="navegarCompetencia" aria-label="Próximo mês" title="Próximo mês" class="rounded-lg border border-gray-300 p-2 text-gray-700 hover:bg-gray-50 disabled:opacity-50">
                        <svg class="h-5 w-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m9 18 6-6-6-6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </button>
                </div>
            @else
                <label class="block text-xs font-medium text-gray-600">Data inicial da competência
                    <input type="date" wire:model.live="dataInicialNota" class="mt-1 block rounded-lg border-gray-300 text-sm">
                </label>
                <label class="block text-xs font-medium text-gray-600">Data final da competência
                    <input type="date" wire:model.live="dataFinalNota" class="mt-1 block rounded-lg border-gray-300 text-sm">
                </label>
            @endif
        </div>
    </div>
    @if($modoPeriodoNota === 'personalizado' && ! \App\Services\Nfse\ListagemNotasNfse::periodoValido($dataInicialNota, $dataFinalNota))
        <p role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">Informe datas válidas, com a data final igual ou posterior à inicial.</p>
    @endif
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        @foreach(['' => ['Total de notas', $resumoNotas['total'], 'R$ '.number_format($resumoNotas['valor'], 2, ',', '.')], 'emitidas' => ['Emitidas', $resumoNotas['emitidas'], 'R$ '.number_format($resumoNotas['valor_emitido'], 2, ',', '.')], 'a_emitir' => ['A emitir', $resumoNotas['a_emitir'], 'R$ '.number_format($resumoNotas['valor_a_emitir'], 2, ',', '.').' · '.$resumoNotas['lotes'].' prontas'], 'pendencias' => ['Com pendências', $resumoNotas['pendencias'], 'Requerem atenção']] as $filtro => [$rotulo, $quantidade, $complemento])
            <button type="button" wire:click="$set('situacaoNota', '{{ $filtro }}')" aria-pressed="{{ $situacaoNota === $filtro ? 'true' : 'false' }}" class="rounded-xl border p-4 text-left transition hover:border-blue-400 focus:ring-2 focus:ring-blue-500 {{ $situacaoNota === $filtro ? 'border-blue-500 bg-blue-50' : 'border-gray-200 bg-white' }}">
                <span class="block text-sm font-medium text-gray-600">{{ $rotulo }}</span>
                <span class="mt-1 block text-2xl font-semibold tabular-nums {{ $filtro === 'emitidas' ? 'text-emerald-700' : ($filtro === 'pendencias' ? 'text-amber-800' : 'text-gray-900') }}">{{ number_format($quantidade, 0, ',', '.') }}</span>
                <span class="mt-1 block text-xs text-gray-600">{{ $complemento }}</span>
            </button>
        @endforeach
    </div>
    <section class="overflow-hidden rounded-xl border border-gray-200 bg-white" aria-label="Listagem de notas de serviço">
        <div class="flex flex-wrap gap-3 border-b border-gray-200 px-4 py-3">
            @foreach(['' => 'Todas', 'a_emitir' => 'A emitir', 'rascunhos' => 'Rascunhos', 'lotes' => 'Prontas para emissão', 'processamento' => 'Em processamento', 'pendencias' => 'Pendências', 'emitidas' => 'Emitidas', 'descartadas' => 'Descartadas'] as $filtro => $rotulo)
                <button type="button" wire:click="$set('situacaoNota', '{{ $filtro }}')" aria-pressed="{{ $situacaoNota === $filtro ? 'true' : 'false' }}" class="text-sm font-medium {{ $situacaoNota === $filtro ? 'text-blue-700 underline' : 'text-gray-600 hover:text-blue-700' }}">{{ $rotulo }} ({{ $resumoNotas[$filtro ?: 'total'] }})</button>
            @endforeach
        </div>
        @if($emissaoEmAndamento)
            <div role="status" class="border-b border-gray-200 bg-blue-50 p-3 text-sm text-blue-700">Emissão em andamento. A lista será atualizada automaticamente. Aguarde a conclusão antes de iniciar outra emissão.</div>
        @endif
        @if(in_array($situacaoNota, ['', 'a_emitir', 'lotes'], true) && $totalProntas > 0)
            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 bg-gray-50 p-4">
                <div>
                    <p class="text-sm font-semibold text-blue-700">{{ $totalProntas }} notas prontas para emissão</p>
                    <p class="text-xs text-gray-600">R$ {{ number_format($valorProntas, 2, ',', '.') }} · {{ $selecionadasListagem->count() }} selecionadas · R$ {{ number_format($selecionadasListagem->sum('valor'), 2, ',', '.') }}</p>
                </div>
                @if($configuracao?->habilitado_preparo && app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir())
                    <div class="flex flex-wrap gap-2">
                        <button type="button" wire:click="prepararEmissaoListagem" wire:loading.attr="disabled" @disabled($selecionadasListagem->isEmpty() || $emissaoEmAndamento) class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50">Emitir selecionadas ({{ $selecionadasListagem->count() }})</button>
                        <button type="button" wire:click="prepararEmissaoListagem(true)" wire:loading.attr="disabled" @disabled($emissaoEmAndamento) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Emitir todas ({{ $totalProntas }})</button>
                    </div>
                @endif
            </div>
        @endif
        @if($confirmacaoEmissao !== [])
            <div class="border-b border-gray-200 bg-blue-50 p-4" role="region" aria-label="Confirmar emissão">
                <p class="text-sm font-semibold text-gray-900">Confirmar emissão de {{ count($confirmacaoEmissao) }} notas?</p>
                <p class="mt-1 text-sm text-gray-700">Valor total: R$ {{ number_format($notasConfirmacao->sum('valor'), 2, ',', '.') }}. As demais notas não serão transmitidas.</p>
                <div class="mt-3 flex gap-2">
                    <button type="button" wire:click="cancelarEmissaoListagem" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700">Cancelar</button>
                    <button type="button" wire:click="confirmarEmissaoListagem" wire:loading.attr="disabled" @disabled($emissaoEmAndamento || $notasConfirmacao->count() !== count($confirmacaoEmissao)) class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">Confirmar emissão</button>
                </div>
            </div>
        @endif
        {{-- Conferência e lotes é ferramenta avançada: nos rascunhos, só os perfis avançados recebem o atalho; as pendências de lote mantêm o caminho de correção. --}}
        @if($situacaoNota === 'pendencias' || ($situacaoNota === 'rascunhos' && (auth()->user()?->isEscritorioAdmin() || auth()->user()?->isGerente() || auth()->user()?->isSuperAdmin())))
            <div class="border-b border-gray-200 bg-gray-50 p-3 text-sm text-gray-700">Confira ou corrija os dados em <a href="{{ route('nfse.central', ['aba' => 'conferencia', 'mes' => $competencia, 'situacao' => $situacaoNota === 'pendencias' ? 'em_lote' : 'rascunho']) }}" class="font-medium text-blue-700 hover:underline">Conferência e lotes</a>.</div>
        @endif
        <div class="flex flex-wrap items-end gap-3 border-b border-gray-200 p-4">
            <label class="min-w-[220px] flex-1 text-xs font-medium text-gray-600">Pesquisar
                <input type="search" wire:model.live.debounce.350ms="busca" maxlength="100" placeholder="Tomador, CPF/CNPJ, serviço, chave..." class="mt-1 block w-full rounded-lg border-gray-300 text-sm">
            </label>
            <label class="block text-xs font-medium text-gray-600">Lote
                <select wire:model.live="filtroLoteNota" class="mt-1 block rounded-lg border-gray-300 text-sm">
                    <option value="">Todos os lotes</option>
                    @foreach($lotesNotas as $id)<option value="{{ $id }}">#{{ $id }}</option>@endforeach
                </select>
            </label>
            <button type="button" wire:click="alternarAgrupamentoNotas" aria-pressed="{{ $agruparNotas ? 'true' : 'false' }}" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">{{ $agruparNotas ? 'Listar notas' : 'Agrupar por lote' }}</button>
            <label class="block text-xs font-medium text-gray-600">Origem
                <select wire:model.live="origemNota" class="mt-1 block rounded-lg border-gray-300 text-sm">
                    <option value="">Todas as origens</option><option value="avulsa">Avulsa</option><option value="planilha">Planilha</option><option value="recorrencia">Recorrência</option>
                </select>
            </label>
            <button type="button" wire:click="limparFiltrosNotas" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Limpar filtros</button>
            <div class="flex flex-wrap gap-2">
                <button type="button" wire:click="exportarNotas('xls')" wire:loading.attr="disabled" @disabled(!$registros->total()) class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-emerald-700 hover:bg-gray-50 disabled:opacity-50">Exportar Excel</button>
                <button type="button" wire:click="exportarNotas('pdf')" wire:confirm="Gerar um ZIP com os PDFs das notas emitidas que correspondem aos filtros atuais, em todas as páginas?" wire:loading.attr="disabled" @disabled(!$registros->total()) class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-blue-700 hover:bg-gray-50 disabled:opacity-50">Exportar PDFs em ZIP</button>
                <button type="button" wire:click="exportarNotas('xml')" wire:confirm="Gerar um ZIP com os XMLs das notas emitidas que correspondem aos filtros atuais, em todas as páginas? Notas canceladas ou com cancelamento pendente ficam de fora." wire:loading.attr="disabled" @disabled(!$registros->total()) class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-blue-700 hover:bg-gray-50 disabled:opacity-50">Exportar XMLs em ZIP</button>
            </div>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm text-gray-600">
            <span>{{ number_format($registros->total(), 0, ',', '.') }} nota(s) encontrada(s)</span>
            <span wire:loading wire:target="busca,competencia,navegarCompetencia,selecionarPeriodoNotas,dataInicialNota,dataFinalNota,situacaoNota,origemNota,ordenarNotas,notasPorPagina,limparFiltrosNotas" role="status">Atualizando…</span>
            <label class="text-xs">Por página <select wire:model.live="notasPorPagina" class="rounded-md border-gray-300 py-1 text-sm"><option value="20">20</option><option value="50">50</option><option value="100">100</option></select></label>
        </div>
        <div class="overflow-x-auto" wire:loading.class="opacity-60" wire:target="busca,competencia,navegarCompetencia,selecionarPeriodoNotas,dataInicialNota,dataFinalNota,situacaoNota,origemNota,ordenarNotas,notasPorPagina,limparFiltrosNotas">
            <table class="w-full divide-y divide-gray-200 text-sm">
                <thead class="bg-gray-50 text-xs font-semibold text-gray-600">
                    <tr>
                        <th scope="col" class="px-4 py-3">
                            @if($configuracao?->habilitado_preparo && app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir())
                                @php
                                    $prontasPagina = $registros->getCollection()->where('categoria_listagem', 'lotes');
                                @endphp
                                <input type="checkbox" wire:click="selecionarPaginaNotas" @checked($prontasPagina->isNotEmpty() && $prontasPagina->every(fn ($n) => isset($notasSelecionadas[$n->id]))) @disabled($prontasPagina->isEmpty() || $emissaoEmAndamento) aria-label="Selecionar notas prontas desta página" class="rounded border-gray-300 text-blue-600">
                            @endif
                        </th>
                        @foreach(['id'=>'Registro', 'snapshot->tomador->nome'=>'Tomador', 'servico'=>'Serviço', 'competencia'=>'Competência', 'valor'=>'Valor', 'situacao'=>'Situação', 'lote'=>'Lote', 'origem'=>'Origem', 'acoes'=>'Ações'] as $coluna => $rotulo)
                            <th scope="col" class="whitespace-nowrap px-4 py-3 {{ $coluna === 'valor' ? 'text-right' : 'text-left' }}" @if(in_array($coluna, \App\Services\Nfse\ListagemNotasNfse::ORDENS, true)) aria-sort="{{ $ordemNota === $coluna ? ($direcaoNota === 'asc' ? 'ascending' : 'descending') : 'none' }}" @endif>
                                @if(in_array($coluna, \App\Services\Nfse\ListagemNotasNfse::ORDENS, true))
                                    <button type="button" wire:click="ordenarNotas('{{ $coluna }}')" class="hover:text-blue-700">{{ $rotulo }} <span aria-hidden="true">{{ $ordemNota === $coluna ? ($direcaoNota === 'asc' ? '↑' : '↓') : '↕' }}</span></button>
                                @else {{ $rotulo }} @endif
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100">
                    @php
                        $loteAnterior = null;
                    @endphp
                    @forelse($registros as $registro)
                        @if($agruparNotas && ($loop->first || $loteAnterior !== $registro->lote_id))
                            <tr wire:key="grupo-notas-{{ $registro->id }}"><td colspan="10" class="bg-gray-50 px-4 py-3 font-semibold text-gray-700">
                                <div class="flex items-center justify-between gap-3">
                                    <span>{{ $registro->lote_id ? 'Lote #'.$registro->lote_id : 'Sem lote' }}</span>
                                    @if($registro->categoria_listagem === 'lotes' && $configuracao?->habilitado_preparo && app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir())
                                        <button type="button" wire:click="prepararEmissaoListagem(true, null, {{ $registro->lote_id }})" @disabled($emissaoEmAndamento) class="text-xs font-medium text-blue-700 hover:underline disabled:opacity-50 ie-list-action ie-list-action-primary">Emitir notas do lote conforme filtros</button>
                                    @endif
                                </div>
                            </td></tr>
                        @endif
                        @php
                            $loteAnterior = $registro->lote_id;
                        @endphp
                        @php
                            $avulsa = !$registro->importacao_id && !$registro->recorrencia_id && !$registro->lote_id;
                            $loteRegistro = $lotesDaPagina->get($registro->lote_id);
                            $itemLote = $loteRegistro?->emissao['itens'][$registro->id] ?? [];
                            $podeOperarLote = $loteRegistro && $configuracao?->habilitado_preparo && app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir();
                            $podeEmitirIndividual = $podeOperarLote && \App\Services\Nfse\EmissaoLoteNfse::podeEmitirNota($loteRegistro, $registro);
                            $urlLote = $loteRegistro ? route('nfse.central', ['aba' => 'conferencia', 'mes' => $loteRegistro->competencia->format('Y-m'), 'situacao' => 'em_lote', 'lote' => $loteRegistro->id]) : null;
                            $chave = $registro->portal['chave'] ?? null;
                            $temDocumento = $registro->status === 'emitida' && is_string($chave) && preg_match('/^[A-Za-z0-9]{50}$/D', $chave);
                            $estadoCancelamento = \App\Services\Nfse\CancelamentoApiNfse::estado($registro);
                            $podeGerirCancelamento = app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurar();
                            $cor = $estadoCancelamento === 'cancelada' ? 'bg-red-50 text-red-800' : match($registro->categoria_listagem) {
                                'emitidas' => 'bg-emerald-50 text-emerald-800',
                                'pendencias' => 'bg-amber-50 text-amber-900',
                                'processamento', 'lotes' => 'bg-blue-50 text-blue-800',
                                default => 'bg-gray-100 text-gray-700',
                            };
                            $origem = $registro->importacao_id ? 'Planilha #'.$registro->importacao_id : ($registro->recorrencia_id ? 'Recorrência #'.$registro->recorrencia_id : 'Avulsa');
                            $servicoNome = data_get($registro->snapshot, 'servico.nome');
                            $rascunhoAvulso = $avulsa && $registro->podeExcluirRascunho() && app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir();
                            $podeEmitirRascunho = $rascunhoAvulso && $configuracao?->habilitado_preparo;
                        @endphp
                        <tr wire:key="nota-{{ $registro->id }}" class="align-top hover:bg-gray-50">
                            <td class="px-4 py-3">
                                @if($registro->categoria_listagem === 'lotes' && $configuracao?->habilitado_preparo && app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir())
                                    <input type="checkbox" wire:click="alternarNotaSelecionada({{ $registro->id }})" @checked(isset($notasSelecionadas[$registro->id])) @disabled($emissaoEmAndamento) aria-label="Selecionar nota {{ $registro->id }}" class="rounded border-gray-300 text-blue-600">
                                @endif
                            </td>
                            <td class="px-4 py-3 font-medium text-gray-700">#{{ $registro->id }}</td>
                            <td class="px-4 py-3"><p class="font-medium text-gray-900">{{ data_get($registro->snapshot, 'tomador.nome') ?: 'Não informado' }}</p><p class="mt-1 whitespace-nowrap text-xs text-gray-500">{{ \App\Rules\CnpjOuCpfValido::format(data_get($registro->snapshot, 'tomador.documento')) }}</p></td>
                            <td class="px-4 py-3"><p class="font-medium text-gray-800">{{ $servicoNome ?: '—' }}</p>@if(filled($registro->descricao) && trim((string) $servicoNome) !== trim($registro->descricao))<p class="mt-1 max-w-xs truncate text-xs text-gray-500" title="{{ $registro->descricao }}">{{ $registro->descricao }}</p>@endif</td>
                            <td class="whitespace-nowrap px-4 py-3 text-gray-700">{{ $registro->competencia->format('d/m/Y') }}</td>
                            <td class="whitespace-nowrap px-4 py-3 text-right font-medium tabular-nums text-gray-900">R$ {{ number_format($registro->valor, 2, ',', '.') }}</td>
                            <td class="px-4 py-3"><span class="inline-block rounded-md px-2 py-1 text-xs font-medium {{ $cor }}">{{ match($registro->categoria_listagem) { 'lotes' => 'Pronta para emissão', 'processamento' => 'Em processamento', 'pendencias' => 'Com pendência', default => $registro->situacaoOperacional() } }}</span></td>
                            <td class="px-4 py-3 text-xs text-gray-600">{{ $registro->lote_id ? '#'.$registro->lote_id : '—' }}</td>
                            <td class="px-4 py-3 text-xs text-gray-600">{{ $origem }} @if($registro->importacao_id)<p class="mt-1">Linha {{ $registro->linha_importacao }}</p>@endif</td>
                            <td class="whitespace-nowrap px-4 py-3">
                                <div class="flex flex-wrap gap-2 text-xs font-medium">
                                    @if($avulsa)<button type="button" wire:click="abrirNota({{ $registro->id }})" class="text-blue-700 hover:underline ie-list-action">Abrir</button>
                                    @else<button type="button" wire:click="visualizarNota({{ $registro->id }})" wire:loading.attr="disabled" aria-haspopup="dialog" class="text-blue-700 hover:underline ie-list-action">Detalhes</button>@endif
                                    @if($podeEmitirIndividual)
                                        <button type="button" wire:click="emitirNotaDoLote({{ $registro->id }}, {{ $registro->versao }})" wire:confirm="Confirma a emissão real somente da nota #{{ $registro->id }}, no valor de R$ {{ number_format($registro->valor, 2, ',', '.') }}? As outras notas permanecerão no lote sem emissão." wire:loading.attr="disabled" @disabled($emissaoEmAndamento) class="ie-list-action ie-list-action-primary">Emitir nota</button>
                                    @endif
                                    @if($podeEmitirRascunho)
                                        <button type="button" wire:click="abrirEmissaoRascunho({{ $registro->id }})" wire:loading.attr="disabled" @disabled($emissaoEmAndamento) class="ie-list-action ie-list-action-primary" aria-label="Emitir a nota {{ $registro->id }}">Emitir</button>
                                    @endif
                                    @if($rascunhoAvulso)
                                        <button type="button" wire:click="excluirRascunhoListagem({{ $registro->id }}, {{ $registro->versao }})" wire:confirm="{{ 'O rascunho para '.(data_get($registro->snapshot, 'tomador.nome') ?: 'tomador não informado').', de R$ '.number_format($registro->valor, 2, ',', '.').', sairá da listagem. O histórico fica preservado e nenhuma NFS-e é cancelada.'.(filled($registro->portal['idr'] ?? null) ? ' O rascunho salvo no Portal Nacional continuará lá.' : '') }}" wire:loading.attr="disabled" data-confirm-titulo="Excluir rascunho #{{ $registro->id }}" data-confirm-rotulo="Excluir rascunho" class="ie-list-action ie-list-action-danger" aria-label="Excluir o rascunho {{ $registro->id }}">Excluir</button>
                                    @endif
                                    @if($podeOperarLote && $registro->status === 'em_lote' && ($registro->portal['canal'] ?? null) === 'api' && in_array($registro->portal['estado'] ?? '', ['incerta', 'emitindo'], true))
                                        <button type="button" wire:click="consultarEmissaoApi({{ $registro->id }})" wire:loading.attr="disabled" class="ie-list-action">Consultar na SEFIN</button>
                                    @endif
                                    @if($podeGerirCancelamento && \App\Services\Nfse\CancelamentoApiNfse::podeCancelar($registro))
                                        <button type="button" wire:click="abrirCancelamentoNfse({{ $registro->id }})" class="ie-list-action ie-list-action-danger" aria-label="Cancelar a NFS-e da nota {{ $registro->id }}">Cancelar NFS-e</button>
                                    @elseif($podeGerirCancelamento && \App\Services\Nfse\CancelamentoApiNfse::podeConsultar($registro))
                                        <button type="button" wire:click="consultarCancelamentoApi({{ $registro->id }})" wire:loading.attr="disabled" class="ie-list-action">Consultar cancelamento</button>
                                    @endif
                                    @if($temDocumento)
                                        <a href="{{ route('nfse.notas.danfse', ['empresa' => $empresa->id, 'nota' => $registro->id, 'download' => 1]) }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-1 text-blue-700 hover:underline ie-list-action" title="Baixar PDF" aria-label="Baixar PDF da nota {{ $registro->id }}"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 17v4h16v-4" stroke-linecap="round" stroke-linejoin="round"/></svg>PDF</a>
                                        <a href="{{ route('nfse.notas.xml', ['empresa' => $empresa->id, 'nota' => $registro->id]) }}" target="_blank" rel="noopener noreferrer" class="text-blue-700 hover:underline ie-list-action" aria-label="Baixar XML da nota {{ $registro->id }}">XML</a>
                                    @endif
                                </div>
                            </td>
                        </tr>
                        @if(!$avulsa && $notaConsultaId === $registro->id)
                            @php($consultaNota = compact('registro', 'loteRegistro', 'itemLote', 'podeOperarLote', 'podeEmitirIndividual', 'urlLote', 'chave', 'temDocumento'))
                        @endif
                    @empty
                        <tr><td colspan="10" class="px-4 py-12 text-center"><p class="font-semibold text-gray-800">Nenhuma nota encontrada</p><p class="mt-1 text-sm text-gray-500">Altere os filtros ou a competência para consultar outros registros.</p></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="border-t border-gray-200 p-4">{{ $registros->links() }}</div>
    </section>
    @if(!empty($consultaNota))
        @php(extract($consultaNota))
        <div wire:key="modal-consulta-nota-{{ $registro->id }}" class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true" aria-labelledby="titulo-consulta-nota" wire:keydown.escape.window="fecharConsultaNota" x-data x-init="$nextTick(() => $refs.fecharConsulta.focus())">
            <div class="flex max-h-[90vh] w-full max-w-3xl flex-col overflow-hidden rounded-xl bg-white shadow-2xl">
                <div class="flex items-start justify-between gap-3 border-b border-gray-100 px-5 py-4">
                    <h2 id="titulo-consulta-nota" class="text-lg font-semibold text-gray-900">Detalhes do registro #{{ $registro->id }}</h2>
                    <button type="button" x-ref="fecharConsulta" wire:click="fecharConsultaNota" class="text-xl leading-none text-gray-400 hover:text-gray-600" aria-label="Fechar">&times;</button>
                </div>
                <div class="overflow-y-auto px-5 py-4">
                    <div class="grid gap-3 text-sm md:grid-cols-3">
                                        <div><p class="text-xs text-gray-500">Tomador</p><p>{{ data_get($registro->snapshot, 'tomador.nome') }}</p><p>{{ \App\Rules\CnpjOuCpfValido::format(data_get($registro->snapshot, 'tomador.documento')) }}</p></div>
                                        <div><p class="text-xs text-gray-500">Serviço</p><p class="whitespace-pre-wrap">{{ $registro->descricao }}</p></div>
                                        <div><p class="text-xs text-gray-500">Valor</p><p class="font-medium">R$ {{ number_format($registro->valor, 2, ',', '.') }}</p><p>{{ $registro->situacaoOperacional() }}</p></div>
                                        @if($temDocumento)<div class="md:col-span-3"><p class="text-xs text-gray-500">Chave de acesso</p><p class="break-all">{{ $chave }}</p></div>@endif
                                        @if($registro->categoria_listagem === 'pendencias')
                                            @if(filled($itemLote['mensagem'] ?? null))
                                                <div class="md:col-span-3"><p class="text-xs font-medium text-amber-800">Motivo da pendência</p><p class="whitespace-pre-wrap break-words">{{ $itemLote['mensagem'] }}</p></div>
                                            @endif
                                            @if(filled($registro->portal['mensagem'] ?? null) && ($registro->portal['mensagem'] ?? null) !== ($itemLote['mensagem'] ?? null))
                                                <div class="md:col-span-3"><p class="text-xs font-medium text-amber-800">Retorno do portal</p><p class="whitespace-pre-wrap break-words">{{ $registro->portal['mensagem'] }}</p></div>
                                            @endif
                                        @endif
                                        @if($loteRegistro)
                                            <div class="md:col-span-3">
                                                <p class="text-xs text-gray-500">Lote #{{ $loteRegistro->id }}</p>
                                                <div class="mt-3 flex flex-wrap gap-2">
                                                    @if($podeEmitirIndividual)
                                                        <button type="button" wire:click="emitirNotaDoLote({{ $registro->id }}, {{ $registro->versao }})" wire:confirm="Confirma a emissão real somente desta nota? As demais não serão transmitidas." wire:loading.attr="disabled" @disabled($emissaoEmAndamento) class="ie-list-action ie-list-action-primary">Emitir nota</button>
                                                    @endif
                                                    @if($podeOperarLote && in_array($loteRegistro->status, ['preparado', 'com_pendencias', 'interrompido'], true))
                                                        <button type="button" wire:click="reprocessarLoteListagem({{ $loteRegistro->id }})" wire:confirm="Confirma a emissão real de todas as notas elegíveis do lote #{{ $loteRegistro->id }}, inclusive fora dos filtros atuais? Notas emitidas ou com retorno incerto não serão reenviadas." wire:loading.attr="disabled" @disabled($emissaoEmAndamento) class="ie-list-action">Reprocessar lote</button>
                                                    @endif
                                                    @if($podeEmitirIndividual && $registro->categoria_listagem === 'pendencias')
                                                        <a href="{{ $urlLote.'&registro='.$registro->id }}" class="ie-list-action">Corrigir pendência</a>
                                                    @endif
                                                    <a href="{{ $urlLote }}" class="ie-list-action">Abrir lote #{{ $loteRegistro->id }}</a>
                                                </div>
                                            </div>
                                        @endif
                                    </div>
                </div>
            </div>
        </div>
    @endif
    @include('livewire.nfse.partials.modal-cancelamento-nfse')
    @include('livewire.nfse.partials.modal-emissao-rascunho')
</div>
