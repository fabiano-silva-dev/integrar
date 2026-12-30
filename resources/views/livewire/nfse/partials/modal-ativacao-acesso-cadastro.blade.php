@php
    $situacao = $liberacaoAcessoNfse['situacao'] ?? null;
    $titulo = match ($situacao) {
        'liberada' => 'Acesso à emissão pela API liberado',
        'sem_resposta' => 'Numeração não confirmada pela SEFIN',
        'pendente' => 'Liberação da emissão pendente',
        default => 'Empresa salva',
    };
@endphp

<x-nfse.modal-edicao identificador="ativacao-acesso-cadastro" :titulo="$titulo" fechar="fecharAtivacaoAcessoNfse" largura="max-w-lg">
    <p class="text-sm font-medium text-gray-900">{{ $ativacaoAcessoNfse['empresa'] }} · {{ $ativacaoAcessoNfse['cnpj'] }}</p>

    <div wire:loading.remove wire:target="confirmarAtivacaoAcessoNfse" class="space-y-3 text-sm">
        @if($situacao === null)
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
        @else
            <div role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-4 text-amber-900">
                <p class="font-medium">O acesso foi salvo. A numeração da DPS ainda está pendente.</p>
                @foreach($liberacaoAcessoNfse['mensagens'] as $mensagem)<p class="mt-2">{{ $mensagem }}</p>@endforeach
                @if($situacao === 'pendente')<p class="mt-2">Revise os dados indicados e retome a liberação em Acesso para emissão.</p>@endif
            </div>
        @endif

        @error('acesso')<p role="alert" class="text-red-700">{{ $message }}</p>@enderror
    </div>

    <p wire:loading wire:target="confirmarAtivacaoAcessoNfse" role="status" class="rounded-lg bg-gray-50 p-4 text-sm text-gray-700">
        Configurando o acesso e consultando na SEFIN a última DPS usada por este CNPJ. Isso pode levar alguns segundos.
    </p>

    <x-slot:rodape>
        <div wire:loading.remove wire:target="confirmarAtivacaoAcessoNfse" class="flex flex-wrap justify-end gap-2">
            <button type="button" wire:click="fecharAtivacaoAcessoNfse" wire:loading.attr="disabled" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">
                {{ match ($situacao) { null => 'Agora não', 'liberada' => 'Concluir', default => 'Fechar' } }}
            </button>
            @if($situacao === null || $situacao === 'sem_resposta')
                <button type="button" wire:click="confirmarAtivacaoAcessoNfse" wire:loading.attr="disabled" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700">
                    {{ $situacao === null ? 'Ativar acesso à emissão' : 'Tentar novamente' }}
                </button>
            @endif
            @if(in_array($situacao, ['pendente', 'sem_resposta'], true))
                <button type="button" wire:click="abrirAcessoNfseDoCadastro" wire:loading.attr="disabled" class="rounded-lg border border-blue-300 bg-white px-4 py-2 font-medium text-blue-700 hover:bg-blue-50">
                    Abrir Acesso para emissão
                </button>
            @endif
        </div>
    </x-slot:rodape>
</x-nfse.modal-edicao>
