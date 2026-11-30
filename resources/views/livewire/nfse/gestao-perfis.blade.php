<div class="max-w-5xl mx-auto p-6">
    <div class="bg-white rounded-xl border p-6 space-y-5">
        <h1 class="text-2xl font-bold">Gerenciamento de perfis tributários</h1>
        <p class="text-gray-600">Copie ou combine regras em uma nova vigência. A versão de origem prevalece nas diferenças da mesclagem. As notas e versões anteriores são preservadas.</p>
        @if(session('nfse_gestao'))<p role="status" class="text-green-800">{{ session('nfse_gestao') }}</p>@endif
        @if($errors->any())<div role="alert" class="text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <label>Operação<select wire:model.live="acao" class="block w-full rounded-md border-gray-300"><option value="copiar">Copiar entre empresas</option><option value="duplicar">Duplicar em nova vigência</option><option value="mesclar">Mesclar em nova versão</option></select></label>
            <label>Nova vigência<input type="month" wire:model.live="vigencia" class="block w-full rounded-md border-gray-300"></label>
            <label>Empresa de origem<select wire:model.live="origemEmpresa" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@foreach($empresas as $e)<option value="{{ $e->id }}">{{ $e->razao_social ?: $e->nome }} · {{ $e->cnpj }}</option>@endforeach</select></label>
            <label>Perfil de origem<select wire:model.live="origemId" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@foreach($perfis as $p)<option value="{{ $p->id }}">#{{ $p->id }} · {{ $p->escopo }} · {{ $p->vigencia->format('m/Y') }}</option>@endforeach</select></label>
            <label>Empresa de destino<select wire:model.live="destinoEmpresa" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@foreach($empresas as $e)<option value="{{ $e->id }}">{{ $e->razao_social ?: $e->nome }} · {{ $e->cnpj }}</option>@endforeach</select></label>
            <label>Escopo no destino<select wire:model.live="destinoServico" class="block w-full rounded-md border-gray-300"><option value="">Perfil da empresa</option>@foreach($servicos as $s)<option value="{{ $s->id }}">{{ $s->nome }}</option>@endforeach</select></label>
            @if($acao === 'mesclar')<label>Perfil base do destino<select wire:model.live="baseId" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@foreach($bases as $p)<option value="{{ $p->id }}">#{{ $p->id }} · {{ $p->escopo }} · {{ $p->vigencia->format('m/Y') }}</option>@endforeach</select></label>@endif
        </div>
        <button wire:click="conferir" wire:loading.attr="disabled" class="bg-indigo-600 text-white px-4 py-2 rounded-lg">Conferir alterações</button>
        @if($previa)
            <div class="border rounded-lg p-4 space-y-3">
                <h2 class="font-bold">Prévia da nova versão · {{ $previa['vigencia'] }}</h2>
                <p>{{ $previa['notas_historicas'] }} notas referenciam o perfil base. Nenhum vínculo histórico será alterado.</p>
                @foreach($previa['depois'] as $campo => $valor)
                    @if(($previa['antes'][$campo] ?? null) !== $valor)
                        <div class="border-b pb-2 text-sm"><strong>{{ $campo }}</strong><p>Anterior: {{ json_encode($previa['antes'][$campo] ?? null, JSON_UNESCAPED_UNICODE) }}</p><p>Novo: {{ json_encode($valor, JSON_UNESCAPED_UNICODE) }}</p></div>
                    @endif
                @endforeach
                <label class="block"><input type="checkbox" wire:model.live="confirmado"> Conferi as diferenças, a empresa, o serviço e a vigência.</label>
                <button wire:click="executar" @disabled(!$confirmado) wire:loading.attr="disabled" class="bg-indigo-600 text-white px-4 py-2 rounded-lg disabled:opacity-50">Confirmar nova versão</button>
            </div>
        @endif
    </div>
</div>
