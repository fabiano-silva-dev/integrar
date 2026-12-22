<div @if($andamento['acompanhar']) wire:poll.visible.15s @endif>
    @if(!auth()->user()?->isSuperAdmin() && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurar())
        <a href="{{ route('nfse.preparacao') }}" class="inline-block mt-2 rounded-lg bg-blue-600 px-3 py-2 font-semibold text-white hover:bg-blue-700 text-sm">Preparação da empresa</a>
    @elseif($andamento['acompanhar'])
        @php($alerta = in_array($andamento['estado'], ['simulacao','pausada','indisponivel','falha','parcial','procuracao_expirada','certificado_indisponivel','sem_acesso','pendente'], true))
        <div role="status" class="rounded-lg border p-3 text-sm {{ $alerta ? 'border-amber-300 bg-amber-50 text-amber-900' : 'border-blue-200 bg-blue-50 text-blue-800' }}">
            <p class="font-semibold">{{ $andamento['titulo'] }}</p>
            @if(!$compacto)<p class="mt-1">{{ $andamento['mensagem'] }}</p>@endif
            @if($andamento['total'])
                <p class="mt-1">{{ $andamento['prontas'] }} de {{ $andamento['total'] }} períodos completos</p>
                <progress aria-label="Períodos completos" class="w-full accent-blue-700" value="{{ $andamento['prontas'] }}" max="{{ $andamento['total'] }}"></progress>
            @endif
            @if(!$compacto)
                @foreach($andamento['avisos'] as $aviso)<p class="mt-1">{{ $aviso }}</p>@endforeach
            @endif
            <a href="{{ route('nfse.central', ['aba'=>'acervo']) }}" class="inline-block mt-2 rounded-lg bg-blue-600 px-3 py-2 font-semibold text-white hover:bg-blue-700">{{ $compacto ? 'Ver andamento' : 'Acompanhar progresso' }}</a>
        </div>
    @endif
</div>
