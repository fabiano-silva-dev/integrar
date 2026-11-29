<?php

namespace App\Jobs\AutomacaoFiscal;

use App\Models\Empresa;
use App\Rules\CnpjValido;
use App\Services\AutomacaoFiscal\ConsultaCadastroEmpresa;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\DB;

class ComplementarCadastroEmpresaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 2;
    public int $timeout = 25;
    public int $backoff = 60;

    public function __construct(public int $operadoraId, public int $empresaId, public string $cnpj)
    {
        $this->onConnection('database')->onQueue('default');
    }

    public function handle(ConsultaCadastroEmpresa $service): void
    {
        $query = Empresa::withoutGlobalScope('operadora')
            ->where('empresa_operadora_id', $this->operadoraId)->whereKey($this->empresaId);
        $empresa = (clone $query)->first();
        if (! $empresa || CnpjValido::digits($empresa->cnpj) !== CnpjValido::digits($this->cnpj)) {
            return;
        }
        // A consulta externa fica fora da transação e não recebe credenciais.
        $dados = $service->consultarPublico($this->cnpj);
        DB::transaction(function () use ($query, $dados) {
            $empresa = $query->lockForUpdate()->first();
            if (! $empresa || CnpjValido::digits($empresa->cnpj) !== CnpjValido::digits($this->cnpj)) {
                return;
            }
            $permitidos = ['razao_social', 'nome_fantasia', 'uf', 'municipio', 'codigo_municipio_ibge',
                'cep', 'logradouro', 'numero', 'complemento', 'bairro', 'email', 'telefone',
                'situacao_cadastral', 'cnae_principal', 'descricao_cnae', 'enquadramento_cadastral'];
            $payload = [];
            foreach ($permitidos as $campo) {
                if (blank($empresa->{$campo}) && filled($dados[$campo] ?? null)) {
                    $payload[$campo] = $dados[$campo];
                }
            }
            if ($payload !== []) {
                $empresa->update($payload);
            }
        });
    }
}
