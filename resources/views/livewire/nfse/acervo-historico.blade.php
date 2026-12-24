<div class="mt-5 space-y-4">
    @if(app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurar())
    <div class="flex flex-wrap gap-3 items-center">
        <a href="{{ route('nfse.preparacao') }}" class="rounded-md bg-blue-600 text-white px-4 py-2 text-sm font-semibold">Preparação da empresa</a>
    </div>
    @endif
    @if(!auth()->user()?->isSuperAdmin() && $andamento && $andamento['acompanhar'])
        @include('livewire.nfse.partials.andamento-busca-acervo')
    @endif
    @if(auth()->user()?->isSuperAdmin())
    @include('livewire.nfse.partials.onboarding-acervo')
    <div class="grid gap-3 grid-cols-2 md:grid-cols-3 xl:grid-cols-6">
        @foreach (['total' => 'Notas únicas', 'xml' => 'XML conferidos', 'detalhes' => 'Detalhes parciais', 'pendentes' => 'A preparar', 'acesso' => 'Pendência de acesso', 'falhas' => 'Falhas'] as $campo => $titulo)
            <div class="rounded-lg border border-gray-200 p-3">
                <p class="text-sm text-gray-600">{{ $titulo }}</p>
                <p class="text-xl font-semibold text-gray-900">{{ $resumo[$campo] }}</p>
            </div>
        @endforeach
    </div>
    <p class="text-sm text-gray-600">A conferência do XML verifica identidade e assinatura incorporada, não a cadeia de confiança nem a situação fiscal atual. O arquivo é reconferido no download.</p>
    @if ($situacaoAutomacao !== 'configurada')
        <p role="status" class="rounded-md bg-amber-50 p-3 text-sm text-amber-900">A automação de emitidas está {{ $situacaoAutomacao }}. O acervo permanece disponível; novas consultas automáticas aguardam a configuração ativa.</p>
    @endif
    @endif
    <div class="flex flex-wrap gap-3 items-end">
        <label class="text-sm text-gray-700">Pesquisar<input type="search" wire:model.live.debounce.400ms="busca" maxlength="100" placeholder="Tomador, documento, número ou chave" class="block w-80 max-w-full rounded-lg border-gray-300 text-sm"></label>
        <label class="text-sm text-gray-700">Enriquecimento<select wire:model.live="filtro" class="block rounded-lg border-gray-300 text-sm">
            @foreach (['todos'=>'Todos', 'revisao'=>'Revisar tomador', 'xml_confirmado'=>'XML conferido', 'detalhes_portal'=>'Detalhes parciais', 'pendentes'=>'A preparar', 'acesso_pendente'=>'Pendência de acesso', 'falha'=>'Falha'] as $valor => $label)
                <option value="{{ $valor }}">{{ $label }}</option>
            @endforeach
        </select></label>
        <button type="button" wire:click="$refresh" class="rounded-lg border border-gray-300 px-3 py-2 text-sm text-blue-700">Atualizar</button>
    </div>
    <div class="overflow-x-auto rounded-lg border border-gray-200">
        <table class="min-w-full text-sm text-left">
            <thead class="bg-gray-50 text-gray-600"><tr>
                @foreach (['Emissão / número', 'Tomador', 'Valor', 'Situação na consulta', 'Origem', 'Enriquecimento', 'Ações'] as $titulo)<th class="px-3 py-2 font-semibold">{{ $titulo }}</th>@endforeach
            </tr></thead>
            <tbody class="divide-y divide-gray-200">
                @forelse ($notas as $nota)
                    <tr wire:key="acervo-{{ $nota->id }}">
                        <td class="px-3 py-2">{{ $nota->data_emissao?->format('d/m/Y') ?? 'Não informada' }}<br>{{ $nota->numero ?: 'Sem número' }}</td>
                        <td class="px-3 py-2">{{ $nota->nome_destinatario ?: 'Não informado' }}<br><span class="text-gray-500">{{ $nota->cnpj_destinatario }}</span></td>
                        <td class="px-3 py-2 whitespace-nowrap">R$ {{ number_format((float)$nota->valor_total, 2, ',', '.') }}</td>
                        <td class="px-3 py-2">{{ data_get($nota->dados_complementares, 'sit_label') ?: (\App\Services\AutomacaoFiscal\ExtratoNfseParser::labelSituacao($nota->situacao) ?: 'Não informada') }}</td>
                        <td class="px-3 py-2">Acervo fiscal
                            @if ($central = $centrais->get($nota->chave_acesso))
                                <br><a class="text-blue-700 hover:underline" href="{{ route('nfse.central', ['aba'=>'notas','nota'=>$central->id]) }}">Registro na Central</a>
                            @endif
                        </td>
                        <td class="px-3 py-2">
                            {{ ['xml_confirmado'=>'XML conferido', 'detalhes_portal'=>'Detalhes do portal (parciais)', 'pendente'=>'Aguardando fila', 'na_fila'=>'Na fila', 'executando'=>'Consultando', 'acesso_pendente'=>'Acesso ou detalhes não confirmados', 'falha'=>'Falha de consulta'][$nota->nfse_enriquecimento_status] ?? 'Não preparado' }}
                            @if (auth()->user()?->isSuperAdmin() && $nota->nfse_enriquecimento_status === 'detalhes_portal')
                                <p class="text-gray-600">{{ match($nota->nfse_enriquecimento_erro) {
                                    'SEM_CERTIFICADO_API' => 'Configure um certificado A1 autorizado para recuperar o XML.',
                                    'XML_AINDA_NAO_DISTRIBUIDO', 'XML_NAO_LOCALIZADO' => 'XML ainda não localizado nas APIs.',
                                    'ADN_LIMITE_CONSUMO' => 'Limite de consultas do ADN atingido.',
                                    'ADN_CONSULTA_RECUSADA', 'ACESSO_NEGADO', 'CERTIFICADO_RECUSADO' => 'A API não autorizou a recuperação. Confira certificado e procuração.',
                                    'XML_NAO_CONFERIDO' => 'O XML retornado não passou na conferência.',
                                    default => 'XML não recuperado. Consulte o diagnóstico para mais informações.'
                                } }}</p>
                                @if($nota->nfse_enriquecimento_repetir_em)<p>Nova tentativa: {{ $nota->nfse_enriquecimento_repetir_em->format('d/m/Y H:i') }}</p>@endif
                            @endif
                            @if ($nota->nfse_xml_validacao === 'confirmado' && !$nota->temXmlPersistido())<br><span class="text-amber-800">Arquivo indisponível</span>
                            @elseif (in_array($nota->nfse_xml_validacao, ['inconclusivo', 'divergente'], true))<br><span class="text-amber-800">XML requer conferência</span>
                            @elseif ($nota->xml_storage_path && !$nota->nfse_xml_validacao)<br><span class="text-gray-500">XML salvo, não conferido</span>@endif
                        </td>
                        <td class="px-3 py-2 space-y-1">
                            <button type="button" wire:click="abrirDetalhes({{ $nota->id }})" class="block text-blue-700 hover:underline">Detalhes</button>
                            @if ($nota->nfse_xml_validacao === 'confirmado' && $nota->temXmlPersistido())
                                <a class="block text-blue-700 hover:underline" href="{{ route('nfse.acervo.xml', ['empresa'=>$empresaId,'documento'=>$nota->id]) }}">Baixar XML</a>
                            @endif
                            @if ($nota->nfse_enriquecimento_status === 'xml_confirmado' && $nota->situacao === 'P100_GERADA' && !$nota->cancelado_em)
                                <p>Tomador {{ $nota->nfse_cadastro ?: 'aguardando análise' }}</p>
                                @if (!in_array($nota->nfse_cadastro, ['criado','complementado','vinculado']))
                                    <button type="button" wire:click="revisar({{ $nota->id }})" class="text-blue-700 underline">Reanalisar XML</button>
                                @endif
                            @endif
                            @if (!$nota->nfse_enriquecimento_status && $situacaoAutomacao === 'configurada')
                                <button type="button" wire:click="preparar({{ $nota->id }})" wire:loading.attr="disabled" class="block text-blue-700 hover:underline">Preparar</button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="p-6 text-center text-gray-600">Nenhuma nota emitida encontrada no acervo.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    {{ $notas->links() }}
    @if ($detalhe)
        <section class="rounded-lg border border-gray-300 bg-gray-50 p-4 space-y-3">
            <div class="flex items-center justify-between"><h2 class="font-semibold">Detalhes da nota {{ $detalhe->numero }}</h2><button type="button" wire:click="fecharDetalhes" class="text-sm text-blue-700">Fechar</button></div>
            <p class="text-sm break-all">Chave: {{ $detalhe->chave_acesso }}</p>
            @if ($evidencia = $detalhe->nfse_evidencia)
                <h3 class="font-medium">Tomador no XML de {{ $detalhe->data_emissao?->format('d/m/Y') }}</h3>
                <dl class="grid gap-2 md:grid-cols-3 text-sm">
                    @foreach ($evidencia['tomador'] as $campo => $valor)
                        @if (filled($valor))
                            <div class="break-words"><dt class="text-gray-600">{{ ucfirst(str_replace('_',' ',$campo)) }}</dt><dd>{{ $valor }}</dd></div>
                        @endif
                    @endforeach
                </dl>
                @if (!empty($evidencia['divergencias']))
                    <p class="text-amber-900">Confira no cadastro os campos {{ implode(', ', $evidencia['divergencias']) }}. Os valores existentes foram preservados.</p>
                @endif
                <h3 class="font-medium">ISS observado nesta nota</h3>
                <p>{{ $evidencia['servico']['descricao'] }} · {{ ['1'=>'Sem retenção','2'=>'Retido pelo tomador','3'=>'Retido pelo intermediário'][$evidencia['iss']['retencao']] ?? 'Retenção não identificada' }} · Alíquota {{ isset($evidencia['iss']['aliquota']) ? $evidencia['iss']['aliquota'].'%' : 'não informada' }} · Município {{ $evidencia['iss']['municipio'] ?: 'não informado' }}</p>
                <p class="text-sm text-gray-600">Dados históricos para conferência. O histórico por si só não altera as regras fiscais.</p>
                @if ($padroes)
                    <h3 class="font-medium">Mesmo tomador, serviço e contexto fiscal</h3>
                    @foreach ($padroes as $padrao => $exemplo)
                        <p>{{ $padrao }} · {{ $exemplo['total'] }} nota(s)
                            <button type="button" class="text-blue-700 underline" wire:click="abrirDetalhes({{ $exemplo['id'] }})">Nota {{ $exemplo['numero'] }} de {{ $exemplo['data'] }}</button>
                        </p>
                    @endforeach
                    @if (count($padroes) > 1)
                        <p class="text-amber-900">Há tratamentos diferentes neste histórico. Confira as origens e a vigência antes de definir uma regra.</p>
                    @endif
                    @if ($podeDefinir && in_array($detalhe->nfse_cadastro, ['criado','vinculado','complementado']))
                        <div class="rounded-lg bg-white p-4 space-y-3 text-sm" wire:key="regra-{{ $detalhe->id }}">
                            <h4 class="font-semibold">Definir retenção para novas notas neste município</h4>
                            <p>Apenas a retenção será sugerida. Alíquotas e valores continuam sujeitos à conferência da operação.</p>
                            <div class="grid gap-3 md:grid-cols-3">
                                <label>Aplicar a<select wire:model.live="escopoIss" class="block w-full rounded-md border-gray-300 text-sm">
                                    <option value="combinacao">Este tomador e este serviço</option>
                                    <option value="tomador">Todos os serviços deste tomador</option>
                                    <option value="servico">Todos os tomadores deste serviço</option>
                                    <option value="empresa">Toda a prestadora</option>
                                </select></label>
                                <label>Retenção<select wire:model="decisao" class="block w-full rounded-md border-gray-300 text-sm">
                                    <option value="">Escolha após revisar</option>
                                    @foreach (\App\Services\Nfse\RetencaoAcervoNfse::OPCOES as $valor => $nome)
                                        <option value="{{ $valor }}">{{ $nome }}</option>
                                    @endforeach
                                </select></label>
                                <label>Válida a partir de<input type="date" wire:model="vigencia" class="block w-full rounded-md border-gray-300 text-sm"></label>
                            </div>
                            @if ($escopoIss !== 'combinacao')
                                <p class="text-amber-900">Esta escolha alcança outras operações. Regras mais específicas continuam prioritárias.</p>
                            @endif
                            @if ($errors->any())<p role="alert" class="text-red-700">{{ $errors->first() }}</p>@endif
                            <button type="button" class="rounded-md bg-blue-700 px-4 py-2 text-white" wire:click="confirmarRetencao" wire:loading.attr="disabled" wire:confirm="Confirma o alcance, a retenção e a data de início selecionados?">Confirmar regra</button>
                            @if ($mensagem)<p role="status">{{ $mensagem }}</p>@endif
                        </div>
                    @endif
                @endif

            @endif
            @if ($detalhe->nfse_detalhes_portal)
                <p class="text-sm text-gray-600">Visualização do portal, informações parciais obtidas em {{ data_get($detalhe->nfse_detalhes_portal, 'consultado_em') }}.</p>
                @foreach (data_get($detalhe->nfse_detalhes_portal, 'secoes', []) as $secao)
                    <div><h3 class="font-medium">{{ $secao['titulo'] }}</h3><dl class="grid gap-2 md:grid-cols-2 text-sm">
                        @foreach ($secao['campos'] as $campo)
                            <div class="break-words"><dt class="text-gray-600">{{ $campo['rotulo'] }}</dt><dd>{{ $campo['valor'] }}</dd></div>
                        @endforeach
                    </dl></div>
                @endforeach
            @else
                <p class="text-sm text-gray-600">Nenhum detalhe adicional da visualização foi armazenado.</p>
            @endif
        </section>
    @endif
</div>
