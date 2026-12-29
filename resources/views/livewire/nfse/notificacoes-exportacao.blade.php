<div class="relative shrink-0" @if($disponivel) wire:poll.10s.visible @endif>
    @if($disponivel)
        <button type="button" wire:click="alternar" aria-label="Notificações" aria-expanded="{{ $aberto ? 'true' : 'false' }}" title="Notificações" class="relative flex h-10 w-10 items-center justify-center rounded-lg text-gray-600 hover:bg-gray-100">
            <svg class="h-6 w-6" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4" stroke-linecap="round" stroke-linejoin="round"/></svg>
            @if($naoLidas)<span class="absolute right-0 top-0 rounded-full bg-blue-600 px-1.5 text-xs font-semibold text-white">{{ $naoLidas > 99 ? '99+' : $naoLidas }}</span>@endif
        </button>
        @if($aberto)
            <div class="absolute right-0 z-50 mt-2 w-80 max-w-[85vw] overflow-hidden rounded-xl border border-gray-200 bg-white shadow-lg">
                <div class="flex items-center justify-between gap-2 border-b p-3">
                    <h2 class="font-semibold text-gray-900">Notificações</h2>
                    <button type="button" wire:click="marcarLidas" class="text-xs font-medium text-blue-700">Marcar como lidas</button>
                </div>
                <div class="max-h-96 divide-y divide-gray-100 overflow-y-auto">
                    @foreach($onboardings as $o)
                        <div wire:key="onboarding-{{ $o->empresa_id }}-{{ $o->fim }}" class="p-3 text-sm {{ !$o->lida_em ? 'bg-blue-50' : '' }}">
                            @if(auth()->user()?->isSuperAdmin())
                            <p class="font-medium text-gray-900">Processamento histórico finalizado · {{ $o->razao_social ?: $o->nome }}</p>
                            <p class="text-xs text-gray-500">{{ \Illuminate\Support\Carbon::parse($o->inicio)->format('d/m/Y') }} a {{ \Illuminate\Support\Carbon::parse($o->fim)->format('d/m/Y') }}</p>
                            <p class="mt-2">{{ $o->notas }} notas · {{ $o->xmls }} XMLs conferidos · {{ $o->tomadores }} tomadores vinculados</p>
                            <p class="mt-1 text-amber-800">{{ $o->servicos }} sugestões de serviços e {{ $o->pendencias }} notas com pendências identificadas.</p>
                            @else
                            <p class="font-medium text-gray-900">Revise a preparação fiscal · {{ $o->razao_social ?: $o->nome }}</p>
                            @endif
                            <p class="text-xs text-gray-500">Confira o perfil tributário e os serviços antes da emissão.</p>
                            <a class="mt-2 inline-block rounded-lg bg-blue-600 px-3 py-2 font-medium text-white hover:bg-blue-700" href="{{ route('trocar-empresa', ['id'=>$o->empresa_id, 'redirect'=>route('nfse.preparacao')]) }}">Preparar empresa</a>
                        </div>
                    @endforeach
                    @forelse($exportacoes as $e)
                        <div wire:key="exportacao-{{ $e->id }}" class="p-3 text-sm {{ !$e->lida_em && in_array($e->status, ['concluido', 'parcial', 'erro'], true) ? 'bg-blue-50' : '' }}">
                            <p class="font-medium text-gray-900">{{ match ($e->formato) { 'xls' => 'Listagem Excel', 'xml' => 'XMLs das NFS-e', default => 'PDFs das NFS-e' } }} · {{ $e->empresa_nome }}</p>
                            <p class="text-xs text-gray-500">{{ $e->created_at->format('d/m/Y H:i') }} · {{ $e->total }} nota(s)</p>
                            @if(in_array($e->status, ['pendente', 'processando'], true))
                                <p class="mt-2 text-blue-700">{{ $e->status === 'pendente' ? 'Na fila' : 'Gerando arquivo' }} @if(isset($progresso[$e->id])) · {{ $progresso[$e->id] }}/{{ $e->total }} processadas @endif</p>
                                @if(isset($progresso[$e->id]))<progress class="mt-1 w-full" max="{{ $e->total }}" value="{{ $progresso[$e->id] }}" aria-label="Progresso"></progress>@endif
                            @elseif(in_array($e->status, ['concluido', 'parcial'], true))
                                <p class="mt-2 {{ $e->status === 'parcial' ? 'text-amber-800' : 'text-emerald-700' }}">{{ $e->sucesso }} de {{ $e->total }} exportadas{{ $e->status === 'parcial' ? ' · com pendências' : '' }}</p>
                                <a class="mt-1 inline-block font-medium text-blue-700 hover:underline ie-list-action" href="{{ route('nfse.exportacoes.download', $e->id) }}">Baixar {{ $e->formato === 'xls' ? 'Excel' : 'ZIP' }}</a>
                                <p class="text-xs text-gray-500">Disponível até {{ $e->expira_em->format('d/m/Y') }}</p>
                            @else
                                <p class="mt-2 text-red-700">Não foi possível gerar o arquivo. Confira os dados e o acesso ao portal e tente novamente.</p>
                            @endif
                        </div>
                    @empty
                        @if($onboardings->isEmpty())<p class="p-4 text-sm text-gray-500">Nenhuma exportação recente.</p>@endif
                    @endforelse
                </div>
            </div>
        @endif
    @endif
</div>
