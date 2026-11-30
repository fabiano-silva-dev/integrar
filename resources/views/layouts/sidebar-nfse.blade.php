@php
    $contextoNfse = \App\Services\OperadoraContext::id();
    $empresasNfse = $contextoNfse ? $empresas->filter(fn ($e) => (int) $e->empresa_operadora_id === (int) $contextoNfse && $e->ativo) : collect();
    $empresaNfse = $empresasNfse->firstWhere('id', session('empresa_selecionada_id'));
    $podeConfigurarNfse = app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurar();
    $adminNfse = auth()->user()?->isEscritorioAdmin() || auth()->user()?->isGerente() || auth()->user()?->isSuperAdmin();
    $abaNfse = request()->query('aba', 'notas');
    $itensNfse = [
        'Operação' => [
            ['Página inicial', route('nfse.inicio'), request()->routeIs('nfse.inicio')],
            ['Notas de serviço', route('nfse.central', ['aba' => 'notas']), request()->routeIs('nfse.central') && $abaNfse === 'notas'],
            ['Recorrências', route('nfse.central', ['aba' => 'recorrencias']), request()->routeIs('nfse.central') && $abaNfse === 'recorrencias'],
            ['Importar planilha', route('nfse.central', ['aba' => 'importar']), request()->routeIs('nfse.central') && $abaNfse === 'importar'],
            ['Conferência e lotes', route('nfse.central', ['aba' => 'conferencia']), request()->routeIs('nfse.central') && $abaNfse === 'conferencia'],
        ],
        'Cadastros' => [
            ['Empresas emissoras', route('nfse.empresas'), request()->routeIs('nfse.empresas') && $abaNfse !== 'nfse'],
            ['Tomadores', route('nfse.central', ['aba' => 'tomadores']), request()->routeIs('nfse.central') && $abaNfse === 'tomadores'],
            ['Serviços', route('nfse.central', ['aba' => 'servicos']), request()->routeIs('nfse.central') && $abaNfse === 'servicos'],
        ],
    ];
    if ($podeConfigurarNfse && $empresaNfse) {
        $itensNfse['Configurações'] = [
            ['Configurações fiscais', route('nfse.empresas', ['empresa' => $empresaNfse->id, 'aba' => 'nfse']), request()->routeIs('nfse.empresas') && $abaNfse === 'nfse'],
            ['Perfis tributários', route('nfse.perfis-tributarios'), request()->routeIs('nfse.perfis-tributarios')],
            ['Certificados e acessos', route('nfse.acessos'), request()->routeIs('nfse.acessos')],
        ];
    }
    // Mantém o acesso à visão geral já disponível para usuários operacionais.
    $itensNfse['Acompanhamento'] = [['Visão geral do escritório', route('nfse.painel'), request()->routeIs('nfse.painel')]];
    if ($adminNfse) {
        $itensNfse['Administração'] = [
            ['Simulações', route('nfse.simulacoes'), request()->routeIs('nfse.simulacoes')],
            ['Homologação', route('nfse.homologacao'), request()->routeIs('nfse.homologacao')],
            ['Fila de homologação', route('nfse.fila-homologacao'), request()->routeIs('nfse.fila-homologacao')],
            ['Configurações gerais', route('configuracoes.nfse'), request()->routeIs('configuracoes.nfse')],
        ];
    }
@endphp
<aside class="fixed inset-y-0 left-0 z-40 flex h-screen w-64 flex-col border-r border-gray-700 bg-gray-900 text-white shadow-xl transition-transform duration-300 ease-in-out lg:translate-x-0 lg:transition-none"
       :class="sidebarMobileOpen ? 'translate-x-0' : '-translate-x-full'" @click.stop @keydown.escape.window="fecharMenu()">
    <div class="p-4 border-b border-gray-700">
        <a href="{{ route('nfse.inicio') }}" class="font-semibold text-white">IntegraExpert | NFS-e</a>
    </div>
    <div class="p-3 border-b border-gray-700">
        <p class="text-xs font-semibold text-gray-300 mb-2">EMPRESA EMISSORA</p>
        @include('partials.seletor-contexto-pill', ['empresas' => $empresasNfse, 'empresaAtual' => $empresaNfse, 'operadoras' => $operadoras])
        @if ($contextoNfse)
            <a href="{{ route('nfse.empresas', ['novo' => 1]) }}" class="block mt-2 text-sm text-white">+ Cadastrar empresa emissora</a>
        @endif
    </div>
    <nav class="flex min-h-0 flex-1 flex-col gap-1 overflow-y-auto px-3 py-3">
        @foreach ($itensNfse as $grupo => $itens)
            <p class="mt-3 mb-1 text-xs font-semibold uppercase text-gray-300">{{ $grupo }}</p>
            @foreach ($itens as [$rotulo, $url, $ativo])
                <a href="{{ $url }}" @if($ativo) aria-current="page" @endif
                   class="block rounded-lg px-3 py-2 text-sm {{ $ativo ? 'bg-indigo-600 text-white' : 'text-gray-300 hover:bg-gray-800 hover:text-white' }}">{{ $rotulo }}</a>
            @endforeach
        @endforeach
    </nav>
    <div class="p-3 border-t border-gray-700">
        <a href="{{ route('home') }}" class="block text-sm text-gray-300 hover:text-white">Voltar ao IntegraExpert</a>
    </div>
</aside>
<div x-show="sidebarMobileOpen" x-transition.opacity @click="fecharMenu()" class="fixed inset-0 z-30 bg-black/50 lg:hidden" x-cloak></div>
