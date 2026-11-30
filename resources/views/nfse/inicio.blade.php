<x-layouts.app>
    @php
        abort_unless(auth()->user()?->podeAcessarSistema(), 403);
        $contexto = \App\Services\OperadoraContext::id();
        $empresa = $contexto ? \App\Models\Empresa::query()->where('empresa_operadora_id', $contexto)->where('ativo', true)->find(session('empresa_selecionada_id')) : null;
        $atalhos = ['notas' => 'Notas de serviço', 'tomadores' => 'Tomadores', 'servicos' => 'Serviços', 'importar' => 'Importar planilha', 'conferencia' => 'Conferência e lotes', 'recorrencias' => 'Recorrências'];
    @endphp
    <div class="p-4 sm:p-6 lg:p-8 max-w-6xl mx-auto">
        <h1 class="text-2xl font-bold text-gray-900">Central de Emissão de NFS-e</h1>
        @if (!$empresa)
            <div class="mt-4 bg-white rounded-xl border border-gray-200 p-5">
                <h2 class="text-xl font-bold">Selecione a empresa emissora</h2>
                <p class="mt-2 text-gray-600">Escolha uma empresa no seletor para iniciar a emissão de NFS-e.</p>
                @if ($contexto)
                    <button type="button" class="mt-4 text-blue-700 font-semibold" x-data @click="sidebarMobileOpen = true; $nextTick(() => $dispatch('destacar-seletor-empresa'))">Selecionar empresa</button>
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
