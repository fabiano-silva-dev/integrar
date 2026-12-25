<div class="p-4 md:p-6">
    <div class="max-w-4xl mx-auto space-y-6">
        <div>
            <h1 class="text-2xl font-bold text-gray-900">Configurações da plataforma</h1>
            <p class="text-sm text-gray-600 mt-1">Liberação dos módulos por escritório e chaves de serviços pagos pela plataforma. Ficam guardadas criptografadas e podem ser trocadas ou revogadas a qualquer momento.</p>
        </div>

        @if ($mensagem)
            <div role="status" class="bg-green-50 border border-green-300 text-green-800 px-4 py-3 rounded-lg text-sm">{{ $mensagem }}</div>
        @endif
        @if ($erro)
            <div role="alert" class="bg-red-50 border border-red-300 text-red-700 px-4 py-3 rounded-lg text-sm">{{ $erro }}</div>
        @endif

        <section class="bg-white rounded-xl border border-gray-200 shadow-sm">
            <header class="px-5 py-4 border-b border-gray-200">
                <h2 class="text-lg font-semibold text-gray-900">Emissor Virtual: escritórios</h2>
                <p class="text-sm text-gray-500 mt-1">Libere o módulo para cada escritório. "Somente rascunhos" gera a nota na Central para emissão manual; "Emissão real" transmite ao portal depois do SIM do solicitante.</p>
            </header>
            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50 text-left"><tr><th class="px-5 py-2">Escritório</th><th class="px-5 py-2">Situação</th><th class="px-5 py-2">IA decide o caminho</th><th class="px-5 py-2">Leituras de IA por dia</th><th class="px-5 py-2"><span class="sr-only">Ações</span></th></tr></thead>
                    <tbody>
                        @forelse ($escritorios as $escritorio)
                            @php($liberacao = $liberacoes->get($escritorio->id))
                            @php($modo = array_key_exists((string) $liberacao?->modo, $modos) ? $liberacao->modo : 'desligado')
                            @php($modoIa = array_key_exists((string) $liberacao?->ia_caminho, $modosIa) ? $liberacao->ia_caminho : 'desligada')
                            <tr class="border-t" wire:key="escritorio-{{ $escritorio->id }}" data-escritorio="{{ $escritorio->id }}" data-modo="{{ $modo }}" data-modo-ia="{{ $modoIa }}">
                                <td class="px-5 py-3">
                                    <div class="font-medium text-gray-900">{{ $escritorio->nome_fantasia ?: $escritorio->razao_social }}</div>
                                    @if (! $escritorio->ativo)<div class="text-xs text-gray-500">Escritório inativo</div>@endif
                                </td>
                                <td class="px-5 py-3">
                                    <span class="inline-block rounded-full px-2 py-0.5 text-xs font-semibold {{ $modo === 'emissao_real' ? 'bg-green-100 text-green-800' : ($modo === 'rascunho' ? 'bg-amber-100 text-amber-800' : 'bg-gray-100 text-gray-600') }}">{{ $modos[$modo] }}</span>
                                    @if ($liberacao?->updated_at)<div class="text-xs text-gray-400 mt-1">Alterado em {{ $liberacao->updated_at->format('d/m/Y H:i') }}@if ($liberacao->autor) por {{ $liberacao->autor->name }}@endif</div>@endif
                                </td>
                                <td class="px-5 py-3">{{ $modosIa[$modoIa] }}</td>
                                <td class="px-5 py-3">{{ $liberacao?->limite_ia_diario ?: \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::LIMITE_IA_PADRAO }}</td>
                                <td class="px-5 py-3 text-right"><button type="button" class="ie-list-action" wire:click="abrirEscritorio({{ $escritorio->id }})">Alterar</button></td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-5 py-4 text-gray-500">Nenhum escritório cadastrado.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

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
                <div class="flex flex-col md:flex-row md:items-center md:justify-between gap-2">
                    <div class="min-w-0">
                        <div class="text-gray-500">Endereço de recebimento @if ($webhookUrlPadrao)<span class="text-xs">(padrão deste servidor)</span>@endif</div>
                        <div class="font-mono text-gray-800 break-all">{{ $webhookUrl }}</div>
                    </div>
                    <button type="button" class="ie-list-action shrink-0" wire:click="abrirUrl">Alterar endereço</button>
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

    @if ($escritorioId)
        @php($escritorioAtual = $escritorios->firstWhere('id', $escritorioId))
        <x-nfse.modal-edicao titulo="Emissor Virtual: {{ $escritorioAtual?->nome_fantasia ?: $escritorioAtual?->razao_social }}" identificador="modal-escritorio-ev" fechar="fecharEscritorio" largura="max-w-lg">
            <form id="form-escritorio-ev" wire:submit="salvarEscritorio" class="space-y-4">
                <fieldset>
                    <legend class="block text-sm font-medium text-gray-700">Situação</legend>
                    <div class="mt-2 space-y-2">
                        @foreach ($modos as $valor => $rotulo)
                            <label class="flex items-start gap-2 text-sm"><input type="radio" wire:model.live="modoEscritorio" value="{{ $valor }}" class="mt-0.5 border-gray-300"><span>{{ $rotulo }}</span></label>
                        @endforeach
                    </div>
                    @error('modoEscritorio') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                    @if ($modoEscritorio === 'emissao_real')
                        <p class="mt-2 rounded-md bg-amber-50 p-2 text-xs text-amber-900">As empresas ativas deste escritório passam a emitir notas reais no portal após o SIM do solicitante. Libere só depois de homologar com o escritório.</p>
                    @endif
                </fieldset>
                <div>
                    <label for="ia-caminho-escritorio" class="block text-sm font-medium text-gray-700">IA decide o caminho</label>
                    <select id="ia-caminho-escritorio" wire:model.live="iaCaminhoEscritorio" class="mt-1 w-full rounded-lg border-gray-300 focus:ring-2 focus:ring-indigo-400 focus:border-indigo-500">
                        @foreach ($modosIa as $valor => $rotulo)
                            <option value="{{ $valor }}">{{ $rotulo }}</option>
                        @endforeach
                    </select>
                    @error('iaCaminhoEscritorio') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                    @if ($iaCaminhoEscritorio === 'sombra')
                        <p class="mt-1 text-xs text-gray-500">Compara as decisões da IA com o atendimento atual, sem usar suas sugestões nas respostas. A comparação consome o limite diário de IA.</p>
                    @elseif ($iaCaminhoEscritorio === 'ligada')
                        <p class="mt-2 rounded-md bg-amber-50 p-2 text-xs text-amber-900">A IA passa a decidir o caminho do atendimento. A emissão continua exigindo SIM. Habilite após homologar.</p>
                    @else
                        <p class="mt-1 text-xs text-gray-500">O atendimento mantém as regras e a leitura inteligente anterior.</p>
                    @endif
                </div>
                <div>
                    <label for="limite-ia-escritorio" class="block text-sm font-medium text-gray-700">Leituras de IA por dia</label>
                    <input id="limite-ia-escritorio" type="number" min="1" max="100000" wire:model="limiteIaEscritorio" placeholder="{{ \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::LIMITE_IA_PADRAO }}"
                           class="mt-1 w-full rounded-lg border-gray-300 focus:ring-2 focus:ring-indigo-400 focus:border-indigo-500">
                    @error('limiteIaEscritorio') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                    <p class="mt-1 text-xs text-gray-500">Somando todas as empresas do escritório. Em branco, vale o padrão.</p>
                </div>
            </form>
            <x-slot:rodape>
                <button type="button" class="ie-list-action" wire:click="fecharEscritorio">Cancelar</button>
                <button type="submit" form="form-escritorio-ev" class="ie-list-action ie-list-action-primary" wire:loading.attr="disabled" wire:target="salvarEscritorio">
                    <span wire:loading.remove wire:target="salvarEscritorio">Salvar</span>
                    <span wire:loading wire:target="salvarEscritorio">Salvando…</span>
                </button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif

    @if ($editandoUrl)
        <x-nfse.modal-edicao titulo="Endereço de recebimento" identificador="modal-url-webhook" fechar="fecharUrl" largura="max-w-lg">
            <form id="form-url-webhook" wire:submit="salvarUrl" class="space-y-2">
                <label for="url-webhook" class="block text-sm font-medium text-gray-700">Endereço que a Evolution chama</label>
                <input id="url-webhook" type="url" wire:model="urlWebhook" placeholder="{{ \App\Services\Plataforma\CredenciaisPlataforma::urlWebhookPadrao() }}"
                       class="w-full rounded-lg border-gray-300 focus:ring-2 focus:ring-indigo-400 focus:border-indigo-500">
                @error('urlWebhook') <p class="text-sm text-red-600">{{ $message }}</p> @enderror
                <p class="text-xs text-gray-500">Deixe em branco para usar o padrão deste servidor. Altere só se a Evolution alcançar o sistema por outro caminho. Os números conectados são reconfigurados ao salvar.</p>
            </form>
            <x-slot:rodape>
                <button type="button" class="ie-list-action" wire:click="fecharUrl">Cancelar</button>
                <button type="submit" form="form-url-webhook" class="ie-list-action ie-list-action-primary" wire:loading.attr="disabled" wire:target="salvarUrl">Salvar</button>
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif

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
