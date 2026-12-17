@php
    $c = $progressoEnderecos['contagem'];
    $finalizado = $progressoEnderecos['finalizado'];
    $processados = $progressoEnderecos['processados'];
    $total = $progressoEnderecos['total'];
    $etapas = $progressoEnderecos['etapas'] ?? [];
    $statusEndereco = ($progressoEnderecos['cancelado'] ?? false) ? 'Processamento cancelado' : ($finalizado ? 'Busca finalizada' : (count($etapas) ? 'Em execução' : 'Na fila — aguardando worker de automações'));
@endphp
@if(!$modalEnderecosAberto)
    <button type="button" wire:click="abrirModalEnderecos" class="mt-3 border border-gray-300 text-blue-700 px-4 py-2 rounded-lg">
        Acompanhar busca de endereços ({{ $processados }}/{{ $total }})
    </button>
@else
    <div wire:key="modal-enderecos-nfse" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50" role="dialog" aria-modal="true" aria-labelledby="titulo-modal-enderecos" wire:keydown.escape="fecharModalEnderecos">
        <div class="bg-white rounded-xl shadow-2xl w-full max-w-5xl max-h-[90vh] flex flex-col overflow-hidden">
            <div class="px-5 py-4 border-b border-gray-100 flex items-start justify-between gap-3 shrink-0">
                <div><h2 id="titulo-modal-enderecos" class="text-lg font-semibold text-gray-900">Completar endereços via NFS-e</h2><p class="text-sm text-gray-500">{{ $empresa->nome }}</p></div>
                <button type="button" wire:click="fecharModalEnderecos" class="text-gray-400 hover:text-gray-600 text-xl leading-none" aria-label="Fechar">&times;</button>
            </div>
            <div class="flex-1 overflow-y-auto px-5 py-4 bg-slate-50 space-y-4">
                <div class="bg-white rounded-xl border border-gray-100 p-4">
                    <div class="flex justify-between gap-2"><strong>{{ $statusEndereco }}</strong><span>{{ $processados }} de {{ $total }} tomador(es)</span></div>
                    <progress aria-label="Progresso de tomadores" class="w-full mt-2" value="{{ $processados }}" max="{{ max(1, $total) }}"></progress>
                </div>
                <div class="bg-slate-950 text-white rounded-xl overflow-hidden">
                    <div class="px-4 py-3 border-b border-slate-700"><strong>Atividade da execução</strong><p class="text-xs text-slate-400">{{ $finalizado ? 'Processamento encerrado' : 'Atualização a cada 3 segundos' }}</p></div>
                    <div class="grid grid-cols-1 md:grid-cols-3">
                        <div class="p-4 border-b md:border-b-0 md:border-r border-slate-700">
                            <p class="text-xs text-slate-400 mb-3">ETAPAS</p>
                            @foreach(['pesquisando'=>'Pesquisar notas', 'xml_local'=>'Verificar XML local', 'download'=>'Ler nota no portal', 'validando'=>'Validar identidade e endereço', 'atualizando'=>'Atualizar cadastro'] as $codigo => $rotulo)
                                <p class="mb-2 text-sm {{ in_array($codigo, array_column($etapas, 'etapa'), true) ? 'text-emerald-300 font-semibold' : 'text-slate-300' }}">{{ $rotulo }}</p>
                            @endforeach
                        </div>
                        <div class="p-4 md:col-span-2 space-y-2">
                            @forelse($etapas as $evento)
                                <div wire:key="etapa-endereco-{{ $evento['id'] }}" class="rounded-lg border border-slate-700 p-3"><strong class="text-sm">{{ $evento['nome'] }}</strong><p class="text-sm text-slate-300">{{ $evento['mensagem'] }}</p><p class="text-xs text-slate-400">{{ date('H:i:s', $evento['at']) }}</p></div>
                            @empty
                                <p class="text-sm text-slate-300">{{ $finalizado ? 'Confira o resultado abaixo.' : 'Aguardando a próxima atividade do worker.' }}</p>
                            @endforelse
                        </div>
                    </div>
                </div>
                <div class="bg-white rounded-xl border border-gray-100 p-4">
                    <h3 class="font-semibold mb-3">Resultado do processamento</h3>
                    <div class="grid grid-cols-2 md:grid-cols-4 gap-3 text-sm">
                        @foreach(['Completos'=>($c['completo'] ?? 0)+($c['ja_completo'] ?? 0),'Parciais'=>$c['parcial'] ?? 0,'Sem nota'=>$c['sem_nota'] ?? 0,'Sem identidade'=>$c['sem_identidade'] ?? 0,'Nota sem endereço'=>$c['xml_sem_endereco'] ?? 0,'Divergências'=>$c['divergencia'] ?? 0,'Leitura pendente'=>$c['download_pendente'] ?? 0,'Falhas'=>$progressoEnderecos['falhas']+($c['sem_permissao'] ?? 0)] as $rotulo => $quantidade)
                            <div class="border rounded-lg p-3"><p class="text-gray-500">{{ $rotulo }}</p><strong class="text-lg">{{ $quantidade }}</strong></div>
                        @endforeach
                    </div>
                </div>
            </div>
            <div class="px-5 py-4 border-t border-gray-100 flex items-center justify-between gap-3 bg-white shrink-0">
                @if(auth()->user()?->isSuperAdmin() || auth()->user()?->isEscritorioAdmin() || auth()->user()?->isGerente())
                    <a href="{{ route('nfse.fila-processamento') }}" class="text-sm font-medium text-indigo-700 hover:text-indigo-900">Ver fila de processamento</a>
                @else<span></span>@endif
                <button type="button" wire:click="fecharModalEnderecos" class="bg-gray-100 px-4 py-2 rounded-lg text-sm font-medium">{{ $finalizado ? 'Fechar' : 'Minimizar' }}</button>
            </div>
        </div>
    </div>
@endif
