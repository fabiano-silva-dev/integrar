<?php

namespace App\Services;

use App\Jobs\Nfse\CompletarEnderecoTomadorJob;
use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Models\Nfse\Lote;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class FilaProcessamento
{
    private const TIPOS = [
        \App\Jobs\AutomacaoFiscal\EnriquecerAcervoNfseJob::class => ['acervo', 'Recuperar XML do acervo NFS-e'],
        \App\Jobs\AutomacaoFiscal\ExecutarAutomacaoPortalJob::class => ['portal', 'Automação do portal'],
        'App\\Jobs\\Nfse\\CompletarEnderecoTomadorJob' => ['enderecos', 'Completar endereços via NFS-e'],
        'App\\Jobs\\Nfse\\EmitirNotaLoteJob' => ['emissao', 'Emissão de notas em lote'],
        'App\\Jobs\\AutomacaoFiscal\\BaixarNfseXmlJob' => ['xml', 'Baixar XML de NFS-e'],
        'App\\Jobs\\Nfse\\ValidarAcessoPortalNfseJob' => ['acesso', 'Testar acesso ao portal'],
        'App\\Jobs\\Nfse\\ProcessarSimulacaoNfseJob' => ['simulacao', 'Simulação de NFS-e'],
        'App\\Jobs\\Nfse\\TransmitirDpsRestritaJob' => ['homologacao', 'Transmissão em homologação'],
    ];

    public function autorizar(): void
    {
        $usuario = auth()->user();
        abort_unless($usuario && $usuario->podeAcessarSistema()
            && ($usuario->isSuperAdmin() || $usuario->isEscritorioAdmin() || $usuario->isGerente()), 403);
        if (! $usuario->isSuperAdmin()) OperadoraContext::requireId();
    }

    private function empresas()
    {
        $this->autorizar();
        return Empresa::withoutGlobalScope('operadora')
            ->when(OperadoraContext::id() !== null, fn ($q) => $q->where('empresa_operadora_id', OperadoraContext::id()))
            ->emissorasNfse()->get(['id','empresa_operadora_id','razao_social','nome','ativo'])->keyBy('id');
    }

    private function fila()
    {
        return DB::connection(config('queue.connections.database.connection'))
            ->table(config('queue.connections.database.table', 'jobs'));
    }

    private function identificar(string $payload, $empresas): ?array
    {
        // Nunca instanciar classes do payload nem devolver credenciais, argumentos ou exceções à tela.
        if (strlen($payload) > 1000000) return null;
        try {
            $json = json_decode($payload, true, 32, JSON_THROW_ON_ERROR);
            $classe = is_string($json['displayName'] ?? null) ? $json['displayName'] : '';
            $atributos = is_string($json['data']['command'] ?? null)
                ? (array) @unserialize($json['data']['command'], ['allowed_classes'=>false, 'max_depth'=>16]) : [];
            if (isset(self::TIPOS[$classe]) && ($atributos['__PHP_Incomplete_Class_Name'] ?? null) !== $classe) return null;
        } catch (\Throwable) {
            return null;
        }
        [$tipo, $titulo] = self::TIPOS[$classe] ?? ['outro', 'Outras tarefas'];
        $empresaId = (int) ($atributos['empresaId'] ?? 0);
        if ($tipo === 'xml') {
            $empresaId = (int) DocumentoFiscal::withoutGlobalScope('operadora')
                ->whereKey((int) ($atributos['documentoId'] ?? 0))->value('empresa_id');
        }
        if (in_array($tipo, ['acervo', 'portal'], true)) {
            $registro = $tipo === 'acervo'
                ? DocumentoFiscal::withoutGlobalScope('operadora')->where('empresa_operadora_id', (int) ($atributos['operadoraId'] ?? 0))
                    ->find((int) ($atributos['documentoId'] ?? 0), ['empresa_id','empresa_operadora_id'])
                : \App\Models\AutomacaoExecucao::withoutGlobalScope('operadora')
                    ->find((int) ($atributos['execucaoId'] ?? 0), ['empresa_id','empresa_operadora_id','gatilho']);
            if (!$registro || (int) $empresas->get($registro->empresa_id)?->empresa_operadora_id !== (int) $registro->empresa_operadora_id) return null;
            $empresaId = (int) $registro->empresa_id;
            if ($tipo === 'portal' && $registro->gatilho === \App\Services\Nfse\CargaInicialNfse::GATILHO) {
                $titulo = 'Consulta histórica de NFS-e';
            }
        }
        $empresa = $empresas->get($empresaId);
        if (! $empresa && ! (auth()->user()->isSuperAdmin() && OperadoraContext::id() === null && $tipo === 'outro' && $empresaId === 0)) return null;
        $batch = $atributos['batchId'] ?? null;
        if (! is_string($batch) || ! preg_match('/^[a-f0-9-]{36}$/D', $batch)) $batch = null;

        return ['tipo'=>$tipo, 'titulo'=>$titulo, 'empresa_id'=>$empresaId,
            'empresa'=>$empresa?->razao_social ?: ($empresa?->nome ?: 'Outras tarefas do servidor'),
            'operadora_id'=>$empresa?->empresa_operadora_id,
            'batch'=>$batch, 'lote_id'=>(int) ($atributos['loteId'] ?? 0),
            'tomador_id'=>(int) ($atributos['tomadorId'] ?? 0),
            'token'=>is_string($atributos['token'] ?? null) ? $atributos['token'] : null];
    }

    public static function nomeFila(string $fila): string
    {
        return match ($fila) { 'automacoes'=>'Automações', 'default'=>'Notas e tarefas gerais', 'documentos'=>'Documentos', default=>'Outras tarefas' };
    }

    public function consultar(): array
    {
        $empresas = $this->empresas();
        $grupos = $posicoes = $batches = $lotes = [];
        $totais = ['aguardando'=>0, 'processando'=>0, 'falhas'=>0];
        foreach ($this->fila()->orderBy('id')->cursor() as $job) {
            $d = $this->identificar($job->payload, $empresas);
            if (! $d) continue;
            $ocupado = $job->reserved_at !== null;
            $cancelado = false;
            $chave = 'job:'.$job->id;
            $acao = $d['tipo'] === 'xml' || ($d['tipo'] === 'enderecos' && ! $d['batch']) ? 'job' : null;
            $alvo = (string) $job->id;
            $cancelavel = $acao !== null && ! $ocupado;
            $total = null;
            $concluidas = 0;
            if ($d['tipo'] === 'enderecos' && $d['batch']) {
                if (! array_key_exists($d['batch'], $batches)) $batches[$d['batch']] = Bus::findBatch($d['batch']);
                $batch = $batches[$d['batch']];
                $cancelado = $batch?->cancelled() ?? false;
                $chave = 'enderecos:'.$d['empresa_id'].':'.$d['batch'];
                $acao = 'enderecos';
                $alvo = $d['batch'];
                $cancelavel = $batch !== null && ! $cancelado;
                $total = $batch?->totalJobs;
                $concluidas = $batch ? min($batch->totalJobs, $batch->processedJobs() + $batch->failedJobs) : 0;
            } elseif ($d['tipo'] === 'emissao') {
                if (! array_key_exists($d['lote_id'], $lotes)) $lotes[$d['lote_id']] = Lote::withoutGlobalScope('operadora')->find($d['lote_id']);
                $lote = $lotes[$d['lote_id']];
                if (! $lote || (int) $lote->empresa_id !== $d['empresa_id'] || (int) $lote->empresa_operadora_id !== (int) $d['operadora_id'] || ($lote->emissao['token'] ?? '') !== $d['token']) continue;
                $cancelado = ! empty($lote->emissao['parar_solicitado']) || $lote->status !== 'emitindo';
                $chave = 'emissao:'.$lote->id;
                $acao = 'emissao';
                $alvo = (string) $lote->id;
                $cancelavel = ! $cancelado;
                $d['titulo'] .= ' #'.$lote->id;
                $total = (int) $lote->quantidade;
                $concluidas = collect($lote->emissao['itens'] ?? [])->filter(fn ($i) => ! in_array($i['status'], ['pendente','processando'], true))->count();
            }
            if ($cancelado && ! $ocupado) continue;
            $totais[$ocupado ? 'processando' : 'aguardando']++;
            if (! $ocupado) $posicoes[$job->queue] = ($posicoes[$job->queue] ?? 0) + 1;
            if (! isset($grupos[$chave])) {
                $grupos[$chave] = ['tipo'=>$d['tipo'], 'titulo'=>$d['titulo'], 'empresa'=>$d['empresa'], 'empresa_id'=>$d['empresa_id'],
                    'fila'=>$job->queue, 'aguardando'=>0, 'processando'=>0, 'criada'=>(int) $job->created_at,
                    'posicao'=>$ocupado ? null : $posicoes[$job->queue], 'etapa'=>'', 'cancelado'=>$cancelado,
                    'acao'=>$acao, 'alvo'=>$alvo, 'cancelavel'=>$cancelavel, 'total'=>$total, 'concluidas'=>$concluidas];
            }
            $grupos[$chave][$ocupado ? 'processando' : 'aguardando']++;
            if ($ocupado && $d['tipo'] === 'enderecos' && $d['batch']) {
                $evento = Cache::get(CompletarEnderecoTomadorJob::chave($d['batch'], $d['tomador_id']).':etapa');
                if (is_array($evento)) $grupos[$chave]['etapa'] = (string) ($evento['mensagem'] ?? '');
            }
        }
        $falhas = [];
        foreach (DB::connection(config('queue.failed.database'))->table(config('queue.failed.table', 'failed_jobs'))
            ->where('failed_at', '>=', now()->subDays(7))->orderByDesc('id')->cursor() as $falha) {
            $d = $this->identificar($falha->payload, $empresas);
            if (! $d) continue;
            $totais['falhas']++;
            if (count($falhas) < 20) $falhas[] = ['titulo'=>$d['titulo'], 'empresa'=>$d['empresa'], 'data'=>$falha->failed_at,
                'motivo'=>str_contains($falha->exception, 'TimeoutExceededException') ? 'Tempo de execução excedido.' : 'Falha registrada no processamento.'];
        }

        return ['totais'=>$totais, 'tarefas'=>array_values($grupos), 'falhas'=>$falhas,
            'empresas'=>$empresas->values(), 'workers'=>auth()->user()->isSuperAdmin() ? MonitorFila::consultar() : [],
            'reinicio'=>auth()->user()->isSuperAdmin() ? Cache::get('fila:ultimo-reinicio') : null];
    }

    public function cancelar(string $tipo, string $alvo): string
    {
        $empresas = $this->empresas();
        if ($tipo === 'emissao' && ctype_digit($alvo)) {
            return DB::transaction(function () use ($alvo, $empresas) {
                $lote = Lote::withoutGlobalScope('operadora')->lockForUpdate()->findOrFail((int) $alvo);
                abort_unless($empresas->has($lote->empresa_id) && (int) $empresas[$lote->empresa_id]->empresa_operadora_id === (int) $lote->empresa_operadora_id, 403);
                if ($lote->status !== 'emitindo') throw ValidationException::withMessages(['fila'=>'Este lote já não está em execução.']);
                $e = $lote->emissao ?? [];
                $e['parar_solicitado'] = true;
                $e['parada_usuario_id'] = auth()->id();
                $e['parada_em'] = now()->toDateTimeString();
                $ocupado = collect($e['itens'] ?? [])->contains(fn ($i) => $i['status'] === 'processando');
                $lote->update(['emissao'=>$e, 'status'=>$ocupado ? 'emitindo' : 'interrompido']);
                Log::notice('Interrupção de lote solicitada na fila.', ['usuario'=>auth()->id(),'lote'=>$lote->id]);
                return $ocupado ? 'Interrupção solicitada. A nota atual será concluída e as seguintes permanecerão pendentes.' : 'Lote interrompido. As notas pendentes foram preservadas.';
            });
        }
        if ($tipo === 'enderecos' && preg_match('/^[a-f0-9-]{36}$/D', $alvo)) {
            // Conferir todas as tarefas do grupo antes de autorizar o cancelamento do batch.
            $encontrou = false;
            foreach ($this->fila()->cursor() as $job) {
                $json = json_decode($job->payload, true);
                if (! str_contains((string) ($json['data']['command'] ?? ''), $alvo)) continue;
                $d = $this->identificar($job->payload, $empresas);
                abort_unless($d && $d['tipo'] === 'enderecos' && $d['batch'] === $alvo && $empresas->has($d['empresa_id']), 403);
                $encontrou = true;
            }
            abort_unless($encontrou, 404);
            $batch = Bus::findBatch($alvo);
            abort_unless($batch, 404);
            $batch->cancel();
            Log::notice('Busca de endereços cancelada na fila.', ['usuario'=>auth()->id(),'batch'=>$alvo]);
            return 'Busca cancelada. A tarefa já iniciada poderá terminar; as demais serão ignoradas.';
        }
        if ($tipo === 'job' && ctype_digit($alvo)) {
            return DB::connection(config('queue.connections.database.connection'))->transaction(function () use ($alvo, $empresas) {
                $job = $this->fila()->where('id', (int) $alvo)->lockForUpdate()->first();
                abort_unless($job, 404);
                $d = $this->identificar($job->payload, $empresas);
                abort_unless($d && $empresas->has($d['empresa_id']) && ($d['tipo'] === 'xml' || ($d['tipo'] === 'enderecos' && ! $d['batch'])), 403);
                if ($job->reserved_at !== null) throw ValidationException::withMessages(['fila'=>'Esta tarefa já começou. Aguarde a conclusão.']);
                $this->fila()->where('id', $job->id)->whereNull('reserved_at')->delete();
                if ($d['tipo'] === 'xml' && $d['token'])
                    \App\Services\AutomacaoFiscal\NfeXmlDownloadProgresso::marcarFalha($d['token'], 'Download cancelado pelo administrador.');
                Log::notice('Tarefa pendente cancelada na fila.', ['usuario'=>auth()->id(),'job'=>$job->id]);
                return 'Tarefa pendente cancelada.';
            });
        }
        abort(422);
    }

    public function reiniciar(): string
    {
        $this->autorizar();
        abort_unless(auth()->user()->isSuperAdmin(), 403);
        if (Artisan::call('queue:restart') !== 0) throw ValidationException::withMessages(['fila'=>'Não foi possível solicitar o reinício.']);
        Cache::put('fila:ultimo-reinicio', ['at'=>time()], now()->addDay());
        Log::notice('Reinício seguro da fila solicitado.', ['usuario'=>auth()->id()]);

        return 'Reinício solicitado. Os processadores serão reiniciados depois de concluírem as tarefas atuais.';
    }
}
