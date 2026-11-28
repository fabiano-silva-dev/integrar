<div class="max-w-3xl mx-auto p-6">
    <div class="bg-white rounded-lg shadow-md p-6">
        <h1 class="text-2xl font-bold text-gray-800">Homologação de NFS-e</h1>
        <p class="text-gray-600 mt-1">Ambiente de teste. Nenhuma opção desta lista emite nota em produção.</p>
        <div class="mt-6 divide-y divide-gray-200 border border-gray-200 rounded-md">
            @foreach ($opcoes as $opcao)
                <a href="{{ route($opcao['rota']) }}" class="block px-4 py-3 hover:bg-gray-50">
                    <span class="font-semibold text-gray-900">{{ $opcao['nome'] }}</span>
                    <span class="block text-sm text-gray-600">{{ $opcao['texto'] }}</span>
                </a>
            @endforeach
        </div>
    </div>
</div>
