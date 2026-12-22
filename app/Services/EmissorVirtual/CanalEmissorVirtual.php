<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Canal;
use App\Services\OperadoraContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CanalEmissorVirtual
{
    public function __construct(
        private readonly TransporteWhatsapp $transporte,
        private readonly EventosEmissorVirtual $eventos,
    ) {}

    /** O número atende todas as empresas do escritório: exige acesso integral. */
    public function podeAdministrar(): bool
    {
        $user = auth()->user();

        return AutorizacaoEmissorVirtual::moduloHabilitado() && $user !== null && $user->podeGerenciarEmpresas()
            && $user->temAcessoIntegralEmpresas() && OperadoraContext::id() !== null;
    }

    public function atual(): ?Canal
    {
        $operadora = OperadoraContext::id();

        return $operadora ? Canal::withoutGlobalScopes()->where('empresa_operadora_id', $operadora)->first() : null;
    }

    public function conectar(): ?string
    {
        abort_unless($this->podeAdministrar(), 403);
        if ((string) config('emissor_virtual.webhook_secret') === '') {
            throw new \RuntimeException('Configure EMISSOR_VIRTUAL_WEBHOOK_SECRET no servidor antes de conectar o número.');
        }
        $operadora = OperadoraContext::requireId();
        $canal = DB::transaction(function () use ($operadora) {
            $canal = Canal::withoutGlobalScopes()->where('empresa_operadora_id', $operadora)->lockForUpdate()->first();
            if (! $canal) {
                $canal = Canal::withoutGlobalScopes()->create([
                    'empresa_operadora_id' => $operadora,
                    'escopo' => 'operadora',
                    'nome_instancia' => config('emissor_virtual.prefixo_instancia').'-'.$operadora.'-'.Str::lower(Str::random(6)),
                    'estado' => 'desconectado',
                ]);
            }

            return $canal;
        });
        $qr = $this->transporte->conectar($canal);
        $canal->update(['estado' => 'conectando']);
        $this->eventos->registrar($operadora, null, 'canal_conexao_solicitada', ['canal_id' => $canal->id]);

        return $qr;
    }

    public function atualizarEstado(?Canal $canal = null): ?Canal
    {
        $canal ??= $this->atual();
        if (! $canal) {
            return null;
        }
        $estado = $this->transporte->estado($canal);
        $this->aplicarEstado($canal, $estado['estado'] ?? null, $estado['numero'] ?? null);

        return $canal->refresh();
    }

    public function aplicarEstado(Canal $canal, ?string $estado, ?string $numero = null): void
    {
        $novo = match ($estado) {
            'open' => 'conectado',
            'connecting' => 'conectando',
            default => 'desconectado',
        };
        $dados = ['estado' => $novo];
        if ($novo === 'conectado') {
            $dados['numero'] = $numero ?? $canal->numero;
            $dados['conectado_em'] = $canal->conectado_em ?? now();
        } elseif ($novo === 'desconectado') {
            $dados['conectado_em'] = null;
        }
        $mudou = $canal->estado !== $novo;
        $canal->update($dados);
        if ($mudou) {
            $this->eventos->registrar((int) $canal->empresa_operadora_id, null, 'canal_'.$novo, ['canal_id' => $canal->id]);
        }
    }

    public function desconectar(): void
    {
        abort_unless($this->podeAdministrar(), 403);
        $canal = $this->atual();
        if ($canal) {
            $this->transporte->desconectar($canal);
            $this->aplicarEstado($canal, 'close');
        }
    }
}
