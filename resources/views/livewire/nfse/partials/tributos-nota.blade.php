<div class="border-t border-gray-200 pt-4 space-y-4">
    <h3 class="font-semibold text-gray-800">Tributos desta nota</h3>
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <livewire:nfse.seletor-municipio wire:model="nota.tributacao.municipio_prestacao" rotulo="Município de prestação" :key="'municipio-nota-'.($notaId ?? $intencao)" />
        @if($configuracao?->regime_tributario === 'simples_nacional')
            <label class="text-sm">Apuração pelo Simples Nacional<select wire:model="nota.tributacao.regApTribSN" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@foreach(\App\Services\Nfse\PerfisTributariosNfse::REGIMES_APURACAO_SN as $valor => $rotulo)<option value="{{ $valor }}">{{ $rotulo }}</option>@endforeach</select></label>
        @endif
        <label class="text-sm">Retenção do ISS<select wire:model="nota.tributacao.iss_retido" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="0">Sem retenção</option><option value="2">Retido pelo tomador</option><option value="3">Retido pelo intermediário</option></select></label>
        <label class="text-sm">Regime especial<select wire:model="nota.tributacao.regime_especial" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="0">Nenhum</option><option value="6">Sociedade de profissionais</option></select></label>
        <label class="text-sm">Alíquota do ISS (%)<x-nfse.input-moeda wire:model="nota.tributacao.aliquota_iss" class="block w-full rounded-md border-gray-300" /></label>
        <label class="text-sm">Preencher IBS/CBS<select wire:model.live="nota.tributacao.ibscbs" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="1">Sim</option><option value="0">Não</option></select></label>
    </div>
    @if(($nota['tributacao']['ibscbs'] ?? '') === '1')
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <label class="text-sm">Classificação tributária<select wire:model.live="nota.tributacao.cclass_trib" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@foreach($classificacoesNota as $classe)<option value="{{ $classe->cclass_trib }}">{{ $classe->descricao_cst }} — {{ $classe->descricao }}</option>@endforeach</select></label>
            <label class="text-sm">Indicador da operação<select wire:model="nota.tributacao.ind_op" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@foreach($indicadoresNota as $indicador)<option value="{{ $indicador->codigo }}">{{ $indicador->descricao }}</option>@endforeach</select></label>
        </div>
    @endif
    <h4 class="font-semibold text-gray-800">Tributação federal</h4>
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        @foreach(['irrf' => 'IRRF retido (R$)', 'csll' => 'Contribuições sociais retidas (R$)', 'inss' => 'Contribuição previdenciária retida (R$)', 'bc_pis_cofins' => 'Base do PIS/COFINS (R$)', 'aliquota_pis' => 'PIS (%)', 'aliquota_cofins' => 'COFINS (%)'] as $campo => $rotulo)
            <label class="text-sm">{{ $rotulo }}<x-nfse.input-moeda wire:model="nota.tributacao.{{ $campo }}" class="block w-full rounded-md border-gray-300" /></label>
        @endforeach
        <label class="text-sm">Situação do PIS/COFINS<select wire:model="nota.tributacao.pis_cofins_situacao" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="01">Alíquota básica</option><option value="02">Alíquota diferenciada</option><option value="04">Revenda monofásica</option><option value="05">Substituição tributária</option><option value="06">Alíquota zero</option><option value="07">Isenta</option><option value="08">Sem incidência</option><option value="09">Suspensa</option><option value="49">Outras operações de saída</option></select></label>
        <label class="text-sm">Retenção de PIS/COFINS/CSLL<select wire:model="nota.tributacao.pis_cofins_retencao" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="0">Sem retenção</option><option value="3">PIS, COFINS e CSLL retidos</option><option value="4">PIS e COFINS retidos</option><option value="5">Somente PIS retido</option><option value="6">Somente COFINS retido</option><option value="7">COFINS e CSLL retidos</option><option value="8">Somente CSLL retida</option><option value="9">PIS e CSLL retidos</option></select></label>
    </div>
    <h4 class="font-semibold text-gray-800">Percentuais aproximados de tributos</h4>
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        @foreach(['percentual_federal' => 'Federal (%)', 'percentual_estadual' => 'Estadual (%)', 'percentual_municipal' => 'Municipal (%)'] as $campo => $rotulo)
            <label class="text-sm">{{ $rotulo }}<x-nfse.input-moeda wire:model="nota.tributacao.{{ $campo }}" class="block w-full rounded-md border-gray-300" /></label>
        @endforeach
    </div>
</div>
