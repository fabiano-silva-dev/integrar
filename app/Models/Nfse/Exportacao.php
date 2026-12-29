<?php

namespace App\Models\Nfse;

class Exportacao extends RegistroNfse
{
    protected $table = 'nfse_exportacoes';
    protected $fillable = ['empresa_operadora_id', 'empresa_id', 'usuario_id', 'empresa_nome', 'formato', 'status', 'notas', 'total', 'sucesso', 'batch_id', 'lida_em', 'expira_em'];
    protected $casts = ['notas' => 'array', 'expira_em' => 'datetime', 'lida_em' => 'datetime'];

    public function diretorio(): string
    {
        return \App\Services\OperadoraStorage::diskPath('exports/nfse/'.$this->id, (int) $this->empresa_operadora_id);
    }

    public function arquivo(): string
    {
        return $this->diretorio().'/notas-'.match ($this->formato) { 'xls' => 'listagem.xls', 'xml' => 'xmls.zip', default => 'pdfs.zip' };
    }
}
