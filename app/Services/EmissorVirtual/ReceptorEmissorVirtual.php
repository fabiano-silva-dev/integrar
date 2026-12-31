<?php

namespace App\Services\EmissorVirtual;

use App\Jobs\EmissorVirtual\ProcessarMensagemEmissorVirtualJob;
use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Mensagem;
use App\Services\Documentos\EvolutionAdaptador;
use Illuminate\Database\QueryException;

/**
 * Entrada do webhook do número de atendimento. Só registra mensagens privadas de números
 * autorizados; o conteúdo de desconhecidos não é baixado nem guardado (CT-23).
 */
class ReceptorEmissorVirtual
{
    public function __construct(
        private readonly AutorizacaoEmissorVirtual $autorizacao,
        private readonly CanalEmissorVirtual $canais,
        private readonly EvolutionAdaptador $evolution,
    ) {}

    /** @return int quantidade de mensagens aceitas */
    public function receber(array $payload): int
    {
        $instancia = is_string($payload['instance'] ?? null) ? $payload['instance'] : null;
        $canal = $instancia ? Canal::withoutGlobalScopes()->where('nome_instancia', $instancia)->first() : null;
        // Escritório sem liberação: o evento é descartado sem registro.
        if (! $canal || ! AutorizacaoEmissorVirtual::moduloHabilitado((int) $canal->empresa_operadora_id)) {
            return 0;
        }
        $tipo = str_replace('_', '.', strtolower((string) ($payload['event'] ?? $payload['type'] ?? '')));
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        if ($tipo === 'connection.update') {
            $numero = NumeroWhatsapp::deJid($this->evolution->telefoneDeJid(is_string($data['wuid'] ?? null) ? $data['wuid'] : null));
            $this->canais->aplicarEstado($canal, is_string($data['state'] ?? null) ? $data['state'] : null, $numero);

            return 0;
        }
        if ($tipo !== 'messages.upsert') {
            return 0;
        }
        $mensagens = isset($data['key']) ? [$data] : (array) ($data['messages'] ?? []);
        $aceitas = 0;
        foreach ($mensagens as $item) {
            if (is_array($item) && $this->registrar($canal, $item)) {
                $aceitas++;
            }
        }

        return $aceitas;
    }

    private function registrar(Canal $canal, array $item): bool
    {
        $chave = is_array($item['key'] ?? null) ? $item['key'] : [];
        $id = is_string($chave['id'] ?? null) ? $chave['id'] : null;
        $jid = is_string($chave['remoteJid'] ?? null) ? $chave['remoteJid'] : '';
        if ($id !== null && ! empty($chave['fromMe']) && $this->privado($jid) && ($destino = $this->remetente($chave, $item)) !== null) {
            // Resposta enviada pelo WhatsApp do escritório: se uma pessoa está atendendo esse número, a pausa continua.
            app(AtendimentoHumanoEmissorVirtual::class)->prorrogar((int) $canal->empresa_operadora_id, $destino);
        }
        if ($id === null || ! empty($chave['fromMe']) || ! $this->privado($jid)) {
            return false;
        }
        $numero = $this->remetente($chave, $item);
        if ($numero === null || $this->autorizacao->vinculos((int) $canal->empresa_operadora_id, $numero)->isEmpty()) {
            return false;
        }
        [$tipo, $texto, $midia] = $this->conteudo($item);
        if ($tipo === null) {
            return false;
        }
        try {
            $mensagem = Mensagem::withoutGlobalScopes()->create([
                'empresa_operadora_id' => $canal->empresa_operadora_id, 'canal_id' => $canal->id, 'direcao' => 'entrada',
                'provedor_id' => mb_substr($id, 0, 120), 'remetente_numero' => $numero, 'tipo' => $tipo, 'status' => 'recebida',
                'texto' => $texto !== null ? mb_substr($texto, 0, 4000) : null,
                'midia' => $midia ? $midia + ['key' => ['id' => $id, 'remoteJid' => $jid, 'fromMe' => false]] : null,
            ]);
        } catch (QueryException $e) {
            if ($this->duplicada($e)) {
                return false;
            }
            throw $e;
        }
        ProcessarMensagemEmissorVirtualJob::dispatch($mensagem->id);

        return true;
    }

    private function privado(string $jid): bool
    {
        return str_ends_with($jid, '@s.whatsapp.net') || str_ends_with($jid, '@lid') || str_ends_with($jid, '@c.us');
    }

    /** O número precisa vir do provedor; nome de contato ou texto da mensagem não identificam o remetente. */
    private function remetente(array $chave, array $item): ?string
    {
        foreach ([$chave['remoteJid'] ?? null, $chave['senderPn'] ?? null, $chave['remoteJidAlt'] ?? null, $item['senderPn'] ?? null] as $jid) {
            if (is_string($jid) && (str_ends_with($jid, '@s.whatsapp.net') || str_ends_with($jid, '@c.us'))) {
                return NumeroWhatsapp::deJid($this->evolution->telefoneDeJid($jid));
            }
        }

        return null;
    }

    /** @return array{0: ?string, 1: ?string, 2: ?array} */
    private function conteudo(array $item): array
    {
        $m = $this->evolution->desembrulharMensagem(is_array($item['message'] ?? null) ? $item['message'] : []);
        if (is_string($m['conversation'] ?? null)) {
            return ['texto', $m['conversation'], null];
        }
        if (is_string($m['extendedTextMessage']['text'] ?? null)) {
            return ['texto', $m['extendedTextMessage']['text'], null];
        }
        if (is_array($m['audioMessage'] ?? null)) {
            $a = $m['audioMessage'];

            return ['audio', null, ['mime' => $a['mimetype'] ?? null, 'bytes' => (int) ($a['fileLength'] ?? 0), 'segundos' => (int) ($a['seconds'] ?? 0)]];
        }
        if (is_array($m['imageMessage'] ?? null)) {
            $i = $m['imageMessage'];

            return ['imagem', is_string($i['caption'] ?? null) ? $i['caption'] : null, ['mime' => $i['mimetype'] ?? null, 'bytes' => (int) ($i['fileLength'] ?? 0)]];
        }
        if (is_array($m['documentMessage'] ?? null)) {
            $d = $m['documentMessage'];
            // A planilha é reconhecida pelo nome: o tipo informado para CSV varia de aparelho para aparelho.
            $extensao = strtolower(pathinfo(is_string($d['fileName'] ?? null) ? $d['fileName'] : '', PATHINFO_EXTENSION));
            $tipo = match (true) {
                ($d['mimetype'] ?? '') === 'application/pdf' => 'pdf',
                in_array($extensao, ['xlsx', 'xls', 'csv'], true) => 'planilha',
                default => 'outro',
            };

            return [$tipo, is_string($d['caption'] ?? null) ? $d['caption'] : null, ['mime' => $d['mimetype'] ?? null, 'bytes' => (int) ($d['fileLength'] ?? 0), 'paginas' => (int) ($d['pageCount'] ?? 0)]
                + ($tipo === 'planilha' ? ['extensao' => $extensao] : [])];
        }

        return ['outro', null, null];
    }

    private function duplicada(QueryException $e): bool
    {
        return in_array((string) ($e->errorInfo[1] ?? ''), ['1062', '19'], true) || str_contains($e->getMessage(), 'UNIQUE');
    }
}
