<div class="max-w-6xl mx-auto p-4 sm:p-6">
    <div class="bg-white rounded-lg shadow-md p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold">Emissor Virtual · escritório</h1>
            <a href="{{ route('nfse.emissor-virtual') }}" class="ie-list-action">Acompanhar solicitações @if($atencao)<span class="ml-1 rounded-full bg-amber-100 px-2 text-xs font-semibold text-amber-900">{{ $atencao }}</span>@endif</a>
        </div>
        <p class="text-gray-600 mt-2">O número de WhatsApp é do escritório e atende todas as empresas clientes. Os sócios ou funcionários autorizados de cada empresa pedem por ele as notas para os clientes delas.</p>
        @if(session('ev_escritorio') && ! $errors->any())<p role="status" class="mt-3 rounded-md bg-green-50 p-3 text-green-800">{{ session('ev_escritorio') }}</p>@endif
        @if($errors->any())<div role="alert" class="mt-3 border border-red-300 rounded-md bg-red-50 p-3 text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif

        <div class="mt-5 grid grid-cols-1 lg:grid-cols-2 gap-4">
            <section class="border rounded-lg p-4" aria-labelledby="ev-canal" @if($canal?->estado === 'conectando') wire:poll.5s="atualizarCanal" @endif>
                <h2 id="ev-canal" class="font-bold text-lg">Número de atendimento</h2>
                @if(!$canal || $canal->estado === 'desconectado')
                    <p class="mt-2 text-amber-900">Nenhum número conectado.</p>
                @elseif($canal->conectado())
                    <p class="mt-2 text-green-700 font-semibold">Conectado · {{ $formatarNumero($canal->numero) }}</p>
                @else
                    <p class="mt-2 text-amber-900">Aguardando a leitura do QR Code no celular do escritório.</p>
                @endif
                @if($qrcode)
                    <img src="{{ str_starts_with($qrcode, 'data:') ? $qrcode : 'data:image/png;base64,'.$qrcode }}" alt="QR Code para conectar o número de atendimento" class="mt-3 w-64 h-64 border rounded-md">
                    <p class="mt-2 text-sm text-gray-600">No celular do escritório: WhatsApp › Aparelhos conectados › Conectar um aparelho.</p>
                @endif
                <div class="mt-3 flex flex-wrap gap-2">
                    @if(!$canal?->conectado())
                        <button type="button" wire:click="conectar" wire:loading.attr="disabled" class="ie-list-action ie-list-action-primary">{{ $qrcode ? 'Gerar novo QR Code' : 'Conectar número' }}</button>
                    @endif
                    @if($canal && $canal->estado !== 'desconectado')
                        <button type="button" wire:click="atualizarCanal" wire:loading.attr="disabled" class="ie-list-action">Atualizar situação</button>
                        <button type="button" wire:click="desconectar" wire:confirm="Desconectar o número de atendimento? Nenhuma empresa conseguirá pedir notas até a nova conexão." wire:loading.attr="disabled" class="ie-list-action ie-list-action-danger">Desconectar</button>
                    @endif
                </div>
                <p class="mt-2 text-sm text-gray-600">Use um número exclusivo para o atendimento, diferente do número do Drive contábil.</p>
            </section>

            <section class="border rounded-lg p-4" aria-labelledby="ev-escritorio-geral">
                <h2 id="ev-escritorio-geral" class="font-bold text-lg">Atendimento do escritório</h2>
                <form wire:submit="salvarNome" class="mt-2 space-y-2">
                    <label class="block text-sm">Nome nas mensagens
                        <input wire:model="nomeAtendimento" maxlength="80" placeholder="{{ $nomePadrao }}" class="mt-1 w-full rounded-md border-gray-300">
                    </label>
                    <p class="text-xs text-gray-500">Aparece na saudação: "Aqui é o atendimento de notas fiscais de {{ $nomeAtendimento !== '' ? $nomeAtendimento : $nomePadrao }}". Vazio usa o nome do escritório.</p>
                    <button type="submit" wire:loading.attr="disabled" class="ie-list-action ie-list-action-primary">Salvar nome</button>
                </form>
                <dl class="mt-4 grid grid-cols-1 sm:grid-cols-2 gap-2 text-sm" data-ev-plataforma>
                    <div class="rounded-md bg-gray-50 p-2"><dt class="text-gray-500">Liberação pela plataforma</dt><dd class="font-semibold {{ $plataforma['modo'] === 'emissao_real' ? 'text-green-700' : 'text-amber-900' }}">{{ $plataforma['rotulo'] }}</dd></div>
                    <div class="rounded-md bg-gray-50 p-2"><dt class="text-gray-500">Leituras inteligentes hoje</dt><dd class="font-semibold">{{ $plataforma['uso_ia_hoje'] }} de {{ $plataforma['limite_ia'] }}</dd></div>
                </dl>
                @if($plataforma['modo'] !== 'emissao_real')<p class="mt-2 text-xs text-gray-500">Neste modo, a confirmação do pedido gera o rascunho na Central; nada é transmitido ao portal. A emissão real é liberada pela plataforma.</p>@endif
            </section>
        </div>

        <section class="mt-6 border rounded-lg p-4" aria-labelledby="ev-mensagens">
            <h2 id="ev-mensagens" class="font-bold text-lg">Mensagens do atendimento</h2>
            <p class="text-sm text-gray-600 mt-1">Valem para todas as empresas clientes. Use <code>{escritorio}</code> para o nome do atendimento e <code>{nome}</code> para o nome cadastrado de quem escreveu.</p>
            <form wire:submit="salvarMensagens" class="mt-3 grid grid-cols-1 lg:grid-cols-2 gap-4">
                <div>
                    <label class="block text-sm font-medium" for="ev-msg-saudacao">Resposta a um cumprimento</label>
                    <p class="text-xs text-gray-500">Quando chega "oi", "bom dia" ou uma mensagem sem dados da nota.</p>
                    <textarea id="ev-msg-saudacao" wire:model.live.debounce.500ms="mensagemSaudacao" rows="4" maxlength="{{ $tamanhoMensagem }}" class="mt-1 w-full rounded-md border-gray-300"></textarea>
                    <button type="button" wire:click="restaurarSaudacao" class="mt-1 text-xs text-indigo-700 underline">Voltar ao texto padrão</button>
                    <p class="mt-2 text-xs text-gray-500">Prévia (com o nome Ana):</p>
                    <p class="rounded-lg bg-blue-50 p-3 text-sm whitespace-pre-line" data-ev-previa="saudacao">{{ $previaSaudacao }}</p>
                </div>
                <div>
                    <label class="block text-sm font-medium" for="ev-msg-abertura">Abertura quando a mensagem já traz os dados da nota</label>
                    <p class="text-xs text-gray-500">Aparece no início da primeira resposta do pedido (o resumo ou a primeira pergunta). Vazio: vai direto ao assunto.</p>
                    <textarea id="ev-msg-abertura" wire:model.live.debounce.500ms="mensagemAbertura" rows="4" maxlength="{{ $tamanhoMensagem }}" placeholder="Ex.: Olá, {nome}! Recebi seu pedido. Confira os dados:" class="mt-1 w-full rounded-md border-gray-300"></textarea>
                    <p class="mt-2 text-xs text-gray-500">Prévia (com o nome Ana):</p>
                    <p class="rounded-lg bg-blue-50 p-3 text-sm whitespace-pre-line" data-ev-previa="abertura">{{ $previaAbertura !== '' ? $previaAbertura."\n\n[resumo da nota]" : '[resumo da nota]' }}</p>
                </div>
                <div class="lg:col-span-2"><button type="submit" wire:loading.attr="disabled" class="ie-list-action ie-list-action-primary">Salvar mensagens</button></div>
            </form>
        </section>

        <section class="mt-6" aria-labelledby="ev-empresas">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <h2 id="ev-empresas" class="font-bold text-lg">Empresas clientes no Emissor Virtual</h2>
                <form wire:submit="adicionarEmpresa" class="flex flex-wrap items-end gap-2">
                    <label class="block text-sm">Configurar outra empresa
                        <select wire:model="novaEmpresa" class="mt-1 rounded-md border-gray-300">
                            <option value="">Selecione</option>
                            @foreach($disponiveis as $e)<option value="{{ $e->id }}">{{ $e->razao_social ?: $e->nome }}</option>@endforeach
                        </select>
                    </label>
                    <button type="submit" class="ie-list-action ie-list-action-primary">Configurar</button>
                </form>
            </div>
            <div class="overflow-x-auto mt-3">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead><tr><th class="text-left p-3">Empresa</th><th class="text-left p-3">Situação</th><th class="text-left p-3">Próximo passo</th><th class="text-left p-3">Números autorizados</th><th class="text-left p-3">Ação</th></tr></thead>
                    <tbody>
                        @forelse($empresas as $item)
                            <tr wire:key="ev-esc-empresa-{{ $item['empresa']->id }}">
                                <td class="p-3">{{ $item['empresa']->razao_social ?: $item['empresa']->nome }}</td>
                                <td class="p-3"><span class="rounded-full px-2 py-0.5 text-xs font-semibold {{ in_array($item['etapas']['estado'], ['ativo', 'pronto_para_ativar'], true) ? 'bg-green-100 text-green-800' : ($item['etapas']['estado'] === 'suspenso' ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-900') }}">{{ $item['etapas']['rotulo'] }}</span></td>
                                <td class="p-3 text-gray-700">{{ $item['etapas']['proximo']['rotulo'] ?? '—' }}</td>
                                <td class="p-3">{{ $item['numeros'] }}</td>
                                <td class="p-3"><button type="button" wire:click="configurarEmpresa({{ $item['empresa']->id }})" class="ie-list-action">Configurar</button></td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="p-3 text-gray-600">Nenhuma empresa configurada. Escolha uma empresa acima para começar.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <section class="mt-6" aria-labelledby="ev-numeros">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <h2 id="ev-numeros" class="font-bold text-lg">Números autorizados de todas as empresas</h2>
                <label class="block text-sm">Buscar por nome ou celular
                    <input wire:model.live.debounce.400ms="buscaNumero" type="search" class="mt-1 rounded-md border-gray-300" placeholder="Ex.: 99904 ou Fabiano">
                </label>
            </div>
            <p class="text-sm text-gray-600 mt-1">Para autorizar um número, use a configuração da empresa. Aqui você vê quem pede por mais de uma empresa e pode bloquear o celular em todas de uma vez.</p>
            <div class="overflow-x-auto mt-3">
                <table class="min-w-full divide-y divide-gray-200 text-sm">
                    <thead><tr><th class="text-left p-3">Nome</th><th class="text-left p-3">Celular</th><th class="text-left p-3">Empresas</th><th class="text-left p-3">Ação</th></tr></thead>
                    <tbody>
                        @forelse($numeros as $n)
                            <tr wire:key="ev-esc-numero-{{ $n['numero'] }}">
                                <td class="p-3">{{ implode(', ', $n['nomes']) }}</td>
                                <td class="p-3 whitespace-nowrap">{{ $formatarNumero($n['numero']) }}</td>
                                <td class="p-3">@foreach($n['empresas'] as $e)<span class="block">{{ $e['nome'] }}@if($e['responsavel'])<span class="text-gray-500"> · responsável {{ $e['responsavel'] }}</span>@endif</span>@endforeach</td>
                                <td class="p-3">
                                    @if($n['empresas'])
                                        <button type="button" wire:click="revogarEmTodas({{ $n['empresas'][0]['remetente_id'] }})" wire:confirm="Revogar este celular em {{ count($n['empresas']) > 1 ? 'todas as '.count($n['empresas']).' empresas' : 'sua empresa' }}? Pedidos abertos dele não serão emitidos." class="ie-list-action ie-list-action-danger">{{ count($n['empresas']) > 1 ? 'Revogar em todas' : 'Revogar' }}</button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="p-3 text-gray-600">{{ $buscaNumero !== '' ? 'Nenhum número encontrado.' : 'Nenhum número autorizado ainda.' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    </div>
</div>
