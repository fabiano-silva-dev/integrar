<?php

namespace App\Services\EmissorVirtual;

use App\Models\Documentos\ConexaoWhatsapp;
use App\Models\EmissorVirtual\Canal;
use App\Services\Documentos\EvolutionAdaptador;
use App\Services\Plataforma\CredenciaisPlataforma;

/** Reaproveita o cliente HTTP da Evolution do Drive contábil, com uma instância própria por escritório. */
class TransporteEvolution implements TransporteWhatsapp
{
    public function __construct(private readonly EvolutionAdaptador $evolution) {}

    public function conectar(Canal $canal): ?string
    {
        $conexao = $this->conexao($canal);
        $instancia = (string) $canal->nome_instancia;
        $estado = $this->evolution->obterEstadoConexao($conexao);
        if (! empty($estado['instancia_inexistente'])) {
            $criada = $this->evolution->requisicao($conexao, 'POST', '/instance/create', [
                'instanceName' => $instancia,
                'qrcode' => true,
                'integration' => 'WHATSAPP-BAILEYS',
                'groupsIgnore' => true,
                'syncFullHistory' => false,
            ]);
            if (! $criada->successful() && $criada->status() !== 409) {
                throw new \RuntimeException('Não foi possível criar o atendimento no WhatsApp. Tente novamente.');
            }
        }
        $this->configurarWebhook($canal);
        $this->evolution->requisicao($conexao, 'POST', "/settings/set/{$instancia}", [
            'rejectCall' => false, 'msgCall' => '', 'groupsIgnore' => true, 'alwaysOnline' => false,
            'readMessages' => false, 'readStatus' => false, 'syncFullHistory' => false,
        ]);
        $dados = $this->evolution->conectarInstancia($conexao);

        return $this->evolution->extrairQrcodeDePayload($dados) ?? $this->evolution->obterQrcodeBase64($conexao);
    }

    public function configurarWebhook(Canal $canal): void
    {
        $webhook = [
            'enabled' => true,
            'url' => app(CredenciaisPlataforma::class)->urlWebhook(),
            'byEvents' => false,
            'base64' => false,
            'events' => ['MESSAGES_UPSERT', 'CONNECTION_UPDATE', 'QRCODE_UPDATED'],
            'headers' => ['x-emissor-virtual-token' => app(CredenciaisPlataforma::class)->tokenWebhook((string) $canal->nome_instancia)],
        ];
        $resposta = $this->evolution->requisicao($this->conexao($canal), 'POST', '/webhook/set/'.$canal->nome_instancia, ['webhook' => $webhook]);
        if (! $resposta->successful()) {
            throw new \RuntimeException('Não foi possível configurar o recebimento de mensagens. Tente novamente.');
        }
    }

    public function estado(Canal $canal): array
    {
        $conexao = $this->conexao($canal);
        $estado = $this->evolution->obterEstadoConexao($conexao);
        $numero = null;
        if (($estado['estado'] ?? null) === 'open') {
            $numero = NumeroWhatsapp::deJid($this->evolution->obterInfoInstancia($conexao)['telefone'] ?? null);
        }

        return ['estado' => $estado['estado'] ?? null, 'numero' => $numero];
    }

    public function desconectar(Canal $canal): void
    {
        $this->evolution->desconectarInstancia($this->conexao($canal));
    }

    public function enviarTexto(Canal $canal, string $numero, string $texto): ?string
    {
        $resposta = $this->evolution->requisicao($this->conexao($canal), 'POST', '/message/sendText/'.$canal->nome_instancia, [
            'number' => $numero,
            'text' => $texto,
        ]);
        if (! $resposta->successful()) {
            throw new \RuntimeException('Falha ao enviar mensagem pelo WhatsApp (HTTP '.$resposta->status().').');
        }

        return is_string($resposta->json('key.id')) ? $resposta->json('key.id') : null;
    }

    public function enviarDocumento(Canal $canal, string $numero, string $base64, string $nomeArquivo, string $legenda): ?string
    {
        $resposta = $this->evolution->requisicao($this->conexao($canal), 'POST', '/message/sendMedia/'.$canal->nome_instancia, [
            'number' => $numero,
            'mediatype' => 'document',
            'mimetype' => 'application/pdf',
            'media' => $base64,
            'fileName' => $nomeArquivo,
            'caption' => $legenda,
        ], 60);
        if (! $resposta->successful()) {
            throw new \RuntimeException('Falha ao enviar o PDF pelo WhatsApp (HTTP '.$resposta->status().').');
        }

        return is_string($resposta->json('key.id')) ? $resposta->json('key.id') : null;
    }

    public function baixarMidia(Canal $canal, array $dados): ?array
    {
        return $this->evolution->baixarMidia($this->conexao($canal), $dados);
    }

    /** Conexão em memória, sem gravar em conexoes_whatsapp, para usar o cliente existente. */
    private function conexao(Canal $canal): ConexaoWhatsapp
    {
        $conexao = new ConexaoWhatsapp;
        $conexao->setAttribute('nome_instancia', $canal->nome_instancia);
        $conexao->setAttribute('empresa_operadora_id', $canal->empresa_operadora_id);

        return $conexao;
    }
}
