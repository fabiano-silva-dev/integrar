<?php

namespace App\Services\EmissorVirtual;

use App\Models\Empresa;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\Remetente;
use App\Models\EmpresasOperadora;
use App\Models\User;
use App\Services\AcessoEmpresas;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/**
 * Autorização do solicitante do WhatsApp, sem sessão web: o número só vale por meio de um
 * usuário responsável ativo, com acesso atual à empresa (D-19).
 */
class AutorizacaoEmissorVirtual
{
    public const PAPEIS_RESPONSAVEL = ['operador', 'gerente', 'admin'];

    /** Liberado para o escritório informado ou, sem ele, para o escritório da sessão. */
    public static function moduloHabilitado(?int $operadoraId = null): bool
    {
        return LiberacaoEmissorVirtual::habilitado($operadoraId ?? \App\Services\OperadoraContext::id());
    }

    /**
     * Vínculos válidos do número no escritório, um por empresa.
     *
     * @return Collection<int, Remetente>
     */
    public function vinculos(int $operadoraId, string $numero): Collection
    {
        if (! self::moduloHabilitado($operadoraId) || ! $this->operadoraAtiva($operadoraId)) {
            return collect();
        }
        $variantes = NumeroWhatsapp::variantes($numero);
        if ($variantes === []) {
            return collect();
        }

        return Remetente::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)
            ->whereIn('numero', $variantes)->where('ativo', true)->orderBy('empresa_id')->get()
            ->filter(fn (Remetente $r) => $this->motivoBloqueio($r) === null)
            ->unique('empresa_id')->values();
    }

    /** Nulo quando o vínculo autoriza o atendimento fiscal neste momento. */
    public function motivoBloqueio(Remetente $remetente): ?string
    {
        if (! self::moduloHabilitado((int) $remetente->empresa_operadora_id)) {
            return 'modulo_desligado';
        }
        if (! $remetente->ativo) {
            return 'remetente_revogado';
        }
        $operadoraId = (int) $remetente->empresa_operadora_id;
        if (! $this->operadoraAtiva($operadoraId)) {
            return 'operadora_inativa';
        }
        $empresa = $this->empresa($operadoraId, (int) $remetente->empresa_id);
        if (! $empresa) {
            return 'empresa_inativa';
        }
        $config = Configuracao::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)
            ->where('empresa_id', $empresa->id)->first();
        if (! $config?->ativo) {
            return 'emissor_desativado';
        }
        if (! $this->responsavelValido((int) $remetente->responsavel_id, $empresa)) {
            return 'responsavel_sem_acesso';
        }
        if (! $this->responsavelValido((int) $config->responsavel_id, $empresa)) {
            return 'responsavel_interno_sem_acesso';
        }

        return null;
    }

    public function empresa(int $operadoraId, int $empresaId): ?Empresa
    {
        return Empresa::withoutGlobalScopes()->where('empresa_operadora_id', $operadoraId)
            ->whereKey($empresaId)->emissorasNfse()->first();
    }

    public function responsavelValido(int $usuarioId, Empresa $empresa): bool
    {
        $usuario = $usuarioId > 0 ? User::query()->find($usuarioId) : null;

        return $usuario !== null && $usuario->podeAcessarSistema()
            && in_array($usuario->role, self::PAPEIS_RESPONSAVEL, true)
            && (int) $usuario->empresa_operadora_id === (int) $empresa->empresa_operadora_id
            && app(AcessoEmpresas::class)->acesso($usuario, (int) $empresa->id);
    }

    /** Versão da política de acesso do usuário, gravada junto da confirmação. */
    public function versaoAcesso(int $usuarioId): int
    {
        return (int) User::query()->whereKey($usuarioId)->value('versao_acesso_empresas');
    }

    /**
     * Executa como o responsável interno, no escritório da empresa, como na emissão em lote.
     * Guard e sessão são restaurados mesmo em caso de exceção.
     */
    public function comoResponsavel(User $usuario, int $operadoraId, int $empresaId, callable $acao): mixed
    {
        $guard = Auth::guard();
        $anterior = $guard->user();
        $sessaoAnterior = session()->only(['operadora_context_id', 'empresa_selecionada_id']);
        try {
            $guard->setUser($usuario);
            session(['operadora_context_id' => $operadoraId, 'empresa_selecionada_id' => $empresaId]);

            return $acao();
        } finally {
            session()->forget(['operadora_context_id', 'empresa_selecionada_id']);
            session($sessaoAnterior);
            $anterior ? $guard->setUser($anterior) : $guard->forgetUser();
        }
    }

    private function operadoraAtiva(int $operadoraId): bool
    {
        return EmpresasOperadora::query()->whereKey($operadoraId)->where('ativo', true)->exists();
    }
}
