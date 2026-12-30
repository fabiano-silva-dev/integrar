<div class="mt-6 space-y-4">
    @if(count($enderecosProcessados) >= count($enderecos) || $linhaEdicao !== null)
        @include('livewire.nfse.partials.andamento-operacao', ['empresaProgresso'=>$empresaId, 'alvos'=>'arquivo,_finishUpload,detectarColunas,lerCabecalho,layoutId,config.aba,refazerMapeamentoIa,tentarNovamenteEnderecos,reprocessarPendencias,revisarPlanilha,salvarEnderecosRevisao,conferir,cadastrarTomadores,importar,localizarCepEdicao,consultarCepEdicao', 'titulo'=>'Processando planilha', 'inicial'=>'Recebendo e conferindo as informações', 'orientacao'=>'Aguarde. A planilha ficará disponível para conferência assim que esta etapa terminar.'])
    @else
        <div x-data="{ aberto: true }" class="mt-3" wire:key="andamento-enderecos-{{ $uploadVersao }}">
            <button type="button" x-show="!aberto" @click="aberto = true" class="text-blue-700">Acompanhar processamento de endereços</button>
            <div x-show="aberto" role="dialog" aria-modal="true" aria-label="Processando planilha" class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4">
                <div class="bg-white rounded-lg shadow-md p-6 w-full max-w-lg space-y-3">
                    <h3 class="text-xl font-bold">Processando planilha</h3>
                    <p class="text-sm text-gray-600">Arquivo lido e colunas identificadas.</p>
                    <p class="font-medium" role="status" aria-live="polite">Consultando cidades, endereços e CEPs</p>
                    <progress class="w-full" value="{{ count($enderecosProcessados) }}" max="{{ count($enderecos) }}"></progress>
                    <p class="text-sm">{{ count($enderecosProcessados) }} de {{ count($enderecos) }} endereços analisados</p>
                    <p class="text-sm text-gray-600">Os endereços que precisarem de ajustes serão destacados ao final.</p>
                    <button type="button" @click="aberto = false" class="text-blue-700">Minimizar e acompanhar na tela</button>
                </div>
            </div>
        </div>
    @endif
    @if($revisaoCadastral)
        <div class="border border-blue-200 bg-blue-50 rounded-lg p-4">
            <h2 class="text-2xl font-bold text-gray-800">Revisar planilha #{{ $reprocessamentoId }} · Endereços dos tomadores</h2>
            <p class="text-sm mt-2">Competência: {{ $competencia }} · {{ count($amostra) }} linhas da planilha, incluindo {{ count($linhasProtegidas) }} já processadas.</p>
            <p class="text-sm font-medium mt-2">Revisão exclusivamente cadastral. Nenhuma nota será gerada, reemitida ou alterada.</p>
        </div>
    @elseif($reprocessamentoId !== null)
        <div class="border rounded-lg p-4">
            <h2 class="text-2xl font-bold text-gray-800">Reprocessar pendências da importação #{{ $reprocessamentoId }}</h2>
            <p class="text-sm mt-2">Competência: {{ $competencia }} · {{ count($linhasProtegidas) }} linhas já aproveitadas e protegidas contra duplicidade.</p>
            <p class="text-sm mt-2">Somente as linhas pendentes são exibidas. O arquivo original, o layout e a competência são preservados. Confira os dados antes de gerar novas notas.</p>
        </div>
    @else
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-center">
        <div>
            <h2 class="text-2xl font-bold text-gray-800">Importar planilha de serviços</h2>
            <p class="text-sm text-gray-600 mt-2">Envie a planilha, confira o mapeamento sugerido e ajuste os dados antes de gerar os rascunhos.</p>
            <p class="text-sm text-gray-600 mt-2">Nenhuma nota é transmitida nesta etapa.</p>
            <p class="text-xs text-gray-600 mt-1">Se houver endereço, o sistema consulta o CEP e pode usar a IA configurada no escritório para interpretar somente essa coluna.</p>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 mt-4">
                <label class="block text-sm">Layout
                    <select wire:model.live="layoutId" wire:loading.attr="disabled" class="w-full rounded-md border-gray-300">
                        <option value="">Novo layout</option>
                        @foreach($layouts as $layout)<option value="{{ $layout->id }}">{{ $layout->nome }} — v{{ $layout->versao }}</option>@endforeach
                    </select>
                </label>
                <label class="block text-sm">Competência fiscal
                    <input type="date" wire:model.live="competencia" class="w-full rounded-md border-gray-300">
                </label>
            </div>
        </div>
        <div wire:key="nfse-upload-{{ $empresaId }}-{{ $uploadVersao }}">
            <x-zona-upload input-id="nfse-planilha-{{ $empresaId }}-{{ $uploadVersao }}"
                accept=".csv,.xls,.xlsx" formato="CSV, XLS ou XLSX · até 2 MB e 200 linhas"
                :nome-arquivo="$arquivo instanceof \Illuminate\Http\UploadedFile ? $arquivo->getClientOriginalName() : null"
                wire:model="arquivo" />
            <p wire:loading wire:target="arquivo,detectarColunas,lerCabecalho,layoutId,config.aba" class="mt-2 text-sm text-blue-700" role="status">Reconhecendo a estrutura da planilha...</p>
        </div>
    </div>
    @endif
    @if(session('nfse_importacao_mensagem') && ! $errors->any())
        <p role="status" class="bg-gray-50 p-3 rounded-md">{{ session('nfse_importacao_mensagem') }}</p>
    @endif
    @if($linhaEdicao === null && $errors->any())
        <div role="alert" class="border border-red-300 rounded-md bg-red-50 p-3 text-red-700">
            @foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach
        </div>
    @endif
    @if(($arquivo || $reprocessamentoId !== null) && !$revisaoCadastral)
        <div class="border rounded-lg p-3 {{ $colunas ? 'border-green-200 bg-green-50' : 'border-gray-200 bg-gray-50' }}">
            <div class="flex flex-wrap gap-x-5 gap-y-2 items-center text-sm">
                <strong class="text-gray-800">{{ $colunas ? 'Colunas reconhecidas automaticamente' : 'Configuração da leitura' }}</strong>
                @if(count($abas) > 1 && !$layoutId)
                    <label class="flex items-center gap-2">Aba
                        <select wire:model.live="config.aba" wire:loading.attr="disabled" class="rounded-md border-gray-300 py-1 text-sm">
                            @foreach($abas as $indice=>$nome)<option value="{{ $indice }}">{{ $nome }}</option>@endforeach
                        </select>
                    </label>
                @elseif(count($abas))
                    <span>Aba: <strong>{{ $abas[$config['aba']] ?? '—' }}</strong></span>
                @endif
                @if($colunas)<span>Cabeçalho: <strong>linha {{ $config['cabecalho'] }}</strong></span>@endif
                @if($tipoArquivo === 'csv' && $colunas)
                    <span>Separador: <strong>{{ ['ponto_virgula'=>'Ponto e vírgula','virgula'=>'Vírgula','tab'=>'Tabulação'][$config['delimitador']] ?? '—' }}</strong></span>
                @endif
                @if($colunas)<span>{{ count($amostra) }} linhas de dados</span>@endif
                @if($ajustes)<span class="text-blue-800">{{ count($ajustes) }} linhas ajustadas. Trocar arquivo, aba ou layout descarta os ajustes.</span>@endif
            </div>
            @if(!$layoutId)
                <details class="mt-2" wire:key="nfse-ajustes-{{ $uploadVersao }}" @if(!$colunas) open @endif>
                    <summary class="cursor-pointer text-sm font-medium text-blue-700">Ajustes manuais</summary>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 mt-3">
                        <label class="block text-sm">Linha do cabeçalho
                            <input type="number" min="1" max="20" wire:model="config.cabecalho" class="w-full rounded-md border-gray-300">
                        </label>
                        @if($tipoArquivo === 'csv')
                            <label class="block text-sm">Separador CSV
                                <select wire:model="config.delimitador" class="w-full rounded-md border-gray-300">
                                    <option value="ponto_virgula">Ponto e vírgula</option><option value="virgula">Vírgula</option><option value="tab">Tabulação</option>
                                </select>
                            </label>
                        @endif
                        <div class="flex flex-wrap items-end gap-2">
                            <button type="button" wire:click="lerCabecalho" wire:loading.attr="disabled" class="border border-gray-300 bg-white rounded-md px-3 py-2 text-sm">Aplicar leitura</button>
                            <button type="button" wire:click="detectarColunas" wire:loading.attr="disabled" class="text-blue-700 text-sm px-2 py-2">Detectar novamente</button>
                        </div>
                    </div>
                    <p class="text-xs text-gray-600 mt-2">Alterar a leitura, a aba, o layout ou o arquivo descarta os ajustes das células.</p>
                </details>
            @endif
        </div>
    @endif
    @if($colunas)
        @unless($revisaoCadastral)
        <section class="border border-gray-200 rounded-lg p-4">
            <div class="flex flex-wrap justify-between items-center gap-2">
                <h3 class="font-semibold text-gray-800">Mapeamento de colunas</h3>
                @if($layoutId && $reprocessamentoId === null)
                    <button type="button" wire:click="ajustarLayout" class="text-sm text-blue-700">Ajustar mapeamento e salvar nova versão</button>
                @elseif(!$layoutId)
                    <button type="button" wire:click="refazerMapeamentoIa" wire:confirm="Refazer as sugestões de mapeamento? Confira novamente os campos." wire:loading.attr="disabled" @disabled($linhaEdicao !== null) class="text-sm text-blue-700">Refazer mapeamento com IA</button>
                @endif
            </div>
            <p class="text-sm text-gray-600 mt-1">
                @if($origemMapeamento === 'ia') Mapeamento inteligente: {{ count($camposMapeadosIa) }} campo(s) sugerido(s) por IA.
                @elseif($origemMapeamento === 'layout') Mapeamento do layout salvo.
                @else Mapeamento pelo cabeçalho.
                @endif Confira os campos antes de continuar.
            </p>
            @if($avisoMapeamento)<p class="text-sm text-amber-900 mt-2">{{ $avisoMapeamento }}</p>@endif
            <p wire:loading wire:target="refazerMapeamentoIa" role="status" class="text-sm text-blue-700 mt-2">Analisando as primeiras linhas da planilha...</p>
            <fieldset @disabled($layoutId) class="mt-4">
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-3">
                    @foreach(['coluna_nome'=>'Nome / razão social do tomador','coluna_tomador'=>'CPF/CNPJ ou código do tomador','coluna_endereco'=>'Endereço completo (separar automaticamente)','coluna_valor'=>'Valor do serviço','coluna_servico'=>'Código interno do serviço (opcional)','coluna_descricao'=>'Descrição (opcional)'] as $campo=>$rotulo)
                        @php($nomePendente = $campo === 'coluna_nome' && !filled($config[$campo] ?? null) && $config['identificacao'] === 'documento' && $reprocessamentoId === null)
                        <label @class(['flex flex-col sm:flex-row sm:items-center gap-2 border rounded-md p-2 text-sm', 'border-red-300 bg-red-50 text-red-700' => $nomePendente, 'border-gray-200 bg-gray-50' => !$nomePendente]) wire:key="mapa-{{ $campo }}">
                            <span class="flex-1 font-medium">
                                {{ $rotulo }}
                                @if($nomePendente)
                                    <span id="mapa-orientacao-nome" class="block text-xs">{{ $layoutId ? 'Ajuste o mapeamento para escolher a coluna do nome.' : 'Selecione a coluna do nome para cadastrar novos tomadores.' }}</span>
                                @elseif(in_array($campo, $camposMapeadosIa, true))
                                    <span class="text-xs text-blue-700">· IA</span>
                                @elseif(!filled($config[$campo] ?? null) && in_array($campo, ['coluna_tomador','coluna_valor'], true))
                                    <span class="text-xs text-amber-900">· Conferir</span>
                                @endif
                            </span>
                            <span class="hidden sm:inline text-gray-500" aria-hidden="true">←</span>
                            <select wire:model.live="config.{{ $campo }}" @class(['w-full sm:w-1/2 rounded-md text-sm', 'border-red-300' => $nomePendente, 'border-gray-300' => !$nomePendente]) @if($nomePendente) aria-describedby="mapa-orientacao-nome" @endif>
                                <option value="">{{ $nomePendente ? 'Selecione a coluna' : 'Não mapeado' }}</option>@foreach($colunas as $indice=>$coluna)<option value="{{ $indice }}">{{ $coluna }}</option>@endforeach
                            </select>
                        </label>
                    @endforeach
                </div>
                @if(!filled($config['coluna_servico'] ?? null))
                    <label class="block text-sm mt-3">Serviço para as notas
                        <select wire:model.live="config.servico_fixo" class="w-full rounded-md border-gray-300">
                            <option value="">Selecione o serviço</option>@foreach($servicos as $servico)<option value="{{ $servico->codigo }}">{{ $servico->nome }} — {{ $servico->codigo }}</option>@endforeach
                        </select>
                    </label>
                @endif
                <p class="text-sm text-gray-600 mt-3">Novos tomadores com CPF/CNPJ válido serão cadastrados ao confirmar. Os cadastros existentes não são sobrescritos.</p>
                <details class="mt-3 border rounded-lg p-3">
                    <summary class="cursor-pointer font-medium text-sm">Outros campos e opções do mapeamento</summary>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-3 mt-3">
                        <label class="block text-sm">Identificar tomador por
                            <select wire:model.live="config.identificacao" class="w-full rounded-md border-gray-300"><option value="documento">CPF/CNPJ</option><option value="codigo_externo">Código externo cadastrado</option></select>
                        </label>
                        <label class="block text-sm">Formato de valores digitados ou texto
                            <select wire:model.live="config.formato_valor" class="w-full rounded-md border-gray-300"><option value="auto">Automático (R$ 1.234,56 ou 1234.56)</option><option value="br">Brasileiro (1.234,56)</option><option value="decimal">Decimal (1234.56)</option></select>
                        </label>
                        @foreach(['coluna_cep'=>'CEP','coluna_logradouro'=>'Logradouro','coluna_numero'=>'Número','coluna_bairro'=>'Bairro','coluna_complemento'=>'Complemento','coluna_municipio'=>'Código IBGE do município','coluna_cidade'=>'Município (nome)','coluna_uf'=>'UF','coluna_email'=>'E-mail','coluna_telefone'=>'Telefone'] as $campo=>$rotulo)
                            <label class="block text-sm" wire:key="mapa-{{ $campo }}">{{ $rotulo }} @if(in_array($campo, $camposMapeadosIa, true))<span class="text-xs text-blue-700">· IA</span>@endif<select wire:model.live="config.{{ $campo }}" class="w-full rounded-md border-gray-300"><option value="">Não mapeado</option>@foreach($colunas as $indice=>$coluna)<option value="{{ $indice }}">{{ $coluna }}</option>@endforeach</select></label>
                        @endforeach
                    </div>
                    <p class="text-xs text-gray-600 mt-2">Quando o endereço estiver em uma única coluna, o sistema separa os campos automaticamente. Colunas específicas têm preferência. Confira o código IBGE, número e bairro na grade; os dados originais ficam no histórico.</p>
                </details>
            </fieldset>
        </section>
        @endunless
        <section class="border border-gray-200 rounded-lg p-4">
            <div class="flex flex-wrap justify-between items-center gap-2">
                <h3 class="font-semibold text-gray-800">{{ $revisaoCadastral ? 'Conferência de endereços dos tomadores' : 'Prévia completa da planilha' }}</h3>
                <span class="text-sm text-gray-600">{{ count($amostra) }} linhas · {{ count($ajustes) }} ajustadas</span>
            </div>
            @if($revisaoCadastral)
                <div class="flex flex-wrap items-center gap-3 mt-3">
                    <label class="text-sm">Exibir
                        <select wire:model.live="filtroRevisao" class="rounded-md border-gray-300 text-sm">
                            <option value="todos">Todas as linhas</option>
                            <option value="incompletos">Endereço incompleto / pendência cadastral</option>
                            <option value="divergentes">Endereços divergentes</option>
                            <option value="pendencias">Pendências de geração</option>
                        </select>
                    </label>
                    <span class="text-sm text-gray-600">{{ count($gradeVisivel) }} de {{ count($gradeFiscal) }} linhas</span>
                </div>
            @else
                <p class="text-sm text-gray-600 mt-1">Todos os campos de endereço e serviço ficam separados para conferência. Use Editar para corrigir os dados. O arquivo original permanece intacto.</p>
            @endif
            @if($ignoradas)<p class="text-sm text-gray-600 mt-2">Linhas de totalização identificadas e excluídas: {{ implode(', ', $ignoradas) }}.</p>@endif
            @if(app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
                <div class="mt-3" @if($buscaNfseAtiva) wire:poll.3s="atualizarProgressoEnderecos" @endif>
                    <div class="flex flex-wrap items-center gap-3">
                        <button type="button" wire:click="buscarEnderecosNfse" wire:loading.attr="disabled"
                            @disabled(!$quantidadeBuscaNfse || $buscaNfseAtiva || $linhaEdicao !== null || count($enderecosProcessados)<count($enderecos))
                            class="bg-blue-600 text-white px-4 py-2 rounded-lg disabled:opacity-50">Buscar endereços via NFS-e ({{ $quantidadeBuscaNfse }})</button>
                        <p class="text-sm text-gray-600">Consulta pelo CPF/CNPJ dos tomadores desta planilha.</p>
                    </div>
                    @if($progressoEnderecos)
                        @include('livewire.nfse.partials.modal-enderecos-nfse')
                    @endif
                </div>
            @endif
            @if($enderecos)
                <div @if(count($enderecosProcessados)<count($enderecos) && $linhaEdicao === null) wire:poll.8s="completarEnderecos" @endif class="mt-3 p-3 rounded-md border border-blue-200 bg-blue-50 text-sm">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div><strong>Reconhecimento de endereços</strong> · {{ count($enderecosProcessados) }} de {{ count($enderecos) }} processados
                            <p class="text-xs text-gray-600 mt-1">CEP, município e IBGE por consulta postal. Se faltar CEP ou município, o sistema pesquisa pelo logradouro e bairro, consulta cadastros e CNPJ, e usa Geoapify e IA quando configurados. {{ (($ia['claude'] ?? false) || $ia['gemini'] || $ia['groq']) ? 'IA disponível para interpretar endereços ambíguos.' : 'IA não configurada. A leitura local e a consulta de CEP continuam disponíveis.' }} Somente o texto do endereço é enviado à IA. A busca nacional consulta logradouro, bairro e número (se informado) no Geoapify e CNPJ empresarial na BrasilAPI, sem enviar CPF, nome ou valor.</p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @if(count($enderecosProcessados)<count($enderecos))
                                <button type="button" wire:click="completarEnderecos" wire:loading.attr="disabled" @disabled($linhaEdicao !== null) class="bg-blue-600 text-white px-3 py-2 rounded-md">Completar próximos endereços agora</button>
                            @else
                                <button type="button" wire:click="tentarNovamenteEnderecos" wire:loading.attr="disabled" @disabled($linhaEdicao !== null) class="text-blue-700">Localizar CEPs faltantes / consultar pendências</button>
                            @endif
                        </div>
                    </div>
                    <p wire:loading wire:target="completarEnderecos,tentarNovamenteEnderecos,arquivo" role="status" class="mt-2 text-blue-800">Consultando CEP e interpretando endereços...</p>
                </div>
            @endif
            @if($revisaoCadastral)
                <div class="overflow-auto max-h-[42rem] mt-3 border border-gray-200 rounded-md">
                    <table class="min-w-full divide-y divide-gray-200 text-sm">
                        <thead class="sticky top-0 bg-gray-100 z-10"><tr>
                            <th class="text-left p-2">Linha / nota</th><th class="text-left p-2">Tomador</th>
                            <th class="text-left p-2">Endereço no cadastro</th><th class="text-left p-2">Endereço original da planilha</th>
                            <th class="text-left p-2">Endereço sugerido</th><th class="text-left p-2">Situação / ação</th>
                        </tr></thead>
                        <tbody class="divide-y divide-gray-100">
                            @forelse($gradeVisivel as $numero => $linha)
                                <tr wire:key="revisao-endereco-{{ $numero }}">
                                    <td class="p-2 align-top">{{ $numero }}<p class="text-gray-600">{{ $linha['nota_gerada'] ? 'Nota já gerada' : 'Pendente' }}</p><p>{{ $linha['valor_formatado'] ?? $linha['valor'] }}</p></td>
                                    <td class="p-2 align-top"><strong>{{ $linha['nome'] ?: '—' }}</strong><p class="text-gray-600">{{ $linha['documento'] }}</p></td>
                                    @foreach(['endereco_atual','endereco_original','proposta_endereco'] as $campo)
                                        <td class="p-2 align-top">
                                            @if(is_array($linha[$campo]))
                                                @php($end = $linha[$campo])
                                                @if(array_filter($end))
                                                    {{ implode(', ', array_filter([$end['logradouro'] ?? '', $end['numero'] ?? '', $end['complemento'] ?? ''])) }}
                                                    <p>{{ $end['bairro'] ?? '' }}</p><p>{{ implode(' / ', array_filter([$end['municipio'] ?? '', $end['uf'] ?? ''])) }} · {{ $end['cep'] ?? '' }}</p>
                                                @else<span class="text-gray-600">Não preenchido</span>@endif
                                            @else{{ $linha[$campo] ?: 'Não informado' }}@endif
                                        </td>
                                    @endforeach
                                    <td class="p-2 align-top">
                                        <p class="{{ $linha['situacao_endereco'] === 'completo' ? 'text-green-700' : 'text-red-700' }}">{{ match($linha['situacao_endereco']) {'completo'=>'Completo', 'incompleto'=>'Incompleto', 'divergente'=>'Divergente', default=>'Sem cadastro'} }}</p>
                                        @if(in_array($linha['situacao_endereco'], ['incompleto', 'sem_cadastro'], true) && $linha['aviso_endereco'] !== '')<p class="{{ $linha['endereco_exigido'] ? 'text-amber-800' : 'text-gray-600' }}">{{ $linha['aviso_endereco'] }}</p>@endif
                                        @if($linha['identidade_divergente'])<p class="text-red-700">Tomador da nota diverge da planilha.</p>
                                        @elseif($linha['existente'] && $linha['ativo'])
                                            <button type="button" wire:click="editarLinha({{ $numero }})" wire:loading.attr="disabled" @disabled($buscaNfseAtiva || count($enderecosProcessados)<count($enderecos)) class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m15 5 4 4M4 20l4-1 13-13-4-4L4 15Z"/></svg>Corrigir endereço</button>
                                            @if($linha['apto_salvar_endereco'])<p class="text-gray-600">Proposta apta para salvar</p>@endif
                                        @endif
                                    </td>
                                </tr>
                            @empty<tr><td colspan="6" class="p-3 text-gray-600">Nenhuma linha neste filtro.</td></tr>@endforelse
                        </tbody>
                    </table>
                </div>
            @else
            <div class="overflow-auto max-h-[42rem] mt-3 border border-gray-200 rounded-md">
                <table class="w-full table-fixed min-w-[1050px] divide-y divide-gray-200 text-xs">
                    <colgroup>
                        <col style="width:3%"><col style="width:12%"><col style="width:8%"><col style="width:6%"><col style="width:10%"><col style="width:9%"><col style="width:13%"><col style="width:5%"><col style="width:10%"><col style="width:13%"><col style="width:6%"><col style="width:5%">
                    </colgroup>
                    <thead class="sticky top-0 bg-gray-100 z-10">
                        <tr><th class="text-left p-2">Lin.</th><th class="text-left p-2">Tomador</th><th class="text-left p-2">CPF/CNPJ</th><th class="text-left p-2">CEP</th><th class="text-left p-2">Município / UF / IBGE</th><th class="text-left p-2">Bairro</th><th class="text-left p-2">Logradouro</th><th class="text-left p-2">Nº</th><th class="text-left p-2">Complemento</th><th class="text-left p-2">Serviço / descrição</th><th class="text-right p-2">Valor</th><th class="text-left p-2">Ação</th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($gradeFiscal as $numero=>$linha)
                            @php($e = $enderecos[$numero] ?? [])
                            <tr wire:key="nfse-planilha-linha-{{ $numero }}" class="{{ isset($ajustes[$numero]) || ($e['origem'] ?? '') === 'ajuste manual' ? 'bg-blue-50' : 'hover:bg-gray-50' }}">
                                <td class="p-2 align-top">{{ $numero }}</td>
                                <td class="p-2 align-top break-words"><strong>{{ $linha['nome'] ?: '—' }}</strong>@if($linha['existente'])<p class="text-gray-600 mt-1">{{ $linha['ativo'] ? 'Cadastro existente' : 'Cadastro inativo' }}</p>@endif @if(filled($linha['email'] ?? null))<p class="text-gray-600">{{ $linha['email'] }}</p>@endif @if(filled($linha['telefone'] ?? null))<p class="text-gray-600">{{ $linha['telefone'] }}</p>@endif</td>
                                <td class="p-2 align-top break-all">{{ $linha['documento'] ?: '—' }}</td>
                                <td class="p-2 align-top break-words {{ $linha['endereco_exigido'] && blank($linha['cep'] ?? null) ? 'text-red-700' : '' }}">{{ $linha['cep'] ?: '—' }}</td>
                                <td class="p-2 align-top break-words">
                                    <p>{{ ($linha['municipio'] ?? '') ?: '—' }} @if(filled($linha['uf'] ?? null)) / {{ $linha['uf'] }}@endif</p>
                                    <p class="{{ $linha['endereco_exigido'] && blank($linha['codigo_municipio_ibge'] ?? null) ? 'text-red-700' : 'text-gray-600' }}">{{ $linha['codigo_municipio_ibge'] ?: 'IBGE pendente' }}</p>
                                    @if($linha['aviso_endereco'] !== '')<p class="mt-1 {{ $linha['endereco_exigido'] ? 'text-amber-800' : 'text-gray-600' }}">{{ $linha['aviso_endereco'] }}</p>@endif
                                    @if(($e['origem'] ?? '') === 'NFS-e')<p class="text-blue-700 mt-1">Endereço via NFS-e</p>@endif
                                    @if(filled($e['aviso'] ?? null) && !$linha['existente'])<p class="text-red-700 mt-1">{{ $e['aviso'] }}</p>@endif
                                </td>
                                @foreach(['bairro','logradouro','numero','complemento'] as $campo)
                                    <td class="p-2 align-top break-words {{ $linha['endereco_exigido'] && $campo !== 'complemento' && blank($linha[$campo] ?? null) ? 'text-red-700' : '' }}">{{ ($linha[$campo] ?? '') ?: '—' }}</td>
                                @endforeach
                                <td class="p-2 align-top break-words"><strong>{{ $linha['servico'] ?: '—' }}</strong><p class="text-gray-600">{{ $linha['descricao'] }}</p></td>
                                <td class="p-2 align-top text-right break-words">{{ $linha['valor_formatado'] ?? ($linha['valor'] ?: '—') }}</td>
                                <td class="p-2 align-top">
                                    <button type="button" wire:click="editarLinha({{ $numero }})" wire:loading.attr="disabled" @disabled($buscaNfseAtiva) class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m15 5 4 4M4 20l4-1 13-13-4-4L4 15Z"/></svg>Editar</button>
                                    @if(isset($ajustes[$numero]) || ($e['origem'] ?? '') === 'ajuste manual')<button type="button" wire:click="desfazerLinha({{ $numero }})" wire:loading.attr="disabled" @disabled($buscaNfseAtiva) class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-red-300 bg-white text-red-700 hover:bg-red-50 focus-visible:ring-red-500"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m9 5-6 6 6 6M3 11h10a7 7 0 0 1 7 7"/></svg>Desfazer</button>@endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @endif
            <p class="mt-2 text-xs text-gray-600">{{ $revisaoCadastral ? 'Somente campos vazios do cadastro são preenchidos. Divergências devem ser conferidas individualmente; nenhuma nota é modificada.' : 'Endereços de tomadores existentes não são sobrescritos. Para completar um cadastro incompleto, abra Editar, localize e confirme o endereço. Para novos tomadores, confira os campos reconhecidos. Complemento é opcional.' }}</p>
            @if($linhaEdicao !== null)
                <x-nfse.modal-edicao :titulo="($revisaoCadastral ? 'Corrigir endereço da linha ' : 'Editar linha ').$linhaEdicao" identificador="nfse-editor-{{ $linhaEdicao }}" fechar="fecharEdicao" :confirmar="true">
                    <form id="nfse-form-linha-{{ $linhaEdicao }}" wire:submit="salvarEdicao($event.target.elements.namedItem('confirmarEndereco').checked)" class="space-y-3">
                    <div wire:key="nfse-erros-editor-{{ $linhaEdicao }}">
                        @if($errors->any())
                            <div role="alert" class="border border-red-300 rounded-md bg-red-50 p-3 text-sm text-red-700">
                                @foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach
                            </div>
                        @endif
                    </div>
                    @if($revisaoCadastral)
                        <p class="text-sm text-gray-600">Tomador: {{ $gradeFiscal[$linhaEdicao]['nome'] ?? '' }} · {{ $gradeFiscal[$linhaEdicao]['documento'] ?? '' }}</p>
                        <p class="text-sm">Endereço original: {{ ($enderecosOriginais[$linhaEdicao] ?? '') ?: 'Não informado na planilha' }}</p>
                    @else
                        <p class="text-sm text-gray-600">Para corrigir o valor do serviço, use {{ match ($config['formato_valor']) { 'br' => '1.234,56', 'decimal' => '1234.56', default => '1.234,56 ou 1234.56' } }}.</p>
                    @endif
                    @include('livewire.partials.preencher-cadastro-ia', ['somenteEndereco' => $revisaoCadastral])
                    <h5 class="font-medium text-sm">Endereço fiscal reconhecido</h5>
                    <div class="grid grid-cols-1 md:grid-cols-4 gap-3" x-on:input="$wire.$set('confirmarEndereco', false, false)">
                        @foreach(['cep'=>'CEP','municipio'=>'Município','uf'=>'UF','codigo_municipio_ibge'=>'Município (IBGE)','bairro'=>'Bairro','logradouro'=>'Logradouro','numero'=>'Número','complemento'=>'Complemento'] as $campo=>$rotulo)
                            @if($campo === 'codigo_municipio_ibge')
                                <div class="block text-sm" wire:key="import-municipio-{{ $linhaEdicao }}-{{ $revisaoCadastroIa }}">
                                    <livewire:nfse.seletor-municipio wire:model="edicaoEndereco.codigo_municipio_ibge" rotulo="Município (IBGE)" :key="'import-municipio-'.$linhaEdicao.'-'.$revisaoCadastroIa" />
                                </div>
                            @else
                            <label class="block text-sm">{{ $rotulo }}
                                <input type="text" wire:model="edicaoEndereco.{{ $campo }}" maxlength="{{ $campo === 'cep' ? 9 : ($campo === 'uf' ? 2 : 255) }}" class="block w-full rounded-md border-gray-300 text-sm">
                            </label>
                            @endif
                        @endforeach
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
<button type="button" wire:click="consultarCepEdicao" wire:loading.attr="disabled" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><circle cx="10.5" cy="10.5" r="6.5"/><path d="m16 16 5 5"/></svg>Consultar CEP e preencher endereço</button>
                    <button type="button" wire:click="localizarCepEdicao" wire:loading.attr="disabled" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg>Localizar CEP, cidade e UF pelo endereço</button>
                    </div>
                    <p wire:loading wire:target="localizarCepEdicao" class="text-sm text-gray-600">Pesquisando endereços e possíveis municípios...</p>
                    @if($opcoesCepEdicao)
                        <div class="border rounded-md bg-white p-3 space-y-2">
                            <p class="font-medium text-sm">Selecione o endereço correto. Confira município, UF, bairro, trecho e número do imóvel.</p>
                            @foreach($opcoesCepEdicao as $opcao)
                                <button type="button" wire:key="cep-opcao-{{ $opcao['cep'] }}" wire:click="escolherCepEdicao('{{ $opcao['cep'] }}')" class="block w-full text-left p-2 border-b text-sm text-blue-700">
                                    {{ substr($opcao['cep'],0,5).'-'.substr($opcao['cep'],5) }} — {{ $opcao['logradouro'] }} · {{ $opcao['bairro'] }} · {{ $opcao['municipio'] }}/{{ $opcao['uf'] }}
                                    @if(filled($opcao['fonte'] ?? null))<span class="text-gray-600"> — {{ $opcao['fonte'] }} (confirmado no ViaCEP)</span>@endif
                                    @if(filled($opcao['trecho']))<span class="text-gray-600"> — {{ $opcao['trecho'] }}</span>@endif
                                </button>
                            @endforeach
                        </div>
                    @endif
                    @if(filled($enderecos[$linhaEdicao]['aviso'] ?? null))
                        <p class="text-sm text-red-700">{{ $enderecos[$linhaEdicao]['aviso'] }}</p>
                    @endif
                    <label class="flex items-center gap-2 text-sm"><input type="checkbox" name="confirmarEndereco" wire:model="confirmarEndereco"> Conferi o CEP, município/UF e código IBGE do endereço corrigido.</label>
                    @if(!$revisaoCadastral && ($gradeFiscal[$linhaEdicao]['existente'] ?? false) && (blank($gradeFiscal[$linhaEdicao]['cep'] ?? null) || blank($gradeFiscal[$linhaEdicao]['codigo_municipio_ibge'] ?? null) || blank($gradeFiscal[$linhaEdicao]['uf'] ?? null)))
                        <button type="button" wire:click="completarCadastroTomador($event.target.closest('form').elements.namedItem('confirmarEndereco').checked)" wire:confirm="Completar os campos vazios do endereço no cadastro deste tomador? Nenhum dado preenchido será sobrescrito." wire:loading.attr="disabled" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20 10c0 5-8 11-8 11S4 15 4 10a8 8 0 0 1 16 0Z"/><circle cx="12" cy="10" r="2.5"/></svg>Completar endereço no cadastro do tomador</button>
                    @endif
                    @unless($revisaoCadastral)
                    <details class="border rounded-md bg-white p-3" open>
                        <summary class="font-medium text-sm cursor-pointer">Dados originais da planilha (nome, documento, valor e demais colunas)</summary>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mt-3">
                        @foreach($colunas as $indice=>$coluna)
                            <label class="block text-sm">{{ $coluna }}
                                <textarea wire:model="edicao.{{ $indice }}" rows="{{ mb_strlen((string)($edicao[$indice] ?? '')) > 100 ? 3 : 1 }}" maxlength="8000" class="block w-full rounded-md border-gray-300 text-sm"></textarea>
                            </label>
                        @endforeach
                        </div>
                    </details>
                    @endunless
                    </form>
                    <x-slot:rodape>
                        <button type="button" x-on:click="$refs.fecharModal.click()" wire:loading.attr="disabled" class="border border-gray-300 bg-white rounded-md px-4 py-2 text-sm">Cancelar edição</button>
                        <button type="submit" form="nfse-form-linha-{{ $linhaEdicao }}" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-md disabled:opacity-50">{{ $revisaoCadastral ? 'Salvar endereço do tomador' : 'Salvar ajustes' }}</button>
                    </x-slot:rodape>
                </x-nfse.modal-edicao>
            @endif
        </section>
        @if(!$revisaoCadastral && !$layoutId)
            <label class="block text-sm max-w-sm">Salvar layout como
                <input type="text" wire:model="nomeLayout" maxlength="120" class="w-full rounded-md border-gray-300">
            </label>
        @endif
        @if(!$revisaoCadastral && $previa)
            <section class="border border-gray-200 rounded-lg p-4">
                <h3 class="font-bold text-gray-800">Conferência para gerar rascunhos</h3>
                @if($reprocessamentoId !== null)<p class="text-sm mt-2">{{ $previa['ja_geradas'] ?? 0 }} linhas já aproveitadas foram excluídas desta conferência.</p>@endif
                <div class="grid grid-cols-1 md:grid-cols-3 gap-3 mt-3">
                    <div class="bg-gray-50 p-3 rounded-md">Aptas: <strong>{{ $previa['aptas'] }}</strong></div>
                    <div class="bg-gray-50 p-3 rounded-md">Pendentes: <strong>{{ $previa['pendentes'] }}</strong></div>
                    <div class="bg-gray-50 p-3 rounded-md">Total apto: <strong>R$ {{ \App\Services\Nfse\ImportacaoPlanilha::formatarValorBr($previa['total']) }}</strong></div>
                </div>
                <div class="border border-gray-200 rounded-lg p-4 mt-3">
                    <h3 class="font-bold text-gray-800">Conferência dos tomadores</h3>
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-3 mt-3">
                        <div class="bg-gray-50 p-3 rounded-md">Tomadores distintos: <strong>{{ $previa['total_tomadores'] }}</strong></div>
                        <div class="bg-gray-50 p-3 rounded-md">Já cadastrados: <strong>{{ $previa['tomadores_existentes'] }}</strong></div>
                        <div class="bg-gray-50 p-3 rounded-md">Novos: <strong>{{ $previa['novos_tomadores'] }}</strong></div>
                        <div class="bg-gray-50 p-3 rounded-md">Com pendências: <strong>{{ $previa['tomadores_pendentes'] }}</strong></div>
                    </div>
                    <p class="mt-3 text-sm">Os novos tomadores válidos serão cadastrados mesmo que suas notas tenham pendências.</p>
                    <button type="button" wire:click="cadastrarTomadores" wire:confirm="Cadastrar os novos tomadores válidos? Nenhuma nota será gerada." wire:loading.attr="disabled" @disabled(!$previa['novos_tomadores'] || $linhaEdicao !== null) class="mt-3 px-4 py-2 rounded-md bg-blue-600 text-white disabled:opacity-50">Cadastrar todos os tomadores válidos ({{ $previa['novos_tomadores'] }})</button>
                </div>
                @if(collect($previa['linhas'])->sum('formulas'))<p class="mt-2 text-sm text-amber-900">Há fórmulas em campos mapeados. Foram utilizados os valores salvos, sem executar fórmulas.</p>@endif
                <div class="overflow-auto max-h-[32rem] mt-3">
                    <table class="min-w-full divide-y divide-gray-200 text-sm"><thead class="sticky top-0 bg-gray-100"><tr><th class="text-left p-2">Linha</th><th class="text-left p-2">Tomador</th><th class="text-left p-2">Serviço / descrição</th><th class="text-right p-2">Valor</th><th class="text-left p-2">Situação</th><th></th></tr></thead><tbody>
                        @foreach($previa['linhas'] as $linha)
                            <tr wire:key="previa-{{ $linha['linha'] }}" class="border-b"><td class="p-2">{{ $linha['linha'] }}</td><td class="p-2">{{ $linha['tomador'] }}<p class="text-gray-600">{{ match($linha['situacao_tomador']) { 'novo' => 'Novo tomador', 'existente' => 'Já cadastrado', default => 'Pendência cadastral' } }}</p>@if($linha['erro_tomador'])<p class="text-red-700">{{ $linha['erro_tomador'] }}</p>@endif @php($cad = $linha['cadastro_efetivo'] ?? [])
                            @if(filled($cad['logradouro'] ?? null))<p class="text-gray-600">{{ $cad['logradouro'] }}, {{ $cad['numero'] ?? '' }} · {{ $cad['bairro'] ?? '' }} · {{ $cad['cep'] ?? '' }} · {{ $cad['uf'] ?? '' }} (IBGE {{ $cad['codigo_municipio_ibge'] ?? '—' }})</p>@endif</td><td class="p-2">{{ $linha['servico'] }}<p class="text-gray-600">{{ $linha['descricao'] }}</p></td><td class="p-2 text-right">{{ $linha['valor_formatado'] ?? $linha['valor'] }}</td><td class="p-2 {{ $linha['erro'] ? 'text-red-700' : 'text-gray-800' }}">{{ $linha['erro'] ?? 'Apta para rascunho' }}@if($linha['ajustada'])<p class="text-blue-700">Ajustada</p>@endif</td><td class="p-2"><button wire:loading.attr="disabled" type="button" wire:click="editarLinha({{ $linha['linha'] }})" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m15 5 4 4M4 20l4-1 13-13-4-4L4 15Z"/></svg>Editar</button></td></tr>
                        @endforeach
                    </tbody></table>
                </div>
                <p class="text-sm text-gray-600 mt-3">Ao confirmar, os tomadores válidos serão cadastrados e apenas as notas aptas serão geradas. As pendências ficam no histórico.</p>
            </section>
        @endif
    @endif
    @if($arquivo || $reprocessamentoId !== null)
        <div class="flex flex-wrap justify-end items-center gap-3 border-t pt-4">
            <span wire:loading class="text-sm text-gray-600" role="status">Processando...</span>
            @if($revisaoCadastral)
                <button type="button" wire:click="cancelar" @disabled($buscaNfseAtiva) class="border border-gray-300 rounded-md px-4 py-2 disabled:opacity-50">Encerrar revisão</button>
                <button type="button" wire:click="salvarEnderecosRevisao" wire:confirm="Salvar apenas os campos de endereço vazios dos tomadores com proposta válida? Nenhuma nota será gerada ou alterada." wire:loading.attr="disabled" @disabled($buscaNfseAtiva || $linhaEdicao !== null || !$quantidadeEnderecosAptos || count($enderecosProcessados)<count($enderecos)) class="bg-blue-600 text-white px-4 py-2 rounded-md disabled:opacity-50">Salvar endereços dos tomadores ({{ $quantidadeEnderecosAptos }})</button>
            @else
            <button type="button" wire:click="cancelar" wire:confirm="Descartar a planilha e os ajustes desta importação?" @disabled($buscaNfseAtiva) class="border border-gray-300 rounded-md px-4 py-2 disabled:opacity-50">Cancelar</button>
            <button type="button" wire:click="conferir" wire:loading.attr="disabled" @disabled($buscaNfseAtiva || !$colunas || $linhaEdicao !== null || count($enderecosProcessados)<count($enderecos)) class="px-4 py-2 rounded-md disabled:opacity-50 {{ $previa ? 'border border-gray-300 text-blue-700' : 'bg-blue-600 text-white' }}">Conferir dados</button>
            @if($previa)
                <button type="button" wire:click="importar" wire:confirm="Confirmar os cadastros novos e gerar os rascunhos aptos? Nenhuma nota será transmitida." wire:loading.attr="disabled" @disabled(($reprocessamentoId === null && !$previa['aptas'] && !$previa['novos_tomadores']) || $linhaEdicao !== null) class="bg-blue-600 text-white px-4 py-2 rounded-md disabled:opacity-50">{{ $reprocessamentoId !== null ? 'Confirmar reprocessamento' : 'Confirmar importação' }} ({{ $previa['aptas'] }} rascunhos)</button>
            @endif
            @endif
        </div>
    @endif
    <h3 class="font-bold text-gray-800 mt-6">Últimas importações</h3>
    <div class="overflow-x-auto mt-3"><table class="min-w-full divide-y divide-gray-200 text-sm"><thead><tr><th class="text-left p-3">Arquivo</th><th class="text-left p-3">Competência</th><th class="text-left p-3">Data da importação</th><th class="text-right p-3">Geradas</th><th class="text-right p-3">Pendentes</th><th class="text-left p-3">Ação</th></tr></thead><tbody>
        @forelse($historico as $item)<tr wire:key="historico-{{ $item->id }}"><td class="p-3">{{ $item->arquivo_original }}</td><td class="p-3">{{ $item->competencia->format('m/Y') }}</td><td class="p-3 whitespace-nowrap">{{ $item->created_at?->format('d/m/Y') ?? '—' }}</td><td class="p-3 text-right">{{ $item->quantidade_gerada }}</td><td class="p-3 text-right">{{ $item->quantidade_pendente }}</td><td class="p-3"><div class="flex flex-wrap items-center gap-2"><button wire:loading.attr="disabled" type="button" wire:click="abrirHistorico({{ $item->id }})" class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>Conferência</button> @if(app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())<button type="button" wire:click="revisarPlanilha({{ $item->id }})" wire:loading.attr="disabled" @disabled($buscaNfseAtiva || $reprocessamentoId !== null || $arquivo) class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M3 15h18M9 3v18"/></svg>Revisar planilha</button>@endif @if($item->quantidade_pendente > 0)<button type="button" wire:click="reprocessarPendencias({{ $item->id }})" wire:confirm="Recuperar a planilha original e reprocessar somente as pendências? Os ajustes não salvos da tela serão descartados." wire:loading.attr="disabled" @disabled($reprocessamentoId !== null || $arquivo) class="inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed border-blue-600 bg-blue-600 text-white hover:bg-blue-700"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11a8 8 0 0 0-14-5L3 9m0-6v6h6M4 13a8 8 0 0 0 14 5l3-3m0 6v-6h-6"/></svg>Reprocessar pendências</button>@endif
        @if(app(\App\Services\Nfse\ImportacaoPlanilha::class)->podeExcluirImportacao())
            <button type="button" class="ie-list-action ie-list-action-danger" wire:click="excluirImportacao({{ $item->id }})" wire:confirm="Excluir definitivamente esta importação, suas notas locais e pendências? Os tomadores serão preservados. Se houver notas transmitidas ou em processamento, a exclusão será bloqueada." wire:loading.attr="disabled" @disabled($buscaNfseAtiva || $reprocessamentoId !== null || $arquivo)>Excluir</button>
        @endif
        </div></td></tr>
        @empty<tr><td colspan="6" class="p-3 text-gray-600">Nenhuma importação realizada.</td></tr>@endforelse
    </tbody></table></div>
    @if($detalhe)
        <div class="mt-4 border border-gray-200 rounded-md p-3"><div class="flex justify-between"><strong>{{ $detalhe->arquivo_original }}</strong><button type="button" wire:click="fecharHistorico" class="text-blue-600">Fechar</button></div>
        @foreach($detalhe->relatorio as $linha)<p class="text-sm mt-2">Linha {{ $linha['linha'] }} — {{ $linha['tomador'] }} — {{ $linha['valor_formatado'] ?? (isset($linha['dados']['valor']) ? \App\Services\Nfse\ImportacaoPlanilha::formatarValorBr($linha['dados']['valor']) : $linha['valor']) }} — {{ $linha['erro'] ?? 'Rascunho gerado' }} @if(!empty($linha['ajustes'])) · {{ count($linha['ajustes']) }} campo(s) ajustado(s) @endif @if(filled(data_get($linha,'endereco_revisao.origem'))) · Endereço: {{ data_get($linha,'endereco_revisao.origem') }} @endif @if(filled(data_get($linha,'cadastro.endereco_integral'))) — Endereço informado: {{ data_get($linha,'cadastro.endereco_integral') }} @endif</p>@endforeach
        </div>
    @endif
</div>
