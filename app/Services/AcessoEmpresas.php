<?php

namespace App\Services;

use App\Models\Empresa;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AcessoEmpresas
{
    public const MODOS = ['todas', 'exceto', 'somente'];

    public static function restrito(): bool
    {
        $user = Auth::user();

        return $user !== null && ! $user->temAcessoIntegralEmpresas();
    }

    public static function idsPermitidos(User $user): Builder
    {
        $query = DB::table('empresas')->select('empresas.id')
            ->where('empresas.empresa_operadora_id', $user->empresa_operadora_id);

        $vinculos = DB::table('usuario_empresa_acessos')->select('empresa_id')->where('user_id', $user->id);

        return match ($user->modoAcessoEmpresas()) {
            'todas' => $query,
            'exceto' => $query->whereNotIn('empresas.id', $vinculos),
            'somente' => $query->whereIn('empresas.id', $vinculos),
            default => $query->whereRaw('1 = 0'),
        };
    }

    public static function filtrar($query, string $coluna): void
    {
        if (self::restrito()) {
            $query->whereIn($coluna, self::idsPermitidos(Auth::user()));
        }
    }

    public static function autorizarEmpresa(int $empresaId): void
    {
        abort_unless(Empresa::query()->whereKey($empresaId)->exists(), 404, 'Empresa não encontrada.');
    }

    public static function autorizarIntegral(): void
    {
        abort_if(self::restrito(), 403, 'Esta operação exige acesso a todas as empresas do escritório.');
    }

    /**
     * Libera ao autor a empresa que ele acabou de cadastrar. No modo "somente" a empresa entra na
     * lista do usuário; nos modos "todas" e "exceto" ela já fica visível. Ampliar o acesso não muda
     * a versão da política, para não encerrar a sessão de quem cadastrou.
     */
    public static function liberarEmpresaCriada(Empresa $empresa): void
    {
        $user = Auth::user();
        if ($user === null || ! self::restrito() || $user->modoAcessoEmpresas() !== 'somente'
            || (int) $empresa->empresa_operadora_id !== (int) $user->empresa_operadora_id) {
            return;
        }

        $user->empresasAcesso()->syncWithoutDetaching([$empresa->id]);
    }

    public static function registrarArquivoExportado(string $nome, array $empresas): void
    {
        if (! self::restrito()) {
            return;
        }
        $nome = basename($nome);
        $path = OperadoraStorage::absolutePath('exports', $nome);
        abort_unless(is_file($path), 404);
        session()->put('exportacao_empresa.'.hash('sha256', $nome), [
            'usuario' => Auth::id(),
            'operadora' => OperadoraContext::requireId(),
            'empresas' => array_values(array_unique(array_map('intval', $empresas))),
            'hash' => hash_file('sha256', $path),
        ]);
    }

    public static function autorizarArquivoExportado(string $nome): void
    {
        if (! self::restrito()) {
            return;
        }
        $nome = basename($nome);
        $registro = session('exportacao_empresa.'.hash('sha256', $nome));
        abort_unless(is_array($registro) && $registro['usuario'] === Auth::id()
            && $registro['operadora'] === OperadoraContext::id() && ! empty($registro['empresas']), 403);
        foreach ($registro['empresas'] as $empresa) {
            self::autorizarEmpresa((int) $empresa);
        }
        $path = OperadoraStorage::absolutePath('exports', $nome);
        abort_unless(is_file($path) && hash_equals($registro['hash'], hash_file('sha256', $path)), 403);
    }

    public function podeEditar(User $alvo): bool
    {
        $ator = Auth::user();
        $tenant = OperadoraContext::id();

        return $ator !== null && $ator->podeGerenciarAcessosEmpresas() && $tenant !== null
            && ! $alvo->isSuperAdmin() && (int) $alvo->empresa_operadora_id === $tenant
            && (int) $ator->id !== (int) $alvo->id
            && ($ator->isSuperAdmin() || ! $alvo->gerencia_acesso_empresas);
    }

    public function idsConfigurados(User $alvo): array
    {
        return DB::table('usuario_empresa_acessos')->where('user_id', $alvo->id)
            ->pluck('empresa_id')->map(fn ($id) => (int) $id)->all();
    }

    public function acesso(User $alvo, int $empresaId): bool
    {
        return self::idsPermitidos($alvo)->where('empresas.id', $empresaId)->exists();
    }

    public function salvar(int $usuarioId, string $modo, array $ids, bool $delegar = false): void
    {
        DB::transaction(function () use ($usuarioId, $modo, $ids, $delegar) {
            $alvo = User::doEscritorio()->lockForUpdate()->findOrFail($usuarioId);
            abort_unless($this->podeEditar($alvo), 403);
            if (! in_array($modo, self::MODOS, true)) {
                throw ValidationException::withMessages(['modoAcesso' => 'Modalidade inválida.']);
            }

            $ids = array_values(array_unique(array_map('intval', $ids)));
            if ($modo === 'exceto' && $ids === []) {
                $modo = 'todas';
            }
            if ($modo === 'todas') {
                $ids = [];
            }
            if (Empresa::query()->where('empresa_operadora_id', $alvo->empresa_operadora_id)->whereIn('id', $ids)->count() !== count($ids)) {
                throw ValidationException::withMessages(['empresasAcessoIds' => 'Selecione somente empresas deste escritório.']);
            }

            $alvo->modo_acesso_empresas = $modo;
            if (Auth::user()->isSuperAdmin()) {
                $alvo->gerencia_acesso_empresas = $delegar && $modo === 'todas' && $alvo->isEscritorioAdmin();
            } elseif ($modo !== 'todas') {
                $alvo->gerencia_acesso_empresas = false;
            }
            $alvo->versao_acesso_empresas = (int) $alvo->versao_acesso_empresas + 1;
            $alvo->save();
            $alvo->empresasAcesso()->sync($ids);
        });
    }

    public function definirAcesso(int $usuarioId, int $empresaId, bool $permitir): void
    {
        DB::transaction(function () use ($usuarioId, $empresaId, $permitir) {
            $alvo = User::doEscritorio()->lockForUpdate()->findOrFail($usuarioId);
            abort_unless($this->podeEditar($alvo), 403);
            self::autorizarEmpresa($empresaId);
            if ($this->acesso($alvo, $empresaId) === $permitir) {
                return;
            }

            if ($alvo->modoAcessoEmpresas() === 'todas') {
                $alvo->modo_acesso_empresas = 'exceto';
                $alvo->gerencia_acesso_empresas = false;
                $alvo->save();
            }

            $alvo->versao_acesso_empresas = (int) $alvo->versao_acesso_empresas + 1;
            $alvo->save();
            $somente = $alvo->modoAcessoEmpresas() === 'somente';
            if ($permitir === $somente) {
                $alvo->empresasAcesso()->syncWithoutDetaching([$empresaId]);
            } else {
                $alvo->empresasAcesso()->detach($empresaId);
                if ($alvo->modoAcessoEmpresas() === 'exceto' && $this->idsConfigurados($alvo) === []) {
                    $alvo->modo_acesso_empresas = 'todas';
                    $alvo->save();
                }
            }
        });
    }
}
