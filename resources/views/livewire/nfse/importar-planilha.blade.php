<div class="mt-6 space-y-4">
    @if(count($enderecosProcessados) >= count($enderecos) || $linhaEdicao !== null)
        @include('livewire.nfse.partials.andamento-operacao', ['empresaProgresso'=>$empresaId, 'alvos'=>'arquivo,_finishUpload,detectarColunas,lerCabecalho,layoutId,config.aba,refazerMapeamentoIa,tentarNovamenteEnderecos,reprocessarPendencias,revisarPlanilha,salvarEnderecosRevisao,conferir,salvarEdicao,desfazerLinha,importar,localizarCepEdicao,consultarCepEdicao', 'titulo'=>'Processando planilha', 'inicial'=>'Recebendo e conferindo as informações', 'orientacao'=>'Aguarde. A planilha ficará disponível para conferência assim que esta etapa terminar.'])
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
            <p class="text-sm mt-2">Somente as linhas pendentes são exibidas. O arquivo, as colunas e a competência da importação original são mantidos.</p>
        </div>
    @else
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5 items-center">
        <div>
            <h2 class="text-2xl font-bold text-gray-800">Importar planilha de serviços</h2>
            <p class="text-sm text-gray-600 mt-2">Envie a planilha ou o PDF com a lista. O sistema reconhece as colunas e os endereços e mostra o que está pronto para virar nota. Nada é transmitido nesta etapa.</p>
            <label class="block text-sm mt-4 max-w-xs">Competência fiscal
                <input type="date" wire:model.live="competencia" class="w-full rounded-md border-gray-300">
            </label>
            @if($layouts->isNotEmpty())
                <details class="mt-3 text-sm" wire:ignore.self @if($layoutId) open @endif>
                    <summary class="cursor-pointer text-gray-700">Opções avançadas</summary>
                    <label class="block mt-2 max-w-sm">Colunas
                        <select wire:model.live="layoutId" wire:loading.attr="disabled" class="w-full rounded-md border-gray-300">
                            <option value="">Reconhecer automaticamente</option>
                            @foreach($layouts as $layout)<option value="{{ $layout->id }}">Iguais a "{{ $layout->nome }}" (versão {{ $layout->versao }})</option>@endforeach
                        </select>
                    </label>
                    <p class="text-xs text-gray-600 mt-1">Quando a planilha tem as mesmas colunas de uma importação anterior, o sistema reaproveita a escolha de colunas sozinho.</p>
                </details>
            @endif
        </div>
        <div wire:key="nfse-upload-{{ $empresaId }}-{{ $uploadVersao }}">
            <x-zona-upload input-id="nfse-planilha-{{ $empresaId }}-{{ $uploadVersao }}"
                accept=".csv,.xls,.xlsx,.pdf" formato="Excel ou CSV (até 200 linhas) ou PDF (até 60 linhas) · até 2 MB"
                :nome-arquivo="$arquivo instanceof \Illuminate\Http\UploadedFile ? $arquivo->getClientOriginalName() : null"
                wire:model="arquivo" />
            <p wire:loading wire:target="arquivo,detectarColunas,lerCabecalho,layoutId,config.aba" class="mt-2 text-sm text-blue-700" role="status">Reconhecendo a estrutura da planilha...</p>
        </div>
    </div>
    @endif
    @if(session('nfse_importacao_mensagem') && ! $errors->any())
        <p role="status" class="bg-gray-50 p-3 rounded-md">{{ session('nfse_importacao_mensagem') }}</p>
    @endif
    @if($linhaEdicao === null && $emissao === [] && $errors->any())
        <div role="alert" class="border border-red-300 rounded-md bg-red-50 p-3 text-red-700">
            @foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach
        </div>
    @endif
    @if(($arquivo || $reprocessamentoId !== null) && !$revisaoCadastral && ! $colunas && $tipoArquivo !== 'pdf')
        {{-- A leitura automática falhou: os ajustes de leitura ficam à vista para o usuário tentar de novo. --}}
        <div class="border border-gray-200 bg-gray-50 rounded-lg p-3" wire:key="nfse-leitura-{{ $uploadVersao }}">
            <strong class="text-sm text-gray-800">Não foi possível reconhecer as colunas automaticamente</strong>
            <p class="text-sm text-gray-600 mt-1">Informe em qual linha está o cabeçalho{{ $tipoArquivo === 'csv' ? ' e o separador' : '' }} e leia a planilha de novo.</p>
            @include('livewire.nfse.partials.planilha-ajustes-leitura')
        </div>
    @endif
    @if($colunas)
        @unless($revisaoCadastral)
        @php
            $nomeColuna = fn ($campo) => filled($config[$campo] ?? null) ? ($colunas[(int) $config[$campo]] ?? '—') : null;
            $servicoFixo = filled($config['servico_fixo'] ?? null) ? $servicos->firstWhere('codigo', $config['servico_fixo']) : null;
            $nomeFaltando = !filled($config['coluna_nome'] ?? null) && $config['identificacao'] === 'documento' && $reprocessamentoId === null;
            $mapeamentoCompleto = filled($config['coluna_tomador'] ?? null) && filled($config['coluna_valor'] ?? null)
                && (filled($config['coluna_servico'] ?? null) || $servicoFixo) && ! $nomeFaltando;
            $layoutAtual = $layoutId ? $layouts->firstWhere('id', $layoutId) : null;
            $resumoColunas = array_filter([
                'Cliente' => $nomeColuna('coluna_nome'), ($config['identificacao'] === 'codigo_externo' ? 'Código do cliente' : 'CPF/CNPJ') => $nomeColuna('coluna_tomador'),
                'Endereço' => $nomeColuna('coluna_endereco'), 'Valor' => $nomeColuna('coluna_valor'),
                'Serviço' => $nomeColuna('coluna_servico') ?? ($servicoFixo ? $servicoFixo->nome : null), 'Descrição' => $nomeColuna('coluna_descricao'),
            ]);
        @endphp
        <section class="border border-gray-200 rounded-lg p-4">
            <div class="flex flex-wrap justify-between items-center gap-2">
                <h3 class="font-semibold text-gray-800">Colunas da planilha</h3>
                <span class="text-sm text-gray-600">{{ $abas[$config['aba']] ?? '' }}{{ count($abas) ? ' · ' : '' }}{{ count($amostra) }} linhas @if($ajustes)· <span class="text-blue-800">{{ count($ajustes) }} ajustadas</span>@endif</span>
            </div>
            @if($avisoMapeamento)<p class="text-sm text-amber-900 mt-2">{{ $avisoMapeamento }}</p>@endif
            @if($mapeamentoCompleto && ! $mapeamentoAberto)
                <dl class="mt-3 flex flex-wrap gap-x-6 gap-y-2 text-sm">
                    @foreach($resumoColunas as $rotulo => $coluna)
                        <div><dt class="text-xs text-gray-500">{{ $rotulo }}</dt><dd class="font-medium text-gray-900">{{ $coluna }}</dd></div>
                    @endforeach
                </dl>
                <div class="mt-3 flex flex-wrap items-center gap-3 text-sm">
                    @if($layoutAtual)<span class="text-gray-600">Mesmas colunas da planilha "{{ $layoutAtual->nome }}" importada antes.</span>@endif
                    @if($reprocessamentoId === null)
                        <button type="button" wire:click="abrirMapeamento" wire:loading.attr="disabled" @disabled($linhaEdicao !== null || $buscaNfseAtiva) class="text-blue-700 font-medium">Alterar colunas</button>
                    @endif
                </div>
                @if($ajustes)<p class="text-xs text-gray-600 mt-2">Trocar o arquivo, a aba ou as colunas descarta os ajustes feitos nas linhas.</p>@endif
            @else
                <p class="text-sm text-gray-600 mt-1">{{ $mapeamentoCompleto ? 'Escolha a coluna da planilha que corresponde a cada informação.' : 'Escolha as colunas que faltam para continuar.' }}</p>
                @if($layoutAtual)
                    <p class="text-sm mt-2">Mesmas colunas da planilha "{{ $layoutAtual->nome }}" importada antes. @if($reprocessamentoId === null)<button type="button" wire:click="abrirMapeamento" class="text-blue-700 font-medium">Alterar colunas</button>@endif</p>
                @endif
                <fieldset @disabled($layoutId) class="mt-4">
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-3">
                        @foreach(['coluna_nome'=>'Nome / razão social do cliente','coluna_tomador'=>'CPF/CNPJ ou código do cliente','coluna_endereco'=>'Endereço completo','coluna_valor'=>'Valor do serviço','coluna_servico'=>'Código do serviço (opcional)','coluna_descricao'=>'Descrição (opcional)'] as $campo=>$rotulo)
                            @php
                                $nomePendente = $campo === 'coluna_nome' && $nomeFaltando;
                                $faltando = $nomePendente || (!filled($config[$campo] ?? null) && in_array($campo, ['coluna_tomador','coluna_valor'], true));
                            @endphp
                            <label @class(['flex flex-col sm:flex-row sm:items-center gap-2 border rounded-md p-2 text-sm', 'border-red-300 bg-red-50 text-red-700' => $faltando, 'border-gray-200 bg-gray-50' => !$faltando]) wire:key="mapa-{{ $campo }}">
                                <span class="flex-1 font-medium">
                                    {{ $rotulo }}
                                    @if($nomePendente)
                                        <span id="mapa-orientacao-nome" class="block text-xs">{{ $layoutId ? 'Ajuste o mapeamento para escolher a coluna do nome.' : 'Selecione a coluna do nome para cadastrar novos tomadores.' }}</span>
                                    @endif
                                </span>
                                <span class="hidden sm:inline text-gray-500" aria-hidden="true">←</span>
                                <select wire:model.live="config.{{ $campo }}" @class(['w-full sm:w-1/2 rounded-md text-sm', 'border-red-300' => $faltando, 'border-gray-300' => !$faltando]) @if($nomePendente) aria-describedby="mapa-orientacao-nome" @endif>
                                    <option value="">{{ $faltando ? 'Selecione a coluna' : 'Não usar' }}</option>@foreach($colunas as $indice=>$coluna)<option value="{{ $indice }}">{{ $coluna }}</option>@endforeach
                                </select>
                            </label>
                        @endforeach
                    </div>
                    @if(!filled($config['coluna_servico'] ?? null))
                        <label @class(['block text-sm mt-3', 'text-red-700' => ! $servicoFixo])>Serviço para as notas
                            <select wire:model.live="config.servico_fixo" @class(['w-full rounded-md', 'border-red-300' => ! $servicoFixo, 'border-gray-300' => $servicoFixo])>
                                <option value="">Selecione o serviço</option>@foreach($servicos as $servico)<option value="{{ $servico->codigo }}">{{ $servico->nome }} — {{ $servico->codigo }}</option>@endforeach
                            </select>
                        </label>
                    @endif
                </fieldset>
                @if($mapeamentoCompleto && $mapeamentoAberto)
                    <button type="button" wire:click="$set('mapeamentoAberto', false)" class="mt-3 text-sm text-blue-700 font-medium">Concluir</button>
                @endif
            @endif
            <details class="mt-4 border-t pt-3" wire:key="nfse-avancado-{{ $uploadVersao }}" wire:ignore.self>
                <summary class="cursor-pointer text-sm font-medium text-gray-700">Opções avançadas</summary>
                <div class="mt-3 space-y-4">
                    @if(count($abas) > 1 && !$layoutId && $reprocessamentoId === null)
                        <label class="block text-sm max-w-sm">Aba da planilha
                            <select wire:model.live="config.aba" wire:loading.attr="disabled" class="w-full rounded-md border-gray-300">
                                @foreach($abas as $indice=>$nome)<option value="{{ $indice }}">{{ $nome }}</option>@endforeach
                            </select>
                        </label>
                    @endif
                    @if(!$layoutId)
                        <div>
                            <p class="text-sm font-medium text-gray-800">Leitura da planilha</p>
                            @include('livewire.nfse.partials.planilha-ajustes-leitura')
                        </div>
                        <div class="flex flex-wrap items-center gap-3">
                            <button type="button" wire:click="refazerMapeamentoIa" wire:confirm="Pedir à IA uma nova sugestão de colunas? As escolhas atuais podem mudar; confira as colunas em seguida." data-confirm-rotulo="Sugerir colunas" wire:loading.attr="disabled" @disabled($linhaEdicao !== null) class="text-sm text-blue-700">Sugerir colunas novamente com IA</button>
                            <p wire:loading wire:target="refazerMapeamentoIa" role="status" class="text-sm text-blue-700">Analisando as primeiras linhas da planilha...</p>
                        </div>
                    @endif
                    <fieldset @disabled($layoutId) class="grid grid-cols-1 md:grid-cols-3 gap-3">
                        <label class="block text-sm">Identificar cliente por
                            <select wire:model.live="config.identificacao" class="w-full rounded-md border-gray-300"><option value="documento">CPF/CNPJ</option><option value="codigo_externo">Código externo cadastrado</option></select>
                        </label>
                        <label class="block text-sm">Formato dos valores
                            <select wire:model.live="config.formato_valor" class="w-full rounded-md border-gray-300"><option value="auto">Automático (R$ 1.234,56 ou 1234.56)</option><option value="br">Brasileiro (1.234,56)</option><option value="decimal">Decimal (1234.56)</option></select>
                        </label>
                        @foreach(['coluna_cep'=>'CEP','coluna_logradouro'=>'Logradouro','coluna_numero'=>'Número','coluna_bairro'=>'Bairro','coluna_complemento'=>'Complemento','coluna_municipio'=>'Código IBGE do município','coluna_cidade'=>'Município (nome)','coluna_uf'=>'UF','coluna_email'=>'E-mail','coluna_telefone'=>'Telefone'] as $campo=>$rotulo)
                            <label class="block text-sm" wire:key="mapa-{{ $campo }}">Coluna de {{ mb_strtolower($rotulo) === 'uf' ? 'UF' : $rotulo }}<select wire:model.live="config.{{ $campo }}" class="w-full rounded-md border-gray-300"><option value="">Não usar</option>@foreach($colunas as $indice=>$coluna)<option value="{{ $indice }}">{{ $coluna }}</option>@endforeach</select></label>
                        @endforeach
                    </fieldset>
                    <p class="text-xs text-gray-600">Quando o endereço estiver todo em uma coluna, o sistema separa CEP, rua, número e bairro sozinho. Colunas específicas de endereço têm preferência.</p>
                </div>
            </details>
        </section>
        @endunless
        <section class="border border-gray-200 rounded-lg p-4">
            <div class="flex flex-wrap justify-between items-center gap-2">
                <h3 class="font-semibold text-gray-800">{{ $revisaoCadastral ? 'Conferência de endereços dos tomadores' : 'Conferência da planilha' }}</h3>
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
                @php
                    $situacoesPrevia = collect($previa['linhas'] ?? [])->keyBy('linha');
                    $aguardandoEnderecos = count($enderecosProcessados) < count($enderecos);
                    $comPendencia = $previa ? collect($gradeFiscal)->keys()->filter(fn ($n) => filled($situacoesPrevia->get($n)['erro'] ?? 'sem conferência'))->count() : 0;
                @endphp
                <p class="text-sm text-gray-600 mt-1">Confira a situação de cada linha. Use Editar para corrigir as que têm pendência. O arquivo original permanece intacto.</p>
                @if($previa)
                    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mt-3 text-sm">
                        <div class="bg-green-50 text-green-900 p-3 rounded-md">Prontas para gerar nota<strong class="block text-lg tabular-nums">{{ $previa['aptas'] }}</strong></div>
                        <div class="{{ $previa['pendentes'] ? 'bg-amber-50 text-amber-900' : 'bg-gray-50' }} p-3 rounded-md">Com pendência<strong class="block text-lg tabular-nums">{{ $previa['pendentes'] }}</strong></div>
                        <div class="bg-gray-50 p-3 rounded-md">Valor das notas prontas<strong class="block text-lg tabular-nums">R$ {{ \App\Services\Nfse\ImportacaoPlanilha::formatarValorBr($previa['total']) }}</strong></div>
                        <div class="bg-gray-50 p-3 rounded-md">Clientes novos<strong class="block text-lg tabular-nums">{{ $previa['novos_tomadores'] }}</strong></div>
                    </div>
                    @if($reprocessamentoId !== null)<p class="text-sm mt-2">{{ $previa['ja_geradas'] ?? 0 }} linhas que já geraram nota não aparecem aqui.</p>@endif
                    @if(collect($previa['linhas'])->sum('formulas'))<p class="mt-2 text-sm text-amber-900">Há fórmulas em campos mapeados. Foram utilizados os valores salvos, sem executar fórmulas.</p>@endif
                @elseif($erroConferencia !== '')
                    <p role="alert" class="mt-3 rounded-md border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{{ $erroConferencia }}</p>
                @elseif($aguardandoEnderecos)
                    <p role="status" class="mt-3 text-sm text-gray-600">A situação de cada linha aparece quando o reconhecimento dos endereços terminar.</p>
                @endif
                @if($previa && $comPendencia > 0)
                    <label class="mt-3 flex items-center gap-2 text-sm">Exibir
                        <select wire:model.live="filtroGrade" class="rounded-md border-gray-300 text-sm">
                            <option value="todas">Todas as linhas ({{ count($gradeFiscal) }})</option>
                            <option value="pendencias">Somente com pendência ({{ $comPendencia }})</option>
                        </select>
                    </label>
                @endif
            @endif
            @if($ignoradas)<p class="text-sm text-gray-600 mt-2">Linhas de total ignoradas: {{ implode(', ', $ignoradas) }}.</p>@endif
            @if($enderecos && count($enderecosProcessados) < count($enderecos))
                @php $percentualEnderecos = (int) floor(count($enderecosProcessados) * 100 / max(1, count($enderecos))); @endphp
                {{-- O reconhecimento continua sozinho, em lotes, enquanto nenhuma linha está em edição. --}}
                <div @if($linhaEdicao === null) wire:poll.8s="completarEnderecos" @endif class="mt-3 rounded-md border border-blue-200 bg-blue-50 p-3 text-sm text-blue-900" role="status">
                    <div class="flex flex-wrap justify-between gap-2">
                        <span>Reconhecendo os endereços dos clientes</span>
                        <span class="tabular-nums">{{ count($enderecosProcessados) }} de {{ count($enderecos) }}</span>
                    </div>
                    <div class="mt-2 h-1.5 rounded-full bg-blue-100" aria-hidden="true"><div class="h-1.5 rounded-full bg-blue-600" style="width: {{ $percentualEnderecos }}%"></div></div>
                </div>
            @endif
            @if(app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa() && ($buscaNfseManual || $buscaNfseAtiva || $progressoEnderecos))
                <div class="mt-3" @if($buscaNfseAtiva) wire:poll.3s="atualizarProgressoEnderecos" @endif>
                    @if($buscaNfseManual && ! $buscaNfseAtiva && count($enderecosProcessados) >= count($enderecos))
                        <div class="flex flex-wrap items-center gap-3 rounded-md border border-gray-200 bg-gray-50 p-3 text-sm">
                            <span class="flex-1 text-gray-700">{{ $quantidadeBuscaNfse }} {{ $quantidadeBuscaNfse === 1 ? 'cliente está' : 'clientes estão' }} sem endereço completo. O sistema pode procurar o endereço em notas fiscais emitidas para {{ $quantidadeBuscaNfse === 1 ? 'ele' : 'eles' }}.
                                @unless($revisaoCadastral)<span class="block text-xs text-gray-500 mt-1">A procura não começou sozinha porque a fila de processamento está parada.</span>@endunless
                            </span>
                            <button type="button" wire:click="buscarEnderecosNfse" wire:loading.attr="disabled" @disabled($linhaEdicao !== null)
                                class="border border-blue-600 text-blue-700 bg-white px-3 py-2 rounded-md">Procurar endereços</button>
                        </div>
                    @endif
                    @if($progressoEnderecos)
                        @include('livewire.nfse.partials.modal-enderecos-nfse')
                    @endif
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
                                                @php $end = $linha[$campo]; @endphp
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
                <table class="w-full table-fixed min-w-[1150px] divide-y divide-gray-200 text-xs">
                    <colgroup>
                        <col style="width:3%"><col style="width:11%"><col style="width:8%"><col style="width:6%"><col style="width:10%"><col style="width:8%"><col style="width:10%"><col style="width:4%"><col style="width:7%"><col style="width:10%"><col style="width:6%"><col style="width:11%"><col style="width:6%">
                    </colgroup>
                    <thead class="sticky top-0 bg-gray-100 z-10">
                        <tr><th class="text-left p-2">Lin.</th><th class="text-left p-2">Cliente</th><th class="text-left p-2">CPF/CNPJ</th><th class="text-left p-2">CEP</th><th class="text-left p-2">Município / UF</th><th class="text-left p-2">Bairro</th><th class="text-left p-2">Logradouro</th><th class="text-left p-2">Nº</th><th class="text-left p-2">Complemento</th><th class="text-left p-2">Serviço / descrição</th><th class="text-right p-2">Valor</th><th class="text-left p-2">Situação</th><th class="text-left p-2">Ação</th></tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100">
                        @foreach($gradeFiscal as $numero=>$linha)
                            @php
                                $e = $enderecos[$numero] ?? [];
                                $situacaoLinha = $situacoesPrevia->get($numero);
                            @endphp
                            @continue($filtroGrade === 'pendencias' && $previa && $situacaoLinha && blank($situacaoLinha['erro']))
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
                                <td class="p-2 align-top break-words">
                                    @if(! $previa)
                                        <span class="text-gray-500">—</span>
                                    @elseif(! $situacaoLinha)
                                        <span class="text-gray-600">Não conferida</span>
                                    @elseif(filled($situacaoLinha['erro']))
                                        <span class="text-red-700">{{ $situacaoLinha['erro'] }}</span>
                                    @else
                                        <span class="font-medium text-green-700">Pronta</span>
                                        @if($situacaoLinha['situacao_tomador'] === 'novo')<p class="text-gray-600">Cliente novo, cadastrado ao gerar</p>@endif
                                    @endif
                                    @if($situacaoLinha && filled($situacaoLinha['erro_tomador']) && $situacaoLinha['erro_tomador'] !== $situacaoLinha['erro'])<p class="text-amber-800">{{ $situacaoLinha['erro_tomador'] }}</p>@endif
                                </td>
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
                    <form id="nfse-form-linha-{{ $linhaEdicao }}" wire:submit="salvarEdicao" class="space-y-3">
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
                        <p class="text-sm text-gray-600">Para corrigir nome, documento ou valor, abra <strong>Dados originais da planilha</strong> no fim desta janela. Valores no formato {{ match ($config['formato_valor']) { 'br' => '1.234,56', 'decimal' => '1234.56', default => '1.234,56 ou 1234.56' } }}.</p>
                    @endif
                    @include('livewire.partials.preencher-cadastro-ia', ['somenteEndereco' => $revisaoCadastral])
                    <h5 class="font-medium text-sm">Endereço fiscal reconhecido</h5>
                    <div class="grid grid-cols-1 md:grid-cols-4 gap-3">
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
                    <p class="text-sm text-gray-600">{{ $revisaoCadastral
                        ? 'Ao salvar, o endereço exibido é confirmado e gravado no cadastro do cliente.'
                        : 'Ao salvar, o endereço exibido é confirmado. Se o cliente já cadastrado estiver sem endereço, os campos vazios do cadastro são completados, sem apagar o que já existe.' }}</p>
                    @unless($revisaoCadastral)
                    <div>
                        <label class="block text-sm font-medium text-gray-800" for="nfse-edicao-descricao-{{ $linhaEdicao }}">Descrição do serviço na nota</label>
                        <textarea id="nfse-edicao-descricao-{{ $linhaEdicao }}" wire:model="edicaoDescricao" rows="3" maxlength="2000"
                            aria-describedby="nfse-edicao-descricao-ajuda-{{ $linhaEdicao }}" @error('edicaoDescricao') aria-invalid="true" @enderror
                            @class(['mt-1 block w-full rounded-md text-sm', 'border-red-300' => $errors->has('edicaoDescricao'), 'border-gray-300' => ! $errors->has('edicaoDescricao')])></textarea>
                        @error('edicaoDescricao')<p class="mt-1 text-sm text-red-700">{{ $message }}</p>@enderror
                        <p id="nfse-edicao-descricao-ajuda-{{ $linhaEdicao }}" class="mt-1 text-xs text-gray-600">Vale só para esta linha. Deixe em branco para usar a descrição padrão do serviço.</p>
                    </div>
                    <details class="border rounded-md bg-white p-3" wire:ignore.self>
                        <summary class="font-medium text-sm cursor-pointer">Dados originais da planilha (nome, documento, valor e demais colunas)</summary>
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mt-3">
                        @foreach($colunas as $indice=>$coluna)
                            {{-- A coluna de descrição é editada no campo "Descrição do serviço na nota". --}}
                            @continue(filled($config['coluna_descricao'] ?? null) && (int) $config['coluna_descricao'] === $indice)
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
                        <button type="submit" form="nfse-form-linha-{{ $linhaEdicao }}" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-md disabled:opacity-50">{{ $revisaoCadastral ? 'Salvar endereço do cliente' : 'Salvar' }}</button>
                    </x-slot:rodape>
                </x-nfse.modal-edicao>
            @endif
        </section>
    @endif
    @if($arquivo || $reprocessamentoId !== null)
        <div class="flex flex-wrap justify-end items-center gap-3 border-t pt-4">
            <span wire:loading class="text-sm text-gray-600" role="status">Processando...</span>
            @if($revisaoCadastral)
                <button type="button" wire:click="cancelar" @disabled($buscaNfseAtiva) class="border border-gray-300 rounded-md px-4 py-2 disabled:opacity-50">Encerrar revisão</button>
                <button type="button" wire:click="salvarEnderecosRevisao" wire:confirm="Salvar apenas os campos de endereço vazios dos tomadores com proposta válida? Nenhuma nota será gerada ou alterada." wire:loading.attr="disabled" @disabled($buscaNfseAtiva || $linhaEdicao !== null || !$quantidadeEnderecosAptos || count($enderecosProcessados)<count($enderecos)) class="bg-blue-600 text-white px-4 py-2 rounded-md disabled:opacity-50">Salvar endereços dos tomadores ({{ $quantidadeEnderecosAptos }})</button>
            @else
            <button type="button" wire:click="cancelar" wire:confirm="Descartar a planilha e os ajustes desta importação?" @disabled($buscaNfseAtiva) class="border border-gray-300 rounded-md px-4 py-2 disabled:opacity-50">Cancelar</button>
            @php
                $aptasGerar = (int) ($previa['aptas'] ?? 0);
                $novosGerar = (int) ($previa['novos_tomadores'] ?? 0);
                $pendentesGerar = (int) ($previa['pendentes'] ?? 0);
                $podeGerar = $previa && $linhaEdicao === null && ! $buscaNfseAtiva && ($reprocessamentoId !== null || $aptasGerar || $novosGerar);
                $mensagemGerar = ($aptasGerar
                        ? 'Gerar '.$aptasGerar.' '.($aptasGerar === 1 ? 'nota' : 'notas').' de '.\Carbon\CarbonImmutable::parse($competencia)->format('m/Y').', no total de R$ '.\App\Services\Nfse\ImportacaoPlanilha::formatarValorBr($previa['total'] ?? '0').'?'
                        : 'Salvar a planilha sem gerar notas?')
                    .($novosGerar ? ' '.$novosGerar.' '.($novosGerar === 1 ? 'cliente novo será cadastrado.' : 'clientes novos serão cadastrados.') : '')
                    .($pendentesGerar ? ' '.$pendentesGerar.' '.($pendentesGerar === 1 ? 'linha com pendência fica salva' : 'linhas com pendência ficam salvas').' para corrigir depois em Corrigir pendências.' : '')
                    .' Nenhuma nota é transmitida agora: a emissão é confirmada em seguida.';
                $rotuloGerar = $aptasGerar ? 'Gerar '.$aptasGerar.' '.($aptasGerar === 1 ? 'nota' : 'notas') : ($novosGerar ? 'Cadastrar '.$novosGerar.' '.($novosGerar === 1 ? 'cliente' : 'clientes') : 'Gerar notas');
            @endphp
            @if($previa && ! $podeGerar && $linhaEdicao === null && ! $buscaNfseAtiva)
                <span class="text-sm text-amber-800">Nenhuma linha está pronta. Corrija as pendências para gerar as notas.</span>
            @endif
            <button type="button" wire:click="importar" wire:confirm="{{ $mensagemGerar }}" data-confirm-titulo="{{ $aptasGerar ? 'Gerar notas' : 'Salvar planilha' }}" data-confirm-rotulo="{{ $rotuloGerar }}" wire:loading.attr="disabled" @disabled(! $podeGerar) class="bg-blue-600 text-white px-4 py-2 rounded-md disabled:opacity-50">{{ $rotuloGerar }}</button>
            @endif
        </div>
    @endif
    @php
        $moeda = fn ($valor) => 'R$ '.\App\Services\Nfse\ConferenciaNfse::formatarValor((string) $valor);
        $spinner = '<svg class="h-4 w-4 animate-spin" viewBox="0 0 24 24" fill="none" aria-hidden="true"><circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"/><path d="M22 12a10 10 0 0 0-10-10" stroke="currentColor" stroke-width="3" stroke-linecap="round"/></svg>';
        $iconeEnviar = '<svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="m22 2-7 20-4-9-9-4 20-7ZM22 2 11 13"/></svg>';
        $iconeVer = '<svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>';
        $iconeCorrigir = '<svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11a8 8 0 0 0-14-5L3 9m0-6v6h6M4 13a8 8 0 0 0 14 5l3-3m0 6v-6h-6"/></svg>';
        $botao = 'inline-flex items-center justify-center gap-1.5 whitespace-nowrap rounded-md border px-3 py-2 text-xs font-medium transition focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 disabled:opacity-50 disabled:cursor-not-allowed';
        $botaoSecundario = $botao.' border-gray-300 bg-white text-blue-700 hover:border-blue-400 hover:bg-blue-50';
        $botaoPrimario = $botao.' border-blue-600 bg-blue-600 text-white hover:bg-blue-700';
        $rotuloSituacao = fn (array $l) => match ($l['grupo']) {
            'emitir' => 'Pronta para emitir', 'andamento' => 'Em emissão', 'faturado' => 'Emitida',
            'fora' => $l['situacao'] === 'cancelada' ? 'Cancelada' : 'Descartada',
            default => $l['situacao'] === 'pendencia' ? 'Não gerou nota' : 'Precisa de atenção',
        };
        $corSituacao = ['emitir' => 'text-blue-800', 'andamento' => 'text-indigo-800', 'faturado' => 'text-emerald-700', 'atencao' => 'text-amber-800', 'fora' => 'text-gray-600'];
    @endphp
    <h3 class="font-bold text-gray-800 mt-6">Últimas importações</h3>
    <div class="overflow-x-auto mt-3"><table class="min-w-full divide-y divide-gray-200 text-sm"><thead><tr><th class="text-left p-3">Arquivo</th><th class="text-left p-3">Competência</th><th class="text-left p-3">Data da importação</th><th class="text-left p-3">Notas</th><th class="text-right p-3">Linhas com pendência</th><th class="text-left p-3">Ação</th></tr></thead><tbody>
        @forelse($historico as $item)
            @php $r = $resumos[$item->id] ?? ['notas' => 0, 'emitidas' => 0, 'rascunhos' => 0, 'em_lote' => 0]; @endphp
            <tr wire:key="historico-{{ $item->id }}">
                <td class="p-3 break-all">{{ $item->arquivo_original }}</td>
                <td class="p-3">{{ $item->competencia->format('m/Y') }}</td>
                <td class="p-3 whitespace-nowrap">{{ $item->created_at?->format('d/m/Y') ?? '—' }}</td>
                <td class="p-3">
                    <span class="font-medium tabular-nums">{{ $r['notas'] }}</span>
                    <p class="text-xs text-gray-600">{{ $r['emitidas'] }} {{ $r['emitidas'] === 1 ? 'emitida' : 'emitidas' }} · {{ $r['rascunhos'] }} a emitir @if($r['em_lote'] > 0)· {{ $r['em_lote'] }} em processamento @endif</p>
                </td>
                <td class="p-3 text-right tabular-nums">{{ $item->quantidade_pendente }}</td>
                <td class="p-3"><div class="flex flex-wrap items-center gap-2">
                    @if($podeEmitir && $r['rascunhos'] + $r['em_lote'] > 0)
                        <button type="button" wire:click="abrirEmissao({{ $item->id }})" wire:loading.attr="disabled" @disabled($linhaEdicao !== null) class="{{ $botaoPrimario }}">{!! $iconeEnviar !!}Emitir notas</button>
                    @endif
                    <button type="button" wire:click="abrirHistorico({{ $item->id }})" wire:loading.attr="disabled" class="{{ $botaoSecundario }}">{!! $iconeVer !!}Ver notas</button>
                    @if($item->quantidade_pendente > 0)
                        <button type="button" wire:click="reprocessarPendencias({{ $item->id }})" wire:confirm="Abrir as {{ $item->quantidade_pendente }} {{ $item->quantidade_pendente === 1 ? 'linha' : 'linhas' }} com pendência de {{ $item->arquivo_original }} para corrigir? As linhas que já geraram nota não são alteradas. Ajustes não salvos da planilha aberta na tela serão descartados." data-confirm-rotulo="Corrigir pendências" wire:loading.attr="disabled" @disabled($reprocessamentoId !== null || $arquivo) class="{{ $botaoSecundario }}">{!! $iconeCorrigir !!}Corrigir pendências</button>
                    @endif
                    @if(app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
                        <button type="button" wire:click="revisarPlanilha({{ $item->id }})" wire:loading.attr="disabled" @disabled($buscaNfseAtiva || $reprocessamentoId !== null || $arquivo) class="{{ $botaoSecundario }}"><svg aria-hidden="true" class="w-4 h-4 shrink-0 pointer-events-none" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M3 15h18M9 3v18"/></svg>Revisar planilha</button>
                    @endif
                    @if(app(\App\Services\Nfse\ImportacaoPlanilha::class)->podeExcluirImportacao())
                        <button type="button" class="ie-list-action ie-list-action-danger" wire:click="excluirImportacao({{ $item->id }})" wire:confirm="Excluir definitivamente a importação {{ $item->arquivo_original }}, suas notas locais e pendências? Os tomadores serão preservados. Se houver notas transmitidas ou em processamento, a exclusão será bloqueada." data-confirm-rotulo="Excluir importação" data-confirm-perigo wire:loading.attr="disabled" @disabled($buscaNfseAtiva || $reprocessamentoId !== null || $arquivo)>Excluir</button>
                    @endif
                </div></td>
            </tr>
        @empty<tr><td colspan="6" class="p-3 text-gray-600">Nenhuma importação realizada.</td></tr>@endforelse
    </tbody></table></div>
    @if($detalhe)
        <x-nfse.modal-edicao :titulo="'Notas da planilha '.$detalhe->arquivo_original" identificador="nfse-importacao-notas-{{ $detalhe->id }}" fechar="fecharHistorico" largura="max-w-3xl">
            @php $contagemLinhas = collect($linhasDetalhe)->countBy('grupo'); @endphp
            <p class="text-sm text-gray-600">Competência {{ $detalhe->competencia->format('m/Y') }} · {{ count($linhasDetalhe) }} linhas · {{ $contagemLinhas['faturado'] ?? 0 }} emitidas · {{ $contagemLinhas['emitir'] ?? 0 }} prontas para emitir · {{ $contagemLinhas['atencao'] ?? 0 }} precisam de atenção</p>
            <ul class="divide-y divide-gray-100 rounded-lg border border-gray-200 text-sm">
                @forelse($linhasDetalhe as $l)
                    <li wire:key="importacao-linha-{{ $detalhe->id }}-{{ $l['linha'] }}" class="flex flex-col gap-1 px-3 py-2 sm:flex-row sm:items-center sm:justify-between">
                        <span>
                            <span class="text-xs text-gray-500">Linha {{ $l['linha'] }}</span>
                            <span class="font-medium text-gray-900">{{ $l['tomador'] ?: '—' }}</span>
                            <span class="whitespace-nowrap tabular-nums text-gray-600">{{ $l['valor'] !== '' ? 'R$ '.$l['valor'] : '' }}</span>
                            <span class="block text-xs {{ $corSituacao[$l['grupo']] ?? 'text-gray-600' }}">{{ $rotuloSituacao($l) }}@if(filled($l['detalhe']) && $l['detalhe'] !== $rotuloSituacao($l)) · {{ $l['detalhe'] }}@endif</span>
                        </span>
                        <span class="flex shrink-0 flex-wrap gap-1">
                            @if($l['grupo'] === 'faturado' && is_string($l['chave']) && preg_match('/^[A-Za-z0-9]{50}$/D', $l['chave']))
                                <a href="{{ route('nfse.notas.xml', ['empresa' => $empresa->id, 'nota' => $l['nota_id']]) }}" target="_blank" rel="noopener noreferrer" class="ie-list-action">XML</a>
                                <a href="{{ route('nfse.notas.danfse', ['empresa' => $empresa->id, 'nota' => $l['nota_id'], 'download' => 1]) }}" target="_blank" rel="noopener noreferrer" class="ie-list-action">PDF</a>
                            @elseif($l['nota_id'] && $l['grupo'] === 'atencao')
                                <a href="{{ route('nfse.central', ['aba' => 'notas', 'mes' => $detalhe->competencia->format('Y-m'), 'nota' => $l['nota_id']]) }}" class="ie-list-action ie-list-action-primary">Abrir nota</a>
                            @endif
                        </span>
                    </li>
                @empty
                    <li class="px-3 py-2 text-gray-600">Nenhuma linha registrada nesta importação.</li>
                @endforelse
            </ul>
            <x-slot:rodape>
                <button type="button" wire:click="fecharHistorico" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50">Fechar</button>
                @if($podeEmitir && ($contagemLinhas['emitir'] ?? 0) > 0)
                    <button type="button" wire:click="abrirEmissao({{ $detalhe->id }})" wire:loading.attr="disabled" class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700 disabled:opacity-60">{!! $iconeEnviar !!}Emitir notas</button>
                @endif
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif
    @if($emissao !== [])
        @php
            $viaApi = \App\Services\Nfse\EmissaoApiNfse::canalApi($empresa);
            $itensEmissao = $emissao['itens'];
            $mesEmissao = \Carbon\CarbonImmutable::createFromFormat('!Y-m', $emissao['mes'])->format('m/Y');
            if ($acompanhamento !== []) {
                $contagemAndamento = collect($andamento)->countBy('grupo');
                $emCurso = ($contagemAndamento['andamento'] ?? 0) + ($contagemAndamento['emitir'] ?? 0);
                $tituloEmissao = $emCurso > 0 ? 'Emitindo NFS-e da planilha' : (($contagemAndamento['atencao'] ?? 0) > 0 ? 'Emissão concluída com pendências' : 'NFS-e emitidas');
            } else {
                $emCurso = 0;
                $tituloEmissao = $itensEmissao === [] ? 'Nenhuma nota pode ser emitida agora' : 'Emitir NFS-e da planilha';
            }
        @endphp
        <x-nfse.modal-edicao :titulo="$tituloEmissao" identificador="nfse-importacao-emissao" fechar="fecharEmissao" largura="max-w-2xl">
            <div class="space-y-4 text-sm" @if($acompanhamento !== [] && $emCurso > 0) wire:poll.2s @endif>
                @if($acompanhamento === [])
                    <p class="text-gray-600">{{ $emissao['arquivo'] }} · competência {{ $mesEmissao }}</p>
                    @if($itensEmissao !== [])
                        <dl class="grid grid-cols-2 gap-3 rounded-lg border border-gray-200 bg-gray-50 p-4 sm:grid-cols-4">
                            <div class="col-span-2"><dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Empresa</dt><dd class="mt-1 font-medium text-gray-900">{{ $empresa->razao_social ?: $empresa->nome }}</dd></div>
                            <div><dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Notas</dt><dd class="mt-1 text-lg font-semibold tabular-nums">{{ count($itensEmissao) }}</dd></div>
                            <div><dt class="text-xs font-medium uppercase tracking-wide text-gray-500">Total</dt><dd class="mt-1 text-lg font-semibold tabular-nums">{{ $moeda($emissao['total']) }}</dd></div>
                        </dl>
                        <ul class="max-h-60 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200">
                            @foreach($itensEmissao as $i)
                                <li wire:key="emissao-item-{{ $i['nota_id'] }}" class="flex items-center justify-between gap-3 px-3 py-2"><span><span class="font-medium text-gray-900">{{ $i['tomador'] }}</span> <span class="text-xs text-gray-500">{{ $i['servico'] }}</span></span><span class="whitespace-nowrap tabular-nums">{{ $moeda($i['valor']) }}</span></li>
                            @endforeach
                        </ul>
                    @endif
                    @if($emissao['pendencias'] !== [])
                        <div role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900">
                            <p class="font-semibold">{{ count($emissao['pendencias']) }} {{ count($emissao['pendencias']) === 1 ? 'nota não será emitida' : 'notas não serão emitidas' }} agora:</p>
                            <ul class="mt-1 list-disc space-y-1 pl-5">@foreach($emissao['pendencias'] as $p)<li><strong>{{ $p['tomador'] }}</strong> ({{ $moeda($p['valor']) }}): {{ $p['motivo'] }}</li>@endforeach</ul>
                        </div>
                    @endif
                    @if($emissao['linhas_pendentes'] > 0)
                        <p class="rounded-lg border border-gray-200 bg-gray-50 p-3 text-gray-700">{{ $emissao['linhas_pendentes'] }} {{ $emissao['linhas_pendentes'] === 1 ? 'linha da planilha ainda não virou nota' : 'linhas da planilha ainda não viraram nota' }}. Use <strong>Corrigir pendências</strong> na lista de importações para completar os dados.</p>
                    @endif
                    @if($itensEmissao !== [])
                        <p class="text-gray-600">As notas serão transmitidas {{ $viaApi ? 'à SEFIN Nacional' : 'ao Portal Nacional' }}. Depois de autorizada, uma NFS-e não pode ser editada, somente cancelada.</p>
                    @else
                        <p class="text-gray-600">Não há notas desta planilha prontas para emitir. As notas já emitidas e as que estão em processamento aparecem em <strong>Ver notas</strong>.</p>
                    @endif
                    @error('emissao')<p role="alert" class="rounded-lg border border-red-200 bg-red-50 p-3 text-red-800">{{ $message }}</p>@enderror
                @else
                    <p role="status" aria-live="polite" class="flex items-center gap-2 rounded-lg bg-gray-50 p-3 text-gray-700">
                        @if($emCurso > 0){!! $spinner !!}@endif
                        {{ $contagemAndamento['faturado'] ?? 0 }} de {{ count($andamento) }} emitidas
                        @if(($contagemAndamento['atencao'] ?? 0) > 0) · {{ $contagemAndamento['atencao'] }} {{ $contagemAndamento['atencao'] === 1 ? 'precisa' : 'precisam' }} de atenção @endif
                        @if($emCurso > 0) · {{ $emCurso }} em andamento @endif
                    </p>
                    <ul class="max-h-72 divide-y divide-gray-100 overflow-y-auto rounded-lg border border-gray-200">
                        @foreach($andamento as $notaId => $a)
                            <li wire:key="emissao-andamento-{{ $notaId }}" class="flex flex-col gap-1 px-3 py-2 sm:flex-row sm:items-center sm:justify-between">
                                <span><span class="font-medium text-gray-900">{{ $a['tomador'] }}</span> <span class="whitespace-nowrap tabular-nums text-gray-600">{{ $moeda($a['valor']) }}</span>
                                    <span class="block text-xs {{ $a['grupo'] === 'atencao' ? 'text-amber-800' : 'text-gray-500' }}">{{ $a['detalhe'] ?? 'Aguardando a vez na fila de emissão' }}</span></span>
                                <span class="flex shrink-0 flex-wrap gap-1">
                                    @if($a['grupo'] === 'faturado' && is_string($a['chave']) && preg_match('/^[A-Za-z0-9]{50}$/D', $a['chave']))
                                        <a href="{{ route('nfse.notas.xml', ['empresa' => $empresa->id, 'nota' => $notaId]) }}" target="_blank" rel="noopener noreferrer" class="ie-list-action">XML</a>
                                        <a href="{{ route('nfse.notas.danfse', ['empresa' => $empresa->id, 'nota' => $notaId, 'download' => 1]) }}" target="_blank" rel="noopener noreferrer" class="ie-list-action">PDF</a>
                                    @elseif($a['grupo'] === 'atencao')
                                        <a href="{{ route('nfse.central', ['aba' => 'notas', 'mes' => $emissao['mes'], 'nota' => $notaId]) }}" class="ie-list-action ie-list-action-primary">Abrir nota</a>
                                    @elseif($a['grupo'] === 'andamento')
                                        <span class="text-blue-700">{!! $spinner !!}</span>
                                    @endif
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    @if(collect($andamento)->contains('situacao', 'incerta'))
                        <p role="alert" class="rounded-lg border border-amber-200 bg-amber-50 p-3 text-amber-900">Há notas aguardando confirmação {{ $viaApi ? 'da SEFIN Nacional' : 'do Portal Nacional' }}. Não emita essas notas novamente; consulte a situação pela nota.</p>
                    @endif
                    @if($emCurso > 0)<p class="text-gray-600">Você pode fechar esta janela: a emissão continua e o resultado aparece em <strong>Ver notas</strong>.</p>@endif
                @endif
            </div>
            <x-slot:rodape>
                @if($acompanhamento === [] && $itensEmissao !== [])
                    <button type="button" wire:click="fecharEmissao" wire:loading.attr="disabled" wire:target="confirmarEmissao" class="rounded-lg border border-gray-300 bg-white px-4 py-2 font-medium text-gray-700 hover:bg-gray-50 disabled:opacity-50">Deixar para depois</button>
                    <button type="button" wire:click="confirmarEmissao" wire:loading.attr="disabled" wire:target="confirmarEmissao" @disabled($errors->has('emissao')) class="inline-flex items-center gap-2 rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700 disabled:opacity-60">
                        <span wire:loading wire:target="confirmarEmissao">{!! $spinner !!}</span>
                        Emitir {{ count($itensEmissao) }} {{ count($itensEmissao) === 1 ? 'nota' : 'notas' }}
                    </button>
                @else
                    <button type="button" wire:click="fecharEmissao" class="rounded-lg bg-blue-600 px-4 py-2 font-semibold text-white hover:bg-blue-700">{{ $acompanhamento !== [] && $emCurso === 0 ? 'Concluir' : 'Fechar' }}</button>
                @endif
            </x-slot:rodape>
        </x-nfse.modal-edicao>
    @endif
</div>
