<?php

namespace App\Services\AutomacaoFiscal;

use App\Models\DocumentoFiscal;
use App\Models\DocumentoFiscalColeta;
use App\Models\Empresa;
use App\Models\PortalIntegracao;
use App\Models\PortalRecurso;
use App\Services\OperadoraStorage;
use App\Services\Nfse\EnriquecimentoAcervoNfse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ImportadorExtratoNfseService
{
    public function __construct(private readonly ExtratoNfseParser $parser)
    {
    }

    /**
     * @return array{coleta: DocumentoFiscalColeta, resumo: array<string, mixed>, avisos: list<string>}
     */
    public function importarArquivo(
        Empresa $empresa,
        string $caminhoLocal,
        string $nomeArquivo,
        ?int $execucaoId = null,
        ?string $recursoCodigo = null
    ): array {
        $parsed = $this->parser->parseArquivo($caminhoLocal);
        $hashArquivo = hash_file('sha256', $caminhoLocal);

        $conteudo = file_get_contents($caminhoLocal);
        $relative = OperadoraStorage::put(
            'automacao-fiscal/artefatos/extratos',
            Str::uuid().'-'.basename($nomeArquivo),
            $conteudo === false ? '' : $conteudo,
            $empresa->empresa_operadora_id
        );

        return $this->persistir(
            $empresa,
            $parsed,
            $nomeArquivo,
            $relative,
            $hashArquivo,
            $execucaoId,
            $recursoCodigo
        );
    }

    /**
     * @param  array{documentos: list<array<string, mixed>>, resumo: array<string, mixed>, avisos: list<string>}  $parsed
     * @return array{coleta: DocumentoFiscalColeta, resumo: array<string, mixed>, avisos: list<string>}
     */
    public function persistir(
        Empresa $empresa,
        array $parsed,
        string $nomeArquivo,
        ?string $storagePath = null,
        ?string $hashArquivo = null,
        ?int $execucaoId = null,
        ?string $recursoCodigo = null
    ): array {
        $portal = PortalIntegracao::query()->where('codigo', 'nfse_nacional')->first();
        $codigoRecurso = $recursoCodigo ?: $this->inferirRecurso($parsed['documentos']);
        $recurso = $portal
            ? PortalRecurso::query()
                ->where('portal_integracao_id', $portal->id)
                ->where('codigo', $codigoRecurso)
                ->first()
            : null;

        $resultado = DB::transaction(function () use (
            $empresa,
            $parsed,
            $nomeArquivo,
            $storagePath,
            $hashArquivo,
            $execucaoId,
            $portal,
            $recurso
        ) {
            $novos = 0;
            $atualizados = 0;
            $ignorados = 0;
            $documentos = [];
            $idsParaXml = [];
            $idsHistorico = [];

            foreach ($parsed['documentos'] as $doc) {
                $doc = ExtratoNfseParser::completarComEmpresa($doc, $empresa->cnpj, $empresa->nome);
                // Identidade do documento: chave_acesso (tamanho variável por tipo/portal).
                $chave = AnaliseFiscalService::normalizarChaveNfse($doc['chave_acesso'] ?? null);
                $doc['chave_acesso'] = $chave;
                $documentos[] = $doc;

                if ($chave === null) {
                    $ignorados++;
                    continue;
                }

                $existente = DocumentoFiscal::query()
                    ->where('empresa_operadora_id', $empresa->empresa_operadora_id)
                    ->where('empresa_id', $empresa->id)
                    ->where('chave_acesso', $chave)
                    ->first();

                $payload = [
                    'empresa_operadora_id' => $empresa->empresa_operadora_id,
                    'empresa_id' => $empresa->id,
                    'portal_integracao_id' => $portal?->id,
                    'portal_recurso_id' => $recurso?->id,
                    'automacao_execucao_id' => $execucaoId,
                    'tipo_documento' => 'nfse',
                    'chave_acesso' => $chave,
                    'identificador_externo' => $doc['identificador_externo'] ?? $chave,
                    'numero' => $doc['numero'],
                    'serie' => $doc['serie'],
                    'modelo' => $doc['modelo'],
                    'data_emissao' => $doc['data_emissao'],
                    'data_entrada_saida' => $doc['data_entrada_saida'],
                    'competencia' => $doc['competencia'],
                    'cnpj_emitente' => $doc['cnpj_emitente'],
                    'nome_emitente' => $doc['nome_emitente'],
                    'ie_emitente' => $doc['ie_emitente'],
                    'uf_emitente' => $doc['uf_emitente'],
                    'cnpj_destinatario' => $doc['cnpj_destinatario'],
                    'nome_destinatario' => $doc['nome_destinatario'],
                    'ie_destinatario' => $doc['ie_destinatario'],
                    'uf_destinatario' => $doc['uf_destinatario'],
                    'valor_total' => $doc['valor_total'] ?? 0,
                    'valor_bc_icms' => $doc['valor_bc_icms'] ?? 0,
                    'valor_icms' => $doc['valor_icms'] ?? 0,
                    'valor_bc_icms_st' => $doc['valor_bc_icms_st'] ?? 0,
                    'valor_icms_st' => $doc['valor_icms_st'] ?? 0,
                    'cfop' => $doc['cfop'],
                    'situacao' => $doc['situacao'],
                    'entrada_saida' => $doc['entrada_saida'],
                    'dados_complementares' => $doc['dados_complementares'] ?? [],
                    'hash_registro' => null,
                    'origem' => 'nfse_nacional_extrato_txt',
                ];

                // Preservar CPF/CNPJ conhecido quando uma consulta posterior omitir a contraparte.
                if ($existente) {
                    foreach (['cnpj_emitente', 'cnpj_destinatario'] as $campo) {
                        $digitos = preg_replace('/\D/', '', (string) ($payload[$campo] ?? ''));
                        if (! in_array(strlen($digitos), [11, 14], true) && filled($existente->{$campo})) {
                            $payload[$campo] = $existente->{$campo};
                        }
                    }
                }

                if ($existente) {
                    // Uma consulta incompleta não apaga a identificação ou a situação já observada.
                    foreach (['numero', 'data_emissao', 'competencia', 'nome_emitente', 'nome_destinatario', 'situacao'] as $campo) {
                        if (blank($payload[$campo]) && filled($existente->{$campo})) {
                            $payload[$campo] = $existente->{$campo} instanceof \DateTimeInterface
                                ? $existente->{$campo}->format('Y-m-d') : $existente->{$campo};
                        }
                    }
                    if (blank(data_get($payload, 'dados_complementares.sit_label')) && $payload['situacao'] === $existente->situacao) {
                        $payload['dados_complementares']['sit_label'] = data_get($existente->dados_complementares, 'sit_label');
                    }
                }
                // Inclui o rótulo da situação para refletir cancelamentos e substituições posteriores.
                $hash = hash('sha256', json_encode([
                    $chave, number_format((float) $payload['valor_total'], 2, '.', ''), $payload['situacao'],
                    $payload['entrada_saida'], data_get($payload, 'dados_complementares.sit_label'),
                    $payload['data_emissao'], $payload['competencia'], $payload['numero'],
                    $payload['nome_emitente'], $payload['nome_destinatario'],
                ], JSON_THROW_ON_ERROR));
                $payload['hash_registro'] = $hash;
                if ($existente) {
                    $idsHistorico[] = (int) $existente->id;
                }

                if (! $existente) {
                    $criado = DocumentoFiscal::create($payload);
                    $idsHistorico[] = (int) $criado->id;
                    $novos++;
                    $idsParaXml[] = (int) $criado->id;
                } elseif ($existente->hash_registro !== $hash
                    || $existente->cnpj_destinatario !== $payload['cnpj_destinatario']
                    || $existente->cnpj_emitente !== $payload['cnpj_emitente']) {
                    $existente->fill($payload);
                    if ($existente->nfse_xml_validacao !== null && $existente->isDirty(['competencia', 'valor_total', 'cnpj_emitente', 'cnpj_destinatario', 'entrada_saida', 'situacao', 'cancelado_em'])) {
                        $existente->nfse_xml_validacao = null;
                        $existente->nfse_grupo = $existente->nfse_cadastro = $existente->nfse_evidencia = null;
                        $existente->nfse_servico_id = $existente->nfse_tomador_id = null;
                        if (! in_array($existente->nfse_enriquecimento_status, ['na_fila', 'executando'], true)) {
                            $existente->nfse_enriquecimento_status = null;
                        }
                    }
                    $existente->save();
                    $atualizados++;
                    if (! $existente->temXmlPersistido()) {
                        $idsParaXml[] = (int) $existente->id;
                    }
                } else {
                    // Mesmo conteúdo: ainda vincula à execução/coleta atual para a análise fiscal.
                    if ($execucaoId && (int) $existente->automacao_execucao_id !== (int) $execucaoId) {
                        $existente->update([
                            'automacao_execucao_id' => $execucaoId,
                            'portal_integracao_id' => $portal?->id ?? $existente->portal_integracao_id,
                            'portal_recurso_id' => $recurso?->id ?? $existente->portal_recurso_id,
                        ]);
                    }
                    $ignorados++;
                    if (! $existente->temXmlPersistido()) {
                        $idsParaXml[] = (int) $existente->id;
                    }
                }
            }

            $resumo = $this->parser->montarResumo($documentos);
            $resumo['importacao'] = [
                'novos' => $novos,
                'atualizados' => $atualizados,
                'ignorados' => $ignorados,
            ];

            $coleta = DocumentoFiscalColeta::create([
                'empresa_operadora_id' => $empresa->empresa_operadora_id,
                'empresa_id' => $empresa->id,
                'automacao_execucao_id' => $execucaoId,
                'origem' => 'nfse_nacional_extrato_txt',
                'nome_arquivo' => $nomeArquivo,
                'storage_path' => $storagePath,
                'hash_arquivo' => $hashArquivo,
                'quantidade_documentos' => count($documentos),
                'quantidade_novos' => $novos,
                'quantidade_atualizados' => $atualizados,
                'quantidade_ignorados' => $ignorados,
                'periodo_inicio' => $resumo['periodo_inicio'] ?? null,
                'periodo_fim' => $resumo['periodo_fim'] ?? null,
                'resumo' => $resumo,
            ]);

            // O acervo da Central reutiliza a nota importada, nunca cria rascunho.
            // Para empresas sem acesso na Central, mantém o fluxo de XML preexistente.
            $gerenciados = app(EnriquecimentoAcervoNfse::class)->registrar($empresa, $idsHistorico);

            return [
                'coleta' => $coleta,
                'resumo' => $resumo,
                'avisos' => $parsed['avisos'],
                'ids_para_xml' => array_values(array_diff($idsParaXml, $gerenciados)),
            ];
        });

        $idsParaXml = $resultado['ids_para_xml'] ?? [];
        unset($resultado['ids_para_xml']);
        if ($idsParaXml !== []) {
            app(NfseXmlDownloadService::class)->enfileirarPendentes(
                $idsParaXml,
                (int) $empresa->empresa_operadora_id
            );
        }

        return $resultado;
    }

    /**
     * @param  list<array<string, mixed>>  $documentos
     */
    private function inferirRecurso(array $documentos): string
    {
        $tipo = $documentos[0]['dados_complementares']['tipo_listagem'] ?? 'emitidas';

        return $tipo === 'recebidas' ? 'nfse_recebidas' : 'nfse_emitidas';
    }
}
