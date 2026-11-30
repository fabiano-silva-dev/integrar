<div class="max-w-5xl mx-auto p-6"><div class="bg-white border rounded-xl p-6 space-y-4">
    <h1 class="text-2xl font-bold">Histórico de atividades</h1>
    @forelse($eventos as $evento)
        <details class="border-b pb-3"><summary class="cursor-pointer text-sm">{{ $evento->created_at->format('d/m/Y H:i') }} · Empresa #{{ $evento->empresa_id }} · Usuário #{{ $evento->usuario_id }} · {{ $evento->acao }} · {{ $evento->entidade }} #{{ $evento->registro_id }}</summary><pre class="whitespace-pre-wrap break-words text-xs mt-2">{{ json_encode($evento->dados, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre></details>
    @empty<p>Nenhuma alteração registrada.</p>@endforelse
    {{ $eventos->links() }}
</div></div>
