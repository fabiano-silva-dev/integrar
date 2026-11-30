<?php

namespace App\Models\Nfse;

class Tomador extends RegistroNfse
{
    protected $table = 'nfse_tomadores';
    protected $fillable = ['documento', 'nome', 'email', 'telefone', 'codigo_externo', 'cep', 'logradouro', 'numero', 'complemento', 'bairro', 'codigo_municipio_ibge', 'uf', 'inscricao_municipal', 'ativo'];
    protected $casts = ['ativo' => 'boolean'];

    public const CAMPOS_ENDERECO = ['cep', 'logradouro', 'numero', 'bairro', 'codigo_municipio_ibge', 'uf'];

    public function enderecoIncompleto(): bool
    {
        foreach (self::CAMPOS_ENDERECO as $campo) {
            if (blank($this->{$campo})) return true;
        }
        return false;
    }

    public function scopeEnderecoIncompleto(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where(function ($q) {
            foreach (self::CAMPOS_ENDERECO as $campo) {
                $q->orWhereNull($campo)->orWhereRaw("TRIM({$campo}) = ?", ['']);
            }
        });
    }
}
