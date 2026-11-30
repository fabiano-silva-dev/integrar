@php
    $eventosProcessamento = \App\Services\Nfse\DiagnosticoEmissaoNfse::historico($historicoEmpresaId,$historicoNotaId);
    if ($historicoLoteId) $eventosProcessamento = $eventosProcessamento->filter(fn ($ev) => (int) ($ev->dados['lote_id'] ?? 0) === (int) $historicoLoteId);
@endphp
<details class="border border-gray-300 rounded-lg p-4" @if(in_array($portalHistorico['estado'] ?? '', ['erro','incerta'], true)) open @endif>
    <summary class="cursor-pointer font-bold">Histórico de processamento</summary>
    <div class="mt-3 space-y-4">
        @forelse($eventosProcessamento->groupBy(fn ($ev) => $ev->dados['operacao'] ?? 'legado')->reverse() as $eventos)
            @php($inicio = $eventos->first())
            <div class="border rounded-md p-3 space-y-2">
                <p class="font-medium">{{ ($inicio->dados['acao'] ?? '') === 'emitir' ? 'Emissão da nota' : 'Preparação da nota no portal' }} — {{ $inicio->dados['data_original'] ?? $inicio->created_at?->format('d/m/Y H:i:s') }}</p>
                @foreach($eventos as $evento)
                    @php($info = $evento->dados)
                    <div class="border-l-2 border-gray-300 pl-3 text-sm">
                        <p class="text-gray-600">{{ $evento->created_at?->format('H:i:s') }} · {{ \App\Services\Nfse\DiagnosticoEmissaoNfse::etapa($info['etapa'] ?? null) }}</p>
                        @if(($info['tipo'] ?? '') === 'resultado')
                            <p class="{{ in_array($info['estado'] ?? '', ['erro','incerta'], true) ? 'text-red-700' : 'text-green-700' }} font-medium">{{ match($info['estado'] ?? '') {'salva'=>'Rascunho confirmado no portal','emitida'=>'Nota emitida','incerta'=>'Emissão sem confirmação','erro'=>'Operação não concluída',default=>'Resultado registrado'} }}</p>
                            @if(filled($info['campo'] ?? null))<p><strong>Campo:</strong> {{ $info['campo'] }}</p>@endif
                            @if(filled($info['mensagem'] ?? null))<p>{{ $info['mensagem'] }}</p>@endif
                            @if(($info['tentativa_emissao'] ?? null) === false)<p>Nenhum comando de emissão registrado nesta tentativa.</p>@endif
                            @if($info['captura'] ?? false)
                                <a class="text-blue-700" target="_blank" rel="noopener noreferrer" href="{{ route('nfse.diagnostico.captura', ['empresa'=>$historicoEmpresaId, 'nota'=>$historicoNotaId, 'atividade'=>$evento->id]) }}">Visualizar tela do portal no momento da falha</a>
                            @endif
                            @if(!empty($info['consultas']))
                                <details><summary class="text-gray-600">Consultas com falha (suporte)</summary>
                                    @foreach($info['consultas'] as $consulta)<p>{{ $consulta['metodo'] }} {{ $consulta['rota'] }} — {{ $consulta['resultado'] }}</p>@endforeach
                                </details>
                            @endif
                            @if(filled($info['codigo'] ?? null))<details><summary class="text-gray-600">Código para suporte</summary>{{ $info['codigo'] }}</details>@endif
                        @elseif(($info['tipo'] ?? '') === 'recuperacao')
                            <p>{{ $info['mensagem'] ?? '' }}</p>
                        @else
                            <p>Etapa iniciada.</p>
                        @endif
                    </div>
                @endforeach
            </div>
        @empty
            @if(filled($portalHistorico['codigo'] ?? null))
                <p class="text-sm">Último retorno: {{ $portalHistorico['mensagem'] ?? 'Sem detalhes disponíveis.' }}</p>
                <p class="text-sm text-gray-600">Esta tentativa ocorreu antes da implantação do histórico detalhado. Não existe captura de tela ou informação adicional registrada.</p>
            @else
                <p class="text-sm text-gray-600">Nenhuma tentativa registrada.</p>
            @endif
        @endforelse
        @if(($portalHistorico['estado'] ?? '') === 'incerta' && ($portalHistorico['dados_envio']['acao'] ?? null) === 'salvar' && ($portalHistorico['tentativa_emissao'] ?? null) === false && ($portalHistorico['codigo'] ?? '') === 'PORTAL_REJECTED')
            <p class="text-sm">A falha anterior ocorreu ao salvar o rascunho. Se estiver em um lote concluído com pendências, use Liberar para correção.</p>
        @elseif(($portalHistorico['estado'] ?? '') === 'incerta')
            <p class="text-sm">Consulte o Portal Nacional antes de qualquer nova emissão. O sistema não repete automaticamente transmissões sem confirmação.</p>
        @elseif(($portalHistorico['estado'] ?? '') === 'erro')
            <p class="text-sm">Confira a pendência, corrija os dados e realize uma nova tentativa.</p>
        @endif
    </div>
</details>
