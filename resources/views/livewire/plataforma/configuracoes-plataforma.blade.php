<div class="p-4 md:p-6">
    <div class="max-w-4xl mx-auto space-y-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Configurações da plataforma</h1>
            <p class="text-sm text-gray-600 mt-1">Chaves de serviços pagos pela plataforma e usados por todos os escritórios. Ficam guardadas criptografadas e podem ser trocadas ou revogadas a qualquer momento.</p>
        </div>

        @if ($mensagem)
            <div role="status" class="bg-green-50 border border-green-300 text-green-800 px-4 py-3 rounded-lg text-sm">{{ $mensagem }}</div>
        @endif
        @if ($erro)
            <div role="alert" class="bg-red-50 border border-red-300 text-red-700 px-4 py-3 rounded-lg text-sm">{{ $erro }}</div>
        @endif

        <section class="bg-white rounded-xl border border-gray-200 shadow-sm">
            <header class="px-5 py-4 border-b border-gray-200">
                <h2 class="text-lg font-semibold text-gray-900">Emissor Virtual: leitura por IA</h2>
                <p class="text-sm text-gray-500 mt-1">Usadas só quando a leitura direta da mensagem não basta, nesta ordem: Claude, Gemini e Groq. Áudio usa Groq ou Gemini. Cada escritório e empresa tem limite diário de uso.</p>
            </header>
            <ul class="divide-y divide-gray-100">
                @foreach ($chavesIa as $chave => $item)
                    <li class="px-5 py-4 flex flex-col md:flex-row md:items-center md:justify-between gap-3" wire:key="chave-{{ $chave }}" data-chave-plataforma="{{ $chave }}">
                        <div class="min-w-0">
                            <div class="font-medium text-gray-900">{{ $item['nome'] }}</div>
                            @if ($item['configurada'])
                                <div class="text-sm text-green-700">Cadastrada, termina em •••• {{ $item['final'] }}</div>
                            @else
                                <div class="text-sm text-gray-500">Não cadastrada</div>
                            @endif
                            @if ($item['alterada_em'])
                                <div class="text-xs text-gray-400">Alterada em {{ $item['alterada_em']->format('d/m/Y H:i') }}@if ($item['alterada_por']) por {{ $item['alterada_por'] }}@endif</div>
                            @endif
                            @isset($testes[$chave])
                                <p class="text-xs mt-1 {{ $testes[$chave]['ok'] ? 'text-green-700' : 'text-red-600' }}">{{ $testes[$chave]['mensagem'] }}</p>
                            @endisset
                        </div>
                        <div class="flex flex-wrap gap-2 shrink-0">
                            @if ($item['configurada'])
                                <button type="button" class="ie-list-action" wire:click="testar('{{ $chave }}')" wire:loading.attr="disabled" wire:target="testar('{{ $chave }}')">
                                    <span wire:loading.remove wire:target="testar('{{ $chave }}')">Testar</span>
                                    <span wire:loading wire:target="testar('{{ $chave }}')">Testando…</span>
                                </button>
                            @endif
                            <button type="button" class="ie-list-action ie-list-action-primary" wire:click="abrirTroca('{{ $chave }}')">{{ $item['configurada'] ? 'Trocar' : 'Cadastrar' }}</button>
                            @if ($item['configurada'])
                                <button type="button" class="ie-list-action ie-list-action-danger" wire:click="revogar('{{ $chave }}')"
                                        wire:confirm="Revogar a chave do {{ $item['nome'] }}? A leitura por IA deixa de usar este provedor imediatamente.">Revogar</button>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>

        <section class="bg-white rounded-xl border border-gray-200 shadow-sm">
            <header class="px-5 py-4 border-b border-gray-200">
                <h2 class="text-lg font-semibold text-gray-900">Emissor Virtual: recebimento de mensagens</h2>
                <p class="text-sm text-gray-500 mt-1">O WhatsApp envia as mensagens para o endereço abaixo junto com um segredo gerado pela plataforma. O segredo nunca é exibido.</p>
            </header>
            <div class="px-5 py-4 space-y-3 text-sm">
                <div>
                    <div class="text-gray-500">Endereço de recebimento</div>
                    <div class="font-mono text-gray-800 break-all">{{ $webhookUrl }}</div>
                </div>
                <div>
                    <div class="text-gray-500">Segredo</div>
                    @if ($webhook['configurada'])
                        <div class="text-green-700">Gerado{{ $webhook['alterada_em'] ? ' em '.$webhook['alterada_em']->format('d/m/Y H:i') : '' }}@if ($webhook['alterada_por']) por {{ $webhook['alterada_por'] }}@endif</div>
                    @else
                        <div class="text-gray-500">Será gerado ao conectar o primeiro número de atendimento.</div>
                    @endif
                </div>
                <p class="text-xs text-gray-500">Cada número de atendimento recebe um token próprio derivado deste segredo.</p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="ie-list-action" wire:click="gerarNovoSegredo" wire:loading.attr="disabled" wire:target="gerarNovoSegredo"
                            wire:confirm="Gerar um novo segredo? Os números de atendimento conectados serão reconfigurados; o segredo anterior ainda vale por {{ \App\Services\Plataforma\CredenciaisPlataforma::TOLERANCIA_SEGREDO_ANTERIOR_MINUTOS }} minutos.">
                        <span wire:loading.remove wire:target="gerarNovoSegredo">Gerar novo segredo</span>
                        <span wire:loading wire:target="gerarNovoSegredo">Gerando…</span>
                    </button>
                    <button type="button" class="ie-list-action ie-list-action-danger" wire:click="gerarNovoSegredo(true)" wire:loading.attr="disabled" wire:target="gerarNovoSegredo"
                            wire:confirm="Invalidar o segredo agora? Use em caso de vazamento: o anterior deixa de valer imediatamente e mensagens em trânsito podem ser perdidas.">Invalidar agora</button>
                </div>
            </div>
        </section>
    </div>

    @if ($editando)
        <x-nfse.modal-edicao titulo="{{ $chavesIa[$editando]['configurada'] ? 'Trocar' : 'Cadastrar' }} chave do {{ $chavesIa[$editando]['nome'] }}" identificador="modal-chave-plataforma" fechar="fecharTroca" largura="max-w-lg">
            <form id="form-chave-plataforma" wire:submit="salvarChave" class="space-y-2">
                <label for="nova-chave" class="block text-sm font-medium text-gray-700">Nova chave</label>
                <input id="nova-chave" type="password" wire:model="novaChave" autocomplete="off" autofocus
                       class="w-full rounded-lg border-gray-300 focus:ring-2 focus:ring-indigo-400 focus:border-indigo-500">
                @error('novaChave') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                <p class="text-xs text-gray-500">A chave substitui a atual imediatamente e não volta a ser exibida.</p>
            </form>
            <x-slot:rodape>
                <button type="button" class="ie-list-action" wire:click="fecharTroca">Cancelar</button>
                <button type="submit" form="form-chave-plataforma" class="ie-list-action ie-list-action-primary" wire:loading.attr="disabled" wire:target="salvarChave">
                    <span wire:loading.remove wire:target="salvarChave">Salvar</span>
                    <span wire:loading wire:target="salvarChave">Salvando…</span>
                </button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif
</div>
