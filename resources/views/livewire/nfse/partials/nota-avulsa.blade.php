@php
    // Pela API nacional não há etapa de conferência no portal: o botão principal já emite.
    $emiteDiretoNota = app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir() && \App\Services\Nfse\EmissaoApiNfse::canalApi($empresa);
@endphp
<div class="flex flex-wrap items-center justify-between gap-3 mt-6">
    <h2 class="text-lg font-semibold text-gray-800">{{ $resumoNota ? 'Resumo da nota' : 'Dados da nota' }}</h2>
    <div class="flex flex-wrap items-center gap-4">
        @if($notaSalva?->podeExcluirRascunho() && app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir())
            <button type="button" wire:click="excluirRascunhoNota" wire:loading.attr="disabled"
                wire:confirm="{{ filled($notaSalva->portal['idr'] ?? null) ? 'Excluir este rascunho do IntegraExpert? O rascunho salvo no Portal Nacional continuará lá. Esta ação não cancela uma NFS-e.' : 'Excluir este rascunho do IntegraExpert?' }}"
                class="text-sm font-medium text-red-700 hover:underline disabled:opacity-50 ie-list-action ie-list-action-danger">Excluir rascunho</button>
        @endif
    </div>
</div>
@if($resumoNota && $notaSalva)
    @php
        $portal = $notaSalva->portal ?? [];
        $editavel = $notaSalva->status === 'rascunho' && !$notaSalva->lote_id && !in_array($portal['estado'] ?? '', ['salvando', 'emitindo', 'emitida', 'incerta'], true);
        $podeEmitir = $editavel && ($portal['estado'] ?? '') === 'salva' && ($portal['versao'] ?? null) === $notaVersao && app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir();
    @endphp
    @php
        $chaveValida = is_string($portal['chave'] ?? null) && preg_match('/^[A-Za-z0-9]{50}$/D', $portal['chave']);
        $emitida = $notaSalva->status === 'emitida';
        $corSituacao = match (true) {
            in_array($portal['estado'] ?? '', ['erro', 'incerta'], true) => 'bg-amber-50 text-amber-900 border-amber-200',
            $emitida => 'bg-emerald-50 text-emerald-800 border-emerald-200',
            default => 'bg-blue-50 text-blue-800 border-blue-200',
        };
    @endphp
    <div class="mt-4 space-y-4" wire:key="resumo-avulsa-{{ $notaSalva->id }}">
        @if($notaSalva->status === 'emitida' && app(\App\Services\Nfse\PreparacaoNfse::class)->podeEmitir())
            <details class="rounded-lg border border-gray-200 bg-white p-4 text-sm">
                <summary class="cursor-pointer font-medium text-blue-700">Importar XML autorizado</summary>
                <p class="mt-2 text-gray-600">Se o portal exigir CAPTCHA, baixe o XML autorizado e importe aqui uma vez. O arquivo original será preservado e o PDF será gerado localmente a partir dele.</p>
                <form wire:submit="importarXmlAutorizado" class="mt-3 flex flex-wrap items-center gap-3">
                    <input type="file" wire:model="xmlAutorizado" accept=".xml,application/xml,text/xml" aria-label="XML autorizado da nota">
                    <button type="submit" wire:loading.attr="disabled" class="rounded-md border border-blue-300 px-3 py-2 text-blue-700 disabled:opacity-50">Armazenar XML autorizado</button>
                    @error('xmlAutorizado')<span role="alert" class="text-red-700">{{ $message }}</span>@enderror
                </form>
            </details>
        @endif

        <section class="rounded-xl border border-gray-200 bg-gray-50 p-4 md:p-5" aria-label="Informações e ações da nota">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <span role="status" class="inline-flex rounded-full border px-3 py-1 text-sm font-medium {{ $corSituacao }}">{{ $notaSalva->situacaoOperacional() }}</span>
            @if($notaSalva->status === 'emitida' && $chaveValida)
                <div class="flex flex-wrap items-center gap-2">
                    <a href="https://www.nfse.gov.br/EmissorNacional/Notas/Visualizar/Index/{{ $portal['chave'] }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Abrir no portal</a>
                    <a href="{{ route('nfse.notas.xml', ['empresa' => $notaSalva->empresa_id, 'nota' => $notaSalva->id]) }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Baixar XML</a>
                    <a href="{{ route('nfse.notas.danfse', ['empresa' => $notaSalva->empresa_id, 'nota' => $notaSalva->id, 'download' => 1]) }}" target="_blank" rel="noopener noreferrer" class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700"><svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M12 3v12m-5-5 5 5 5-5M4 17v4h16v-4" stroke-linecap="round" stroke-linejoin="round"/></svg>Baixar PDF</a>
                </div>
            @elseif($notaSalva->status !== 'emitida')
                <div class="flex flex-wrap items-center gap-2">
                    @if($editavel && $emiteDiretoNota && $notaSalva->podeExcluirRascunho())
                        <button type="button" wire:click="editarSecaoNota('todas')" class="rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50">Editar nota</button>
                        <button type="button" wire:click="salvarNota" wire:loading.attr="disabled" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Emitir nota</button>
                        <span wire:loading wire:target="salvarNota" role="status" class="text-sm text-gray-600">Conferindo a nota…</span>
                    @elseif($editavel && !$podeEmitir)<button type="button" wire:click="editarSecaoNota('todas')" class="rounded-lg border border-blue-300 bg-white px-4 py-2 text-sm font-semibold text-blue-700 hover:bg-blue-50">Conferir dados para emissão</button>@endif
                    @if(filled($portal['idr'] ?? null))<a href="https://www.nfse.gov.br/EmissorNacional/DPS/EmitirNFSe?idr={{ urlencode($portal['idr']) }}" target="_blank" rel="noopener noreferrer" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-gray-700">Conferir no portal</a>@endif
                    @if($podeEmitir)<button type="button" wire:click="emitirNota" wire:confirm="Confirma a emissão desta nota com os dados apresentados no resumo?" wire:loading.attr="disabled" class="rounded-lg bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Emitir nota</button>@endif
                    <span wire:loading wire:target="emitirNota" role="status" class="text-sm text-gray-600">Emitindo nota…</span>
                </div>
            @endif
            </div>
            <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <div class="rounded-xl border border-gray-200 bg-white p-4">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500">Valor do serviço registrado</p>
                    <p class="mt-2 text-2xl font-semibold tabular-nums text-gray-900">R$ {{ number_format($notaSalva->valor, 2, ',', '.') }}</p>
                    @if($editavel)<button type="button" wire:click="editarSecaoNota('valores')" class="mt-2 text-sm font-medium text-blue-700 hover:underline ie-list-action">Editar competência e valor</button>@endif
                </div>
                <div class="rounded-xl border border-gray-200 bg-white p-4">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500">Competência fiscal</p>
                    <p class="mt-2 text-xl font-semibold tabular-nums text-gray-900">{{ $notaSalva->competencia->format('d/m/Y') }}</p>
                </div>
                <div class="rounded-xl border border-gray-200 bg-white p-4">
                    <p class="text-xs font-medium uppercase tracking-wide text-gray-500">Origem</p>
                    <p class="mt-2 text-xl font-semibold text-gray-900">Nota avulsa</p>
                    <p class="mt-1 text-xs text-gray-500">Registro interno #{{ $notaSalva->id }}</p>
                </div>
            </div>
            @if($emitida && $chaveValida)
                <div class="mt-4 rounded-lg border border-gray-200 bg-white p-3">
                    <p class="text-xs font-medium text-gray-500">Chave de acesso da NFS-e</p>
                    <p class="mt-1 break-all font-mono text-sm text-gray-800">{{ $portal['chave'] }}</p>
                </div>
            @elseif($emitida)
                <p class="mt-3 text-sm text-amber-800">Chave de acesso não confirmada. Consulte o histórico antes de baixar os documentos.</p>
            @endif
        </section>
        @if(($portal['estado'] ?? '') === 'erro')
            <p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800">O portal não confirmou a operação. {{ $portal['mensagem'] ?? '' }} @if(($portal['codigo'] ?? '') === 'SUMMARY_CHANGED')O resumo foi alterado no portal. Confira e salve novamente.@endif</p>
        @elseif(($portal['estado'] ?? '') === 'incerta')
            <p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800">Confira esta nota no portal antes de continuar. A operação ficou sem confirmação e não será repetida automaticamente.</p>
        @elseif($notaSalva->lote_id)
            <p class="rounded-lg border border-gray-200 bg-gray-50 p-3 text-sm text-gray-600">Esta nota está no lote #{{ $notaSalva->lote_id }}. Desfaça o lote na conferência para editar a nota avulsa.</p>
        @endif

        <section aria-label="Dados registrados na nota" class="space-y-3">
            <h3 class="text-base font-semibold text-gray-900">{{ $emitida ? 'Dados da nota' : 'Confira os dados da nota' }}</h3>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="border border-gray-200 rounded-xl p-5">
                <div class="flex items-center justify-between gap-3"><h3 class="font-semibold text-gray-900">Tomador</h3>@if($editavel)<button type="button" wire:click="editarSecaoNota('tomador')" class="text-blue-700 text-sm font-medium hover:underline ie-list-action">Editar tomador</button>@endif</div>
                <p class="mt-2">{{ data_get($notaSalva->snapshot, 'tomador.nome') }}</p>
                <p class="text-sm text-gray-600">{{ \App\Rules\CnpjOuCpfValido::format(data_get($notaSalva->snapshot, 'tomador.documento')) }}</p>
                <p class="text-sm text-gray-600">{{ collect(data_get($notaSalva->snapshot, 'tomador'))->only(['logradouro', 'numero', 'complemento', 'bairro', 'cep', 'uf'])->filter()->implode(' · ') }}</p>
                <p class="text-sm text-gray-600">{{ data_get($notaSalva->snapshot, 'tomador.email') }} {{ data_get($notaSalva->snapshot, 'tomador.telefone') }}</p>
                @if($avisoEnderecoNota)<p class="mt-2 text-sm rounded-md border p-2 {{ $avisoEnderecoNota['impede'] ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-gray-200 bg-gray-50 text-gray-700' }}">{{ $avisoEnderecoNota['texto'] }}</p>@endif
            </div>
            <div class="border border-gray-200 rounded-xl p-5">
                <div class="flex items-center justify-between gap-3"><h3 class="font-semibold text-gray-900">Serviço</h3>@if($editavel)<button type="button" wire:click="editarSecaoNota('servico')" class="text-blue-700 text-sm font-medium hover:underline ie-list-action">Editar serviço</button>@endif</div>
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
        </section>
        @if(filled($portal['resumo'] ?? null))
            @include('livewire.nfse.partials.resumo-portal-nota', ['textoResumoPortal' => $portal['resumo'], 'resumoExpandido' => !$emitida])
        @endif
        @if($editavel)
            <div class="flex justify-end"><button type="button" wire:click="editarSecaoNota('tributos')" class="rounded-lg border border-gray-300 px-3 py-2 text-sm font-medium text-blue-700 hover:bg-gray-50">Editar tributos</button></div>
        @endif
        <details class="border border-gray-200 rounded-xl bg-white p-4" @if($errors->any()) open @endif>
            <summary class="cursor-pointer font-semibold text-gray-800">Tributação da nota</summary>
            <div class="mt-3 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                @foreach(\App\Services\Nfse\NotaPortalNfse::ROTULOS_TRIBUTARIOS as $campo => $rotulo)
                    @php
                        $valorTributo = data_get($notaSalva->snapshot, 'tributacao.'.$campo);
                    @endphp
                    @if($valorTributo !== null && $valorTributo !== '')
                        <div class="rounded-lg bg-gray-50 p-3 text-sm"><span class="block text-xs text-gray-600">{{ ucfirst($rotulo) }}</span><p class="mt-1 break-words font-medium text-gray-900">{{ $valorTributo }}</p></div>
                    @endif
                @endforeach
            </div>
            @if(! $podeEmitir && $editavel)<p class="mt-3 text-sm text-gray-600">Confira a tributação e os demais dados antes de enviar ao portal.</p>@endif
        </details>
        @include('livewire.nfse.partials.historico-processamento', ['historicoNotaId'=>$notaSalva->id, 'historicoEmpresaId'=>$notaSalva->empresa_id, 'portalHistorico'=>$portal, 'historicoLoteId'=>null])
    </div>
@else
    <form wire:submit="salvarNota" class="mt-4 space-y-4">
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            @if(in_array($secaoNota, ['todas', 'tomador'], true))
                @error('nota.tomador_id')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <div class="block text-sm md:col-span-2">Tomador
                    @php $tomadorNota = $tomadores->firstWhere('id', (int) ($nota['tomador_id'] ?? 0)); @endphp
                    <x-nfse.combobox :selecionado="filled($nota['tomador_id'] ?? null)" :rotulo="$tomadorNota ? $tomadorNota->nome.' — '.$tomadorNota->documento : ''" busca-model="buscaTomador" :busca-valor="$buscaTomador" :resultados="$opcoesTomador" selecionar-method="escolherTomadorNota" limpar-method="limparTomadorNota" placeholder="Busque pelo nome ou documento" vazio="Nenhum tomador encontrado." :sem-resultados="blank($nota['tomador_id'] ?? null) && $opcoesTomador === []" novo-method="novoTomadorDaNota" />
                    @if($tomadorNota)<button type="button" wire:click="editarCadastroDaNota('tomadores')" class="mt-2 text-blue-600 ie-list-action">Editar dados do tomador</button>@endif
                    @if($avisoEnderecoNota)<p class="mt-2 text-sm rounded-md border p-2 {{ $avisoEnderecoNota['impede'] ? 'border-amber-200 bg-amber-50 text-amber-900' : 'border-gray-200 bg-gray-50 text-gray-700' }}">{{ $avisoEnderecoNota['texto'] }}</p>@endif
                </div>
            @endif
            @if(in_array($secaoNota, ['todas', 'servico'], true))
                @error('nota.servico_id')<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
                <div class="block text-sm md:col-span-2">Serviço
                    @php $servicoNota = $servicos->firstWhere('id', (int) ($nota['servico_id'] ?? 0)); @endphp
                    <x-nfse.combobox :selecionado="filled($nota['servico_id'] ?? null)" :rotulo="$servicoNota ? $servicoNota->codigo.' — '.$servicoNota->nome : ''" busca-model="buscaServico" :busca-valor="$buscaServico" :resultados="$opcoesServico" selecionar-method="escolherServicoNota" limpar-method="limparServicoNota" placeholder="Busque pelo nome do serviço" vazio="Nenhum serviço encontrado." :sem-resultados="blank($nota['servico_id'] ?? null) && $opcoesServico === []" />
                    @if($servicoNota)<button type="button" wire:click="editarCadastroDaNota('servicos')" class="mt-2 text-blue-600 ie-list-action">Editar cadastro do serviço</button>@endif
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
            <button type="submit" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg disabled:opacity-50">{{ $emiteDiretoNota ? 'Emitir nota' : 'Conferir para emissão' }}</button>
            <button type="button" wire:click="salvarRascunhoNota" wire:loading.attr="disabled" class="px-4 py-2 rounded-lg bg-gray-50 disabled:opacity-50">Salvar rascunho</button>
            <button type="button" wire:click="{{ $notaId ? 'abrirNota('.$notaId.')' : 'voltarListagem' }}" wire:confirm="Descartar alterações não salvas da nota?" data-confirm-se-alterado="nota" data-confirm-rotulo="Descartar alterações" class="px-4 py-2 rounded-lg bg-gray-50">Cancelar</button>
            <span wire:loading wire:target="salvarNota" role="status" class="text-sm text-gray-600">{{ $emiteDiretoNota ? 'Conferindo a nota…' : 'Salvando nota e preparando o resumo…' }}</span>
            <span wire:loading wire:target="salvarRascunhoNota" role="status" class="text-sm text-gray-600">Salvando rascunho…</span>
        </div>
    </form>
@endif
@if($cadastroNota !== '')
    <div x-data @if(! $editandoId) x-init="$nextTick(() => $el.querySelector('form input[type=text]')?.focus())" @endif x-on:keydown.escape.prevent.stop="$refs.fecharCadastro.click()" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center z-[60] p-4">
        <div role="dialog" aria-modal="true" aria-label="{{ $editandoId ? 'Editar cadastro' : 'Cadastrar tomador' }}" class="bg-white rounded-lg p-6 w-full max-w-7xl max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between gap-3"><h3 class="text-xl font-bold">{{ $cadastroNota === 'tomadores' ? ($editandoId ? 'Editar tomador' : 'Cadastrar tomador') : 'Editar cadastro do serviço' }}</h3><button type="button" x-ref="fecharCadastro" wire:click="fecharCadastroDaNota" wire:loading.attr="disabled" wire:confirm="Descartar alterações não salvas do cadastro?" data-confirm-se-alterado="form,retemIssqn,textoCadastroIa" data-confirm-rotulo="Descartar alterações" class="text-blue-600">Fechar</button></div>
            <p class="mt-2 text-sm text-gray-600">{{ $editandoId ? 'As alterações atualizam o cadastro para as próximas notas. Notas já emitidas mantêm seus dados.' : 'Ao salvar, o tomador é selecionado na nota.' }}</p>
            @if($errors->any())
                <div role="alert" class="mt-3 border border-red-300 rounded-md bg-red-50 p-3 text-sm text-red-700">
                    @foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach
                </div>
            @endif
            <form wire:submit="salvarCadastroDaNota" class="mt-4 grid grid-cols-1 md:grid-cols-3 gap-4">
                @include($cadastroNota === 'tomadores' ? 'livewire.nfse.partials.form-tomador' : 'livewire.nfse.partials.form-servico')
                <div class="md:col-span-3"><button type="submit" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg">Salvar cadastro</button></div>
            </form>
        </div>
    </div>
@endif
