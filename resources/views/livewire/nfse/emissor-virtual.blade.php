<div class="max-w-6xl mx-auto p-4 sm:p-6">
    <div class="bg-white rounded-lg shadow-md p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold">Emissor Virtual</h1>
            @if($configura)<a href="{{ route('nfse.emissor-virtual.configuracao') }}" class="ie-list-action ie-list-action-primary">Configurar empresa</a>@endif
        </div>
        <p class="text-gray-600 mt-2">Notas solicitadas pelo WhatsApp, com confirmação do solicitante antes da emissão.</p>
        @if(session('ev_mensagem') && ! $errors->any())<p role="status" class="mt-3 rounded-md bg-green-50 p-3 text-green-800">{{ session('ev_mensagem') }}</p>@endif
        @if($errors->any())<div role="alert" class="mt-3 border border-red-300 rounded-md bg-red-50 p-3 text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif

        <section class="mt-5 border rounded-lg p-4" aria-labelledby="ev-canal" @if($gerenciaCanal && $canal?->estado === 'conectando') wire:poll.5s="atualizarCanal" @endif>
            <h2 id="ev-canal" class="font-bold text-lg">Número de atendimento do escritório</h2>
            @if(!$canal || $canal->estado === 'desconectado')
                <p class="mt-2 text-amber-900">Nenhum número conectado.</p>
            @elseif($canal->conectado())
                <p class="mt-2 text-green-700 font-semibold">Conectado · {{ $formatarNumero($canal->numero) }}</p>
            @else
                <p class="mt-2 text-amber-900">Aguardando a leitura do QR Code no celular do escritório.</p>
            @endif
            @if($gerenciaCanal)
                @if($qrcode)
                    <img src="{{ str_starts_with($qrcode, 'data:') ? $qrcode : 'data:image/png;base64,'.$qrcode }}" alt="QR Code para conectar o número de atendimento" class="mt-3 w-64 h-64 border rounded-md">
                @endif
                <div class="mt-3 flex flex-wrap gap-2">
                    @if(!$canal?->conectado())
                        <button type="button" wire:click="conectar" wire:loading.attr="disabled" class="ie-list-action ie-list-action-primary">{{ $qrcode ? 'Gerar novo QR Code' : 'Conectar número' }}</button>
                    @endif
                    @if($canal && $canal->estado !== 'desconectado')
                        <button type="button" wire:click="atualizarCanal" wire:loading.attr="disabled" class="ie-list-action">Atualizar situação</button>
                        <button type="button" wire:click="desconectar" wire:confirm="Desconectar o número de atendimento? Nenhuma mensagem será recebida até a nova conexão." wire:loading.attr="disabled" class="ie-list-action ie-list-action-danger">Desconectar</button>
                    @endif
                </div>
                <p class="mt-2 text-sm text-gray-600">Use um número exclusivo para o atendimento, diferente do número do Drive contábil.</p>
            @endif
        </section>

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
                    <div><dt class="text-gray-600">Tomador</dt><dd>{{ $detalhe->resumo['tomador'] }} ({{ \App\Services\EmissorVirtual\ConversaEmissorVirtual::mascararDocumento($detalhe->resumo['documento'] ?? '') }})</dd></div>
                    <div><dt class="text-gray-600">Valor</dt><dd>R$ {{ number_format((float) $detalhe->resumo['valor'], 2, ',', '.') }}</dd></div>
                    <div class="sm:col-span-2"><dt class="text-gray-600">Serviço e descrição</dt><dd>{{ $detalhe->resumo['servico'] }} — {{ $detalhe->resumo['descricao'] }}</dd></div>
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
                    <li wire:key="ev-evt-{{ $e->id }}">{{ $e->created_at->format('d/m H:i') }} — {{ \Illuminate\Support\Str::of($e->tipo)->replace('_', ' ')->ucfirst() }}</li>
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
