@php
    $moeda = fn ($valor) => $valor === null ? '—' : 'R$ '.\App\Services\Nfse\ConferenciaNfse::formatarValor((string) $valor);
    $mesCurto = fn (string $mes) => \Carbon\CarbonImmutable::createFromFormat('!Y-m', $mes)->format('m/Y');
    $coresConfianca = ['alta' => 'bg-emerald-50 text-emerald-800 ring-emerald-200', 'media' => 'bg-amber-50 text-amber-900 ring-amber-200', 'baixa' => 'bg-gray-100 text-gray-700 ring-gray-200'];
    $periodo = $mesCurto($analise['meses'][0]).' a '.$mesCurto(end($analise['meses']));
    $titulo = match ($painel) {
        'editar' => 'Revisar sugestão · '.($focado['tomador'] ?? ''),
        'historico' => 'Notas de '.($focado['tomador'] ?? ''),
        'resultado' => 'Contratos criados',
        default => 'Sugerir contratos pelo acervo',
    };
@endphp
<div>
    <x-nfse.modal-edicao :titulo="$titulo" identificador="rec-assistente" fechar="fechar" largura="max-w-5xl">
        @error('assistente')<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-800">{{ $message }}</p>@enderror

        @if($painel === 'lista')
            <div class="space-y-3 text-sm">
                <p class="text-gray-700">Analisamos {{ $analise['notas'] }} {{ $analise['notas'] === 1 ? 'nota emitida' : 'notas emitidas' }} de {{ $periodo }} e agrupamos por tomador e serviço.
                    Nada é emitido aqui: você só cria os contratos mensais, que aparecem depois em “Cobrar em” do mês.</p>
                @if(count($analise['cobertos']) < count($analise['meses']))
                    <p class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900">O acervo tem notas em {{ count($analise['cobertos']) }} dos últimos {{ count($analise['meses']) }} meses. Sugestões ficam com confiança menor até o acervo ser completado.</p>
                @endif
                @if(($analise['sem_xml'] ?? 0) > 0)
                    <p class="text-xs text-gray-500">{{ $analise['sem_xml'] }} {{ $analise['sem_xml'] === 1 ? 'nota do período ainda não teve' : 'notas do período ainda não tiveram' }} o XML conferido no acervo: entram na série do tomador quando ele tem um só serviço, e a descrição sugerida vem das notas conferidas.</p>
                @endif
                @if($analise['sem_identificacao'] > 0)
                    <p class="text-xs text-gray-500">{{ $analise['sem_identificacao'] }} {{ $analise['sem_identificacao'] === 1 ? 'nota ficou' : 'notas ficaram' }} fora por não ter CPF/CNPJ do tomador.</p>
                @endif
                @if($analise['limite_excedido'])
                    <p class="text-xs text-amber-800">O acervo do período é muito grande; só as primeiras notas foram analisadas.</p>
                @endif
                @if($iaOcupada)
                    <div role="status" @if($iaEstado === 'pendente') wire:init="interpretar" @endif class="flex items-center gap-2 rounded-lg border border-blue-200 bg-blue-50 p-3 text-blue-900">
                        <svg class="h-4 w-4 shrink-0 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>
                        <span>Interpretando as descrições com IA: {{ $iaProcessadas }} de {{ $iaProcessadas + $analise['ia_pendentes'] }} {{ $iaProcessadas + $analise['ia_pendentes'] === 1 ? 'sugestão revisada' : 'sugestões revisadas' }}. As sugestões abaixo já podem ser conferidas.</span>
                    </div>
                @elseif($iaEstado === 'falhou')
                    <div role="alert" class="flex flex-wrap items-center gap-2 rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900">
                        <span class="flex-1">A IA não respondeu agora. As sugestões abaixo usam só o cálculo pelas notas e podem ser usadas normalmente.</span>
                        <button type="button" wire:click="interpretar" class="ie-list-action">Tentar de novo</button>
                    </div>
                @elseif($iaEstado === 'limite')
                    <p class="text-xs text-gray-600">A IA revisou {{ $iaProcessadas }} sugestões nesta abertura; as demais usam o cálculo pelas notas e são revisadas na próxima vez.</p>
                @endif

                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <select wire:model.live="filtro" aria-label="Mostrar" class="rounded-md border-gray-300 text-sm">
                        <option value="prontas">Sugestões ({{ ($contagem['apta'] ?? 0) + ($contagem['pendente'] ?? 0) }})</option>
                        <option value="baixa">Pouca evidência ({{ $contagem['baixa'] ?? 0 }})</option>
                        <option value="existentes">Já têm contrato ({{ $contagem['existente'] ?? 0 }})</option>
                        <option value="ignoradas">Ignoradas ({{ $contagem['ignorada'] ?? 0 }})</option>
                        <option value="todas">Todas</option>
                    </select>
                    <input type="search" wire:model.live.debounce.300ms="busca" placeholder="Pesquisar tomador, CPF/CNPJ ou serviço" aria-label="Pesquisar sugestões" class="w-full rounded-md border-gray-300 text-sm sm:flex-1">
                </div>

                <ul class="divide-y divide-gray-100 rounded-lg border border-gray-200">
                    @forelse($lista as $c)
                        @php
                            $marcada = ($selecionadas[$c['chave']] ?? null) === $c['hash'];
                            $editado = $edicoes[$c['chave']] ?? null;
                            $valorExibido = $editado['valor'] ?? $c['valor'];
                        @endphp
                        <li wire:key="sug-{{ md5($c['chave']) }}-{{ substr($c['hash'], 0, 8) }}" class="flex gap-3 p-3 {{ $marcada ? 'bg-blue-50/40' : '' }}">
                            <div class="w-4 shrink-0 pt-0.5">
                                @if($selecionavel($c))
                                    <input type="checkbox" @checked($marcada) wire:click="alternar('{{ $c['chave'] }}', '{{ $c['hash'] }}')" aria-label="Criar contrato para {{ $c['tomador'] }}" class="h-4 w-4 rounded border-gray-300 text-blue-600">
                                @endif
                            </div>
                            <div class="min-w-0 flex-1 space-y-1">
                                <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
                                    <p class="font-medium text-gray-900">{{ $c['tomador'] }} <span class="font-normal text-gray-500">· {{ $c['rotulo'] ?? $c['servico'] }}@if($c['rotulo'] && $c['rotulo'] !== $c['servico']) <span class="text-xs">(serviço {{ $c['servico'] }})</span>@endif</span></p>
                                    <p class="whitespace-nowrap font-semibold tabular-nums">{{ $moeda($valorExibido) }}<span class="text-xs font-normal text-gray-500">/mês</span></p>
                                </div>
                                <div class="flex flex-wrap items-center gap-2 text-xs">
                                    <span class="inline-flex whitespace-nowrap rounded-full px-2 py-0.5 font-medium ring-1 {{ $coresConfianca[$c['confianca']] }}">Confiança {{ mb_strtolower(\App\Services\Nfse\AssistenteRecorrenciasNfse::CONFIANCAS[$c['confianca']]) }}</span>
                                    <span class="text-gray-600">{{ $c['meses_cobrados'] }} de {{ $c['meses_cobertos'] }} meses · dia {{ $editado['dia'] ?? $c['dia'] }} · começa em {{ $mesCurto($editado['inicio'] ?? $c['inicio']) }}</span>
                                    @if($editado)<span class="rounded bg-blue-100 px-1.5 py-0.5 text-blue-800">Revisada</span>@endif
                                </div>
                                <div class="flex flex-wrap gap-1" aria-label="Valores por mês">
                                    @foreach($c['serie'] as $mes => $v)
                                        <span class="rounded px-1.5 py-0.5 text-[11px] tabular-nums {{ $v === null ? 'bg-gray-50 text-gray-400' : 'bg-gray-100 text-gray-700' }}" title="{{ $mesCurto($mes) }}">{{ \Carbon\CarbonImmutable::createFromFormat('!Y-m', $mes)->locale('pt_BR')->isoFormat('MMM') }} {{ $v === null ? '—' : \App\Services\Nfse\ConferenciaNfse::formatarValor($v) }}</span>
                                    @endforeach
                                </div>
                                @if($c['ia']['estado'] === 'aplicada' && ($c['ia']['justificativa'] || $c['ia']['dividida']))
                                    <p class="text-xs text-indigo-900"><span class="mr-1 rounded bg-indigo-50 px-1.5 py-0.5 font-medium text-indigo-800 ring-1 ring-indigo-200">IA</span>@if($c['ia']['dividida'])Serviço mensal separado dos demais deste tomador. @endif{{ $c['ia']['justificativa'] }}</p>
                                @endif
                                <ul class="space-y-0.5 text-xs">
                                    @foreach(array_slice($c['a_favor'], 0, 3) as $t)<li class="text-gray-600">✓ {{ $t }}</li>@endforeach
                                    @foreach($c['ia']['alertas'] as $t)<li class="text-amber-800">! {{ $t }}</li>@endforeach
                                    @foreach($c['contra'] as $t)<li class="text-amber-800">! {{ $t }}</li>@endforeach
                                    @if($c['texto_pendencia'] && ! ($c['pendencia'] === 'servico' && filled($editado['servico_id'] ?? null)))<li class="font-medium text-red-700">{{ $c['texto_pendencia'] }}</li>@endif
                                    @if($c['existente'])<li class="text-gray-600">Contrato existente: {{ $c['existente']['referencia'] }}</li>@endif
                                </ul>
                                <div class="flex flex-wrap gap-1 pt-1">
                                    @if(in_array($c['pendencia'], ['tomador', 'tomador_inativo'], true) && $c['estado'] !== 'existente')
                                        <button type="button" wire:click="prepararTomador('{{ $c['chave'] }}')" wire:confirm="{{ $c['pendencia'] === 'tomador' ? 'Cadastrar '.$c['tomador'].' como tomador, com os dados da última nota emitida para ele?' : 'Reativar o tomador '.$c['tomador'].'? Ele volta a poder receber notas.' }}" data-confirm-rotulo="{{ $c['pendencia'] === 'tomador' ? 'Cadastrar tomador' : 'Reativar tomador' }}" class="ie-list-action ie-list-action-primary">{{ $c['pendencia'] === 'tomador' ? 'Cadastrar tomador' : 'Reativar tomador' }}</button>
                                    @endif
                                    @if(! in_array($c['estado'], ['existente', 'ignorada'], true))
                                        <button type="button" wire:click="editar('{{ $c['chave'] }}')" class="ie-list-action {{ $c['pendencia'] === 'servico' && ! filled($editado['servico_id'] ?? null) ? 'ie-list-action-primary' : '' }}">{{ $c['pendencia'] === 'servico' ? 'Escolher serviço e revisar' : 'Revisar dados' }}</button>
                                    @endif
                                    <button type="button" wire:click="historico('{{ $c['chave'] }}')" class="ie-list-action">Ver notas</button>
                                    @if($c['estado'] === 'ignorada')
                                        <button type="button" wire:click="restaurar('{{ $c['chave'] }}')" class="ie-list-action">Voltar a sugerir</button>
                                    @elseif($c['estado'] !== 'existente')
                                        <button type="button" wire:click="ignorar('{{ $c['chave'] }}', '{{ $c['hash'] }}')" wire:confirm="Ignorar a sugestão de {{ $c['tomador'] }} ({{ $c['servico'] }})? Ela só volta a aparecer se surgirem notas de meses mais novos." data-confirm-rotulo="Ignorar sugestão" class="ie-list-action">Ignorar</button>
                                    @endif
                                </div>
                            </div>
                        </li>
                    @empty
                        <li class="p-6 text-center text-gray-600">
                            @if($analise['notas'] === 0)
                                O acervo não tem notas emitidas de {{ $periodo }}. Atualize o acervo de notas da empresa para receber sugestões.
                            @else
                                Nenhuma sugestão neste filtro.
                            @endif
                        </li>
                    @endforelse
                </ul>
            </div>
        @elseif($painel === 'editar' && $focado)
            <form id="form-rec-sugestao" wire:submit="salvarEdicao" class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-2">
                @if($errors->any())<div role="alert" class="rounded-md border border-red-300 bg-red-50 p-3 text-red-700 sm:col-span-2">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif
                <p class="text-gray-600 sm:col-span-2">Sugerido pelo acervo: {{ $moeda($focado['valor']) }} por mês, dia {{ $focado['dia'] }}, a partir de {{ $mesCurto($focado['inicio']) }}. Ajuste o que for preciso.</p>
                <label class="block sm:col-span-2">Serviço
                    <select wire:model="edicao.servico_id" required class="w-full rounded-md border-gray-300">
                        <option value="">Escolha o serviço</option>
                        @foreach($servicosAtivos as $s)<option value="{{ $s->id }}">{{ $s->nome }}</option>@endforeach
                    </select>
                </label>
                <label class="block">Valor mensal (R$)<x-nfse.input-moeda wire:model="edicao.valor" required class="w-full rounded-md border-gray-300" /></label>
                <label class="block">Dia previsto para emitir (1–31)<input type="number" wire:model="edicao.dia" min="1" max="31" required class="w-full rounded-md border-gray-300"></label>
                <label class="block">Primeiro mês<input type="month" wire:model="edicao.inicio" required class="w-full rounded-md border-gray-300"></label>
                <label class="block">Último mês (opcional)<input type="month" wire:model="edicao.fim" class="w-full rounded-md border-gray-300"></label>
                <label class="block sm:col-span-2">Referência do contrato (opcional)<input type="text" wire:model="edicao.referencia" maxlength="100" placeholder="{{ $focado['tomador'] }} — {{ $focado['rotulo'] ?? $focado['servico'] }}" class="w-full rounded-md border-gray-300">
                    <span class="text-xs text-gray-500">Em branco, usamos o nome sugerido.</span></label>
                <label class="block sm:col-span-2">Descrição da nota<textarea wire:model="edicao.descricao" rows="3" maxlength="2000" required class="w-full rounded-md border-gray-300"></textarea>
                    <span class="text-xs text-gray-500">Use {mes} e {ano} para o mês e o ano de cada nota.</span></label>
            </form>
        @elseif($painel === 'historico' && $focado)
            <div class="space-y-3 text-sm">
                <p class="text-gray-700">{{ $focado['rotulo'] ?? $focado['servico'] }} · {{ $focado['meses_cobrados'] }} de {{ $focado['meses_cobertos'] }} meses com nota. Notas marcadas como adicionais ou eventuais não entram no valor mensal.</p>
                @if($focado['ia']['estado'] === 'aplicada' && $focado['ia']['justificativa'])
                    <p class="rounded-lg border border-indigo-100 bg-indigo-50 p-3 text-indigo-900"><span class="font-semibold">Leitura da IA:</span> {{ $focado['ia']['justificativa'] }}</p>
                @endif
                <ul class="space-y-0.5 text-xs">
                    @foreach($focado['a_favor'] as $t)<li class="text-gray-600">✓ {{ $t }}</li>@endforeach
                    @foreach($focado['contra'] as $t)<li class="text-amber-800">! {{ $t }}</li>@endforeach
                </ul>
                <div class="overflow-x-auto rounded-lg border border-gray-200">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="bg-gray-50 text-left text-xs font-medium uppercase tracking-wide text-gray-500">
                            <tr><th class="p-2">Competência</th><th class="p-2">NFS-e</th><th class="p-2">Emissão</th><th class="p-2 text-right">Valor</th><th class="hidden p-2 md:table-cell">Descrição</th></tr>
                        </thead>
                        <tbody class="divide-y divide-gray-100">
                            @foreach($focado['notas'] as $n)
                                <tr class="{{ $n['extra'] ? 'text-gray-500' : '' }}">
                                    <td class="p-2 tabular-nums">{{ $mesCurto($n['competencia']) }}</td>
                                    <td class="p-2">nº {{ $n['numero'] }}@if($n['eventual']) <span class="rounded bg-indigo-50 px-1 text-[11px] text-indigo-800">eventual (IA)</span>@elseif($n['extra']) <span class="rounded bg-gray-100 px-1 text-[11px]">adicional</span>@endif</td>
                                    <td class="p-2 tabular-nums">{{ $n['data'] ? \Carbon\Carbon::parse($n['data'])->format('d/m') : '—' }}</td>
                                    <td class="whitespace-nowrap p-2 text-right tabular-nums">{{ $moeda($n['valor']) }}</td>
                                    <td class="hidden max-w-xs truncate p-2 text-xs md:table-cell" title="{{ $n['descricao'] }}">{{ $n['descricao'] ?: '—' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @elseif($painel === 'resultado')
            <div class="space-y-3 text-sm">
                @if($resultado['criadas'] !== [])
                    <div class="rounded-lg border border-emerald-200 bg-emerald-50 p-3 text-emerald-900">
                        <p class="font-semibold">{{ count($resultado['criadas']) }} {{ count($resultado['criadas']) === 1 ? 'contrato criado' : 'contratos criados' }}. Nenhuma nota foi emitida.</p>
                        <ul class="mt-1 list-disc space-y-0.5 pl-5">@foreach($resultado['criadas'] as $r)<li>{{ $r['tomador'] }} · {{ $r['servico'] }} · {{ $moeda($r['valor']) }}</li>@endforeach</ul>
                    </div>
                @endif
                @if($resultado['existentes'] !== [])
                    <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 text-gray-800">
                        <p class="font-semibold">{{ count($resultado['existentes']) }} já {{ count($resultado['existentes']) === 1 ? 'tinha' : 'tinham' }} contrato e {{ count($resultado['existentes']) === 1 ? 'não foi duplicado' : 'não foram duplicados' }}:</p>
                        <ul class="mt-1 list-disc pl-5">@foreach($resultado['existentes'] as $r)<li>{{ $r['tomador'] }} · {{ $r['servico'] }}</li>@endforeach</ul>
                    </div>
                @endif
                @if($resultado['pendencias'] !== [])
                    <div role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900">
                        <p class="font-semibold">{{ count($resultado['pendencias']) }} não {{ count($resultado['pendencias']) === 1 ? 'pôde' : 'puderam' }} ser {{ count($resultado['pendencias']) === 1 ? 'criado' : 'criados' }}:</p>
                        <ul class="mt-1 list-disc space-y-0.5 pl-5">@foreach($resultado['pendencias'] as $r)<li><strong>{{ $r['tomador'] }}</strong> ({{ $r['servico'] }}): {{ $r['motivo'] }}</li>@endforeach</ul>
                    </div>
                @endif
            </div>
        @endif

        <x-slot:rodape>
            @if($painel === 'lista')
                <div class="mr-auto self-center text-sm">
                    <p class="font-semibold text-gray-900">{{ $quantidadeMarcada }} {{ $quantidadeMarcada === 1 ? 'sugestão marcada' : 'sugestões marcadas' }} · {{ $moeda($totalMarcado) }}/mês</p>
                    <p class="flex gap-3 text-xs">
                        <button type="button" wire:click="marcarTodas" class="font-medium text-blue-700 hover:underline">Marcar todas prontas</button>
                        @if($quantidadeMarcada > 0)<button type="button" wire:click="desmarcarTodas" class="font-medium text-gray-600 hover:underline">Desmarcar todas</button>@endif
                    </p>
                </div>
                <button type="button" wire:click="fechar" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">Fechar</button>
                <button type="button" wire:click="criar" @disabled($quantidadeMarcada === 0 || $iaOcupada) @if($iaOcupada) title="Aguarde a IA terminar de revisar as sugestões" @endif wire:loading.attr="disabled" wire:target="criar"
                        wire:confirm="Criar {{ $quantidadeMarcada }} {{ $quantidadeMarcada === 1 ? 'contrato' : 'contratos' }} de recorrência, somando {{ $moeda($totalMarcado) }} por mês? Nenhuma nota será emitida agora; os contratos aparecem em “Cobrar em” do mês." data-confirm-rotulo="Criar contratos"
                        class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Criar {{ $quantidadeMarcada }} {{ $quantidadeMarcada === 1 ? 'contrato' : 'contratos' }}</button>
            @elseif($painel === 'editar')
                <button type="button" wire:click="voltar" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">Voltar às sugestões</button>
                <button type="submit" form="form-rec-sugestao" wire:loading.attr="disabled" wire:target="salvarEdicao" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700 disabled:opacity-50">Usar estes dados</button>
            @elseif($painel === 'historico')
                <button type="button" wire:click="voltar" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700">Voltar às sugestões</button>
            @else
                <button type="button" wire:click="voltar" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">Ver outras sugestões</button>
                <button type="button" wire:click="fechar" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700">Concluir</button>
            @endif
        </x-slot:rodape>
    </x-nfse.modal-edicao>
</div>
