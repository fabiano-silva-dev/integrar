@php
    $situacao = $liberacaoAcessoNfse['situacao'] ?? null;
    $titulo = match ($situacao) {
        'liberada' => 'Acesso à emissão pela API liberado',
        'sem_resposta' => 'Numeração não confirmada pela SEFIN',
        'pendente' => 'Liberação da emissão pendente',
        default => 'Empresa salva',
    };
@endphp

<div x-data="nfseAtivacaoAcesso" x-on:click.capture="if (etapa) $event.stopPropagation()" x-on:keydown.escape.capture="if (etapa) $event.stopPropagation()">
    <x-nfse.modal-edicao identificador="ativacao-acesso-cadastro" :titulo="$titulo" fechar="fecharAtivacaoAcessoNfse" largura="max-w-lg">
        <p class="text-sm font-medium text-gray-900">{{ $ativacaoAcessoNfse['empresa'] }} · {{ $ativacaoAcessoNfse['cnpj'] }}</p>

        <div x-show="!etapa" x-ref="resumo" tabindex="-1" class="space-y-3 text-sm">
            @if($situacao === null && ! $acessoNfseCadastroSalvo)
                <p>Confirme a ativação do acesso para emissão de NFS-e. A SEFIN será consultada para definir a numeração da DPS.</p>
                <dl class="space-y-2 rounded-lg border border-gray-200 bg-gray-50 p-4">
                    <div><dt class="text-gray-600">Canal de emissão</dt><dd class="font-medium">API Nacional</dd></div>
                    <div><dt class="text-gray-600">Forma de acesso</dt><dd class="font-medium">Certificado por procuração</dd></div>
                    <div><dt class="text-gray-600">Certificado do escritório</dt><dd class="font-medium">{{ $ativacaoAcessoNfse['certificado'] }}</dd></div>
                </dl>
            @elseif($situacao === 'liberada')
                <p role="status" class="rounded-lg border border-emerald-200 bg-emerald-50 p-4 text-emerald-900">
                    Acesso salvo com o certificado do escritório. A próxima DPS da série {{ $liberacaoAcessoNfse['serie'] }} usará o número {{ $liberacaoAcessoNfse['ultimo'] + 1 }}.
                </p>
            @elseif($situacao !== null)
                <div role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-amber-900">
                    <p class="font-medium">O acesso foi salvo. A numeração da DPS ainda está pendente.</p>
                    @foreach($liberacaoAcessoNfse['mensagens'] as $mensagem)<p class="mt-2">{{ $mensagem }}</p>@endforeach
                    @if($situacao === 'pendente')<p class="mt-2">Revise os dados indicados e retome a liberação em Acesso para emissão.</p>@endif
                </div>
            @else
                <p>O acesso foi salvo. Consulte a SEFIN para definir a numeração da DPS.</p>
            @endif

            @error('acesso')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror
            <p x-show="falha" x-cloak role="alert" class="text-amber-900">Não foi possível confirmar o resultado. Tente novamente.</p>
        </div>

        <div x-show="etapa" x-cloak x-ref="andamento" tabindex="-1" class="space-y-3 rounded-lg bg-gray-50 p-4 text-sm text-gray-700">
            <ol aria-label="Andamento da ativação" aria-live="polite" class="space-y-3">
                <li class="flex items-center gap-3">
                    <span aria-hidden="true" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">✓</span>
                    Empresa cadastrada
                </li>
                <li class="flex items-center gap-3" x-bind:aria-current="etapa === 'acesso' ? 'step' : null">
                    <span x-show="etapa === 'acesso'" aria-hidden="true" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-blue-100 text-blue-700">
                        <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M12 3a9 9 0 0 1 9 9" stroke-linecap="round"/></svg>
                    </span>
                    <span x-show="etapa === 'sefin'" aria-hidden="true" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-emerald-100 text-emerald-700">✓</span>
                    <span x-text="etapa === 'acesso' ? 'Salvando o acesso por procuração' : 'Acesso por procuração salvo'"></span>
                </li>
                <li class="flex items-center gap-3" x-bind:aria-current="etapa === 'sefin' ? 'step' : null">
                    <span x-show="etapa === 'acesso'" aria-hidden="true" class="h-6 w-6 shrink-0 rounded-full border border-gray-300"></span>
                    <span x-show="etapa === 'sefin'" aria-hidden="true" class="flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-blue-100 text-blue-700">
                        <svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><path d="M12 3a9 9 0 0 1 9 9" stroke-linecap="round"/></svg>
                    </span>
                    <span x-text="etapa === 'sefin' ? 'Consultando a última DPS na SEFIN' : 'Consulta à SEFIN aguardando'"></span>
                </li>
            </ol>
            <p class="border-t border-gray-200 pt-3 text-gray-600">Tempo decorrido <span class="font-medium tabular-nums" x-text="tempoDecorrido">0:00</span></p>
        </div>

        <x-slot:rodape>
            <div x-show="!etapa" class="flex flex-wrap justify-end gap-2">
                <button type="button" wire:click="fecharAtivacaoAcessoNfse" wire:loading.attr="disabled" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">
                    {{ match (true) { ! $acessoNfseCadastroSalvo => 'Agora não', $situacao === 'liberada' => 'Concluir', default => 'Fechar' } }}
                </button>
                @if($situacao === null || $situacao === 'sem_resposta')
                    <button type="button" x-on:click="ativar()" wire:loading.attr="disabled" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700">
                        {{ match (true) { ! $acessoNfseCadastroSalvo => 'Ativar acesso à emissão', $situacao === null => 'Consultar a SEFIN', default => 'Tentar novamente' } }}
                    </button>
                @endif
                @if($acessoNfseCadastroSalvo && $situacao !== 'liberada')
                    <button type="button" wire:click="abrirAcessoNfseDoCadastro" wire:loading.attr="disabled" class="rounded-lg border border-blue-300 bg-white px-4 py-2 font-medium text-blue-700 hover:bg-blue-50">
                        Abrir Acesso para emissão
                    </button>
                @endif
            </div>
        </x-slot:rodape>
    </x-nfse.modal-edicao>
</div>
