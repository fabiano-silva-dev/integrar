<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOperadora;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Empresa extends Model
{
    use HasFactory, BelongsToOperadora;

    protected static function booted(): void
    {
        // Quem tem acesso restrito e cadastra uma empresa passa a enxergá-la.
        static::created(fn (Empresa $empresa) => \App\Services\AcessoEmpresas::liberarEmpresaCriada($empresa));
    }

    protected $fillable = [
        'nome',
        'razao_social',
        'nome_fantasia',
        'cnpj',
        'inscricao_estadual',
        'inscricao_municipal',
        'uf',
        'codigo_municipio_ibge',
        'municipio',
        'cep',
        'logradouro',
        'numero',
        'complemento',
        'bairro',
        'email',
        'telefone',
        'situacao_cadastral',
        'cnae_principal',
        'descricao_cnae',
        'enquadramento_cadastral',
        'codigo_sistema',
        'codigo_conta_banco',
        'pasta_drive_nome',
        'ativo',
        'empresa_operadora_id',
    ];

    protected $casts = [
        'ativo' => 'boolean',
    ];

    public function scopeEmissorasNfse(Builder $query): Builder
    {
        return $query->where('empresas.ativo', true)
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('nfse_configuracoes')
                ->whereColumn('nfse_configuracoes.empresa_id', 'empresas.id')
                ->whereColumn('nfse_configuracoes.empresa_operadora_id', 'empresas.empresa_operadora_id')
                ->where('nfse_configuracoes.habilitado_preparo', true));
    }

    public function importacoes(): HasMany
    {
        return $this->hasMany(Importacao::class);
    }

    public function lancamentos(): HasMany
    {
        return $this->hasMany(Lancamento::class);
    }

    public function planoContas(): HasMany
    {
        return $this->hasMany(PlanoConta::class);
    }

    public function integracoes(): HasMany
    {
        return $this->hasMany(EmpresaIntegracao::class);
    }

    public function certificadosDigitais(): HasMany
    {
        return $this->hasMany(CertificadoDigital::class);
    }

    public function gruposWhatsapp(): HasMany
    {
        return $this->hasMany(\App\Models\Documentos\GrupoWhatsapp::class);
    }

    public function gruposWhatsappVinculados(): BelongsToMany
    {
        return $this->belongsToMany(
            \App\Models\Documentos\GrupoWhatsapp::class,
            'grupo_whatsapp_empresas',
            'empresa_id',
            'grupo_whatsapp_id'
        )->withTimestamps();
    }

    public function pastasDrive(): HasMany
    {
        return $this->hasMany(\App\Models\Documentos\EmpresaPastaDrive::class);
    }
}
