@php
    $total = $janelas->count();
    $prontas = $janelas->where('status','sucesso')->count();
    $erros = $janelas->whereIn('status',['falha','sucesso_parcial'])->count();
    $emCurso = $andamento['em_curso'] || ($situacaoAutomacao === 'configurada' && $resumo['pendentes'] && !config('automacao_fiscal.fake_mode', true));
@endphp
<section class="rounded-xl border border-gray-200 bg-white p-5 space-y-4" @if($emCurso && !$ajustes && !$selecionados && !$exibirResumoTributario) wire:poll.visible.15s @endif>
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h2 class="text-lg font-semibold text-gray-900">Preparação da empresa</h2>
        <button type="button" wire:click="$refresh" class="rounded-lg border border-gray-300 px-3 py-2 text-sm text-blue-700">Atualizar situação</button>
    </div>
    <div role="status" class="rounded-lg bg-blue-50 p-3 text-sm text-blue-800">
        <p class="font-semibold">{{ $andamento['titulo'] }}</p>
        <p>{{ $andamento['mensagem'] }}</p>
        @if($andamento['inicio'])<p class="mt-1">Período: {{ $andamento['inicio'] }} a {{ $andamento['fim'] }}</p>@endif
        @if($andamento['motivo_documentos'])
            <p class="mt-1 text-gray-600">{{ $andamento['motivo_documentos'] }}</p>
        @endif
        @if($andamento['estado'] === 'preparando_documentos' && $resumo['aguardando'] && !$resumo['na_fila'] && !$resumo['executando'] && !$resumo['bloqueio_acesso'])
            <button type="button" wire:click="continuarProcessamento" wire:loading.attr="disabled" wire:target="continuarProcessamento"
                class="mt-2 rounded-lg bg-blue-700 text-white px-4 py-2 disabled:opacity-50">Continuar processamento</button>
            <p wire:loading wire:target="continuarProcessamento" class="text-gray-600">Verificando e encaminhando XMLs...</p>
        @endif
    </div>
    @if ($mensagem)<p role="status" class="text-sm text-blue-800">{{ $mensagem }}</p>@endif
    @if($andamento['avisos'])
        <div class="bg-amber-50 text-amber-900 rounded-lg p-3 text-sm">
            @foreach($andamento['avisos'] as $aviso)<p>{{ $aviso }}</p>@endforeach
        </div>
    @endif
    @if($andamento['operacao'])
        <details class="rounded-lg border border-gray-200 p-3 text-sm">
            <summary class="cursor-pointer font-medium">Diagnóstico das automações</summary>
            <p class="mt-2">Processador de automações: {{ match($andamento['operacao']['worker']) {'disponivel'=>'Disponível recentemente','ocupado'=>'Em execução recentemente','indisponivel'=>'Monitoramento indisponível',default=>'Sem confirmação recente'} }}</p>
            <p>Verificação automática a cada cinco minutos: {{ match($andamento['operacao']['agendador']) {'recente'=>'Confirmada recentemente','atrasado'=>'Atrasada','indisponivel'=>'Monitoramento indisponível',default=>'Sem confirmação recente'} }}</p>
            <p class="text-gray-600">A ausência de confirmação pode ser causada pelo serviço do agendador ou pelo cache do monitoramento.</p>
            @if($andamento['bloqueios'])
                <p class="mt-2 font-medium">Consultas marcadas como ativas (até 10 por tipo)</p>
                @foreach($andamento['bloqueios']['consultas'] as $consulta)
                    <p>Consulta #{{ $consulta->id }} · {{ $consulta->empresa?->razao_social ?: $consulta->empresa?->nome }} · {{ str_replace('_', ' ', $consulta->status) }} · atualizada {{ $consulta->updated_at?->format('d/m/Y H:i') }}</p>
                @endforeach
                @foreach($andamento['bloqueios']['xmls'] as $xml)
                    <p>XML #{{ $xml->id }} · {{ $xml->empresa?->razao_social ?: $xml->empresa?->nome }} · {{ str_replace('_', ' ', $xml->nfse_enriquecimento_status) }} · atualizado {{ $xml->updated_at?->format('d/m/Y H:i') }}</p>
                @endforeach
                @if($andamento['bloqueios']['consultas']->isEmpty() && $andamento['bloqueios']['xmls']->isEmpty())
                    <p>O bloqueio pertence a uma empresa fora dos seus acessos. Consulte o administrador.</p>
                @endif
                <p class="text-gray-600">A recuperação libera apenas registros antigos sem job correspondente e sem execução protegida na fila database.</p>
            @endif
            @if(auth()->user()?->isSuperAdmin() || auth()->user()?->isEscritorioAdmin() || auth()->user()?->isGerente())
                <a href="{{ route('nfse.fila-processamento') }}" class="text-blue-700 underline">Ver fila de processamento</a>
            @endif
        </details>
    @endif
    <div class="grid gap-3 md:grid-cols-3 text-sm">
        @foreach([
            'Acesso' => $andamento['acesso_configurado'] ? 'Configurado' : 'Não configurado',
            'Integração e agenda' => ucfirst($situacaoAutomacao),
        ] as $etapa => $descricao)
            <div class="rounded-lg border border-gray-200 p-3">
                <p class="font-medium">{{ $etapa }}</p>
                <p class="text-gray-600">{{ $descricao }}</p>
            </div>
        @endforeach
    </div>
    <div class="grid gap-5 md:grid-cols-3 text-sm">
        <div>
            <h3 class="font-medium">1. Consulta dos seis meses</h3>
            @if ($total)
                <p class="mt-1">{{ $prontas }} de {{ $total }} períodos completos</p>
                <progress class="w-full accent-blue-700" value="{{ $prontas }}" max="{{ $total }}">{{ $prontas }}/{{ $total }}</progress>
                <details class="mt-1"><summary class="cursor-pointer text-blue-700">Conferir períodos</summary>
                    @foreach ($janelas as $janela)
                        <p class="py-1">{{ $janela->periodo_inicio?->format('d/m/Y') }} a {{ $janela->periodo_fim?->format('d/m/Y') }} · {{ str_replace('_',' ', $janela->status) }}</p>
                    @endforeach
                </details>
            @else
                <p class="mt-1 text-gray-600">Carga inicial ainda não registrada.</p>
            @endif
        </div>
        <div>
            <h3 class="font-medium">2. Documentos do acervo</h3>
            <p class="mt-1">{{ $resumo['xml'] }} de {{ $resumo['total'] }} com XML conferido</p>
            @if ($resumo['total'])
                <progress class="w-full accent-blue-700" value="{{ $resumo['xml'] }}" max="{{ $resumo['total'] }}"></progress>
            @endif
            <p class="mt-1">{{ $resumo['aguardando'] }} aguardando envio · {{ $resumo['na_fila'] }} na fila · {{ $resumo['executando'] }} consultando</p>
            @if($resumo['detalhes'] || $resumo['falhas'] || $resumo['acesso'])
                <p class="text-gray-600">{{ $resumo['detalhes'] }} com detalhes parciais · {{ $resumo['falhas'] + $resumo['acesso'] }} com pendência ou falha</p>
            @endif
            @if($resumo['detalhes'])
                <p class="text-gray-600">Apenas os XMLs conferidos alimentam os cadastros automaticamente.</p>
                @if($resumo['novas_tentativas'] && $situacaoAutomacao === 'configurada' && !config('automacao_fiscal.fake_mode', true))
                    <p>{{ $resumo['novas_tentativas'] }} nota(s) com nova tentativa automática prevista.
                        @if($resumo['proxima_tentativa']) Próxima: {{ \Carbon\Carbon::parse($resumo['proxima_tentativa'])->format('d/m/Y H:i') }}.@else Aguardando a próxima verificação da fila.@endif
                    </p>
                @endif
                <button type="button" class="ie-list-action" wire:click="$set('filtro','detalhes_portal')">Ver notas sem XML</button>
            @endif
        </div>
        <div>
            <h3 class="font-medium">3. Cadastros</h3>
            <p class="mt-1">{{ $vinculos }} tomadores vinculados · {{ $grupos->total() }} sugestões de serviço</p>
            @if ($revisar)
                <button type="button" class="text-amber-800 underline" wire:click="$set('filtro','revisao')">Revisar tomadores de {{ $revisar }} nota(s)</button>
            @endif
            @if ($contagens->get(''))
                <p>{{ $contagens->get('') }} XML(s) aguardando análise cadastral.</p>
                @if ($situacaoAutomacao === 'configurada')
                    <button type="button" class="text-blue-700 underline" wire:click="analisarAnteriores" wire:loading.attr="disabled">Analisar XMLs anteriores</button>
                @endif
            @endif
        </div>
    </div>
    @if ($erros || $resumo['falhas'] || $resumo['acesso'] || $resumo['detalhes'])
        <div class="bg-amber-50 text-amber-900 rounded-lg p-3 text-sm">
            {{ $erros }} período(s) incompleto(s) e {{ $resumo['falhas'] + $resumo['acesso'] + $resumo['detalhes'] }} documento(s) com recuperação incompleta.
            @if ($situacaoAutomacao === 'configurada')
                <button type="button" wire:click="retomar" wire:loading.attr="disabled" class="ie-list-action">Tentar recuperar XMLs pendentes</button>
            @endif
        </div>
    @endif
    <div class="rounded-lg border border-gray-200 p-3 text-sm space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h3 class="font-medium">Evidências tributárias do acervo</h3>
            <button type="button" wire:click="alternarResumoTributario" wire:loading.attr="disabled" class="rounded-lg border border-gray-300 px-3 py-2 text-sm text-blue-700">{{ $exibirResumoTributario ? 'Recolher análise' : 'Conferir análise tributária' }}</button>
        </div>
        @if($resumoTributario !== null)
            <p class="text-gray-600">Notas emitidas elegíveis com evidência histórica. Os resultados não definem alíquota nem retenção automaticamente.</p>
            <div class="grid gap-3 grid-cols-2 md:grid-cols-4">
                @foreach(['notas'=>'Notas analisadas','retidas'=>'Com ISS retido','sem_retencao'=>'Sem retenção','indefinidas'=>'Retenção indefinida','sem_aliquota'=>'Sem alíquota informada','contextos'=>'Contextos vinculados','conflitos'=>'Contextos divergentes','sem_contexto'=>'Notas sem vínculo suficiente','regras_registradas'=>'Registros de regras de retenção'] as $campo => $rotulo)
                    <div class="rounded-lg border border-gray-200 p-3">
                        <p class="text-gray-600">{{ $rotulo }}</p>
                        <p class="text-xl font-semibold">{{ $resumoTributario[$campo] }}</p>
                    </div>
                @endforeach
            </div>
            @if($resumoTributario['conflitos'])<p class="text-amber-800">Há tratamentos diferentes em contextos comparáveis. Confira as notas de origem e a vigência antes de definir uma regra.</p>@endif
            @if($resumoTributario['distribuicao'])
                <div class="overflow-x-auto">
                    <table class="min-w-full text-sm text-left">
                        <thead class="bg-gray-50"><tr><th class="px-3 py-2">Retenção e alíquota histórica</th><th class="px-3 py-2">Notas</th></tr></thead>
                        <tbody class="divide-y divide-gray-200">
                            @foreach(array_slice($resumoTributario['distribuicao'], 0, 20, true) as $rotulo => $quantidade)
                                <tr><td class="px-3 py-2">{{ $rotulo }}</td><td class="px-3 py-2">{{ $quantidade }}</td></tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                @if(count($resumoTributario['distribuicao']) > 20)<p class="text-gray-600">Exibindo os 20 tratamentos mais frequentes; {{ count($resumoTributario['distribuicao']) - 20 }} adicionais compõem os totais.</p>@endif
            @endif
            <p class="text-gray-600">As regras registradas podem ter vigências e escopos distintos. Revise as evidências nos detalhes de cada nota. O painel não confirma configurações fiscais.</p>
        @endif
    </div>
    <div class="text-sm text-gray-600">
        @if($andamento['registrada_em'])<p>Consulta registrada: {{ $andamento['registrada_em'] }}</p>@endif
        @if($andamento['iniciada_em'])<p>Primeira execução: {{ $andamento['iniciada_em'] }}</p>@endif
        @if($andamento['atualizada_em'])<p>Última atualização dos períodos: {{ $andamento['atualizada_em'] }}</p>@endif
        @if($andamento['consulta_concluida_em'])<p>Consulta histórica concluída em: {{ $andamento['consulta_concluida_em'] }}</p>@endif
    </div>
</section>
@if ($grupos->total())
<section class="rounded-xl border border-gray-200 bg-white p-5 space-y-3 text-sm">
    <h2 class="text-lg font-semibold">Serviços identificados</h2>
    <p>Confira os códigos e a descrição antes de confirmar. O valor histórico não será definido como preço padrão.</p>
    @foreach ($grupos as $grupo)
        @php($origem = $origens->get($grupo->origem))
        @continue(!$origem)
        @php($s = $origem->nfse_evidencia['servico'])
        <div wire:key="sugestao-{{ $origem->id }}" class="border-t pt-3 space-y-2">
            <label class="flex gap-3 items-start">
                <input type="checkbox" wire:model.live="selecionados" value="{{ $origem->id }}" class="rounded border-gray-300">
                <span class="font-semibold break-words">{{ $s['codigo_tributacao_nacional'] }} · {{ $s['descricao'] }}</span>
            </label>
            <p class="text-gray-600">{{ $grupo->quantidade }} nota(s) · R$ {{ number_format($grupo->minimo,2,',','.') }} a R$ {{ number_format($grupo->maximo,2,',','.') }} · Municipal {{ $s['codigo_tributacao_municipal'] ?: 'não informado' }} · NBS {{ $s['nbs'] ?: 'não informada' }}</p>
            <button type="button" wire:click="abrirDetalhes({{ $origem->id }})" class="text-blue-700 underline">Ver nota {{ $origem->numero }}</button>
            <button type="button" wire:click="editarSugestao({{ $origem->id }})" class="ml-3 text-blue-700 underline">Ajustar cadastro</button>
            @if (isset($ajustes[$origem->id]))
                <div class="grid gap-3 md:grid-cols-3">
                    @foreach (['codigo'=>'Código interno','nome'=>'Nome','codigo_tributacao_nacional'=>'Código nacional','codigo_tributacao_municipal'=>'Código municipal','nbs'=>'NBS','descricao'=>'Descrição'] as $campo => $rotulo)
                        <label>{{ $rotulo }}<input wire:model="ajustes.{{ $origem->id }}.{{ $campo }}" class="block w-full rounded-md border-gray-300 text-sm"></label>
                    @endforeach
                </div>
            @endif
        </div>
    @endforeach
    @if ($errors->any())<p role="alert" class="text-red-700">{{ $errors->first() }}</p>@endif
    <button type="button" wire:click="confirmarServicos" wire:loading.attr="disabled" @disabled(!$selecionados) class="rounded-lg bg-blue-700 text-white px-4 py-2 disabled:opacity-50">Confirmar selecionados ({{ count($selecionados) }})</button>
    {{ $grupos->links() }}
</section>
@endif
