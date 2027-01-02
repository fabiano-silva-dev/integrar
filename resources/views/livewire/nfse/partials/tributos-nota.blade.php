<div class="border-t border-gray-200 pt-4 space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <h3 class="font-semibold text-gray-800">Tributos desta nota</h3>
        @if(filled($nota['servico_id'] ?? null))
            <button type="button" wire:click="aplicarPerfilNota" wire:confirm="Recarregar os parâmetros do perfil e substituir as alterações tributárias desta nota?" class="text-blue-600 text-sm">Recarregar perfil tributário</button>
        @endif
        @if(app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
            <a href="{{ route('nfse.perfis-tributarios') }}" target="_blank" rel="noopener" class="text-blue-600 text-sm">Configurar perfis tributários</a>
        @endif
    </div>
    <p class="text-sm text-gray-600">Confira os parâmetros recuperados da empresa e do serviço. Retenções e valores específicos dependem desta operação.</p>
    @if ($retencaoSugerida ?? null)
        <p class="text-sm text-blue-800">{{ $retencaoSugerida === 'revisar' ? 'Revise a retenção antes de continuar.' : 'Retenção sugerida por regra confirmada no acervo. Confira a operação.' }}</p>
    @elseif (($retencaoSugerida ?? null) === '0')
        <p class="text-sm text-blue-800">Sem retenção conforme regra confirmada no acervo. Confira a operação.</p>
    @endif
    @foreach(\App\Services\Nfse\NotaPortalNfse::ROTULOS_TRIBUTARIOS as $campo => $rotulo)
        @error('nota.tributacao.'.$campo)<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@enderror
    @endforeach
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <livewire:nfse.seletor-municipio wire:model="nota.tributacao.municipio_prestacao" rotulo="Município de prestação" :key="'municipio-nota-'.($notaId ?? $intencao)" />
        @if($configuracao?->regime_tributario === 'simples_nacional')
            <label class="text-sm">Apuração pelo Simples Nacional<select wire:model="nota.tributacao.regApTribSN" class="block w-full rounded-md border-gray-300 @error('nota.tributacao.regApTribSN') border-red-300 @enderror" @error('nota.tributacao.regApTribSN') aria-invalid="true" @enderror><option value="">Selecione</option>@foreach(\App\Services\Nfse\PerfisTributariosNfse::REGIMES_APURACAO_SN as $valor => $rotulo)<option value="{{ $valor }}">{{ $valor }} — {{ $rotulo }}</option>@endforeach</select></label>
        @endif
        <label class="text-sm">Retenção do ISS<select wire:model="nota.tributacao.iss_retido" class="block w-full rounded-md border-gray-300 @error('nota.tributacao.iss_retido') border-red-300 @enderror" @error('nota.tributacao.iss_retido') aria-invalid="true" @enderror><option value="">Selecione</option><option value="0">0 — Sem retenção</option><option value="2">2 — Retido pelo tomador</option><option value="3">3 — Retido pelo intermediário</option></select></label>
        <label class="text-sm">Regime especial<select wire:model="nota.tributacao.regime_especial" class="block w-full rounded-md border-gray-300 @error('nota.tributacao.regime_especial') border-red-300 @enderror" @error('nota.tributacao.regime_especial') aria-invalid="true" @enderror><option value="">Selecione</option>@foreach(\App\Services\Nfse\PerfisTributariosNfse::REGIMES_ESPECIAIS as $codigo => $rotulo)<option value="{{ $codigo }}">{{ $codigo }} — {{ $rotulo }}</option>@endforeach</select></label>
        <label class="text-sm">Alíquota do ISS (%)<x-nfse.input-moeda wire:model="nota.tributacao.aliquota_iss" class="block w-full rounded-md border-gray-300 @error('nota.tributacao.aliquota_iss') border-red-300 @enderror" @error('nota.tributacao.aliquota_iss') aria-invalid="true" @enderror /></label>
        <label class="text-sm">Preencher IBS/CBS<select wire:model.live="nota.tributacao.ibscbs" class="block w-full rounded-md border-gray-300 @error('nota.tributacao.ibscbs') border-red-300 @enderror" @error('nota.tributacao.ibscbs') aria-invalid="true" @enderror><option value="">Selecione</option><option value="1">1 — Sim</option><option value="0">0 — Não</option></select></label>
    </div>
    @if(($nota['tributacao']['ibscbs'] ?? '') === '1')
        @php
            $cstNota = (string) ($nota['tributacao']['cst'] ?? '');
            $classeNota = $classificacoesNota->where('cst', $cstNota)->firstWhere('cclass_trib', $nota['tributacao']['cclass_trib'] ?? null);
            $nbsNota = $servicos->firstWhere('id', (int) ($nota['servico_id'] ?? 0))?->nbs;
        @endphp
        <div class="grid grid-cols-1 gap-4">
            <label class="text-sm">Código de Situação Tributária (CST)<select wire:model.live="nota.tributacao.cst" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@if($cstNota && !$classificacoesNota->contains('cst', $cstNota))<option value="{{ $cstNota }}">{{ $cstNota }} — Indisponível na competência</option>@endif @foreach($classificacoesNota->unique('cst') as $tipo)<option value="{{ $tipo->cst }}">{{ $tipo->cst }} — {{ \App\Services\Nfse\CatalogoTributarioNfse::rotuloCst($tipo->cst, $tipo->descricao_cst) }}</option>@endforeach</select></label>
            <label class="text-sm">Código de Classificação Tributária (cClassTrib)<select wire:model.live="nota.tributacao.cclass_trib" wire:key="classe-nota-{{ $cstNota }}" @disabled(!$cstNota) class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@if(filled($nota['tributacao']['cclass_trib'] ?? null) && !$classeNota)<option value="{{ $nota['tributacao']['cclass_trib'] }}">{{ $nota['tributacao']['cclass_trib'] }} — Indisponível na competência</option>@endif @foreach($classificacoesNota->where('cst', $cstNota) as $classe)<option value="{{ $classe->cclass_trib }}">{{ $classe->cclass_trib }} — {{ $classe->descricao }}</option>@endforeach</select></label>
            @if($classeNota)
                <p class="text-sm text-gray-600">Redução IBS: {{ $classeNota->reducao_ibs !== null ? number_format((float)$classeNota->reducao_ibs, 2, ',', '.').'%' : 'Não informada' }} · Redução CBS: {{ $classeNota->reducao_cbs !== null ? number_format((float)$classeNota->reducao_cbs, 2, ',', '.').'%' : 'Não informada' }}</p>
            @endif
            <label class="text-sm">Item da NBS correspondente ao serviço prestado<input type="text" readonly value="{{ $nbsNota ?: 'NBS não configurada no serviço' }}" class="block w-full rounded-md border-gray-300 bg-gray-50"></label>
            <label class="text-sm">Código indicador da operação (cIndOp)<select wire:model="nota.tributacao.ind_op" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@if(filled($nota['tributacao']['ind_op'] ?? null) && !$indicadoresNota->contains('codigo', $nota['tributacao']['ind_op']))<option value="{{ $nota['tributacao']['ind_op'] }}">{{ $nota['tributacao']['ind_op'] }} — Indisponível na competência</option>@endif @foreach($indicadoresNota as $indicador)<option value="{{ $indicador->codigo }}">{{ $indicador->codigo }} — {{ \App\Services\Nfse\CatalogoIndicadoresNfse::rotuloOperacao($indicador->descricao) }}</option>@endforeach</select></label>
        </div>
    @endif
    <h4 class="font-semibold text-gray-800">Tributação federal</h4>
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        @foreach(['irrf' => 'IRRF retido (R$)', 'csll' => 'Contribuições sociais retidas (R$)', 'inss' => 'Contribuição previdenciária retida (R$)', 'bc_pis_cofins' => 'Base do PIS/COFINS (R$)', 'aliquota_pis' => 'PIS (%)', 'aliquota_cofins' => 'COFINS (%)'] as $campo => $rotulo)
            <label class="text-sm">{{ $rotulo }}<x-nfse.input-moeda wire:model="nota.tributacao.{{ $campo }}" class="block w-full rounded-md border-gray-300 @error('nota.tributacao.'.$campo) border-red-300 @enderror" /></label>
        @endforeach
        <label class="text-sm">Situação do PIS/COFINS<select wire:model="nota.tributacao.pis_cofins_situacao" class="block w-full rounded-md border-gray-300 @error('nota.tributacao.pis_cofins_situacao') border-red-300 @enderror" @error('nota.tributacao.pis_cofins_situacao') aria-invalid="true" @enderror><option value="">Selecione</option><option value="01">01 — Alíquota básica</option><option value="02">02 — Alíquota diferenciada</option><option value="04">04 — Revenda monofásica</option><option value="05">05 — Substituição tributária</option><option value="06">06 — Alíquota zero</option><option value="07">07 — Isenta</option><option value="08">08 — Sem incidência</option><option value="09">09 — Suspensa</option><option value="49">49 — Outras operações de saída</option></select></label>
        <label class="text-sm">Retenção de PIS/COFINS/CSLL<select wire:model="nota.tributacao.pis_cofins_retencao" class="block w-full rounded-md border-gray-300 @error('nota.tributacao.pis_cofins_retencao') border-red-300 @enderror" @error('nota.tributacao.pis_cofins_retencao') aria-invalid="true" @enderror><option value="">Selecione</option><option value="0">0 — Sem retenção</option><option value="3">3 — PIS, COFINS e CSLL retidos</option><option value="4">4 — PIS e COFINS retidos</option><option value="5">5 — Somente PIS retido</option><option value="6">6 — Somente COFINS retido</option><option value="7">7 — COFINS e CSLL retidos</option><option value="8">8 — Somente CSLL retida</option><option value="9">9 — PIS e CSLL retidos</option></select></label>
    </div>
    <h4 class="font-semibold text-gray-800">Percentuais aproximados de tributos</h4>
    @php
        $servicoIbpt = $servicos->firstWhere('id', (int) ($nota['servico_id'] ?? 0));
        $avisoIbpt = $servicoIbpt && $empresa ? \App\Services\Nfse\TabelaIbptNfse::aviso(app(\App\Services\Nfse\TabelaIbptNfse::class)->paraServico($empresa, $servicoIbpt->nbs, $servicoIbpt->codigo_tributacao_nacional)) : null;
    @endphp
    @if($avisoIbpt)<p class="text-sm text-amber-900 bg-amber-50 border border-amber-200 rounded-md p-3">{{ $avisoIbpt }}</p>@endif
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        @foreach(['percentual_federal' => 'Federal (%)', 'percentual_estadual' => 'Estadual (%)', 'percentual_municipal' => 'Municipal (%)'] as $campo => $rotulo)
            <label class="text-sm">{{ $rotulo }}<x-nfse.input-moeda wire:model="nota.tributacao.{{ $campo }}" class="block w-full rounded-md border-gray-300 @error('nota.tributacao.'.$campo) border-red-300 @enderror" /></label>
        @endforeach
    </div>
</div>
