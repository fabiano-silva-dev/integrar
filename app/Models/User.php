<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use App\Services\OperadoraContext;
use Illuminate\Database\Eloquent\Builder;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'empresa_operadora_id',
        'ativo',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected static function booted(): void
    {
        static::creating(function (User $user) {
            if ($user->empresa_operadora_id === null && !$user->isSuperAdmin() && OperadoraContext::id() !== null) {
                $user->empresa_operadora_id = OperadoraContext::id();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'ativo' => 'boolean',
            'gerencia_acesso_empresas' => 'boolean',
            'versao_acesso_empresas' => 'integer',
        ];
    }

    public function modoAcessoEmpresas(): string
    {
        if ($this->isSuperAdmin()) {
            return 'todas';
        }

        return $this->modo_acesso_empresas ?? 'todas';
    }

    public function temAcessoIntegralEmpresas(): bool
    {
        return $this->modoAcessoEmpresas() === 'todas';
    }

    public function podeGerenciarAcessosEmpresas(): bool
    {
        return $this->isSuperAdmin() || ($this->isEscritorioAdmin()
            && $this->temAcessoIntegralEmpresas() && (bool) $this->gerencia_acesso_empresas);
    }

    /** Integrações, automação, campos contábeis, situação e exclusão das empresas. */
    public function podeGerenciarEmpresas(): bool
    {
        return $this->podeAcessarSistema()
            && ($this->isSuperAdmin() || $this->isEscritorioAdmin() || $this->isGerente());
    }

    /**
     * Incluir empresas (manual, certificado ou planilha), editar dados cadastrais, ativar a NFS-e
     * e atualizar o certificado. O operador também pode; edição vale só para empresas a que tem acesso.
     */
    public function podeCadastrarEmpresas(): bool
    {
        return $this->podeAcessarSistema()
            && in_array($this->role, ['operador', 'gerente', 'admin', 'super_admin'], true);
    }

    public function podeAdministrarUsuarios(): bool
    {
        return $this->isSuperAdmin() || ($this->temAcessoIntegralEmpresas()
            && ($this->isEscritorioAdmin() || $this->isGerente()));
    }

    public function empresasAcesso(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Empresa::class, 'usuario_empresa_acessos', 'user_id', 'empresa_id');
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function isEscritorioAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isGerente(): bool
    {
        return $this->role === 'gerente';
    }

    public function podeVerLogDocumentos(): bool
    {
        return $this->isSuperAdmin() || $this->isEscritorioAdmin();
    }

    public function podeGerenciarPdfConversaoErro(): bool
    {
        return $this->isSuperAdmin() || $this->isEscritorioAdmin();
    }

    public function podeAbrirGoogleDriveExterno(): bool
    {
        return $this->temAcessoIntegralEmpresas() && ($this->isSuperAdmin() || $this->isEscritorioAdmin());
    }

    /**
     * @return list<string>
     */
    public function niveisQuePodeAtribuir(): array
    {
        if (! $this->podeAdministrarUsuarios()) {
            return [];
        }

        if ($this->isSuperAdmin() || $this->isEscritorioAdmin()) {
            return ['operador', 'gerente', 'admin'];
        }

        if ($this->isGerente()) {
            return ['operador'];
        }

        return [];
    }

    public function podeAtribuirNivel(string $role): bool
    {
        return in_array($role, $this->niveisQuePodeAtribuir(), true);
    }

    public function podeEditarUsuario(self $alvo): bool
    {
        if ($alvo->isSuperAdmin() || ! $this->podeAdministrarUsuarios()) {
            return false;
        }

        if (! $this->isSuperAdmin() && ((int) $alvo->empresa_operadora_id !== (int) $this->empresa_operadora_id
            || ($alvo->gerencia_acesso_empresas && (int) $alvo->id !== (int) $this->id))) {
            return false;
        }

        if ($this->isSuperAdmin() || $this->isEscritorioAdmin()) {
            return true;
        }

        if ($this->isGerente()) {
            return (int) $alvo->id === (int) $this->id || $alvo->role === 'operador';
        }

        return false;
    }

    public function estaAtivo(): bool
    {
        return (bool) ($this->ativo ?? true);
    }

    public function escritorioPermiteAcesso(): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $operadora = $this->empresaOperadora;

        return $operadora !== null && (bool) $operadora->ativo;
    }

    public function podeAcessarSistema(): bool
    {
        return $this->estaAtivo() && $this->escritorioPermiteAcesso();
    }

    public function mensagemBloqueioAcesso(): string
    {
        if (! $this->estaAtivo()) {
            return 'Este usuário está inativo.';
        }

        if (! $this->escritorioPermiteAcesso()) {
            return 'Este escritório está desativado.';
        }

        return 'Acesso não autorizado.';
    }

    public function podeAlterarStatusUsuario(self $alvo): bool
    {
        if ((int) $alvo->id === (int) $this->id) {
            return false;
        }

        return $this->podeEditarUsuario($alvo);
    }

    public function podeExcluirUsuario(self $alvo): bool
    {
        if ((int) $alvo->id === (int) $this->id || ! $this->podeEditarUsuario($alvo)) {
            return false;
        }

        if ($this->isSuperAdmin() || $this->isEscritorioAdmin()) {
            return true;
        }

        if ($this->isGerente()) {
            return $alvo->role === 'operador';
        }

        return false;
    }

    public function podeAlterarNivelDe(self $alvo): bool
    {
        if (! $this->podeEditarUsuario($alvo) || ((int) $alvo->id === (int) $this->id && $alvo->gerencia_acesso_empresas)) {
            return false;
        }

        if ($this->isGerente() && (int) $alvo->id === (int) $this->id) {
            return false;
        }

        if ($this->isSuperAdmin() || $this->isEscritorioAdmin()) {
            return true;
        }

        if ($this->isGerente()) {
            return $alvo->role === 'operador';
        }

        return false;
    }

    public function empresaOperadora(): BelongsTo
    {
        return $this->belongsTo(EmpresasOperadora::class, 'empresa_operadora_id');
    }

    public function scopeDoEscritorio(Builder $query): Builder
    {
        $operadoraId = OperadoraContext::id();

        if ($operadoraId !== null) {
            $query->where('empresa_operadora_id', $operadoraId);
        }

        return $query;
    }
}
