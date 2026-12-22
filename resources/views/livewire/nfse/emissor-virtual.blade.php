<div class="max-w-6xl mx-auto p-4 sm:p-6">
    <div class="bg-white rounded-lg shadow-md p-4 sm:p-6">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-2xl font-bold">Emissor Virtual</h1>
            @if($configura)<a href="{{ route('nfse.emissor-virtual.configuracao') }}" class="ie-list-action ie-list-action-primary">Configurar empresa</a>@endif
        </div>
        <p class="text-gray-600 mt-2">Notas solicitadas pelo WhatsApp, com confirmação do solicitante antes da emissão.</p>
        @if(session('ev_mensagem') && ! $errors->any())<p role="status" class="mt-3 rounded-md bg-green-50 p-3 text-green-800">{{ session('ev_mensagem') }}</p>@endif
        @if($errors->any())<div role="alert" class="mt-3 border border-red-300 rounded-md bg-red-50 p-3 text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif

        <section class="mt-5 border rounded-lg p-4" aria-labelledby="ev-canal" @if($gerenciaCanal && $canal?->estado === 'conectando') wire:poll.5s="atualizarCanal" @endif>
            <h2 id="ev-canal" class="font-bold text-lg">Número de atendimento do escritório</h2>
            @if(!$canal || $canal->estado === 'desconectado')
                <p class="mt-2 text-amber-900">Nenhum número conectado.</p>
            @elseif($canal->conectado())
                <p class="mt-2 text-green-700 font-semibold">Conectado · {{ $formatarNumero($canal->numero) }}</p>
            @else
                <p class="mt-2 text-amber-900">Aguardando a leitura do QR Code no celular do escritório.</p>
            @endif
            @if($gerenciaCanal)
                @if($qrcode)
                    <img src="{{ str_starts_with($qrcode, 'data:') ? $qrcode : 'data:image/png;base64,'.$qrcode }}" alt="QR Code para conectar o número de atendimento" class="mt-3 w-64 h-64 border rounded-md">
                @endif
                <div class="mt-3 flex flex-wrap gap-2">
                    @if(!$canal?->conectado())
                        <button type="button" wire:click="conectar" wire:loading.attr="disabled" class="ie-list-action ie-list-action-primary">{{ $qrcode ? 'Gerar novo QR Code' : 'Conectar número' }}</button>
                    @endif
                    @if($canal && $canal->estado !== 'desconectado')
                        <button type="button" wire:click="atualizarCanal" wire:loading.attr="disabled" class="ie-list-action">Atualizar situação</button>
                        <button type="button" wire:click="desconectar" wire:confirm="Desconectar o número de atendimento? Nenhuma mensagem será recebida até a nova conexão." wire:loading.attr="disabled" class="ie-list-action ie-list-action-danger">Desconectar</button>
                    @endif
                </div>
                <p class="mt-2 text-sm text-gray-600">Use um número exclusivo para o atendimento, diferente do número do Drive contábil.</p>
            @endif
        </section>
    </div>
</div>
