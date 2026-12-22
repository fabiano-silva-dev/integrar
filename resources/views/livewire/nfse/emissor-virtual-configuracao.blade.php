<div class="max-w-5xl mx-auto p-4 sm:p-6">
    <div class="bg-white rounded-lg shadow-md p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold">Emissor Virtual · configuração</h1>
            <a href="{{ route('nfse.emissor-virtual') }}" class="ie-list-action">Solicitações e número de atendimento</a>
        </div>
        <p class="text-gray-600 mt-2">Emissão de NFS-e pelo WhatsApp para os números autorizados desta empresa.</p>
        @if(session('ev_config_mensagem') && ! $errors->any())<p role="status" class="mt-3 rounded-md bg-green-50 p-3 text-green-800">{{ session('ev_config_mensagem') }}</p>@endif
        @if($errors->any() && ! $modalRemetente)<div role="alert" class="mt-3 border border-red-300 rounded-md bg-red-50 p-3 text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif

        @if(!$empresa)
            <p class="mt-4">Selecione a empresa prestadora no cabeçalho.</p>
        @else
            <p class="mt-4 bg-gray-50 rounded-md p-3"><strong>{{ $empresa->razao_social ?: $empresa->nome }}</strong> · {{ $empresa->cnpj }}
                · <span class="{{ $config?->ativo ? 'text-green-700' : 'text-amber-900' }} font-semibold">{{ $config?->ativo ? 'Atendimento ativo' : 'Atendimento desativado' }}</span></p>

            <section class="mt-5 border rounded-lg p-4" aria-labelledby="ev-prontidao">
                <h2 id="ev-prontidao" class="font-bold text-lg">Prontidão</h2>
                <ol class="mt-2 space-y-2">
                    @foreach($prontidao as $item)
                        <li class="flex items-start gap-2" data-ev-prontidao="{{ $item['chave'] }}" data-ok="{{ $item['ok'] ? 'true' : 'false' }}">
                            <span class="{{ $item['ok'] ? 'text-green-700' : 'text-amber-900' }} font-semibold">{{ $item['ok'] ? 'Concluído' : 'Pendente' }}</span>
                            <span>{{ $item['rotulo'] }}@if($item['detalhe'])<span class="block text-sm text-gray-600">{{ $item['detalhe'] }}</span>@endif</span>
                        </li>
                    @endforeach
                </ol>
                <div class="mt-3 flex flex-wrap gap-2">
                    @if($config?->ativo)
                        <button type="button" wire:click="suspender" wire:confirm="Suspender o atendimento? Solicitações abertas não serão emitidas." wire:loading.attr="disabled" class="ie-list-action ie-list-action-danger">Suspender atendimento</button>
                    @else
                        <button type="button" wire:click="ativar" wire:loading.attr="disabled" @disabled(collect($prontidao)->contains('ok', false)) class="ie-list-action ie-list-action-primary disabled:opacity-50">Ativar atendimento</button>
                    @endif
                </div>
            </section>

            <form wire:submit="salvar" class="mt-5 space-y-5">
                <section class="border rounded-lg p-4 space-y-3" aria-labelledby="ev-atendimento">
                    <h2 id="ev-atendimento" class="font-bold text-lg">Atendimento</h2>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
                        <label class="block text-sm">Nome nas mensagens<input wire:model="form.nome_atendimento" maxlength="80" class="w-full rounded-md border-gray-300"></label>
                        <label class="block text-sm">Responsável interno
                            <select wire:model="form.responsavel_id" class="w-full rounded-md border-gray-300">
                                <option value="">Selecione</option>
                                @foreach($responsaveis as $u)<option value="{{ $u->id }}">{{ $u->name }}</option>@endforeach
                            </select>
                        </label>
                        <div class="text-sm">Modelo de linguagem
                            <div class="flex gap-2">
                                <select wire:model="form.modelo_segmento" aria-label="Modelo de linguagem" class="w-full rounded-md border-gray-300">
                                    <option value="">Nenhum</option>
                                    @foreach($modelos as $chave => $m)<option value="{{ $chave }}">{{ $m['nome'] }}</option>@endforeach
                                </select>
                                <button type="button" wire:click="aplicarModelo" class="ie-list-action">Aplicar</button>
                            </div>
                        </div>
                    </div>
                    <label class="block text-sm">Como a empresa costuma pedir as notas
                        <textarea wire:model="form.contexto" rows="4" maxlength="4000" class="w-full rounded-md border-gray-300" placeholder="Ex.: Somos uma clínica. Quando pedirem consulta, use o serviço Consulta."></textarea>
                    </label>
                </section>

                <section class="border rounded-lg p-4 space-y-3" aria-labelledby="ev-servicos">
                    <h2 id="ev-servicos" class="font-bold text-lg">Serviços</h2>
                    @if($servicos->isEmpty())
                        <p class="text-amber-900">Cadastre os serviços da empresa na Central antes de configurar o atendimento.</p>
                    @else
                        <fieldset>
                            <legend class="text-sm font-semibold">Serviços que podem ser emitidos pelo WhatsApp</legend>
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-1 mt-1">
                                @foreach($servicos as $s)
                                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" wire:model="form.servicos_permitidos" value="{{ $s->id }}" class="rounded border-gray-300">{{ $s->nome }}</label>
                                @endforeach
                            </div>
                        </fieldset>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                            <label class="block text-sm">Serviço padrão
                                <select wire:model="form.servico_padrao_id" class="w-full rounded-md border-gray-300">
                                    <option value="">Sempre perguntar</option>
                                    @foreach($servicos as $s)<option value="{{ $s->id }}">{{ $s->nome }}</option>@endforeach
                                </select>
                            </label>
                            <label class="block text-sm">Complemento da descrição
                                <select wire:model="form.complemento_descricao" class="w-full rounded-md border-gray-300">
                                    <option value="nao">Não usar</option>
                                    <option value="opcional">Usar quando informado</option>
                                    <option value="obrigatorio">Pedir sempre</option>
                                </select>
                            </label>
                        </div>
                        <label class="block text-sm">Descrição padrão (vazio usa a descrição do serviço)
                            <textarea wire:model="form.descricao_padrao" rows="2" maxlength="2000" class="w-full rounded-md border-gray-300"></textarea>
                        </label>
                        <div>
                            <p class="text-sm font-semibold">Apelidos dos serviços</p>
                            <div class="space-y-2 mt-1">
                                @foreach($form['aliases_servicos'] ?? [] as $i => $alias)
                                    <div class="flex flex-wrap gap-2 items-center" wire:key="ev-alias-{{ $i }}">
                                        <input wire:model="form.aliases_servicos.{{ $i }}.alias" aria-label="Apelido" maxlength="40" class="rounded-md border-gray-300">
                                        <select wire:model="form.aliases_servicos.{{ $i }}.servico_id" aria-label="Serviço do apelido" class="rounded-md border-gray-300">
                                            <option value="">Serviço</option>
                                            @foreach($servicos as $s)<option value="{{ $s->id }}">{{ $s->nome }}</option>@endforeach
                                        </select>
                                        <button type="button" wire:click="removerAlias({{ $i }})" class="ie-list-action ie-list-action-danger">Remover</button>
                                    </div>
                                @endforeach
                            </div>
                            <button type="button" wire:click="adicionarAlias" class="ie-list-action mt-2">+ Apelido</button>
                        </div>
                    @endif
                </section>

                <section class="border rounded-lg p-4 space-y-3" aria-labelledby="ev-entrada">
                    <h2 id="ev-entrada" class="font-bold text-lg">Mensagens e entrega</h2>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-2 text-sm">
                        <label class="flex items-center gap-2"><input type="checkbox" wire:model="form.aceita_audio" class="rounded border-gray-300">Aceitar áudio</label>
                        <label class="flex items-center gap-2"><input type="checkbox" wire:model="form.aceita_imagem" class="rounded border-gray-300">Aceitar foto de documento</label>
                        <label class="flex items-center gap-2"><input type="checkbox" wire:model="form.aceita_pdf" class="rounded border-gray-300">Aceitar PDF com dados do tomador</label>
                        <label class="flex items-center gap-2"><input type="checkbox" wire:model="form.permite_cadastro_tomador" class="rounded border-gray-300">Permitir cadastrar tomador novo pela conversa</label>
                        <label class="flex items-center gap-2"><input type="checkbox" wire:model="form.enviar_pdf_whatsapp" class="rounded border-gray-300">Enviar o PDF da nota pelo WhatsApp</label>
                        <label class="flex items-center gap-2"><input type="checkbox" wire:model="form.enviar_email_tomador" class="rounded border-gray-300">Enviar a nota para o e-mail do tomador</label>
                    </div>
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                        <label class="block text-sm">Valor máximo por nota (vazio = sem limite)
                            <x-nfse.input-moeda wire:model="form.teto_valor" class="w-full rounded-md border-gray-300" />
                        </label>
                        <label class="block text-sm">Limite diário de leituras inteligentes (vazio = padrão)
                            <input type="number" min="1" max="10000" wire:model="form.limite_ia_diario" class="w-full rounded-md border-gray-300">
                        </label>
                    </div>
                </section>

                <div class="flex gap-2">
                    <button type="submit" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg">Salvar configuração</button>
                    <span wire:loading wire:target="salvar" class="text-sm text-gray-600 self-center">Salvando…</span>
                </div>
            </form>

            <section class="mt-6 border rounded-lg p-4" aria-labelledby="ev-remetentes">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 id="ev-remetentes" class="font-bold text-lg">Números autorizados</h2>
                    <button type="button" wire:click="abrirRemetente" class="ie-list-action ie-list-action-primary">+ Autorizar número</button>
                </div>
                <div class="overflow-x-auto mt-3">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead><tr><th class="text-left p-3">Nome</th><th class="text-left p-3">Celular</th><th class="text-left p-3">Responsável</th><th class="text-left p-3">Situação</th><th class="text-left p-3">Ação</th></tr></thead>
                        <tbody>
                            @forelse($remetentes as $r)
                                <tr wire:key="ev-remetente-{{ $r->id }}">
                                    <td class="p-3">{{ $r->nome }}</td>
                                    <td class="p-3">{{ $formatarNumero($r->numero) }}</td>
                                    <td class="p-3">{{ $r->responsavel?->name }}</td>
                                    <td class="p-3">{{ $r->ativo ? 'Autorizado' : 'Revogado em '.$r->revogado_em?->format('d/m/Y H:i') }}</td>
                                    <td class="p-3">@if($r->ativo)<button type="button" wire:click="revogarRemetente({{ $r->id }})" wire:confirm="Revogar a autorização deste número? Solicitações abertas dele não serão emitidas." class="ie-list-action ie-list-action-danger">Revogar</button>@endif</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="p-3 text-gray-600">Nenhum número autorizado.</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            @if($config?->exists)
                <section class="mt-6 border rounded-lg p-4" aria-labelledby="ev-simulacao">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <h2 id="ev-simulacao" class="font-bold text-lg">Simulação</h2>
                        @if($simulacao)<button type="button" wire:click="novaSimulacao" class="ie-list-action">Nova simulação</button>@endif
                    </div>
                    <p class="text-sm text-gray-600 mt-1">Escreva como o cliente escreveria. Nada é enviado ao WhatsApp nem ao portal.</p>
                    <div class="mt-3 space-y-2" aria-live="polite">
                        @foreach($simulacao as $i => $linha)
                            <div wire:key="ev-sim-{{ $i }}" class="rounded-lg p-3 text-sm whitespace-pre-line {{ $linha['de'] === 'cliente' ? 'bg-green-50 ml-8' : ($linha['de'] === 'dados' ? 'bg-gray-50 text-gray-600' : 'bg-blue-50 mr-8') }}">{{ $linha['texto'] }}</div>
                        @endforeach
                    </div>
                    <form wire:submit="simular" class="mt-3 flex flex-col sm:flex-row gap-2">
                        <textarea wire:model="mensagemSimulada" rows="2" maxlength="2000" aria-label="Mensagem simulada" class="flex-1 rounded-md border-gray-300" placeholder="Ex.: emite 350 para CPF 123.456.789-09"></textarea>
                        <button type="submit" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg self-start">Enviar</button>
                    </form>
                    @error('mensagemSimulada')<p class="text-sm text-red-700 mt-1">{{ $message }}</p>@enderror
                </section>
            @endif

            @if($modalRemetente)
                <x-nfse.modal-edicao titulo="Autorizar número" identificador="ev-modal-remetente" fechar="fecharRemetente" largura="max-w-xl" :confirmar="true">
                    <form id="ev-form-remetente" wire:submit="salvarRemetente" class="space-y-3">
                        @if($errors->any())<div role="alert" class="border border-red-300 rounded-md bg-red-50 p-3 text-sm text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif
                        <label class="block text-sm">Nome de quem vai pedir as notas<input wire:model="remetente.nome" required maxlength="120" class="w-full rounded-md border-gray-300"></label>
                        <label class="block text-sm">Celular com DDD<input wire:model="remetente.numero" required inputmode="tel" placeholder="(55) 99999-9999" class="w-full rounded-md border-gray-300"></label>
                        <label class="block text-sm">Usuário responsável pelas emissões deste número
                            <select wire:model="remetente.responsavel_id" required class="w-full rounded-md border-gray-300">
                                <option value="">Selecione</option>
                                @foreach($responsaveis as $u)<option value="{{ $u->id }}">{{ $u->name }}</option>@endforeach
                            </select>
                        </label>
                    </form>
                    <x-slot:rodape>
                        <button type="button" wire:click="fecharRemetente" class="bg-gray-50 px-4 py-2 rounded-lg">Cancelar</button>
                        <button type="submit" form="ev-form-remetente" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg">Autorizar</button>
                    </x-slot:rodape>
                </x-nfse.modal-edicao>
            @endif
        @endif
    </div>
</div>
