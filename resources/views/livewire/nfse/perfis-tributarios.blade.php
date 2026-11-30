<div class="{{ $servicoFixoId !== null ? 'mt-4' : 'max-w-7xl mx-auto p-6' }}">
    <div class="{{ $servicoFixoId !== null ? '' : 'bg-white rounded-lg shadow-md p-6' }}">
        <div class="flex flex-wrap justify-between gap-3">
            <h1 class="text-2xl font-bold">{{ $servicoFixoId !== null ? 'Tributação do serviço' : 'Perfis tributários de NFS-e' }}</h1>
            @if($servicoFixoId === null && app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurar())<a href="{{ route('nfse.homologacao') }}" class="text-blue-600">Homologação</a>@endif
        </div>
        @if($servicoFixoId !== null)
            <p class="mt-2 text-gray-600">{{ $servicoFixo?->codigo }} — {{ $servicoFixo?->nome }}</p>
            <p class="mt-2 text-gray-600">As regras deste serviço são aplicadas conforme a vigência da nota. O regime e a apuração são definidos no perfil da empresa. <a href="{{ route('nfse.perfis-tributarios') }}" class="text-blue-600">Configurar perfil da empresa</a></p>
        @else
            <p class="mt-2 text-gray-600">Cadastre primeiro o perfil da empresa (regime e apuração). Depois, cadastre as regras por serviço. A emissão pelo portal combina os dados vigentes do prestador e do serviço; sem regra específica utiliza os padrões declarados no perfil geral.</p>
        @endif
        <p class="mt-3 bg-amber-50 border border-amber-300 rounded-md p-3 text-sm text-amber-900">Cadastro declaratório. Não há cálculo automático, validação oficial de CST/cClassTrib ou emissão de produção. Casos fora do gerador simplificado permanecem bloqueados.</p>
        @if(session('nfse_perfil_mensagem') && ! $errors->any())<p role="status" class="mt-3">{{ session('nfse_perfil_mensagem') }}</p>@endif
        @if($errors->any())<div role="alert" class="mt-3 border border-red-300 rounded-md p-3 text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif
        @if(!$empresa)
            <p class="mt-4">Selecione o prestador no cabeçalho.</p>
        @else
            <p class="mt-4"><strong>{{ $empresa->razao_social ?: $empresa->nome }}</strong> · {{ $empresa->cnpj }}</p>
            @if($formularioAberto)
            <div class="flex flex-wrap items-center justify-between gap-3 mt-4">
                <h2 class="font-bold text-xl">{{ $perfilEditandoId ? 'Editar perfil do mês' : 'Nova versão tributária' }}</h2>
                <button type="button" wire:click="voltarListagem" class="text-blue-700">Voltar à listagem</button>
            </div>
            <form wire:submit="salvar" class="mt-4 space-y-5">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    @if($servicoFixoId === null)
                        <label class="text-sm">Aplicação<select wire:model.live="servicoId" @disabled($perfilEditandoId !== null) class="block w-full rounded-md border-gray-300"><option value="">Padrão da empresa</option>@foreach($servicos->where('ativo',true) as $s)<option value="{{ $s->id }}">{{ $s->codigo }} — {{ $s->nome }}</option>@endforeach</select></label>
                    @else
                        <label class="text-sm">Serviço<input type="text" readonly value="{{ $servicoFixo?->nome }}" class="block w-full rounded-md border-gray-300 bg-gray-50"></label>
                    @endif
                    <label class="text-sm">Vigência a partir de<input type="month" wire:model.live="vigencia" required @disabled($perfilEditandoId !== null) class="block w-full rounded-md border-gray-300"></label>
                    @if($servicoId === '')
                    <label class="text-sm">Regime tributário<select wire:model.live="form.regime" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="mei">MEI</option><option value="simples_nacional">Simples Nacional</option><option value="normal">Regime normal</option></select></label>
                    @if($form['regime']==='simples_nacional')<label class="text-sm md:col-span-3">Regime de apuração no Simples Nacional<select wire:model="form.regApTribSN" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@foreach(\App\Services\Nfse\PerfisTributariosNfse::REGIMES_APURACAO_SN as $codigo => $rotulo)<option value="{{ $codigo }}">{{ $codigo }} — {{ $rotulo }}</option>@endforeach</select></label>@endif
                    @else
                        <p class="text-sm text-gray-600 md:col-span-3">Regime, apuração e regime especial serão recuperados do perfil vigente da empresa.</p>
                    @endif
                </div>
                                    @if($servicoId === '')
                        <label class="text-sm">Regime especial<select wire:model.live="form.regime_especial" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="nao">0 — Nenhum</option><option value="sim">Possui regime especial</option><option value="indefinido">A definir</option></select></label>
                        @if($form['regime_especial'] === 'sim')
                            <label class="text-sm">Código do regime especial<select wire:model="form.regime_especial_codigo" class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@foreach(\App\Services\Nfse\PerfisTributariosNfse::REGIMES_ESPECIAIS as $codigo => $rotulo)@if($codigo != 0)<option value="{{ $codigo }}">{{ $codigo }} — {{ $rotulo }}</option>@endif @endforeach</select></label>
                        @endif
                    @endif

                @if($servicoId === '')
                    <label class="block text-sm"><input type="checkbox" wire:model.live="padraoServicos"> Também cadastrar regras padrão para os serviços sem perfil específico</label>
                @endif
                @if($servicoId !== '' || $padraoServicos)
                <h2 class="font-bold border-t pt-4">Regras do serviço</h2>
                <livewire:nfse.seletor-municipio wire:model="form.municipio_prestacao" wire:key="municipio-perfil" />
                 <p class="text-sm text-gray-600">Por padrão, utiliza o município da empresa emissora. Altere somente quando o serviço for prestado em outro município.</p>
                <h2 class="font-bold border-t pt-4">Tributação Municipal — ISSQN</h2>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <label class="text-sm">Tributação do ISSQN<select wire:model="form.iss" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@foreach(['tributado'=>'1 — Operação tributável','imune'=>'Imune','isento'=>'Isento','nao_incidente'=>'Não incidente','exportacao'=>'Exportação','suspenso'=>'Suspenso','outro'=>'Outro / revisar'] as $v=>$l)<option value="{{ $v }}">{{ $l }}</option>@endforeach</select></label>
                    <label class="text-sm">Retenção de ISS<select wire:model="form.iss_retido" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="nao">Não retido</option><option value="tomador">Tomador</option><option value="intermediario">Intermediário</option><option value="indefinido">A definir</option></select></label>
                    <label class="text-sm">Alíquota ISS (%) — se aplicável<x-nfse.input-moeda wire:model="form.aliquota_iss" placeholder="Ex.: 2,00" class="block w-full rounded-md border-gray-300" /></label>
                    @foreach(['deducoes_beneficios'=>'Deduções ou benefícios'] as $campo=>$label)
                        <label class="text-sm">{{ $label }}<select wire:model="form.{{ $campo }}" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="nao">Não</option><option value="sim">Sim</option><option value="indefinido">A definir</option></select></label>
                    @endforeach
                </div>
                <h2 class="font-bold border-t pt-4">Tributação Federal — retenções</h2>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    @foreach(\App\Services\Nfse\PerfisTributariosNfse::RETENCOES as $campo)
                        <label class="text-sm">{{ strtoupper($campo) }} retido<select wire:model="form.retencoes.{{ $campo }}" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="nao">Não</option><option value="sim">Sim</option><option value="indefinido">A definir</option></select></label>
                    @endforeach
                </div>
                <h2 class="font-bold border-t pt-4">PIS e COFINS do serviço</h2>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <label class="text-sm">CST PIS/COFINS<select wire:model="form.pis_cofins_situacao" class="block w-full rounded-md border-gray-300"><option value="">Não configurado</option><option value="01">01 — Alíquota básica</option><option value="02">02 — Alíquota diferenciada</option><option value="04">04 — Revenda monofásica</option><option value="05">05 — Substituição tributária</option><option value="06">06 — Alíquota zero</option><option value="07">07 — Isenta</option><option value="08">08 — Sem incidência</option><option value="09">09 — Suspensa</option><option value="49">49 — Outras operações de saída</option></select></label>
                    @foreach(['aliquota_pis' => 'PIS (%)', 'aliquota_cofins' => 'COFINS (%)'] as $campo => $rotulo)
                        <label class="text-sm">{{ $rotulo }}<x-nfse.input-moeda wire:model="form.{{ $campo }}" placeholder="Ex.: 0,65" class="block w-full rounded-md border-gray-300" /></label>
                    @endforeach
                </div>
                <h2 class="font-bold border-t pt-4">Reforma Tributária — IBS/CBS</h2>
                <label class="block text-sm max-w-xl">Preenchimento do grupo IBS/CBS<select wire:model.live="form.ibscbs" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="dispensado">Dispensado conforme regra aplicável</option><option value="exigido">Exigido</option><option value="indefinido">A definir</option></select></label>
                @php
                    $opcoesComboClassificacao = $opcoesClasse->map(fn ($classe) => ['valor' => $classe->cclass_trib, 'titulo' => $classe->cclass_trib.' — '.$classe->descricao, 'detalhe' => $classe->descricao_cst])->all();
                    $opcoesComboIndicador = $indicadores->map(fn ($indicador) => ['valor' => $indicador->codigo, 'titulo' => $indicador->codigo.' — '.\App\Services\Nfse\CatalogoIndicadoresNfse::rotuloOperacao($indicador->descricao), 'detalhe' => ''])->all();
                    $rotuloIndicador = $indicadorEscolhido ? $indicadorEscolhido->codigo.' — '.\App\Services\Nfse\CatalogoIndicadoresNfse::rotuloOperacao($indicadorEscolhido->descricao) : '';
                @endphp
                <label class="block text-sm font-medium">Código de Situação Tributária (CST)
                    <select wire:model.live="form.cst" class="block w-full rounded-md border-gray-300">
                        <option value="">Selecione o CST</option>
                        @if(filled($form['cst']) && !$tipos->contains('cst', $form['cst']))<option value="{{ $form['cst'] }}">{{ $form['cst'] }} — Indisponível na competência</option>@endif
                        @foreach($tipos as $tipo)<option value="{{ $tipo->cst }}">{{ $tipo->cst }} — {{ \App\Services\Nfse\CatalogoTributarioNfse::rotuloCst($tipo->cst, $tipo->descricao_cst) }}</option>@endforeach
                    </select>
                </label>
                @if($tipos->isEmpty())<p class="text-sm text-amber-900">Não há situações tributárias disponíveis na competência. Confira a vigência e a instalação do catálogo fiscal.</p>@endif
                <div>
                    <p class="text-sm font-medium">Código de Classificação Tributária (cClassTrib)</p>
                    @if(blank($form['cst']))
                        <p class="text-sm text-gray-600">Selecione primeiro o CST.</p>
                    @elseif(filled($form['cclass_trib'] ?? null) && ! $classificacaoEscolhida)
                        <div class="mt-1 flex items-start justify-between gap-3 border border-amber-300 rounded-md p-3 bg-amber-50">
                            <p class="text-sm text-amber-900">{{ $form['cclass_trib'] }} — classificação indisponível na competência.</p>
                            <button type="button" wire:click="limparClassificacao" class="text-blue-700 text-sm shrink-0">Trocar</button>
                        </div>
                    @else
                        <x-nfse.combobox :selecionado="(bool) $classificacaoEscolhida" :rotulo="$classificacaoEscolhida ? $classificacaoEscolhida->cclass_trib.' — '.$classificacaoEscolhida->descricao : ''" busca-model="buscaClassificacao" :busca-valor="$buscaClassificacao" :resultados="$opcoesComboClassificacao" selecionar-method="escolherClassificacao" limpar-method="limparClassificacao" :largo="true" placeholder="Busque código ou descrição da classificação" vazio="Nenhuma classificação deste CST encontrada." :sem-resultados="! $classificacaoEscolhida && $opcoesComboClassificacao === []" />
                    @endif
                    @if($classificacaoEscolhida)
                        <div class="grid grid-cols-2 gap-3 mt-3">
                            <div class="border border-gray-200 rounded-md p-3 text-sm">Redução IBS: <strong>{{ $classificacaoEscolhida->reducao_ibs !== null ? number_format((float) $classificacaoEscolhida->reducao_ibs, 2, ',', '.').'%' : 'Não informada' }}</strong></div>
                            <div class="border border-gray-200 rounded-md p-3 text-sm">Redução CBS: <strong>{{ $classificacaoEscolhida->reducao_cbs !== null ? number_format((float) $classificacaoEscolhida->reducao_cbs, 2, ',', '.').'%' : 'Não informada' }}</strong></div>
                        </div>
                    @endif
                </div>
                @if($servicoNbs)
                    <div>
                        <p class="text-sm font-medium">Item da NBS correspondente ao serviço prestado</p>
                        @if($erroCatalogoNbs)
                            <p class="text-sm text-amber-900">Catálogo NBS indisponível. Confira a instalação dos recursos oficiais.</p>
                        @elseif($alterandoNbs)
                            <x-nfse.combobox :selecionado="filled($nbsPendente)" :rotulo="$nbsPendente ? $nbsPendente.' — '.$descricaoNbsPendente : ''" busca-model="buscaNbs" :busca-valor="$buscaNbs" :resultados="$opcoesNbs" selecionar-method="escolherNbs" limpar-method="limparNbsPendente" :largo="true" placeholder="Busque qualquer NBS pelo código ou descrição" vazio="Nenhuma NBS encontrada." :sem-resultados="$opcoesNbs === []" />
                            <div class="flex flex-wrap gap-2 mt-2">
                                <button type="button" wire:click="salvarNbs" @disabled(!$nbsPendente) wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-md disabled:opacity-50">Salvar NBS no serviço</button>
                                <button type="button" wire:click="cancelarNbs" class="text-blue-700">Cancelar alteração</button>
                            </div>
                        @else
                            <div class="flex items-center gap-3 border border-gray-300 rounded-md p-3">
                                <span class="flex-1 text-sm">{{ $servicoNbs->nbs ? $servicoNbs->nbs.' — '.($descricaoNbs ?? 'Código não localizado no catálogo') : 'NBS não configurada' }}</span>
                                @if($servicoNbs->ativo)<button type="button" wire:click="alterarNbs" class="text-blue-700 text-sm">Selecionar / alterar NBS</button>@endif
                            </div>
                        @endif
                        <p class="text-sm text-gray-600">A NBS pertence ao cadastro do serviço, não à versão do perfil. Notas anteriores preservam seus dados.</p>
                    </div>
                @endif
                <div>
                    <p class="text-sm font-medium">Código indicador da operação (cIndOp)</p>
                    @if(filled($form['ind_op'] ?? null) && ! $indicadorEscolhido)
                        <div class="mt-1 flex items-start justify-between gap-3 border border-amber-300 rounded-md p-3 bg-amber-50">
                            <p class="text-sm text-amber-900">O indicador desta versão não está disponível na competência.</p>
                            <button type="button" wire:click="limparIndicador" class="text-blue-700 text-sm shrink-0">Trocar</button>
                        </div>
                    @else
                        <x-nfse.combobox :selecionado="(bool) $indicadorEscolhido" :rotulo="$rotuloIndicador" busca-model="buscaIndicador" :busca-valor="$buscaIndicador" :resultados="$opcoesComboIndicador" selecionar-method="escolherIndicador" limpar-method="limparIndicador"  :largo="true" placeholder="Busque código ou descrição da operação" vazio="Nenhum indicador encontrado." :sem-resultados="! $indicadorEscolhido && $opcoesComboIndicador === []" />
                    @endif
                </div>
                @if($indicadorEscolhido)<p class="text-sm text-gray-600">{{ $indicadorEscolhido->fundamento }}</p>@endif
                <h2 class="font-bold border-t pt-4">Percentuais aproximados de tributos (não são alíquotas de retenção)</h2>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    @foreach(['pTotTribFed'=>'Federal','pTotTribEst'=>'Estadual','pTotTribMun'=>'Municipal'] as $campo=>$label)
                        <label class="text-sm">{{ $label }} (%)<x-nfse.input-moeda wire:model="form.percentuais_tributos.{{ $campo }}" required placeholder="0,00" class="block w-full rounded-md border-gray-300" /></label>
                    @endforeach
                </div>
                @endif
                <label class="block text-sm">Fundamento e orientações do responsável fiscal<textarea wire:model="form.fundamento" required rows="3" maxlength="2000" class="block w-full rounded-md border-gray-300" placeholder="Regra, referência normativa, aplicabilidade e ressalvas."></textarea></label>
                <label class="block text-sm"><input type="checkbox" wire:click="confirmarRevisao" @checked($confirmado) required> Confirmei os dados e a vigência. {{ $perfilEditandoId ? 'As alterações serão registradas no histórico. Notas já emitidas não serão alteradas.' : 'Uma nova vigência não sobrescreve o histórico.' }}</label>
                <div class="flex flex-wrap gap-2">
                    <button type="submit" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-md">{{ $perfilEditandoId ? 'Salvar alterações' : 'Registrar versão tributária' }}</button>
                    <button type="button" wire:click="voltarListagem" class="bg-gray-50 px-4 py-2 rounded-md">Cancelar</button>
                </div>
            </form>
            @else
            <div class="flex flex-wrap items-center justify-between gap-3 mt-6">
                <h2 class="font-bold text-xl">Histórico de versões</h2>
                @if($servicoFixoId === null || $servicoFixo?->ativo)<button type="button" wire:click="novoPerfil" class="bg-blue-600 text-white px-4 py-2 rounded-lg">{{ $servicoFixoId !== null ? '+ Configurar tributação / nova vigência' : '+ Novo perfil tributário' }}</button>@else<p class="text-sm text-gray-600">Ative o serviço para registrar nova vigência.</p>@endif
            </div>
            <p class="text-sm text-gray-600">Na emissão pelo portal, a versão do serviço determina suas regras e a versão da empresa determina o regime do prestador. Edite o perfil do mês atual para corrigir dados ou copie uma versão para registrar outra vigência.</p>
            @forelse($perfis as $p)
                @php($impedimentos = app(\App\Services\Nfse\PerfisTributariosNfse::class)->impedimentos($p,$cfg))
                <div wire:key="perfil-{{ $p->id }}" class="border-b p-3 text-sm">
                    <div class="flex flex-wrap justify-between gap-2"><strong>#{{ $p->id }} · {{ $p->servico_id ? ($servicos->firstWhere('id',$p->servico_id)?->nome ?? 'Serviço #'.$p->servico_id) : 'Padrão da empresa' }} · {{ $p->vigencia->format('m/Y') }}</strong>@if($p->vigencia->format('Y-m') === now()->format('Y-m') && (!$p->servico_id || $servicos->firstWhere('id', $p->servico_id)?->ativo))<button type="button" wire:click="editarPerfil({{ $p->id }})" class="text-blue-600">Editar perfil do mês</button>@endif @if(app(\App\Services\Nfse\PreparacaoNfse::class)->podeGerenciarPerfis() && ($servicoFixoId === null || $servicoFixo?->ativo))<button type="button" wire:click="copiar({{ $p->id }})" class="text-blue-600">Copiar para nova vigência</button>@endif</div>
                    <p>{{ $p->dados['regime'] }} @if(isset($p->dados['iss'])) · ISS {{ $p->dados['iss'] }} · IBS/CBS {{ $p->dados['ibscbs'] }} @else · Perfil exclusivo do prestador @endif @if(filled($p->dados['cst'] ?? null)) · CST {{ $p->dados['cst'] }} / {{ $p->dados['cclass_trib'] }} @endif @if(filled($p->dados['ind_op'] ?? null)) · cIndOp {{ $p->dados['ind_op'] }} @endif</p>
                    @if($ref = $referencias->get($p->classificacao_catalogo_id))
                        <p class="text-gray-600">Referência registrada: {{ $ref->versao }} ({{ $ref->fonte }}, {{ $ref->publicada_em }}) — {{ $ref->descricao }}</p>
                    @elseif(filled($p->dados['cclass_trib'] ?? null))
                        <p class="text-amber-900">Classificação declarada sem vínculo a versão de catálogo.</p>
                    @endif
                    @if($refInd = $referenciasIndop->get($p->indop_catalogo_id))
                        <p class="text-gray-600">Referência cIndOp: {{ $refInd->versao }} — {{ $refInd->descricao }}</p>
                    @elseif(filled($p->dados['ind_op'] ?? null))
                        <p class="text-amber-900">Indicador declarado sem vínculo a edição do catálogo.</p>
                    @endif
                    <p class="text-gray-600 whitespace-pre-wrap">{{ $p->dados['fundamento'] }}</p>
                    @if($impedimentos && isset($p->dados['iss']))<p class="text-red-700">Impedimentos da DPS de homologação: {{ implode(' ', $impedimentos) }}</p>@elseif(isset($p->dados['iss']))<p class="text-gray-600">Compatível com o recorte local, sujeito à conferência e homologação.</p>@endif
                </div>
            @empty<p class="mt-3 text-gray-600">Nenhum perfil cadastrado.</p>@endforelse
            {{ $perfis->links() }}
            @endif
        @endif
    </div>
</div>
