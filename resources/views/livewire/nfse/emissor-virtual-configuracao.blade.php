<div class="max-w-5xl mx-auto p-4 sm:p-6">
    <div class="bg-white rounded-lg shadow-md p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold">Emissor Virtual · empresa cliente</h1>
            <div class="flex flex-wrap gap-2">
                <a href="{{ route('nfse.emissor-virtual') }}" class="ie-list-action">Solicitações</a>
                <a href="{{ route('configuracoes.emissor-virtual') }}" class="ie-list-action">Configurações do escritório</a>
            </div>
        </div>
        <p class="text-gray-600 mt-2">O que vale para esta empresa: quem dela pode pedir notas pelo WhatsApp do escritório, quais serviços e como ela costuma pedir.</p>
        @if(session('ev_config_mensagem') && ! $errors->any())<p role="status" class="mt-3 rounded-md bg-green-50 p-3 text-green-800">{{ session('ev_config_mensagem') }}</p>@endif
        @if($errors->any() && ! $modalRemetente && ! $modalCopia)<div role="alert" class="mt-3 border border-red-300 rounded-md bg-red-50 p-3 text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif

        @if(!$empresa)
            <p class="mt-4">Selecione a empresa no cabeçalho ou escolha uma em <a href="{{ route('configuracoes.emissor-virtual') }}" class="text-indigo-700 underline">Configurações do escritório</a>.</p>
        @else
            <p class="mt-4 bg-gray-50 rounded-md p-3"><strong>{{ $empresa->razao_social ?: $empresa->nome }}</strong> · {{ $empresa->cnpj }}
                · <span class="{{ $config?->ativo ? 'text-green-700' : 'text-amber-900' }} font-semibold">{{ $config?->ativo ? 'Atendimento ativo' : 'Atendimento desativado' }}</span></p>

            @if($etapas)
                <nav class="mt-5 border rounded-lg p-4" aria-labelledby="ev-etapas" data-ev-estado="{{ $etapas['estado'] }}">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 id="ev-etapas" class="font-bold text-lg">Passo a passo</h2>
                        <span class="rounded-full px-3 py-1 text-xs font-semibold {{ in_array($etapas['estado'], ['ativo', 'pronto_para_ativar'], true) ? 'bg-green-100 text-green-800' : ($etapas['estado'] === 'suspenso' ? 'bg-red-100 text-red-800' : 'bg-amber-100 text-amber-900') }}">{{ $etapas['rotulo'] }}</span>
                    </div>
                    <ol class="mt-3 grid grid-cols-1 sm:grid-cols-5 gap-2">
                        @foreach($etapas['passos'] as $i => $passo)
                            <li data-ev-passo="{{ $passo['chave'] }}" data-ok="{{ $passo['ok'] ? 'true' : 'false' }}">
                                <a href="{{ $passo['url'] ?? '#'.$passo['ancora'] }}" class="block rounded-md border p-2 text-sm hover:bg-gray-50 {{ $passo['ok'] ? 'border-green-300' : (($etapas['proximo']['chave'] ?? null) === $passo['chave'] ? 'border-indigo-400 ring-1 ring-indigo-300' : 'border-gray-200') }}">
                                    <span class="block text-xs {{ $passo['ok'] ? 'text-green-700' : 'text-gray-500' }}">{{ $passo['ok'] ? 'Concluído' : 'Passo '.($i + 1) }}</span>
                                    <span class="font-medium">{{ $passo['rotulo'] }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ol>
                    @if($etapas['proximo'])
                        <p class="mt-3 text-sm text-gray-700"><strong>Próximo passo:</strong> {{ $etapas['proximo']['rotulo'] }}@if(! empty($etapas['proximo']['detalhe'])) — {{ $etapas['proximo']['detalhe'] }}@endif</p>
                    @endif
                    <p class="mt-1 text-xs text-gray-500">O progresso fica salvo: você pode sair e continuar depois de onde parou.</p>
                </nav>
            @endif

            <section id="ev-prontidao-secao" class="mt-5 border rounded-lg p-4" aria-labelledby="ev-prontidao">
                <h2 id="ev-prontidao" class="font-bold text-lg">Prontidão</h2>
                <ol class="mt-2 space-y-2">
                    @foreach($prontidao as $item)
                        <li class="flex items-start gap-2" data-ev-prontidao="{{ $item['chave'] }}" data-ok="{{ $item['ok'] ? 'true' : 'false' }}">
                            <span class="{{ $item['ok'] ? 'text-green-700' : 'text-amber-900' }} font-semibold">{{ $item['ok'] ? 'Concluído' : 'Pendente' }}</span>
                            <span>{{ $item['rotulo'] }}@if($item['chave'] === 'canal' && ! $item['ok']) <a href="{{ route('configuracoes.emissor-virtual') }}" class="text-sm text-indigo-700 underline">Abrir configurações do escritório</a>@endif @if($item['detalhe'])<span class="block text-sm text-gray-600">{{ $item['detalhe'] }}</span>@endif</span>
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
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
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
                    <div class="flex flex-wrap items-center gap-2 rounded-md bg-indigo-50 p-3 text-sm">
                        <span class="text-indigo-900">Para começar mais rápido:</span>
                        <button type="button" wire:click="sugerir" wire:loading.attr="disabled" wire:target="sugerir" class="ie-list-action">
                            <span wire:loading.remove wire:target="sugerir">{{ $iaDisponivel ? 'Sugerir texto e apelidos' : 'Sugerir apelidos pelo cadastro' }}</span>
                            <span wire:loading wire:target="sugerir">Preparando sugestão…</span>
                        </button>
                        <button type="button" wire:click="abrirCopia" class="ie-list-action">Copiar de outra empresa</button>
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
                        <label class="flex items-center gap-2"><input type="checkbox" wire:model="form.aceita_pdf" class="rounded border-gray-300">Aceitar PDF e planilha (dados do tomador ou lista de notas)</label>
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
                                    <td class="p-3">{{ $r->ativo ? ($r->pode_cancelar_nfse ? 'Pode cancelar NFS-e pelo WhatsApp' : 'Autorizado') : 'Revogado em '.$r->revogado_em?->format('d/m/Y H:i') }}</td>
                                    <td class="p-3">@if($r->ativo)
                                        <div class="flex flex-wrap gap-2">
                                        @if($r->pode_cancelar_nfse)
                                            <button type="button" wire:click="definirCancelamentoRemetente({{ $r->id }}, false)" wire:loading.attr="disabled" class="ie-list-action"
                                                wire:confirm="Retirar de {{ $r->nome }} ({{ $formatarNumero($r->numero) }}) a permissão de concluir cancelamentos de NFS-e pelo WhatsApp?" data-confirm-rotulo="Retirar permissão">Retirar cancelamento</button>
                                        @else
                                            <button type="button" wire:click="definirCancelamentoRemetente({{ $r->id }}, true)" wire:loading.attr="disabled" class="ie-list-action"
                                                wire:confirm="Permitir que {{ $r->nome }} ({{ $formatarNumero($r->numero) }}) cancele pelo WhatsApp as NFS-e elegíveis desta empresa? O cancelamento é definitivo após a confirmação da SEFIN." data-confirm-rotulo="Liberar cancelamento">Liberar cancelamento</button>
                                        @endif
                                            <button type="button" wire:click="enviarTeste({{ $r->id }})" wire:loading.attr="disabled" wire:target="enviarTeste({{ $r->id }})" class="ie-list-action">Enviar teste</button>
                                            <button type="button" wire:click="revogarRemetente({{ $r->id }})" wire:confirm="Revogar a autorização de {{ $r->nome }} ({{ $formatarNumero($r->numero) }})? O número perde o acesso à emissão e ao cancelamento pelo WhatsApp." class="ie-list-action ie-list-action-danger">Revogar</button>
                                        </div>
                                    @endif</td>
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
                    <p class="text-sm text-gray-600 mt-1">Escreva como o sócio ou funcionário autorizado da empresa escreveria ao pedir a nota de um cliente. Nada é enviado ao WhatsApp nem ao portal.</p>
                    <div class="mt-3 rounded-md bg-gray-50 p-3 text-sm" data-ev-entendimento>
                        <p class="font-semibold">Como o atendimento vai entender (formulário atual)</p>
                        <ul class="mt-1 list-disc pl-5 text-gray-700">@foreach($entendimento as $linha)<li>{{ $linha }}</li>@endforeach</ul>
                        <p class="mt-1 text-xs text-gray-500">A simulação usa a configuração salva; salve antes de testar mudanças.</p>
                    </div>
                    <div class="mt-3 space-y-2" aria-live="polite">
                        @foreach($simulacao as $i => $linha)
                            @if($linha['de'] === 'diagnostico')
                                <details wire:key="ev-sim-{{ $i }}" class="rounded-lg p-3 text-sm bg-gray-50 text-gray-600">
                                    <summary class="font-semibold">Diagnóstico da mensagem</summary>
                                    <p class="mt-2 whitespace-pre-line">{{ $linha['texto'] }}</p>
                                </details>
                            @else
                                <div wire:key="ev-sim-{{ $i }}" class="rounded-lg p-3 text-sm whitespace-pre-line {{ $linha['de'] === 'solicitante' ? 'bg-green-50 ml-8' : ($linha['de'] === 'dados' ? 'bg-gray-50 text-gray-600' : 'bg-blue-50 mr-8') }}">{{ $linha['texto'] }}</div>
                            @endif
                        @endforeach
                    </div>
                    <form wire:submit="simular" class="mt-3 flex flex-col sm:flex-row gap-2">
                        <textarea wire:model="mensagemSimulada" rows="2" maxlength="2000" aria-label="Mensagem simulada" class="flex-1 rounded-md border-gray-300" placeholder="Ex.: emite 350 para CPF 123.456.789-09"></textarea>
                        <button type="submit" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg self-start">Enviar</button>
                    </form>
                    @error('mensagemSimulada')<p class="text-sm text-red-700 mt-1">{{ $message }}</p>@enderror
                </section>
            @endif

            @if($sugestao)
                <x-nfse.modal-edicao titulo="Sugestão para revisar" identificador="ev-modal-sugestao" fechar="fecharSugestao" largura="max-w-2xl">
                    <p class="text-sm text-gray-600">{{ $sugestao['origem'] === 'ia' ? 'Gerada por IA a partir dos serviços e das descrições usadas nas notas da empresa, sem dados de clientes.' : 'Gerada a partir dos nomes dos serviços cadastrados.' }} Nada é salvo até você revisar o formulário e clicar em Salvar configuração.</p>
                    @if($sugestao['contexto'])
                        <div><p class="text-sm font-semibold">Texto sugerido</p><p class="mt-1 whitespace-pre-line rounded-md bg-gray-50 p-3 text-sm">{{ $sugestao['contexto'] }}</p></div>
                    @endif
                    <div>
                        <p class="text-sm font-semibold">Apelidos sugeridos</p>
                        @php($nomesServicos = $servicos->pluck('nome', 'id'))
                        @forelse($sugestao['aliases'] as $a)
                            <p class="text-sm">"{{ $a['alias'] }}" → {{ $nomesServicos[$a['servico_id']] ?? '' }}</p>
                        @empty
                            <p class="text-sm text-gray-600">Nenhum apelido novo.</p>
                        @endforelse
                    </div>
                    <x-slot:rodape>
                        <button type="button" wire:click="fecharSugestao" class="ie-list-action">Descartar</button>
                        <button type="button" wire:click="usarSugestao" class="ie-list-action ie-list-action-primary">Usar no formulário</button>
                    </x-slot:rodape>
                </x-nfse.modal-edicao>
            @endif

            @if($modalCopia)
                <x-nfse.modal-edicao titulo="Copiar preferências de outra empresa" identificador="ev-modal-copia" fechar="fecharCopia" largura="max-w-2xl">
                    @if($errors->has('copia'))<div role="alert" class="border border-red-300 rounded-md bg-red-50 p-3 text-sm text-red-700">{{ $errors->first('copia') }}</div>@endif
                    <p class="text-sm text-gray-600">Copia só preferências de linguagem e de atendimento. Não copia números autorizados, responsável, serviços permitidos, descrição fiscal, teto nem limites.</p>
                    <label class="block text-sm">Empresa de origem
                        <select wire:model.live="copiarDe" class="mt-1 w-full rounded-md border-gray-300">
                            <option value="">Selecione</option>
                            @foreach($origensCopia as $o)<option value="{{ $o->empresa_id }}">{{ $o->empresa->razao_social ?: $o->empresa->nome }}{{ $o->ativo ? ' · ativa' : '' }}</option>@endforeach
                        </select>
                    </label>
                    @if($origensCopia->isEmpty())<p class="text-sm text-gray-600">Nenhuma outra empresa configurada a que você tenha acesso.</p>@endif
                    @if($previaCopia)
                        <div data-ev-previa-copia>
                            <p class="text-sm font-semibold">O que muda no formulário</p>
                            @forelse($previaCopia['campos'] as $c)
                                <div class="mt-1 text-sm"><span class="font-medium">{{ $c['rotulo'] }}:</span>
                                    @if(is_bool($c['novo'])) {{ $c['atual'] ? 'sim' : 'não' }} → {{ $c['novo'] ? 'sim' : 'não' }}
                                    @else <span class="block whitespace-pre-line rounded bg-gray-50 p-2 text-gray-700">{{ \Illuminate\Support\Str::limit((string) $c['novo'], 400) }}</span>
                                    @endif
                                </div>
                            @empty
                                <p class="text-sm text-gray-600">As preferências já são iguais.</p>
                            @endforelse
                            @if($previaCopia['aliases'])
                                <p class="mt-2 text-sm font-semibold">Apelidos (ligados aos serviços desta empresa)</p>
                                @foreach($previaCopia['aliases'] as $a)<p class="text-sm">"{{ $a['alias'] }}" → {{ $a['servico'] }}</p>@endforeach
                            @endif
                            @if($previaCopia['sem_correspondencia'])
                                <p class="mt-2 text-sm text-amber-900">Sem serviço correspondente nesta empresa (não serão copiados): {{ implode(', ', $previaCopia['sem_correspondencia']) }}.</p>
                            @endif
                        </div>
                    @endif
                    <x-slot:rodape>
                        <button type="button" wire:click="fecharCopia" class="ie-list-action">Cancelar</button>
                        <button type="button" wire:click="aplicarCopia" @disabled(! $previaCopia) class="ie-list-action ie-list-action-primary">Usar no formulário</button>
                    </x-slot:rodape>
                </x-nfse.modal-edicao>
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
