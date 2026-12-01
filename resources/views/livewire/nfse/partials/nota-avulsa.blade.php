<div class="flex flex-wrap items-center justify-between gap-3 mt-6">
    <h2 class="text-xl font-bold text-gray-800">{{ $notaId ? 'Nota #'.$notaId : 'Nova nota avulsa' }}</h2>
    <button type="button" wire:click="voltarListagem" class="text-blue-700">Voltar à listagem</button>
</div>
@if($resumoNota && $notaSalva)
    @php
        $portal = $notaSalva->portal ?? [];
        $editavel = $notaSalva->status === 'rascunho' && !$notaSalva->lote_id && !in_array($portal['estado'] ?? '', ['salvando', 'emitindo', 'emitida', 'incerta'], true);
        $podeEmitir = $editavel && ($portal['estado'] ?? '') === 'salva' && ($portal['versao'] ?? null) === $notaVersao && app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir();
    @endphp
    <div class="mt-4 space-y-4">
        <p role="status" class="font-semibold text-gray-700">{{ $notaSalva->situacaoOperacional() }}</p>
        @include('livewire.nfse.partials.historico-processamento', ['historicoNotaId'=>$notaSalva->id, 'historicoEmpresaId'=>$notaSalva->empresa_id, 'portalHistorico'=>$portal, 'historicoLoteId'=>null])
        <div class="flex flex-wrap items-center justify-between gap-3 border-b border-gray-200 pb-3">
            <h3 class="font-semibold text-gray-800">Confira os dados da nota</h3>
            <span class="text-sm text-gray-600">{{ $notaSalva->competencia->format('d/m/Y') }} · R$ {{ number_format($notaSalva->valor, 2, ',', '.') }}</span>
        </div>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="border border-gray-200 rounded-lg p-4">
                <div class="flex items-center justify-between gap-3"><h3 class="font-semibold">Tomador</h3>@if($editavel)<button type="button" wire:click="editarSecaoNota('tomador')" class="text-blue-600 text-sm">Editar tomador</button>@endif</div>
                <p class="mt-2">{{ data_get($notaSalva->snapshot, 'tomador.nome') }}</p>
                <p class="text-sm text-gray-600">{{ \App\Rules\CnpjOuCpfValido::format(data_get($notaSalva->snapshot, 'tomador.documento')) }}</p>
                <p class="text-sm text-gray-600">{{ collect(data_get($notaSalva->snapshot, 'tomador'))->only(['logradouro', 'numero', 'complemento', 'bairro', 'cep', 'uf'])->filter()->implode(' · ') }}</p>
                <p class="text-sm text-gray-600">{{ data_get($notaSalva->snapshot, 'tomador.email') }} {{ data_get($notaSalva->snapshot, 'tomador.telefone') }}</p>
            </div>
            <div class="border border-gray-200 rounded-lg p-4">
                <div class="flex items-center justify-between gap-3"><h3 class="font-semibold">Serviço</h3>@if($editavel)<button type="button" wire:click="editarSecaoNota('servico')" class="text-blue-600 text-sm">Editar serviço</button>@endif</div>
                <p class="mt-2">{{ data_get($notaSalva->snapshot, 'servico.nome') }}</p>
                <p class="whitespace-pre-wrap text-sm text-gray-600">{{ $notaSalva->descricao }}</p>
                @php
                    $codNacional = (string) data_get($notaSalva->snapshot, 'servico.codigo_tributacao_nacional');
                    $codNbs = (string) data_get($notaSalva->snapshot, 'servico.nbs');
                    $descNacional = $descNbs = null;
                    try {
                        $catalogoServico = app(\App\Services\Nfse\CatalogoServicosNfse::class);
                        $descNacional = $catalogoServico->descricao('nacional', $codNacional);
                        $descNbs = $codNbs !== '' ? $catalogoServico->descricao('nbs', $codNbs) : null;
                    } catch (\RuntimeException $e) {
                        // O código do snapshot permanece visível mesmo sem catálogo.
                    }
                @endphp
                <p class="text-sm text-gray-600">Código nacional: {{ $codNacional }} @if($descNacional) — {{ $descNacional }} @endif</p>
                <p class="text-sm text-gray-600">Complemento: {{ data_get($notaSalva->snapshot, 'servico.codigo_tributacao_municipal') ?: 'Não informado' }}</p>
                <p class="text-sm text-gray-600">NBS: {{ $codNbs ?: 'Não informada' }} @if($descNbs) — {{ $descNbs }} @endif</p>
            </div>
        </div>
        <div class="flex flex-wrap gap-3">
            @if($editavel)
                <button type="button" wire:click="editarSecaoNota('valores')" class="text-blue-600 text-sm">Editar competência e valor</button>
                <button type="button" wire:click="editarSecaoNota('tributos')" class="text-blue-600 text-sm">Editar tributos</button>
            @endif
        </div>
        <details class="border border-gray-200 rounded-lg p-4" @if($errors->any()) open @endif>
            <summary class="cursor-pointer font-semibold text-gray-800">Tributação da nota</summary>
            <div class="mt-3 grid grid-cols-1 md:grid-cols-3 gap-4">
                @foreach(\App\Services\Nfse\NotaPortalNfse::ROTULOS_TRIBUTARIOS as $campo => $rotulo)
                    @php
                        $valorTributo = data_get($notaSalva->snapshot, 'tributacao.'.$campo);
                    @endphp
                    @if($valorTributo !== null && $valorTributo !== '')
                        <div class="text-sm"><span class="text-gray-600">{{ ucfirst($rotulo) }}</span><p>{{ $valorTributo }}</p></div>
                    @endif
                @endforeach
            </div>
            @if(! $podeEmitir && $editavel)<p class="mt-3 text-sm text-gray-600">Confira a tributação e os demais dados antes de enviar ao portal.</p>@endif
        </details>
        @if(filled($portal['resumo'] ?? null))
            <div class="border border-gray-200 rounded-lg p-4">
                <h3 class="font-semibold text-gray-800">Resumo para conferência</h3>
                <div class="mt-3 whitespace-pre-line text-sm text-gray-700">{{ $portal['resumo'] }}</div>
            </div>
        @endif
        @if(($portal['estado'] ?? '') === 'erro')
            <p role="alert" class="text-red-700">O portal não confirmou a operação. {{ $portal['mensagem'] ?? '' }} @if(($portal['codigo'] ?? '') === 'SUMMARY_CHANGED')O resumo foi alterado no portal. Confira e salve novamente.@endif</p>
        @elseif(($portal['estado'] ?? '') === 'incerta')
            <p role="alert" class="text-red-700">Confira esta nota no portal antes de continuar. A operação ficou sem confirmação e não será repetida automaticamente.</p>
        @elseif($notaSalva->lote_id)
            <p class="text-sm text-gray-600">Esta nota está no lote #{{ $notaSalva->lote_id }}. Desfaça o lote na conferência para editar a nota avulsa.</p>
        @endif
        @if($notaSalva->status === 'emitida' && filled($portal['chave'] ?? null))
            <p role="status" class="text-green-700">Nota emitida.</p>
            <a href="https://www.nfse.gov.br/EmissorNacional/Notas/Visualizar/Index/{{ $portal['chave'] }}" target="_blank" rel="noopener noreferrer" class="text-blue-600">Abrir nota no portal</a>
            <a href="https://www.nfse.gov.br/EmissorNacional/Notas/Download/NFSe/{{ $portal['chave'] }}" target="_blank" rel="noopener noreferrer" class="text-blue-600">Baixar XML</a>
            <a href="{{ route('nfse.notas.danfse', ['empresa' => $notaSalva->empresa_id, 'nota' => $notaSalva->id]) }}" target="_blank" rel="noopener noreferrer" class="text-blue-600">Baixar PDF</a>
        @else
            <div class="flex flex-wrap items-center gap-3 border-t border-gray-200 pt-4">
                <button type="button" wire:click="emitirNota" wire:confirm="Confirma a emissão desta nota com os dados apresentados no resumo?" wire:loading.attr="disabled" @disabled(!$podeEmitir) class="bg-blue-600 text-white px-4 py-2 rounded-lg disabled:opacity-50">Emitir nota</button>
                @if($editavel && !$podeEmitir)<button type="button" wire:click="editarSecaoNota('todas')" class="text-blue-600 text-sm">Conferir dados para emissão</button>@endif
                @if(filled($portal['idr'] ?? null))<a href="https://www.nfse.gov.br/EmissorNacional/DPS/EmitirNFSe?idr={{ urlencode($portal['idr']) }}" target="_blank" rel="noopener noreferrer" class="text-blue-600 text-sm">Conferir no portal</a>@endif
                <span wire:loading wire:target="emitirNota" role="status" class="text-sm text-gray-600">Emitindo nota…</span>
            </div>
        @endif
    </div>
@else
    <form wire:submit="salvarNota" class="mt-4 space-y-4">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            @if(in_array($secaoNota, ['todas', 'tomador'], true))
                @error('nota.tomador_id')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <div class="block text-sm md:col-span-2">Tomador
                    @php $tomadorNota = $tomadores->firstWhere('id', (int) ($nota['tomador_id'] ?? 0)); @endphp
                    <x-nfse.combobox :selecionado="filled($nota['tomador_id'] ?? null)" :rotulo="$tomadorNota ? $tomadorNota->nome.' — '.$tomadorNota->documento : ''" busca-model="buscaTomador" :busca-valor="$buscaTomador" :resultados="$opcoesTomador" selecionar-method="escolherTomadorNota" limpar-method="limparTomadorNota" placeholder="Busque pelo nome ou documento" vazio="Nenhum tomador encontrado." :sem-resultados="blank($nota['tomador_id'] ?? null) && $opcoesTomador === []" />
                    @if($tomadorNota)<button type="button" wire:click="editarCadastroDaNota('tomadores')" class="mt-2 text-blue-600">Editar dados do tomador</button>@endif
                </div>
            @endif
            @if(in_array($secaoNota, ['todas', 'servico'], true))
                @error('nota.servico_id')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <div class="block text-sm md:col-span-2">Serviço
                    @php $servicoNota = $servicos->firstWhere('id', (int) ($nota['servico_id'] ?? 0)); @endphp
                    <x-nfse.combobox :selecionado="filled($nota['servico_id'] ?? null)" :rotulo="$servicoNota ? $servicoNota->codigo.' — '.$servicoNota->nome : ''" busca-model="buscaServico" :busca-valor="$buscaServico" :resultados="$opcoesServico" selecionar-method="escolherServicoNota" limpar-method="limparServicoNota" placeholder="Busque pelo nome do serviço" vazio="Nenhum serviço encontrado." :sem-resultados="blank($nota['servico_id'] ?? null) && $opcoesServico === []" />
                    @if($servicoNota)<button type="button" wire:click="editarCadastroDaNota('servicos')" class="mt-2 text-blue-600">Editar cadastro do serviço</button>@endif
                </div>
                @error('nota.descricao')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <label class="block text-sm md:col-span-2">Descrição<textarea wire:model="nota.descricao" rows="3" required class="w-full rounded-md border-gray-300"></textarea></label>
            @endif
            @if(in_array($secaoNota, ['todas', 'valores'], true))
                @error('nota.competencia')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <label class="block text-sm">Competência fiscal<input type="date" wire:model.live="nota.competencia" required class="w-full rounded-md border-gray-300"></label>
                @error('nota.valor')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <label class="block text-sm">Valor (R$)<x-nfse.input-moeda wire:model="nota.valor" required class="w-full rounded-md border-gray-300" /></label>
            @endif
        </div>
        @if(in_array($secaoNota, ['todas', 'tributos'], true))
            <details class="border border-gray-200 rounded-lg p-4" wire:key="tributos-form-{{ $notaId ?? $intencao }}-{{ $secaoNota }}" @if($secaoNota === 'tributos' || $errors->any()) open @endif>
                <summary class="cursor-pointer font-semibold text-gray-800">Tributação — visualizar e editar</summary>
                @include('livewire.nfse.partials.tributos-nota')
            </details>
        @endif
        <div class="flex flex-wrap items-center gap-3">
            <button type="submit" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg">Conferir para emissão</button>
            <button type="button" wire:click="salvarRascunhoNota" wire:loading.attr="disabled" class="px-4 py-2 rounded-lg bg-gray-50">Salvar rascunho</button>
            <button type="button" wire:click="{{ $notaId ? 'abrirNota('.$notaId.')' : 'voltarListagem' }}" class="px-4 py-2 rounded-lg bg-gray-50">Cancelar</button>
            <span wire:loading wire:target="salvarNota" role="status" class="text-sm text-gray-600">Salvando nota e preparando o resumo…</span>
        </div>
    </form>
@endif
@if($cadastroNota !== '')
    <div class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-50 p-4">
        <div role="dialog" aria-modal="true" aria-label="Editar cadastro" class="bg-white rounded-lg p-6 w-full max-w-7xl max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between gap-3"><h3 class="text-xl font-bold">{{ $cadastroNota === 'tomadores' ? 'Editar tomador' : 'Editar cadastro do serviço' }}</h3><button type="button" wire:click="fecharCadastroDaNota" class="text-blue-600">Fechar</button></div>
            <p class="mt-2 text-sm text-gray-600">As alterações atualizam o cadastro para as próximas notas. Notas já emitidas mantêm seus dados.</p>
            <form wire:submit="salvarCadastroDaNota" class="mt-4 grid grid-cols-1 md:grid-cols-3 gap-4">
                @include($cadastroNota === 'tomadores' ? 'livewire.nfse.partials.form-tomador' : 'livewire.nfse.partials.form-servico')
                <div class="md:col-span-3"><button type="submit" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg">Salvar cadastro</button></div>
            </form>
        </div>
    </div>
@endif
