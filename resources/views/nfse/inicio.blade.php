<x-layouts.app>
    @php
        abort_unless(auth()->user()?->podeAcessarSistema(), 403);
        $contexto = \App\Services\OperadoraContext::id();
        $empresasEmissoras = $contexto ? \App\Models\Empresa::query()->where('empresa_operadora_id', $contexto)->emissorasNfse()->orderBy('nome')->get() : collect();
        $empresa = $empresasEmissoras->firstWhere('id', session('empresa_selecionada_id'));
        $atalhos = ['notas' => 'Notas de serviço', 'tomadores' => 'Tomadores', 'servicos' => 'Serviços', 'importar' => 'Importar planilha', 'recorrencias' => 'Recorrências'];
    @endphp
    <div class="p-4 sm:p-6 lg:p-8 max-w-6xl mx-auto">
        <h1 class="text-2xl font-bold text-gray-900">Central de Emissão de NFS-e</h1>
        @if (!$empresa)
            <div class="mt-4 bg-white rounded-xl border border-gray-200 p-5">
                <h2 class="text-xl font-bold">Selecione a empresa emissora</h2>
                <p class="mt-2 text-gray-600">Escolha uma empresa no seletor para iniciar a emissão de NFS-e.</p>
                @if ($contexto)
                    <div class="mt-4" x-data="{ busca: '' }">
                        <label for="busca-empresa-emissora" class="block text-sm font-semibold">Pesquisar empresa</label>
                        <input id="busca-empresa-emissora" type="search" x-model="busca" placeholder="Razão social ou CNPJ" class="mt-2 w-full rounded-md border-gray-300">
                        <div class="mt-3 max-h-80 overflow-y-auto">
                            @forelse ($empresasEmissoras as $item)
                                <a href="{{ route('nfse.selecionar-empresa', ['empresa' => $item->id]) }}"
                                   x-show="!busca.trim() || $el.textContent.toLocaleLowerCase('pt-BR').includes(busca.trim().toLocaleLowerCase('pt-BR')) || (busca.replace(/[^0-9]/g, '').length > 0 && $el.dataset.cnpj.includes(busca.replace(/[^0-9]/g, '')))"
                                   data-cnpj="{{ preg_replace('/\D/', '', $item->cnpj) }}"
                                   class="block border-b border-gray-200 p-3 hover:bg-gray-50">
                                    <strong>{{ $item->razao_social ?: $item->nome }}</strong>
                                    <p class="text-sm text-gray-600">{{ $item->cnpj }}</p>
                                </a>
                            @empty
                                <p class="text-sm text-gray-600">Nenhuma empresa habilitada para emissão de NFS-e.</p>
                            @endforelse
                        </div>
                    </div>
                    <a class="block mt-4 text-blue-700" href="{{ route('nfse.empresas', ['novo' => 1]) }}">Cadastrar empresa emissora</a>
                @else
                    <p class="mt-2 text-gray-600">Selecione primeiro o escritório.</p>
                @endif
            </div>
        @else
            <p class="mt-2 text-gray-600">{{ $empresa->razao_social ?: $empresa->nome }} · {{ $empresa->cnpj }}</p>
            @php
                $mes = request()->query('mes', now()->format('Y-m'));
                $mes = is_string($mes) && preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $mes) ? $mes : now()->format('Y-m');
                $inicioNfse = app(\App\Services\Nfse\InicioNfse::class)->dados($empresa->id, $mes);
            @endphp
            @if(session('nfse_inicio_mensagem'))<p role="status" class="mt-4 rounded-md bg-green-50 p-3 text-sm text-green-800">{{ session('nfse_inicio_mensagem') }}</p>@endif
            @error('servicos')<p role="alert" class="mt-4 rounded-md bg-red-50 p-3 text-sm text-red-800">{{ $message }}</p>@enderror
            <form method="get" class="mt-4 flex items-end gap-3"><label class="text-sm font-semibold">Competência<input type="month" name="mes" value="{{ $mes }}" class="block rounded-md border-gray-300"></label><button class="bg-indigo-600 text-white rounded-lg px-4 py-2">Atualizar indicadores</button></form>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mt-4">
                @foreach($inicioNfse['indicadores'] as $rotulo => $quantidade)
                    <div class="bg-white rounded-xl border p-4"><p class="text-sm text-gray-600">{{ $rotulo }}</p><strong class="text-2xl text-gray-900">{{ $quantidade }}</strong></div>
                @endforeach
            </div>
            @php($sugestoesAcervo = app(\App\Services\Nfse\AssistenteRecorrenciasNfse::class)->resumo($empresa->id))
            @if($sugestoesAcervo['quantidade'] > 0)
                <div class="mt-5 flex flex-col gap-3 rounded-xl border border-indigo-200 bg-indigo-50 p-4 text-indigo-900 sm:flex-row sm:items-center sm:justify-between">
                    <p>As notas já emitidas indicam <strong>{{ $sugestoesAcervo['quantidade'] }} {{ $sugestoesAcervo['quantidade'] === 1 ? 'cobrança mensal' : 'cobranças mensais' }}</strong> ainda sem contrato de recorrência, somando R$ {{ \App\Services\Nfse\ConferenciaNfse::formatarValor($sugestoesAcervo['valor']) }} por mês. Nada é cadastrado sem a sua confirmação.</p>
                    <a href="{{ route('nfse.central', ['aba' => 'recorrencias', 'assistente' => 1]) }}" class="shrink-0 self-start rounded-md bg-blue-600 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-700 sm:self-auto">Ver sugestões</a>
                </div>
            @endif
            @php($totalConcluidas = collect($inicioNfse['etapas'])->filter(fn ($etapa) => $etapa[1])->count())
            @if($totalConcluidas < count($inicioNfse['etapas']))
            <section class="bg-white rounded-xl border p-5 mt-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="font-bold text-lg">Preparação da empresa emissora</h2>
                    @php($gestorNfse = app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurar())
                    @if($gestorNfse)
                        <a href="{{ route('nfse.preparacao') }}" class="bg-blue-600 rounded-md px-4 py-2 text-white text-sm font-semibold">Preparar perfil e serviços</a>
                    @endif
                </div>
                <p class="text-sm text-gray-600 mt-2">{{ $totalConcluidas }} de {{ count($inicioNfse['etapas']) }} etapas concluídas · competência {{ $mes }}</p>
                <ol class="mt-3 space-y-2">
                    @foreach($inicioNfse['etapas'] as $etapaChecklist)
                        @php([$rotulo, $concluida, $url, $pendencias] = $etapaChecklist)
                        @php($dispensa = $etapaChecklist[4] ?? [])
                        <li class="flex items-start gap-3 border-b border-gray-200 p-3" data-preparacao-etapa="{{ $loop->iteration }}" data-concluida="{{ $concluida ? 'true' : 'false' }}">
                            <span class="{{ $concluida ? 'text-green-700' : 'text-amber-900' }}" aria-hidden="true">
                                @if($concluida)
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" stroke-width="2"/><path d="m7 12 3 3 7-7" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                @else
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" stroke-width="2"/><path d="M12 7v6m0 4h.01" stroke-width="2" stroke-linecap="round"/></svg>
                                @endif
                            </span>
                            <div>
                                <a class="text-indigo-700 font-semibold" href="{{ $url }}">{{ $loop->iteration }}. {{ $rotulo }}</a>
                                <span class="text-sm {{ $concluida ? 'text-green-700' : 'text-amber-900' }}"> · {{ $concluida ? 'Concluída' : 'Pendente' }}</span>
                                @foreach(array_slice($pendencias, 0, 5) as $pendencia)
                                    <p class="text-sm text-gray-600 mt-2">{{ $pendencia }}</p>
                                @endforeach
                                @if(count($pendencias) > 5)
                                    <p class="text-sm text-gray-600 mt-2">Mais {{ count($pendencias) - 5 }} pendências. Acesse a etapa para revisar.</p>
                                @endif
                                @if($dispensa['aviso'] ?? null)
                                    <p class="text-sm text-amber-900 mt-2">{{ $dispensa['aviso'] }}</p>
                                @endif
                                @if(! $concluida && ($dispensa['dispensavel'] ?? false) && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
                                    <form method="post" action="{{ route('nfse.inicio.servicos.revisar-depois') }}" class="mt-3 flex flex-wrap items-center gap-3">
                                        @csrf
                                        <input type="hidden" name="mes" value="{{ $mes }}">
                                        <input type="hidden" name="assinatura" value="{{ $dispensa['assinatura'] }}">
                                        <button class="rounded-md border border-blue-300 bg-white px-3 py-1.5 text-sm font-medium text-blue-700 hover:bg-blue-50">Revisar depois</button>
                                        <span class="text-sm text-gray-600">A empresa já pode emitir: os tributos destes serviços são informados em cada nota.</span>
                                    </form>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
                <p class="text-sm text-gray-600 mt-3">Revise as etapas pendentes. A conferência de cada nota, os valores de retenção e a autorização fiscal continuam necessários. A confirmação de acesso refere-se ao último teste da configuração atual.</p>
            </section>
            @endif
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5 mt-4">
                @foreach ($atalhos as $aba => $rotulo)
                    <a href="{{ route('nfse.central', ['aba' => $aba]) }}" class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 hover:shadow-md hover:border-indigo-200 transition">
                        <x-menu-icon name="document" class="w-7 h-7 text-indigo-600" />
                        <h2 class="mt-4 font-semibold text-gray-900">{{ $rotulo }}</h2>
                    </a>
                @endforeach
                @if (app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
                    <a href="{{ route('nfse.perfis-tributarios', ['configurar' => 1, 'empresa' => $empresa->id, 'mes' => $mes]) }}" class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 hover:shadow-md hover:border-indigo-200 transition">Configurar tributação</a>
                    <a href="{{ route('nfse.acessos') }}" class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 hover:shadow-md hover:border-indigo-200 transition">Certificados e acessos</a>
                @endif
                @if (\App\Services\EmissorVirtual\AutorizacaoEmissorVirtual::moduloHabilitado())
                    <a href="{{ route('nfse.emissor-virtual') }}" class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 hover:shadow-md hover:border-indigo-200 transition">Emissor Virtual (WhatsApp)</a>
                @endif
            </div>
        @endif
    </div>
</x-layouts.app>
