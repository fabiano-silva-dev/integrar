<x-layouts.app>
    @php
        abort_unless(auth()->user()?->podeAcessarSistema(), 403);
        $contexto = \App\Services\OperadoraContext::id();
        $empresasEmissoras = $contexto ? \App\Models\Empresa::query()->where('empresa_operadora_id', $contexto)->emissorasNfse()->orderBy('nome')->get() : collect();
        $empresa = $empresasEmissoras->firstWhere('id', session('empresa_selecionada_id'));
        $atalhos = ['notas' => 'Notas de serviço', 'tomadores' => 'Tomadores', 'servicos' => 'Serviços', 'importar' => 'Importar planilha', 'conferencia' => 'Conferência e lotes', 'recorrencias' => 'Recorrências'];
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
            <form method="get" class="mt-4 flex items-end gap-3"><label class="text-sm font-semibold">Competência<input type="month" name="mes" value="{{ $mes }}" class="block rounded-md border-gray-300"></label><button class="bg-indigo-600 text-white rounded-lg px-4 py-2">Atualizar indicadores</button></form>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 mt-4">
                @foreach($inicioNfse['indicadores'] as $rotulo => $quantidade)
                    <div class="bg-white rounded-xl border p-4"><p class="text-sm text-gray-600">{{ $rotulo }}</p><strong class="text-2xl text-gray-900">{{ $quantidade }}</strong></div>
                @endforeach
            </div>
            <section class="bg-white rounded-xl border p-5 mt-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="font-bold text-lg">Preparação da empresa emissora</h2>
                    @php($gestorNfse = app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurar())
                    @if($gestorNfse)
                        <a href="{{ route('nfse.preparacao') }}" class="bg-blue-600 rounded-md px-4 py-2 text-white text-sm font-semibold">Preparar perfil e serviços</a>
                    @endif
                </div>
                @php($rotasGestorNfse = [route('nfse.perfis-tributarios'), route('nfse.acessos')])
                @php($totalConcluidas = collect($inicioNfse['etapas'])->filter(fn ($etapa) => $etapa[1])->count())
                <p class="text-sm text-gray-600 mt-2">{{ $totalConcluidas }} de {{ count($inicioNfse['etapas']) }} etapas concluídas · competência {{ $mes }}</p>
                <ol class="mt-3 space-y-2">
                    @foreach($inicioNfse['etapas'] as [$rotulo, $concluida, $url, $pendencias])
                        <li class="flex items-start gap-3 border-b border-gray-200 p-3" data-preparacao-etapa="{{ $loop->iteration }}" data-concluida="{{ $concluida ? 'true' : 'false' }}">
                            <span class="{{ $concluida ? 'text-green-700' : 'text-amber-900' }}" aria-hidden="true">
                                @if($concluida)
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" stroke-width="2"/><path d="m7 12 3 3 7-7" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                @else
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10" stroke-width="2"/><path d="M12 7v6m0 4h.01" stroke-width="2" stroke-linecap="round"/></svg>
                                @endif
                            </span>
                            <div>
                                @if($gestorNfse || ! in_array($url, $rotasGestorNfse, true))
                                    <a class="text-indigo-700 font-semibold" href="{{ $url }}">{{ $loop->iteration }}. {{ $rotulo }}</a>
                                @else
                                    <span class="font-semibold text-gray-900">{{ $loop->iteration }}. {{ $rotulo }}</span>
                                @endif
                                <span class="text-sm {{ $concluida ? 'text-green-700' : 'text-amber-900' }}"> · {{ $concluida ? 'Concluída' : 'Pendente' }}</span>
                                @foreach(array_slice($pendencias, 0, 5) as $pendencia)
                                    <p class="text-sm text-gray-600 mt-2">{{ $pendencia }}</p>
                                @endforeach
                                @if(count($pendencias) > 5)
                                    <p class="text-sm text-gray-600 mt-2">Mais {{ count($pendencias) - 5 }} pendências. Acesse a etapa para revisar.</p>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ol>
                <p class="text-sm text-gray-600 mt-3">{{ $totalConcluidas === count($inicioNfse['etapas']) ? 'Preparação cadastral concluída.' : 'Revise as etapas pendentes.' }} A conferência de cada nota, os valores de retenção e a autorização fiscal continuam necessários. A confirmação de acesso refere-se ao último teste da configuração atual.</p>
            </section>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5 mt-4">
                @foreach ($atalhos as $aba => $rotulo)
                    <a href="{{ route('nfse.central', ['aba' => $aba]) }}" class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 hover:shadow-md hover:border-indigo-200 transition">
                        <x-menu-icon name="document" class="w-7 h-7 text-indigo-600" />
                        <h2 class="mt-4 font-semibold text-gray-900">{{ $rotulo }}</h2>
                    </a>
                @endforeach
                @if (app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurar())
                    <a href="{{ route('nfse.empresas', ['empresa' => $empresa->id, 'aba' => 'nfse']) }}" class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 hover:shadow-md hover:border-indigo-200 transition">Configurações fiscais</a>
                    <a href="{{ route('nfse.acessos') }}" class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 hover:shadow-md hover:border-indigo-200 transition">Certificados e acessos</a>
                @endif
                @if (\App\Services\EmissorVirtual\AutorizacaoEmissorVirtual::moduloHabilitado())
                    <a href="{{ route('nfse.emissor-virtual') }}" class="bg-white rounded-2xl border border-gray-200 shadow-sm p-5 hover:shadow-md hover:border-indigo-200 transition">Emissor Virtual (WhatsApp)</a>
                @endif
            </div>
        @endif
    </div>
</x-layouts.app>
