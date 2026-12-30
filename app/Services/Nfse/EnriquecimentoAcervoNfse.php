<?php

namespace App\Services\Nfse;

use App\Jobs\AutomacaoFiscal\EnriquecerAcervoNfseJob;
use App\Models\AutomacaoExecucao;
use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\AcessoEmissao;
use App\Services\AutomacaoFiscal\AnaliseFiscalService;
use App\Services\AutomacaoFiscal\NfseXmlDownloadService;
use App\Services\AutomacaoFiscal\Sefaz\NfseConsultaXmlException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class EnriquecimentoAcervoNfse
{
    /** @return list<int> IDs emitidos cuja preparação passa a ser gerenciada pelo acervo. */
    public function registrar(Empresa $empresa, array $ids): array
    {
        if ($ids === [] || ! AcessoEmissao::withoutGlobalScope('operadora')->daEmpresa($empresa)->exists()) {
            return [];
        }
        $q = $this->notas((int) $empresa->empresa_operadora_id)->where('empresa_id', $empresa->id)->whereIn('id', $ids);
        $gerenciados = (clone $q)->pluck('id')->map(fn ($id) => (int) $id)->all();
        // Uma consulta repetida não recoloca documentos concluídos ou com pendência na fila.
        (clone $q)->whereNull('nfse_enriquecimento_status')->update(['nfse_enriquecimento_status' => 'pendente']);
        if ($gerenciados !== []) {
            DB::afterCommit(fn () => $this->tentarDespachar((int) $empresa->empresa_operadora_id));
        }

        return $gerenciados;
    }

    public function retomarAcesso(Empresa $empresa): void
    {
        $this->notas((int) $empresa->empresa_operadora_id)->where('empresa_id', $empresa->id)
            ->whereIn('nfse_enriquecimento_status', ['acesso_pendente', 'detalhes_portal'])
            ->update(['nfse_enriquecimento_status' => 'pendente', 'nfse_enriquecimento_erro' => null,
                'nfse_enriquecimento_tentativas' => 0, 'nfse_enriquecimento_repetir_em' => null]);
        DB::afterCommit(fn () => $this->tentarDespachar((int) $empresa->empresa_operadora_id));
    }

    /**
     * Confere de novo, sem portal nem API, o XML já guardado das notas que ficaram sem conferência (por exemplo,
     * depois de passar a aceitar um formato de assinatura de prefeitura). Só promove para xml_confirmado e então
     * vincula tomador, serviço e grupo fiscal; nota que continua sem conferência fica como estava.
     *
     * @return array{analisadas: int, confirmadas: int}
     */
    public function reconferirXmlGuardado(Empresa $empresa): array
    {
        $ids = $this->notas((int) $empresa->empresa_operadora_id)->where('empresa_id', $empresa->id)
            ->whereIn('nfse_enriquecimento_status', ['detalhes_portal', 'falha'])
            ->where('nfse_xml_validacao', XmlAcervoNfse::INCONCLUSIVO)->whereNotNull('xml_storage_path')->orderBy('id')->pluck('id');
        $xmls = app(XmlAcervoNfse::class);
        $confirmadas = 0;
        foreach ($ids as $id) {
            $confirmada = DB::transaction(function () use ($empresa, $id, $xmls) {
                $nota = $this->notas((int) $empresa->empresa_operadora_id)->where('empresa_id', $empresa->id)->whereKey($id)
                    ->whereIn('nfse_enriquecimento_status', ['detalhes_portal', 'falha'])->lockForUpdate()->first();
                $xml = $nota ? $xmls->ler($empresa, $nota) : null;
                if ($xml === null || $xmls->verificar($empresa, $nota, $xml) !== XmlAcervoNfse::CONFIRMADO) {
                    return false;
                }
                $nota->update(['nfse_xml_validacao' => XmlAcervoNfse::CONFIRMADO]);
                $this->concluir($nota, 'xml_confirmado');

                return true;
            }, 3);
            if ($confirmada) {
                app(CadastrosAcervoNfse::class)->processar($empresa, (int) $id);
                $confirmadas++;
            }
        }

        return ['analisadas' => $ids->count(), 'confirmadas' => $confirmadas];
    }

    public function tentarDespachar(int $operadoraId, ?int $empresaId = null): bool
    {
        try {
            return $this->despachar($operadoraId, $empresaId);
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    public function reconciliar(): int
    {
        $ids = $this->aguardandoDespacho(DocumentoFiscal::withoutGlobalScopes(['operadora', 'acesso_empresa'])
            ->where('tipo_documento', 'nfse')->where('entrada_saida', 'S'))
            ->distinct()->pluck('empresa_operadora_id');

        return $ids->sum(fn ($id) => (int) $this->tentarDespachar((int) $id));
    }

    public function ocupado(int $operadoraId): bool
    {
        return $this->notas($operadoraId)->withoutGlobalScope('acesso_empresa')
            ->whereIn('nfse_enriquecimento_status', ['na_fila', 'executando'])->exists();
    }

    public function consultaAtiva(int $operadoraId): bool
    {
        return AutomacaoExecucao::withoutGlobalScopes(['operadora', 'acesso_empresa'])
            ->where('empresa_operadora_id', $operadoraId)->whereIn('status', ['na_fila', 'executando'])->exists();
    }

    public function habilitada(Empresa $empresa): bool
    {
        return $empresa->ativo && $this->elegiveis($empresa->empresa_operadora_id)->where('empresa_id', $empresa->id)->exists();
    }

    public function despachar(int $operadoraId, ?int $empresaId = null): bool
    {
        if (config('automacao_fiscal.fake_mode', true)) {
            return false;
        }
        if ((config('queue.connections.database.connection') ?: DB::getDefaultConnection()) !== DB::getDefaultConnection()) {
            throw new RuntimeException('A fila database deve usar a mesma conexão do acervo NFS-e.');
        }
        return DB::transaction(function () use ($operadoraId, $empresaId) {
            if (! EmpresasOperadora::query()->where('ativo', true)->lockForUpdate()->find($operadoraId)
                || $this->ocupado($operadoraId)
                || $this->consultaAtiva($operadoraId)) {
                return false;
            }
            $nota = $this->aguardandoDespacho($this->elegiveis($operadoraId)
                ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId)))
                ->whereHas('empresa', fn ($q) => $q->withoutGlobalScope('operadora')->where('empresa_operadora_id', $operadoraId)->where('ativo', true))
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('documentos_fiscais as bloqueadas')
                    ->whereColumn('bloqueadas.empresa_operadora_id', 'documentos_fiscais.empresa_operadora_id')
                    ->whereColumn('bloqueadas.empresa_id', 'documentos_fiscais.empresa_id')
                    ->where('bloqueadas.nfse_enriquecimento_status', 'acesso_pendente')
                    ->where('bloqueadas.nfse_enriquecimento_erro', 'CONFIGURACAO_INVALIDA'))
                ->orderByRaw("CASE WHEN nfse_enriquecimento_status = 'pendente' THEN 0 ELSE 1 END")
                ->orderByDesc('data_emissao')->orderByDesc('id')->lockForUpdate()->first();
            if (! $nota) {
                return false;
            }
            $nota->update(['nfse_enriquecimento_status' => 'na_fila', 'nfse_enriquecimento_repetir_em' => null]);
            $job = (new EnriquecerAcervoNfseJob((int) $nota->id, $operadoraId))->onConnection('database')->onQueue('automacoes')->beforeCommit();
            Queue::connection('database')->push($job, '', 'automacoes');
            DB::afterCommit(fn () => MonitorAcervo::registrar($nota, 'XML enfileirado'));

            return true;
        }, 3);
    }

    public function processar(int $operadoraId, int $id): void
    {
        $nota = $this->notas($operadoraId)->whereKey($id)->first();
        if (! $nota || ! in_array($nota->nfse_enriquecimento_status, ['na_fila', 'executando'], true)) {
            return;
        }
        if (config('automacao_fiscal.fake_mode', true)) {
            $nota->update(['nfse_enriquecimento_status' => 'pendente']);

            return;
        }
        $empresa = Empresa::withoutGlobalScope('operadora')->where('empresa_operadora_id', $operadoraId)->where('ativo', true)->find($nota->empresa_id);
        if (! $empresa || ! EmpresasOperadora::whereKey($operadoraId)->where('ativo', true)->exists()) {
            $this->concluir($nota, 'acesso_pendente', 'EMPRESA_INATIVA');

            return;
        }
        if (! $this->elegiveis($operadoraId)->whereKey($id)->exists()) {
            $nota->update(['nfse_enriquecimento_status' => 'pendente']);

            return;
        }
        $nota->update(['nfse_enriquecimento_status' => 'executando',
            'nfse_enriquecimento_tentativas' => (int) $nota->nfse_enriquecimento_tentativas + 1]);
        MonitorAcervo::registrar($nota, 'Consulta iniciada');
        try {
            $chave = AnaliseFiscalService::normalizarChaveNfse($nota->chave_acesso);
            if (! $chave) {
                $this->concluir($nota, 'falha', 'CHAVE_INVALIDA');

                return;
            }
            $verificador = app(XmlAcervoNfse::class);
            $xml = $verificador->ler($empresa, $nota);
            if ($xml !== null && $this->verificar($empresa, $nota, $xml)) {
                $this->concluir($nota, 'xml_confirmado');
                app(CadastrosAcervoNfse::class)->processar($empresa, $nota->id);

                return;
            }

            // Credenciais e representação são revalidadas no worker, nunca recebidas do navegador.
            $entrada = app(ValidacaoPortalNfse::class)->entradaParaConsulta($operadoraId, (int) $empresa->id, null, true);
            $xmls = app(NfseXmlDownloadService::class);
            $motivoXml = 'SEM_CERTIFICADO_API';
            try {
                if ($xmls->documentoElegivel($nota)) {
                    $xmls->baixar($nota, priorizarAdn: true);
                    $nota->refresh();
                    $baixado = $verificador->ler($empresa, $nota);
                    $motivoXml = 'XML_NAO_CONFERIDO';
                    if ($baixado !== null && $this->verificar($empresa, $nota, $baixado)) {
                        $motivoXml = null;
                    }
                }
            } catch (NfseConsultaXmlException $e) {
                $motivoXml = $e->codigoTecnico;
            } catch (\Throwable) {
                $motivoXml = 'XML_API_INDISPONIVEL';
            }
            if ($motivoXml === null) {
                $this->concluir($nota, 'xml_confirmado');
                app(CadastrosAcervoNfse::class)->processar($empresa, $nota->id);

                return;
            }
            MonitorAcervo::registrar($nota, 'XML não recuperado pela API', $motivoXml);

            // Detalhes previamente confirmados permanecem úteis; não repetir o navegador a cada tentativa.
            if ($nota->nfse_detalhes_portal) {
                $this->concluir($nota, 'detalhes_portal', $motivoXml);

                return;
            }
            $representante = str_ends_with($entrada['mode'], '_representante');
            $ret = app(PortalWebNfseRunner::class)->lerVisualizacao(['access' => $entrada, 'chave' => $chave, 'danfse' => true]);
            unset($entrada);
            if (($ret['code'] ?? '') !== 'ACCESS_CONFIRMED' || ($ret['identityConfirmed'] ?? false) !== true
                || ($ret['representationConfirmed'] ?? null) !== $representante || ($ret['chave'] ?? null) !== $chave
                || ($ret['emitenteDocumento'] ?? null) !== preg_replace('/\D/', '', (string) $empresa->cnpj)) {
                $codigo = $ret['code'] ?? '';
                $this->concluir($nota, in_array($codigo, ['LOGIN_REJECTED', 'REPRESENTATION_NOT_CONFIRMED', 'MANUAL_REQUIRED'], true) ? 'acesso_pendente' : 'falha',
                    'VISUALIZACAO_NAO_CONFIRMADA');

                return;
            }
            $secoes = $this->secoes($ret['secoes'] ?? null);
            if ($secoes === []) {
                $this->concluir($nota, 'falha', 'DETALHES_INDISPONIVEIS');

                return;
            }
            $nota->update(['nfse_detalhes_portal' => ['fonte' => 'visualizacao_portal', 'chave' => $chave,
                'consultado_em' => now()->toIso8601String(), 'secoes' => $secoes]]);
            $this->concluir($nota, 'detalhes_portal', $motivoXml);
        } catch (ValidationException) {
            $this->concluir($nota, 'acesso_pendente', 'CONFIGURACAO_INVALIDA');
        } catch (\Throwable $e) {
            report($e);
            $this->concluir($nota, 'falha', 'ENRIQUECIMENTO_INTERROMPIDO');
        }
    }

    private function verificar(Empresa $empresa, DocumentoFiscal $nota, string $xml): bool
    {
        $estado = app(XmlAcervoNfse::class)->verificar($empresa, $nota, $xml);
        $nota->update(['nfse_xml_validacao' => $estado]);

        return $estado === XmlAcervoNfse::CONFIRMADO;
    }

    /** Somente campos de texto limitados; nunca HTML nem interpretação fiscal. */
    private function secoes(mixed $dados): array
    {
        if (! is_array($dados) || ! array_is_list($dados) || count($dados) > 50 || strlen(json_encode($dados, JSON_THROW_ON_ERROR)) > 262144) {
            return [];
        }
        $secoes = [];
        foreach ($dados as $secao) {
            if (! is_array($secao) || ! is_string($secao['titulo'] ?? null) || mb_strlen($secao['titulo']) > 250
                || ! is_array($secao['campos'] ?? null) || ! array_is_list($secao['campos']) || count($secao['campos']) > 150) {
                return [];
            }
            $campos = [];
            foreach ($secao['campos'] as $campo) {
                if (! is_array($campo) || ! is_string($campo['rotulo'] ?? null) || ! is_string($campo['valor'] ?? null)
                    || mb_strlen($campo['rotulo']) > 250 || mb_strlen($campo['valor']) > 20000) {
                    return [];
                }
                $campos[] = ['rotulo' => $campo['rotulo'], 'valor' => $campo['valor']];
            }
            if ($campos !== []) {
                $secoes[] = ['titulo' => $secao['titulo'], 'campos' => $campos];
            }
        }

        return $secoes;
    }

    public function falhar(int $operadoraId, int $id): void
    {
        $alteradas = $this->notas($operadoraId)->whereKey($id)->whereIn('nfse_enriquecimento_status', ['na_fila', 'executando'])
            ->update(['nfse_enriquecimento_status' => 'falha', 'nfse_enriquecimento_erro' => 'FILA_INTERROMPIDA', 'nfse_enriquecimento_em' => now()]);
        if ($alteradas && ($nota = $this->notas($operadoraId)->find($id))) {
            MonitorAcervo::registrar($nota, 'Falha', 'FILA_INTERROMPIDA');
        }
    }

    private function concluir(DocumentoFiscal $nota, string $estado, ?string $erro = null): void
    {
        $intervalo = [1 => 60, 2 => 360][(int) $nota->nfse_enriquecimento_tentativas] ?? null;
        $repetir = $estado === 'detalhes_portal' && ! in_array($erro, ['SEM_CERTIFICADO_API', 'XML_NAO_CONFERIDO'], true) && $intervalo !== null;
        $nota->update(['nfse_enriquecimento_status' => $estado, 'nfse_enriquecimento_erro' => $erro,
            'nfse_enriquecimento_em' => now(), 'nfse_enriquecimento_repetir_em' => $repetir ? now()->addMinutes($intervalo) : null]);
        MonitorAcervo::registrar($nota, $estado, $erro);
    }

    private function aguardandoDespacho(Builder $query): Builder
    {
        return $query->where(fn ($q) => $q->where('nfse_enriquecimento_status', 'pendente')
            ->orWhere(fn ($q) => $q->where('nfse_enriquecimento_status', 'detalhes_portal')
                ->where(fn ($q) => $q->where('nfse_enriquecimento_tentativas', 0)
                    ->orWhere('nfse_enriquecimento_repetir_em', '<=', now()))));
    }

    private function elegiveis(int $operadoraId): Builder
    {
        return $this->notas($operadoraId)->whereExists(fn ($q) => $q->selectRaw('1')
            ->from('nfse_acessos_emissao as acessos')
            ->where('acessos.empresa_operadora_id', $operadoraId)
            ->whereColumn('acessos.empresa_id', 'documentos_fiscais.empresa_id'))
            ->whereExists(fn ($q) => $q->selectRaw('1')->from('empresa_integracoes as integracoes')
                ->join('portais_integracao as portais', 'portais.id', '=', 'integracoes.portal_integracao_id')
                ->join('empresa_integracao_recursos as vinculos', 'vinculos.empresa_integracao_id', '=', 'integracoes.id')
                ->join('portal_recursos as recursos', 'recursos.id', '=', 'vinculos.portal_recurso_id')
                ->join('agendas_automacao as agendas', 'agendas.id', '=', 'vinculos.agenda_automacao_id')
                ->whereColumn('integracoes.empresa_id', 'documentos_fiscais.empresa_id')
                ->where('integracoes.empresa_operadora_id', $operadoraId)->where('vinculos.empresa_operadora_id', $operadoraId)
                ->where('agendas.empresa_operadora_id', $operadoraId)
                ->where('integracoes.ativo', true)->where('vinculos.ativo', true)
                ->where('portais.codigo', OnboardingAutomacaoNfse::PORTAL)->where('portais.ativo', true)
                ->whereColumn('recursos.portal_integracao_id', 'portais.id')
                ->where('recursos.codigo', OnboardingAutomacaoNfse::RECURSO)->where('recursos.ativo', true)
                ->where('agendas.ativo', true)->where('agendas.frequencia', '<>', 'manual'));
    }

    private function notas(int $operadoraId): Builder
    {
        return DocumentoFiscal::withoutGlobalScope('operadora')->where('empresa_operadora_id', $operadoraId)
            ->where('tipo_documento', 'nfse')->where('entrada_saida', 'S');
    }
}
