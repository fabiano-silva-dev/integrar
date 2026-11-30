<x-layouts.app>
    @php
        abort_unless(auth()->user()?->podeAcessarSistema(), 403);
        $contexto = \App\Services\OperadoraContext::id();
        $empresasEmissoras = $contexto ? \App\Models\Empresa::query()->where('empresa_operadora_id', $contexto)->where('ativo', true)->orderBy('nome')->get() : collect();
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
                                <a href="{{ route('trocar-empresa', ['id' => $item->id, 'redirect' => route('nfse.inicio')]) }}"
                                   x-show="!busca.trim() || $el.textContent.toLocaleLowerCase('pt-BR').includes(busca.trim().toLocaleLowerCase('pt-BR')) || (busca.replace(/[^0-9]/g, '').length > 0 && $el.dataset.cnpj.includes(busca.replace(/[^0-9]/g, '')))"
                                   data-cnpj="{{ preg_replace('/\D/', '', $item->cnpj) }}"
                                   class="block border-b border-gray-200 p-3 hover:bg-gray-50">
                                    <strong>{{ $item->razao_social ?: $item->nome }}</strong>
                                    <p class="text-sm text-gray-600">{{ $item->cnpj }}</p>
                                </a>
                            @empty
                                <p class="text-sm text-gray-600">Nenhuma empresa ativa cadastrada.</p>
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
            </div>
        @endif
    </div>
</x-layouts.app>
