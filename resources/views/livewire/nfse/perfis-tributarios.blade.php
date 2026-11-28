<div class="max-w-7xl mx-auto p-6">
    <div class="bg-white rounded-lg shadow-md p-6">
        <div class="flex flex-wrap justify-between gap-3">
            <h1 class="text-2xl font-bold">Perfis tributários de NFS-e</h1>
            <a href="{{ route('nfse.homologacao') }}" class="text-blue-600">Homologação</a>
        </div>
        <p class="mt-2 text-gray-600">Cadastre a regra geral da empresa e, quando necessário, uma regra completa por serviço. A versão vigente na competência da nota é utilizada na preparação da DPS, independentemente de sua origem.</p>
        <p class="mt-3 bg-amber-50 border border-amber-300 rounded-md p-3 text-sm text-amber-900">Cadastro declaratório. Não há cálculo automático, validação oficial de CST/cClassTrib ou emissão de produção. Casos fora do gerador simplificado permanecem bloqueados.</p>
        @if(session('nfse_perfil_mensagem'))<p role="status" class="mt-3">{{ session('nfse_perfil_mensagem') }}</p>@endif
        @if($errors->any())<div role="alert" class="mt-3 border border-red-300 rounded-md p-3 text-red-700">@foreach($errors->all() as $erro)<p>{{ $erro }}</p>@endforeach</div>@endif
        @if(!$empresa)
            <p class="mt-4">Selecione o prestador no cabeçalho.</p>
        @else
            <p class="mt-4"><strong>{{ $empresa->razao_social ?: $empresa->nome }}</strong> · {{ $empresa->cnpj }}</p>
            @if($formularioAberto)
            <div class="flex flex-wrap items-center justify-between gap-3 mt-4">
                <h2 class="font-bold text-xl">Nova versão tributária</h2>
                <button type="button" wire:click="voltarListagem" class="text-blue-700">Voltar à listagem</button>
            </div>
            <form wire:submit="salvar" class="mt-4 space-y-5">
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <label class="text-sm">Aplicação<select wire:model="servicoId" class="block w-full rounded-md border-gray-300"><option value="">Padrão da empresa</option>@foreach($servicos->where('ativo',true) as $s)<option value="{{ $s->id }}">{{ $s->codigo }} — {{ $s->nome }}</option>@endforeach</select></label>
                    <label class="text-sm">Vigência a partir de<input type="month" wire:model.live="vigencia" required class="block w-full rounded-md border-gray-300"></label>
                    <label class="text-sm">Regime tributário<select wire:model.live="form.regime" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="mei">MEI</option><option value="simples_nacional">Simples Nacional</option><option value="normal">Regime normal</option></select></label>
                    @if($form['regime']==='simples_nacional')<label class="text-sm md:col-span-3">Regime de apuração no Simples Nacional<select wire:model="form.regApTribSN" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@foreach(\App\Services\Nfse\PerfisTributariosNfse::REGIMES_APURACAO_SN as $codigo => $rotulo)<option value="{{ $codigo }}">{{ $rotulo }}</option>@endforeach</select></label>@endif
                    <livewire:nfse.seletor-municipio wire:model="form.municipio_prestacao" wire:key="municipio-perfil" />
                </div>
                <h2 class="font-bold border-t pt-4">ISS e retenções</h2>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <label class="text-sm">Tratamento do ISS<select wire:model="form.iss" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option>@foreach(['tributado'=>'Tributado','imune'=>'Imune','isento'=>'Isento','nao_incidente'=>'Não incidente','exportacao'=>'Exportação','suspenso'=>'Suspenso','outro'=>'Outro / revisar'] as $v=>$l)<option value="{{ $v }}">{{ $l }}</option>@endforeach</select></label>
                    <label class="text-sm">Retenção de ISS<select wire:model="form.iss_retido" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="nao">Não retido</option><option value="tomador">Tomador</option><option value="intermediario">Intermediário</option><option value="indefinido">A definir</option></select></label>
                    <label class="text-sm">Alíquota ISS (%) — se aplicável<input wire:model="form.aliquota_iss" placeholder="Ex.: 2.00" pattern="[0-9]{1,3}\.[0-9]{2}" class="block w-full rounded-md border-gray-300"></label>
                    @foreach(['regime_especial'=>'Regime especial','deducoes_beneficios'=>'Deduções ou benefícios'] as $campo=>$label)
                        <label class="text-sm">{{ $label }}<select wire:model="form.{{ $campo }}" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="nao">Não</option><option value="sim">Sim</option><option value="indefinido">A definir</option></select></label>
                    @endforeach
                    @foreach(\App\Services\Nfse\PerfisTributariosNfse::RETENCOES as $campo)
                        <label class="text-sm">{{ strtoupper($campo) }} retido<select wire:model="form.retencoes.{{ $campo }}" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="nao">Não</option><option value="sim">Sim</option><option value="indefinido">A definir</option></select></label>
                    @endforeach
                </div>
                <h2 class="font-bold border-t pt-4">Reforma Tributária — IBS/CBS</h2>
                <label class="block text-sm max-w-xl">Preenchimento do grupo IBS/CBS<select wire:model.live="form.ibscbs" required class="block w-full rounded-md border-gray-300"><option value="">Selecione</option><option value="dispensado">Dispensado conforme regra aplicável</option><option value="exigido">Exigido</option><option value="indefinido">A definir</option></select></label>
                <div>
                    <p class="text-sm font-medium">Classificação tributária</p>
                    @if($classificacaoEscolhida)
                        <div class="mt-1 flex items-start justify-between gap-3 border border-gray-300 rounded-md p-3 bg-gray-50">
                            <div>
                                <p class="font-medium">{{ $classificacaoEscolhida->descricao }}</p>
                                <p class="text-sm text-gray-600">{{ $classificacaoEscolhida->descricao_cst }}</p>
                            </div>
                            <button type="button" wire:click="limparClassificacao" class="text-blue-700 text-sm shrink-0">Trocar</button>
                        </div>
                    @elseif(filled($form['cclass_trib']))
                        <div class="mt-1 flex items-start justify-between gap-3 border border-amber-300 rounded-md p-3 bg-amber-50">
                            <p class="text-sm text-amber-900">A classificação desta versão não está disponível na competência.</p>
                            <button type="button" wire:click="limparClassificacao" class="text-blue-700 text-sm shrink-0">Trocar</button>
                        </div>
                    @else
                        <input type="search" wire:model.live.debounce.250ms="buscaClassificacao" placeholder="Busque pela situação, por exemplo imunidade ou alíquota zero" class="mt-1 block w-full rounded-md border-gray-300" aria-label="Buscar classificação tributária">
                        <div class="mt-2 max-h-72 overflow-y-auto border border-gray-200 rounded-md divide-y">
                            @if(mb_strlen(trim($buscaClassificacao)) >= 2)
                                @forelse($opcoesClasse as $classe)
                                    <button type="button" wire:key="classe-{{ $classe->cclass_trib }}" wire:click="escolherClassificacao('{{ $classe->cclass_trib }}')" class="block w-full text-left p-2 hover:bg-blue-50">
                                        <span class="font-medium">{{ $classe->descricao }}</span>
                                        <span class="block text-sm text-gray-600">{{ $classe->descricao_cst }}</span>
                                    </button>
                                @empty
                                    <p class="p-2 text-sm text-gray-600">Nenhuma situação encontrada.</p>
                                @endforelse
                            @elseif(blank($form['cst']))
                                @forelse($tipos as $tipo)
                                    <button type="button" wire:key="tipo-{{ $tipo->cst }}" wire:click="escolherTipo('{{ $tipo->cst }}')" class="block w-full text-left p-2 hover:bg-blue-50">{{ $tipo->descricao_cst }}</button>
                                @empty
                                    <p class="p-2 text-sm text-gray-600">Nenhuma classificação disponível nesta competência.</p>
                                @endforelse
                            @else
                                <div class="flex items-center justify-between p-2 bg-gray-50">
                                    <span class="text-sm font-medium">{{ $opcoesClasse->first()->descricao_cst ?? '' }}</span>
                                    <button type="button" wire:click="limparClassificacao" class="text-blue-700 text-sm">Voltar</button>
                                </div>
                                @foreach($opcoesClasse as $classe)
                                    <button type="button" wire:key="situacao-{{ $classe->cclass_trib }}" wire:click="escolherClassificacao('{{ $classe->cclass_trib }}')" class="block w-full text-left p-2 hover:bg-blue-50">{{ $classe->descricao }}</button>
                                @endforeach
                            @endif
                        </div>
                    @endif
                </div>
                <div>
                    <p class="text-sm font-medium">Indicador da operação</p>
                    @if($indicadorEscolhido)
                        <div class="mt-1 flex items-start justify-between gap-3 border border-gray-300 rounded-md p-3 bg-gray-50">
                            <p class="font-medium">{{ \Illuminate\Support\Str::of($indicadorEscolhido->descricao)->before(' | ')->replace(["\r", "\n"], ' ') }}</p>
                            <button type="button" wire:click="limparIndicador" class="text-blue-700 text-sm shrink-0">Trocar</button>
                        </div>
                    @elseif(filled($form['ind_op']))
                        <div class="mt-1 flex items-start justify-between gap-3 border border-amber-300 rounded-md p-3 bg-amber-50">
                            <p class="text-sm text-amber-900">O indicador desta versão não está disponível na competência.</p>
                            <button type="button" wire:click="limparIndicador" class="text-blue-700 text-sm shrink-0">Trocar</button>
                        </div>
                    @else
                        <input type="search" wire:model.live.debounce.250ms="buscaIndicador" placeholder="Busque a operação, por exemplo local ou exportação" class="mt-1 block w-full rounded-md border-gray-300" aria-label="Buscar indicador da operação">
                        <div class="mt-2 max-h-72 overflow-y-auto border border-gray-200 rounded-md divide-y">
                            @forelse($indicadores as $indicador)
                                <button type="button" wire:key="indop-{{ $indicador->codigo }}" wire:click="escolherIndicador('{{ $indicador->codigo }}')" class="block w-full text-left p-2 hover:bg-blue-50">{{ \Illuminate\Support\Str::of($indicador->descricao)->before(' | ')->replace(["\r", "\n"], ' ') }}</button>
                            @empty
                                <p class="p-2 text-sm text-gray-600">Nenhum indicador encontrado.</p>
                            @endforelse
                        </div>
                    @endif
                </div>
                <h2 class="font-bold border-t pt-4">Percentuais aproximados de tributos (não são alíquotas de retenção)</h2>
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    @foreach(['pTotTribFed'=>'Federal','pTotTribEst'=>'Estadual','pTotTribMun'=>'Municipal'] as $campo=>$label)
                        <label class="text-sm">{{ $label }} (%)<input wire:model="form.percentuais_tributos.{{ $campo }}" required placeholder="0.00" pattern="[0-9]{1,3}\.[0-9]{2}" class="block w-full rounded-md border-gray-300"></label>
                    @endforeach
                </div>
                <label class="block text-sm">Fundamento e orientações do responsável fiscal<textarea wire:model="form.fundamento" required rows="3" maxlength="2000" class="block w-full rounded-md border-gray-300" placeholder="Regra, referência normativa, aplicabilidade e ressalvas."></textarea></label>
                <label class="block text-sm"><input type="checkbox" wire:model="confirmado" required> Confirmei os dados e a vigência. Sei que o cadastro não constitui validação fiscal e que uma nova versão não sobrescreve o histórico.</label>
                <div class="flex flex-wrap gap-2">
                    <button type="submit" wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-md">Registrar versão tributária</button>
                    <button type="button" wire:click="voltarListagem" class="bg-gray-50 px-4 py-2 rounded-md">Cancelar</button>
                </div>
            </form>
            @else
            <div class="flex flex-wrap items-center justify-between gap-3 mt-6">
                <h2 class="font-bold text-xl">Histórico de versões</h2>
                <button type="button" wire:click="novoPerfil" class="bg-blue-600 text-white px-4 py-2 rounded-lg">+ Novo perfil tributário</button>
            </div>
            <p class="text-sm text-gray-600">A última versão do serviço na competência prevalece sobre o padrão da empresa. Copie uma versão para registrar outra vigência.</p>
            @forelse($perfis as $p)
                @php($impedimentos = app(\App\Services\Nfse\PerfisTributariosNfse::class)->impedimentos($p,$cfg))
                <div wire:key="perfil-{{ $p->id }}" class="border-b p-3 text-sm">
                    <div class="flex flex-wrap justify-between gap-2"><strong>#{{ $p->id }} · {{ $p->servico_id ? ($servicos->firstWhere('id',$p->servico_id)?->nome ?? 'Serviço #'.$p->servico_id) : 'Padrão da empresa' }} · {{ $p->vigencia->format('m/Y') }}</strong><button type="button" wire:click="copiar({{ $p->id }})" class="text-blue-600">Copiar para nova vigência</button></div>
                    <p>{{ $p->dados['regime'] }} · ISS {{ $p->dados['iss'] }} · IBS/CBS {{ $p->dados['ibscbs'] }} @if($p->dados['cst']) · CST {{ $p->dados['cst'] }} / {{ $p->dados['cclass_trib'] }} @endif</p>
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
                    @if($impedimentos)<p class="text-red-700">Impedimentos atuais: {{ implode(' ', $impedimentos) }}</p>@else<p class="text-gray-600">Compatível com o recorte local, sujeito à conferência e homologação.</p>@endif
                </div>
            @empty<p class="mt-3 text-gray-600">Nenhum perfil cadastrado.</p>@endforelse
            {{ $perfis->links() }}
            @endif
        @endif
    </div>
</div>
