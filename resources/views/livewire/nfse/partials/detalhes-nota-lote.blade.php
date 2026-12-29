<div class="mt-4 border border-gray-300 rounded-lg p-4 space-y-3" wire:key="detalhe-nota-{{ $notaDetalhesId }}-{{ $notaDetalhesLoteId ?? 'rascunho' }}" x-data x-init="$nextTick(() => $el.scrollIntoView({block: 'start'}))">
    <div class="flex flex-wrap justify-between gap-2">
        <h3 class="font-bold text-xl">Nota #{{ $notaDetalhesId }} — detalhes para emissão</h3>
        <button type="button" wire:click="fecharNota" class="text-blue-600">Fechar</button>
    </div>
    @php
        $snap = $dadosNota['snapshot'] ?? [];
        $tributos = $snap['tributacao'] ?? [];
        $refs = $snap['perfis_tributarios'] ?? [];
        $envio = $dadosNota['dados_envio'] ?? null;
        $camposEndereco = ['cep'=>'CEP','logradouro'=>'Logradouro','numero'=>'Número','complemento'=>'Complemento','bairro'=>'Bairro','municipio'=>'Município','uf'=>'UF','codigo_municipio_ibge'=>'IBGE'];
    @endphp
    @include('livewire.nfse.partials.historico-processamento', ['historicoNotaId'=>$notaDetalhesId, 'historicoEmpresaId'=>$empresaId, 'portalHistorico'=>$notaDetalhes?->portal ?? [], 'historicoLoteId'=>$notaDetalhesLoteId])
    <p class="text-sm text-gray-600">Dados registrados na nota. Esta visualização não transmite nem altera documentos.</p>
    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div><p class="text-sm text-gray-600">Competência</p><strong>{{ substr((string)($dadosNota['competencia'] ?? ''), 0, 10) }}</strong></div>
        <div><p class="text-sm text-gray-600">Valor</p><strong>R$ {{ \App\Services\Nfse\ConferenciaNfse::formatarValor((string) ($dadosNota['valor'] ?? '0.00')) }}</strong></div>
        <div><p class="text-sm text-gray-600">Situação</p><strong>{{ $notaDetalhes?->situacaoOperacional() ?? 'Histórico do lote' }}</strong></div>
    </div>
    <div class="border-t pt-4 grid grid-cols-1 md:grid-cols-2 gap-4">
        @foreach(['prestador'=>'Prestador','tomador'=>'Tomador'] as $chave=>$titulo)
            <div>
                <h4 class="font-bold">{{ $titulo }}</h4>
                <p>{{ data_get($snap, $chave.'.razao_social') ?: data_get($snap, $chave.'.nome', '—') }}</p>
                <p class="text-sm">{{ data_get($snap, $chave.'.cnpj') ?: data_get($snap, $chave.'.documento', '—') }}</p>
                @foreach($camposEndereco as $campo=>$rotulo)
                    <p class="text-sm"><strong>{{ $rotulo }}:</strong> {{ data_get($snap,$chave.'.'.$campo) ?: '—' }}</p>
                @endforeach
                <p class="text-sm"><strong>Inscrição municipal:</strong> {{ data_get($snap,$chave.'.inscricao_municipal') ?: '—' }}</p>
                @if($chave === 'tomador')
                    <p class="text-sm"><strong>E-mail:</strong> {{ data_get($snap,'tomador.email') ?: '—' }}</p>
                    <p class="text-sm"><strong>Telefone:</strong> {{ data_get($snap,'tomador.telefone') ?: '—' }}</p>
                @endif
            </div>
        @endforeach
    </div>
    <div class="border-t pt-4">
        <h4 class="font-bold">Serviço prestado</h4>
        <p>{{ data_get($snap,'servico.nome') ?: '—' }}</p>
        <p class="text-sm">{{ $dadosNota['descricao'] ?? '—' }}</p>
        @foreach(['codigo_tributacao_nacional'=>'Código nacional','codigo_tributacao_municipal'=>'Código municipal','nbs'=>'NBS'] as $campo=>$rotulo)
            <p class="text-sm"><strong>{{ $rotulo }}:</strong> {{ data_get($snap,'servico.'.$campo) ?: '—' }}</p>
        @endforeach
    </div>
    <div class="border-t pt-4">
        <h4 class="font-bold">Tributação da nota</h4>
        <p class="text-sm text-gray-600">Perfil da empresa: {{ $refs['empresa'] ?? 'Não vinculado' }} · Perfil do serviço: {{ $refs['servico'] ?? 'Não vinculado' }}</p>
        <div class="overflow-x-auto mt-3"><table class="min-w-full text-sm"><thead><tr><th class="text-left p-2">Campo</th><th class="text-left p-2">Gravado na nota</th>@if($podeAtualizarNota)<th class="text-left p-2">Padrão vigente</th>@endif</tr></thead><tbody>
            @foreach(\App\Services\Nfse\NotaPortalNfse::ROTULOS_TRIBUTARIOS as $campo=>$rotulo)
                @php
                    $valor = $tributos[$campo] ?? null;
                    $padrao = $padroesNota[$campo] ?? null;
                    $formatar = fn ($v) => blank($v) ? '—' : match($campo) {
                        'municipio_prestacao' => (app(\App\Services\Nfse\MunicipiosIbge::class)->rotulo((string) $v) ?? $v).' ('.$v.')',
                        'ibscbs' => (string)$v === '1' ? '1 — Sim' : '0 — Não',
                        default => (string)$v,
                    };
                @endphp
                <tr class="border-b"><td class="p-2">{{ $rotulo }}</td><td class="p-2 {{ blank($valor) && filled($padrao) ? 'text-red-700' : '' }}">{{ $formatar($valor) }}</td>@if($podeAtualizarNota)<td class="p-2">{{ $formatar($padrao) }}</td>@endif</tr>
            @endforeach
        </tbody></table></div>
    </div>
    @if($itemNota['mensagem'] ?? false)
        <p class="text-sm"><strong>Último resultado:</strong> {{ $itemNota['mensagem'] }}</p>
    @endif
    @php($pendencias = array_unique(array_merge($itemNota['erros'] ?? [], $errosNota)))
    @if($pendencias)
        <div class="border border-red-300 rounded-md p-3 text-red-700">
            <strong>Pendências de validação</strong>
            @foreach($pendencias as $pendencia)<p class="text-sm">{{ $pendencia }}</p>@endforeach
        </div>
    @endif
    @if($podeAtualizarNota)
        <button type="button" wire:click="atualizarDadosNota({{ $notaDetalhesId }}, {{ $notaDetalhes->versao }}, {{ $notaDetalhesLoteId ?? 'null' }})" wire:confirm="Atualizar os dados cadastrais e substituir os parâmetros tributários padrão pelos perfis vigentes? Valor, descrição e retenções específicas da operação serão preservados. Confira antes de emitir." wire:loading.attr="disabled" class="bg-blue-600 text-white px-4 py-2 rounded-lg">Atualizar dados e tributação</button>
        @if(app(\App\Services\Nfse\PreparacaoNfse::class)->podeConfigurarEmpresa())
            <a href="{{ route('nfse.perfis-tributarios') }}" target="_blank" rel="noopener" class="text-blue-600 ie-list-action">Configurar perfis tributários</a>
        @endif
    @endif
    <details class="border rounded-md p-3">
        <summary class="font-medium">Dados técnicos encaminhados ao robô</summary>
        @if($envio)
            <p class="text-sm text-gray-600">Última tentativa registrada: {{ $envio['data'] ?? '' }} · {{ $envio['acao'] ?? '' }} · Versão {{ $envio['versao'] ?? '' }}. O registro não comprova autorização fiscal.</p>
            <pre class="overflow-auto text-xs">{{ json_encode($envio['nota'] ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) }}</pre>
        @else
            <p class="text-sm text-gray-600">Nenhum envio técnico registrado para esta nota. Abaixo, dados locais para conferência.</p>
            <pre class="overflow-auto text-xs">{{ json_encode(['competencia'=>$dadosNota['competencia'] ?? null, 'valor'=>$dadosNota['valor'] ?? null, 'descricao'=>$dadosNota['descricao'] ?? null, 'snapshot'=>$snap], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) }}</pre>
        @endif
    </details>
    @if(filled($dadosNota['resumo_portal'] ?? null))
        @include('livewire.nfse.partials.resumo-portal-nota', ['textoResumoPortal' => $dadosNota['resumo_portal'], 'resumoExpandido' => false])
    @endif
</div>
