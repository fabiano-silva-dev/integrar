<div class="max-w-6xl mx-auto p-4 sm:p-6">
    <div class="bg-white rounded-lg shadow-md p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold">Emissor Virtual</h1>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('nfse.emissor-virtual.conversas') }}" class="ie-list-action">Conversas</a>
                @if($configura)<a href="{{ route('nfse.emissor-virtual.configuracao') }}" class="ie-list-action ie-list-action-primary">Configurar empresa cliente</a>@endif
            </div>
        </div>
        <p class="text-gray-600 mt-2">Notas que as empresas clientes pedem pelo WhatsApp do escritório para os clientes delas, com confirmação de quem pediu antes da emissão.</p>
        @if(session('ev_mensagem') && ! $errors->any())<p role="status" class="mt-3 rounded-md bg-green-50 p-3 text-green-800">{{ session('ev_mensagem') }}</p>@endif
        @if($errors->any())<div role="alert" class="mt-3 border border-red-300 rounded-md bg-red-50 p-3 text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif

        <section class="mt-5 rounded-lg bg-gray-50 p-3 text-sm flex flex-wrap items-center justify-between gap-2" aria-label="Número de atendimento do escritório" data-ev-canal="{{ $canal?->estado ?? 'desconectado' }}">
            <p>
                <span class="font-semibold">Número de atendimento do escritório:</span>
                @if($canal?->conectado())<span class="text-green-700">conectado · {{ $formatarNumero($canal->numero) }}</span>
                @elseif($canal?->estado === 'conectando')<span class="text-amber-900">aguardando a leitura do QR Code</span>
                @else<span class="text-amber-900">não conectado</span>@endif
            </p>
            @if($gerenciaCanal)<a href="{{ route('configuracoes.emissor-virtual') }}" class="ie-list-action">Configurações do escritório</a>@endif
        </section>

        @if(session('ev_atendimento'))
            <p class="mt-5 rounded-md bg-green-50 p-3 text-sm text-green-800" role="status">{{ session('ev_atendimento') }}</p>
        @endif
        @if($atendimentos->isNotEmpty())
            <section class="mt-5 rounded-lg border border-amber-300 bg-amber-50 p-4" aria-labelledby="ev-atendimentos">
                <h2 id="ev-atendimentos" class="font-bold text-lg">Pediram atendimento ({{ $atendimentos->count() }})</h2>
                <p class="text-sm text-gray-700 mt-1">Responda pelo WhatsApp do escritório, na conversa com o número. Enquanto isso, as respostas automáticas ficam pausadas nele; cada resposta do escritório prorroga a pausa por {{ \App\Services\EmissorVirtual\AtendimentoHumanoEmissorVirtual::HORAS }} horas.</p>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full text-sm bg-white rounded-md">
                        <thead class="bg-gray-50 text-left"><tr><th class="p-3">Pedido em</th><th class="p-3">Solicitante</th><th class="p-3">Empresa</th><th class="p-3">Mensagem</th><th class="p-3">Pausa até</th><th class="p-3"><span class="sr-only">Ações</span></th></tr></thead>
                        <tbody>
                            @foreach($atendimentos as $at)
                                @php($nomeAt = $nomeRemetente($at->remetente_numero))
                                <tr wire:key="ev-atend-{{ $at->id }}" class="border-t">
                                    <td class="p-3 whitespace-nowrap">{{ $at->humano_desde?->format('d/m/Y H:i') }}</td>
                                    <td class="p-3 whitespace-nowrap">{{ $nomeAt ? $nomeAt.' · ' : '' }}{{ $mascararNumero($at->remetente_numero) }}</td>
                                    <td class="p-3">{{ $at->empresaHumano ? ($at->empresaHumano->razao_social ?: $at->empresaHumano->nome) : 'Mais de uma empresa' }}</td>
                                    <td class="p-3">{{ $at->humano_mensagem }}</td>
                                    <td class="p-3 whitespace-nowrap">{{ $at->humano_ate?->format('d/m H:i') }}</td>
                                    <td class="p-3">
                                        <button type="button" wire:click="devolverAtendimento({{ $at->id }})"
                                            wire:confirm="O atendimento automático volta a responder {{ $nomeAt ?: 'o número' }} ({{ $mascararNumero($at->remetente_numero) }}) a partir da próxima mensagem. Use quando a conversa com o escritório terminar."
                                            data-confirm-rotulo="Devolver ao automático" class="ie-list-action ie-list-action-primary">Devolver ao automático</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif
        @if($pedidosCancelamento->isNotEmpty())
            <section class="mt-5 rounded-lg border border-amber-300 bg-amber-50 p-4" aria-labelledby="ev-cancelamentos">
                <h2 id="ev-cancelamentos" class="font-bold text-lg">Pedidos de cancelamento ({{ $pedidosCancelamento->count() }})</h2>
                <p class="text-sm text-gray-700 mt-1">Pedidos feitos pelo WhatsApp. A nota só é cancelada quando o escritório aprova.</p>
                <div class="mt-3 overflow-x-auto">
                    <table class="min-w-full text-sm bg-white rounded-md">
                        <thead class="bg-gray-50 text-left"><tr><th class="p-3">Pedido em</th><th class="p-3">Empresa</th><th class="p-3">Nota</th><th class="p-3">Motivo</th><th class="p-3">Situação</th><th class="p-3"><span class="sr-only">Ações</span></th></tr></thead>
                        <tbody>
                            @foreach($pedidosCancelamento as $pc)
                                @php($numeroPc = $pc->nota ? \App\Services\EmissorVirtual\ConsultaNotasEmissorVirtual::numero($pc->nota) : null)
                                <tr wire:key="ev-canc-{{ $pc->id }}" class="border-t">
                                    <td class="p-3 whitespace-nowrap">{{ $pc->created_at->format('d/m/Y H:i') }}</td>
                                    <td class="p-3">{{ $pc->empresa?->razao_social ?: $pc->empresa?->nome }}</td>
                                    <td class="p-3">{{ $numeroPc ? 'nº '.$numeroPc : 'sem número' }} · {{ $pc->nota ? \App\Services\EmissorVirtual\ConsultaNotasEmissorVirtual::tomador($pc->nota).' · R$ '.number_format((float) $pc->nota->valor, 2, ',', '.') : '' }}</td>
                                    <td class="p-3">{{ $pc->motivo }}</td>
                                    <td class="p-3">{{ $pc->rotuloEstado() }}</td>
                                    <td class="p-3"><button type="button" wire:click="abrirCancelamento({{ $pc->id }})" class="ie-list-action ie-list-action-primary">Analisar</button></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
        @endif

        <section class="mt-5" aria-labelledby="ev-solicitacoes">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 id="ev-solicitacoes" class="font-bold text-lg">Solicitações</h2>
                <button type="button" wire:click="alternarIndicadores" class="ie-list-action" aria-expanded="{{ $mostrarIndicadores ? 'true' : 'false' }}" aria-controls="ev-indicadores">
                    {{ $mostrarIndicadores ? 'Ocultar indicadores' : 'Ver indicadores' }}
                </button>
            </div>
            <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <label class="block text-sm">Situação
                    <select wire:model.live="filtroEstado" class="mt-1 w-full rounded-md border-gray-300">
                        <option value="atencao">Precisam de atenção</option>
                        <option value="">Todas</option>
                        @foreach(\App\Models\EmissorVirtual\Solicitacao::ROTULOS as $valor => $rotulo)
                            <option value="{{ $valor }}">{{ $rotulo }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block text-sm">Empresa
                    <select wire:model.live="filtroEmpresa" class="mt-1 w-full rounded-md border-gray-300">
                        <option value="">Todas</option>
                        @foreach($empresas as $empresa)
                            <option value="{{ $empresa->id }}">{{ $empresa->razao_social ?: $empresa->nome }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="block text-sm">Período
                    <select wire:model.live="filtroDias" class="mt-1 w-full rounded-md border-gray-300">
                        <option value="7">Últimos 7 dias</option>
                        <option value="30">Últimos 30 dias</option>
                        <option value="90">Últimos 90 dias</option>
                    </select>
                </label>
                <label class="block text-sm">Solicitante
                    <input type="search" inputmode="tel" wire:model.live.debounce.500ms="filtroSolicitante" placeholder="4 últimos dígitos" class="mt-1 w-full rounded-md border-gray-300">
                </label>
            </div>
            @if($indicadores)
                @include('livewire.nfse.partials.emissor-virtual-indicadores', ['i' => $indicadores])
            @endif
            <div class="mt-3 overflow-x-auto" wire:loading.class="opacity-60">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left"><tr><th class="p-3">Data</th><th class="p-3">Empresa</th><th class="p-3">Tomador</th><th class="p-3">Valor</th><th class="p-3">Situação</th><th class="p-3"><span class="sr-only">Ações</span></th></tr></thead>
                    <tbody>
                        @forelse($solicitacoes as $s)
                            <tr wire:key="ev-sol-{{ $s->id }}" class="border-t">
                                <td class="p-3 whitespace-nowrap">{{ $s->created_at->format('d/m/Y H:i') }}</td>
                                <td class="p-3">{{ $s->empresa?->razao_social ?: $s->empresa?->nome }}</td>
                                <td class="p-3">{{ $s->resumo['tomador'] ?? ($s->dados['tomador_nome'] ?? ($s->dados['nome'] ?? ($s->dados['nome_busca'] ?? '—'))) }}</td>
                                @php($valorLista = $s->resumo['valor'] ?? ($s->dados['valor'] ?? null))
                                <td class="p-3 whitespace-nowrap">{{ $valorLista !== null ? 'R$ '.number_format((float) $valorLista, 2, ',', '.') : '—' }}</td>
                                <td class="p-3">{{ $s->rotuloEstado() }}@if(!empty($s->dados['tratada']))<span class="block text-xs text-gray-600">Tratada</span>@endif</td>
                                <td class="p-3"><button type="button" wire:click="abrirDetalhe({{ $s->id }})" class="ie-list-action">Detalhes</button></td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="p-4 text-gray-600">Nenhuma solicitação encontrada com esses filtros.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <div class="mt-3">{{ $solicitacoes->links() }}</div>
        </section>
    </div>

    @if($pedidoCancelamento)
        @php($notaPc = $pedidoCancelamento->nota)
        @php($numeroNotaPc = $notaPc ? \App\Services\EmissorVirtual\ConsultaNotasEmissorVirtual::numero($notaPc) : null)
        @php($descricaoPc = $notaPc ? \App\Services\EmissorVirtual\CancelamentoEmissorVirtual::descricaoNota($notaPc) : 'nota')
        @php($aberto = in_array($pedidoCancelamento->estado, \App\Models\EmissorVirtual\PedidoCancelamento::ABERTOS, true))
        @php($pelaApi = $notaPc && \App\Services\Nfse\CancelamentoApiNfse::podeCancelar($notaPc))
        <x-nfse.modal-edicao titulo="Pedido de cancelamento" identificador="ev-cancelamento" fechar="fecharCancelamento" largura="max-w-2xl">
            @if(session('ev_cancelamento'))<p role="status" class="rounded-md bg-green-50 p-3 text-green-800">{{ session('ev_cancelamento') }}</p>@endif
            @error('cancelamento')<p role="alert" class="rounded-md bg-red-50 p-3 text-red-700">{{ $message }}</p>@enderror
            <div wire:loading.flex wire:target="aprovarCancelamento,consultarCancelamento" role="status" class="items-center gap-2 rounded-md bg-blue-50 p-3 text-blue-900">
                <svg aria-hidden="true" class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4" class="opacity-25"/><path fill="currentColor" d="M4 12a8 8 0 018-8v4a4 4 0 00-4 4H4z" class="opacity-75"/></svg>
                Comunicando com a SEFIN. Não feche esta janela.
            </div>
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-2 text-sm">
                <div><dt class="text-gray-600">Situação</dt><dd class="font-semibold">{{ $pedidoCancelamento->rotuloEstado() }}</dd></div>
                <div><dt class="text-gray-600">Empresa</dt><dd>{{ $pedidoCancelamento->empresa?->razao_social ?: $pedidoCancelamento->empresa?->nome }}</dd></div>
                <div><dt class="text-gray-600">Nota</dt><dd>{{ $numeroNotaPc ? 'nº '.$numeroNotaPc : 'sem número' }}@if($notaPc) · {{ $notaPc->situacaoOperacional() }}@endif</dd></div>
                <div><dt class="text-gray-600">Cliente e valor</dt><dd>{{ $notaPc ? \App\Services\EmissorVirtual\ConsultaNotasEmissorVirtual::tomador($notaPc).' · R$ '.number_format((float) $notaPc->valor, 2, ',', '.') : '—' }}</dd></div>
                <div><dt class="text-gray-600">Solicitante</dt><dd>{{ $mascararNumero($pedidoCancelamento->remetente_numero) }}</dd></div>
                <div><dt class="text-gray-600">Pedido em</dt><dd>{{ $pedidoCancelamento->created_at->format('d/m/Y H:i') }}</dd></div>
                <div class="sm:col-span-2"><dt class="text-gray-600">Motivo informado</dt><dd>{{ $pedidoCancelamento->motivo ?: '—' }}</dd></div>
                @if($pedidoCancelamento->resposta)<div class="sm:col-span-2"><dt class="text-gray-600">Último retorno</dt><dd>{{ $pedidoCancelamento->resposta }}</dd></div>@endif
            </dl>
            @if($notaPc)<a href="{{ route('nfse.notas.danfse', [$pedidoCancelamento->empresa_id, $notaPc->id]) }}" target="_blank" rel="noopener" class="ie-list-action inline-block">Ver DANFSe</a>@endif

            @if($aberto && $configura)
                @if($pedidoCancelamento->estado === 'aguardando_escritorio' && $pelaApi)
                    <fieldset class="rounded-lg border p-3 space-y-2">
                        <legend class="px-1 font-semibold text-sm">Cancelar na SEFIN (evento oficial)</legend>
                        <label class="block text-sm">Motivo oficial
                            <select wire:model="cancelamentoMotivo" class="mt-1 w-full rounded-md border-gray-300">
                                @foreach($motivosCancelamento as $codigo => $rotulo)<option value="{{ $codigo }}">{{ $rotulo }}</option>@endforeach
                            </select>
                        </label>
                        @error('cancelamentoMotivo')<p class="text-sm text-red-700">{{ $message }}</p>@enderror
                        <label class="block text-sm">Justificativa (15 a 255 caracteres)
                            <textarea wire:model="cancelamentoJustificativa" rows="3" maxlength="255" class="mt-1 w-full rounded-md border-gray-300"></textarea>
                        </label>
                        @error('cancelamentoJustificativa')<p class="text-sm text-red-700">{{ $message }}</p>@enderror
                    </fieldset>
                @elseif($pedidoCancelamento->estado === 'aguardando_escritorio')
                    <p class="rounded-md bg-amber-50 p-3 text-sm text-amber-900">Esta nota não foi emitida pela API nacional, ou já tem um cancelamento registrado. Cancele no Emissor Nacional e depois conclua o pedido aqui para avisar o solicitante.</p>
                @endif
                <label class="block text-sm">Resposta ao solicitante, se recusar (opcional)
                    <textarea wire:model="cancelamentoResposta" rows="2" maxlength="500" placeholder="Ex.: a nota já foi paga pelo cliente; fale com o escritório." class="mt-1 w-full rounded-md border-gray-300"></textarea>
                </label>
                @error('cancelamentoResposta')<p class="text-sm text-red-700">{{ $message }}</p>@enderror
            @endif
            <x-slot:rodape>
                @if($aberto && $configura)
                    @if($pedidoCancelamento->estado === 'aguardando_escritorio')
                        <button type="button" wire:click="recusarCancelamento" wire:loading.attr="disabled"
                                wire:confirm="Recusar o pedido de cancelamento da {{ $descricaoPc }}? A nota continua válida e o solicitante é avisado pelo WhatsApp." data-confirm-rotulo="Recusar pedido"
                                class="ie-list-action">Recusar pedido</button>
                    @endif
                    @if($pedidoCancelamento->estado === 'em_confirmacao')
                        <button type="button" wire:click="consultarCancelamento" wire:loading.attr="disabled" class="ie-list-action ie-list-action-primary">Consultar na SEFIN</button>
                    @elseif($pelaApi)
                        <button type="button" wire:click="aprovarCancelamento" wire:loading.attr="disabled"
                                wire:confirm="Cancelar na SEFIN a {{ $descricaoPc }}? O cancelamento é definitivo e o solicitante é avisado pelo WhatsApp." data-confirm-rotulo="Cancelar a NFS-e"
                                class="ie-list-action ie-list-action-danger">Cancelar a NFS-e</button>
                    @else
                        <button type="button" wire:click="concluirCancelamentoNoPortal" wire:loading.attr="disabled"
                                wire:confirm="Confirmar que a {{ $descricaoPc }} já foi cancelada no Emissor Nacional? O solicitante é avisado pelo WhatsApp." data-confirm-rotulo="Concluir pedido"
                                class="ie-list-action ie-list-action-primary">Já cancelei no Emissor Nacional</button>
                    @endif
                @elseif($aberto)
                    <p class="text-sm text-gray-600 mr-auto">Só administradores e gerentes decidem pedidos de cancelamento.</p>
                @endif
                <button type="button" wire:click="fecharCancelamento" class="ie-list-action">Fechar</button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif

    @if($detalhe)
        <x-nfse.modal-edicao titulo="Solicitação pelo WhatsApp" identificador="ev-detalhe" fechar="fecharDetalhe" largura="max-w-3xl">
            @if(session('ev_detalhe'))<p role="status" class="rounded-md bg-green-50 p-3 text-green-800">{{ session('ev_detalhe') }}</p>@endif
            @error('detalhe')<p role="alert" class="rounded-md bg-red-50 p-3 text-red-700">{{ $message }}</p>@enderror
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-2 text-sm">
                <div><dt class="text-gray-600">Situação</dt><dd class="font-semibold">{{ $detalhe->rotuloEstado() }}</dd></div>
                <div><dt class="text-gray-600">Solicitante</dt><dd>{{ $mascararNumero($detalhe->remetente_numero) }}</dd></div>
                <div><dt class="text-gray-600">Empresa</dt><dd>{{ $detalhe->empresa?->razao_social ?: $detalhe->empresa?->nome }}</dd></div>
                <div><dt class="text-gray-600">Recebida em</dt><dd>{{ $detalhe->created_at->format('d/m/Y H:i') }}</dd></div>
                @if($detalhe->resumo)
                    <div><dt class="text-gray-600">Tomador</dt><dd>{{ $detalhe->resumo['tomador'] }}@if(!empty($detalhe->resumo['documento'])) ({{ \App\Services\EmissorVirtual\ConversaEmissorVirtual::mascararDocumento($detalhe->resumo['documento']) }})@endif</dd></div>
                    <div><dt class="text-gray-600">Valor</dt><dd>R$ {{ number_format((float) $detalhe->resumo['valor'], 2, ',', '.') }}</dd></div>
                    <div class="sm:col-span-2"><dt class="text-gray-600">Serviço e descrição</dt><dd>{{ $detalhe->resumo['servico'] }} — {{ $detalhe->resumo['descricao'] }}</dd></div>
                    @if(!empty($detalhe->resumo['itens']))
                        <div class="sm:col-span-2"><dt class="text-gray-600">Notas da lista (cada uma tem a própria solicitação depois da confirmação)</dt>
                            <dd><ul>@foreach($detalhe->resumo['itens'] as $item)<li wire:key="ev-item-{{ $item['numero'] }}">{{ $item['numero'] }} - {{ $item['resumo']['tomador'] }} · R$ {{ number_format((float) $item['resumo']['valor'], 2, ',', '.') }}</li>@endforeach</ul></dd></div>
                    @endif
                @elseif($detalhe->dados)
                    <div><dt class="text-gray-600">Tomador</dt><dd>{{ $detalhe->dados['tomador_nome'] ?? ($detalhe->dados['nome'] ?? ($detalhe->dados['nome_busca'] ?? 'Não identificado')) }}@isset($detalhe->dados['documento']) ({{ \App\Services\EmissorVirtual\ConversaEmissorVirtual::mascararDocumento($detalhe->dados['documento']) }})@endisset</dd></div>
                    <div><dt class="text-gray-600">Valor</dt><dd>{{ isset($detalhe->dados['valor']) ? 'R$ '.number_format((float) $detalhe->dados['valor'], 2, ',', '.') : 'Não informado' }}</dd></div>
                @endif
                @if($detalhe->confirmada_em)<div><dt class="text-gray-600">Confirmada em</dt><dd>{{ $detalhe->confirmada_em->format('d/m/Y H:i') }}</dd></div>@endif
                @if($detalhe->erro)<div class="sm:col-span-2"><dt class="text-gray-600">Motivo</dt><dd>{{ \Illuminate\Support\Str::of($detalhe->erro)->replace('_', ' ')->ucfirst() }}</dd></div>@endif
                @if($detalhe->entrega)<div class="sm:col-span-2"><dt class="text-gray-600">Entrega</dt><dd>PDF pelo WhatsApp: {{ ['enviado' => 'enviado', 'falha' => 'falhou'][$detalhe->entrega['whatsapp'] ?? ''] ?? 'não enviado' }}@isset($detalhe->entrega['email']) · E-mail: {{ $detalhe->entrega['email'] === 'enviado' ? 'enviado' : 'falhou' }}@endisset</dd></div>@endif
            </dl>
            <h3 class="font-semibold mt-4">Conversa</h3>
            <div class="space-y-2">
                @forelse($mensagens as $m)
                    <div wire:key="ev-msg-{{ $m->id }}" class="rounded-lg p-3 text-sm whitespace-pre-line {{ $m->direcao === 'entrada' ? 'bg-green-50 mr-8' : 'bg-blue-50 ml-8' }}">
                        <span class="block text-xs text-gray-600">{{ $m->created_at->format('d/m H:i') }} · {{ $m->direcao === 'entrada' ? 'Solicitante' : 'Emissor Virtual' }}@if($m->status === 'falha') · não entregue @endif</span>
                        {{ $m->texto !== null ? \App\Services\EmissorVirtual\ConversaEmissorVirtual::mascararCpfsNoTexto($m->texto) : ($m->tipo === 'texto' ? 'Texto removido pela política de retenção.' : 'Arquivo: '.$m->tipo) }}
                    </div>
                @empty
                    <p class="text-sm text-gray-600">Sem mensagens registradas.</p>
                @endforelse
            </div>
            <h3 class="font-semibold mt-4">Histórico</h3>
            <ul class="text-sm text-gray-700 list-disc pl-5">
                @foreach($eventos as $e)
                    <li wire:key="ev-evt-{{ $e->id }}">{{ $e->created_at->format('d/m H:i') }} — {{ \Illuminate\Support\Str::of($e->tipo)->replace('_', ' ')->ucfirst() }}
                        @if ($e->tipo === 'caminho_divergente')
                            ({{ $e->dados['modo_ia'] ?? '' }}: regras {{ str_replace('_', ' ', $e->dados['caminho_regra'] ?? '') }}, IA {{ str_replace('_', ' ', $e->dados['caminho_ia'] ?? '') }}, confiança {{ $e->dados['confianca_ia'] ?? '' }})
                        @endif
                    </li>
                @endforeach
            </ul>
            <x-slot:rodape>
                @if($detalhe->nota_id && $detalhe->nota?->status === 'emitida')
                    <a href="{{ route('nfse.notas.danfse', [$detalhe->empresa_id, $detalhe->nota_id]) }}" target="_blank" rel="noopener" class="ie-list-action">Ver DANFSe</a>
                    <button type="button" wire:click="reenviar" wire:loading.attr="disabled" class="ie-list-action ie-list-action-primary">Reenviar PDF</button>
                @elseif($detalhe->nota_id)
                    <a href="{{ route('nfse.central') }}" class="ie-list-action">Abrir Central de emissão</a>
                @endif
                @if(in_array($detalhe->estado, \App\Livewire\Nfse\EmissorVirtual::ATENCAO, true) && empty($detalhe->dados['tratada']))
                    <button type="button" wire:click="marcarTratada" wire:loading.attr="disabled" class="ie-list-action">Marcar como tratada</button>
                @endif
                <button type="button" wire:click="fecharDetalhe" class="ie-list-action">Fechar</button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif
</div>
