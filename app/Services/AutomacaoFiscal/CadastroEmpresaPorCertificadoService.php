<?php

namespace App\Services\AutomacaoFiscal;

use App\Models\Empresa;
use App\Rules\CnpjValido;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class CadastroEmpresaPorCertificadoService
{
    private CertificadoDigitalService $certificadoService;

    public function __construct(CertificadoDigitalService $certificadoService)
    {
        $this->certificadoService = $certificadoService;
    }

    /**
     * Cadastra/atualiza a empresa a partir do PFX e grava o certificado
     * com a mesma rotina de Configurações → Certificados (`armazenar`).
     *
     * @return array{
     *     empresa: Empresa,
     *     criado: bool,
     *     mensagem: string
     * }
     */
    public function cadastrar(
        UploadedFile $arquivo,
        int $operadoraId,
        string $senha,
        ?string $nome = null
    ): array {
        $nomeCertificado = trim((string) ($nome ?: pathinfo($arquivo->getClientOriginalName(), PATHINFO_FILENAME)));
        if ($nomeCertificado === '') {
            $nomeCertificado = 'Certificado A1';
        }

        $binario = file_get_contents($arquivo->getRealPath());
        if ($binario === false || $binario === '') {
            throw new RuntimeException('Não foi possível ler o arquivo do certificado.');
        }
        $metadados = $this->certificadoService->extrairMetadados($binario, trim($senha));
        $documento = preg_replace('/\D/', '', (string) ($metadados['documento_titular'] ?? ''));

        if (strlen($documento) !== 14 || ! CnpjValido::isValid($documento)) {
            throw new RuntimeException(
                'Não foi possível obter um CNPJ válido do certificado. Use um certificado A1 de pessoa jurídica.'
            );
        }

        return DB::transaction(function () use ($arquivo, $operadoraId, $senha, $nomeCertificado, $metadados, $documento) {
            $cnpj = CnpjValido::format($documento);
            $titular = trim((string) ($metadados['titular'] ?? ''));
            $nomeEmpresa = $titular !== '' ? $titular : $nomeCertificado;

            // Procura em todo o escritório: um usuário com acesso restrito não pode criar
            // uma duplicata nem atualizar uma empresa que não lhe foi liberada.
            $empresa = Empresa::query()->withoutGlobalScope('acesso_empresa')
                ->where('empresa_operadora_id', $operadoraId)
                ->whereRaw("REPLACE(REPLACE(REPLACE(REPLACE(cnpj, '.', ''), '/', ''), '-', ''), ' ', '') = ?", [$documento])
                ->first();

            if ($empresa && ! Empresa::query()->whereKey($empresa->id)->exists()) {
                throw new RuntimeException(
                    'Este CNPJ já está cadastrado neste escritório, mas você não tem acesso a essa empresa. Peça a liberação ao gestor.'
                );
            }

            $criado = false;

            if ($empresa) {
                $empresa->update([
                    'nome' => $empresa->nome ?: $nomeEmpresa,
                    'razao_social' => $empresa->razao_social ?: $nomeEmpresa,
                    'nome_fantasia' => $empresa->nome_fantasia ?: $nomeEmpresa,
                    'ativo' => true,
                ]);
            } else {
                $empresa = Empresa::create([
                    'empresa_operadora_id' => $operadoraId,
                    'nome' => $nomeEmpresa,
                    'razao_social' => $nomeEmpresa,
                    'nome_fantasia' => $nomeEmpresa,
                    'cnpj' => $cnpj,
                    'ativo' => true,
                ]);
                $criado = true;
            }

            $this->certificadoService->armazenar(
                $arquivo,
                $senha,
                $nomeCertificado,
                $operadoraId,
                $empresa->id
            );

            return [
                'empresa' => $empresa->fresh(),
                'criado' => $criado,
                'mensagem' => $criado
                    ? 'Empresa criada e certificado vinculado.'
                    : 'Empresa atualizada e certificado vinculado.',
            ];
        });
    }
}
