<?php

namespace App\Services\Nfse;

use App\Models\CertificadoDigital;
use App\Models\Empresa;
use App\Models\Nfse\AcessoEmissao;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\DpsLocal;
use App\Models\Nfse\DpsSequencia;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Services\AutomacaoFiscal\CertificadoDigitalService;
use App\Services\Nfse\Dps\AssinadorDps;
use App\Services\Nfse\Dps\GeradorDps;
use App\Services\Nfse\Dps\RetornoSefinRestrita;
use App\Services\Nfse\Dps\TransporteSefinRestrita;
use App\Services\Nfse\Dps\ValidadorDps;
use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Emissão fiscal real pela API SEFIN Nacional (tpAmb 1), com certificado da empresa ou do procurador.
 * Uma única transmissão por DPS: falha de comunicação vira resultado incerto e só pode ser consultada.
 */
class EmissaoApiNfse
{
    public const AMBIENTE = 1;
    public const MAXIMO = 999999999999999;
    public const PENDENCIA_LIBERACAO = 'Emissão pela API ainda não liberada para esta empresa. Em Acesso para emissão, clique em "Liberar emissão pela API".';

    /** Campos tributários que a DPS gerada ainda não representa; notas com eles seguem pelo Emissor Web. */
    private const CAMPOS_NAO_SUPORTADOS = ['irrf', 'csll', 'inss', 'bc_pis_cofins', 'aliquota_iss', 'aliquota_pis',
        'aliquota_cofins', 'pis_cofins_situacao', 'pis_cofins_retencao'];

    public function __construct(
        private AcessoEmissaoNfse $acessos,
        private CertificadoDigitalService $certificados,
        private GeradorDps $gerador,
        private AssinadorDps $assinador,
        private ValidadorDps $validador,
        private TransporteSefinRestrita $transporte,
    ) {}

    public static function canalApi(Empresa $empresa): bool
    {
        return AcessoEmissao::withoutGlobalScope('operadora')->daEmpresa($empresa)->value('canal') === 'api';
    }

    /** Impedimentos de configuração, sem rede e sem abrir a chave privada. */
    public function pendencias(Empresa $empresa): array
    {
        $p = [];
        if (! config('automacao_fiscal.nfse_api_producao_enabled', true)) {
            $p[] = 'Emissão pela API nacional suspensa neste servidor pelo administrador do sistema.';
        }
        if (! in_array(config('automacao_fiscal.nfse_dps_algoritmo'), ['rsa-sha1', 'rsa-sha256'], true)) {
            $p[] = 'Algoritmo de assinatura da DPS não configurado no servidor.';
        }
        try {
            $this->validador->garantirDisponivel(self::AMBIENTE);
        } catch (RuntimeException) {
            $p[] = 'Esquema XSD oficial da DPS indisponível no servidor.';
        }
        try {
            [$acesso] = $this->resolverAcesso($empresa);
        } catch (ValidationException $e) {
            return [...$p, ...collect($e->errors())->flatten()->all()];
        }
        $cfg = Configuracao::withoutGlobalScope('operadora')->daEmpresa($empresa)->where('habilitado_preparo', true)->first();
        $serie = ltrim((string) $cfg?->serie_dps, '0');
        if (! preg_match('/^[1-9]\d{0,4}$/D', $serie)) {
            $p[] = 'Informe a série da DPS nas configurações da empresa.';
        } elseif (! $this->sequencias($empresa, $acesso->documento_prestador, $serie)->exists()) {
            $p[] = self::PENDENCIA_LIBERACAO;
        }

        return $p;
    }

    public function hashAcesso(Empresa $empresa): string
    {
        if ($pendencias = $this->pendencias($empresa)) {
            throw ValidationException::withMessages(['acesso' => $pendencias]);
        }
        [$a, $c] = $this->resolverAcesso($empresa);

        return hash_hmac('sha256', json_encode([
            'canal' => 'api', $a->only(['id', 'modo', 'canal', 'documento_prestador', 'certificado_digital_id', 'procuracao_ate']),
            $c->only(['id', 'fingerprint', 'documento_titular', 'valido_ate']),
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    public function numeracao(Empresa $empresa): ?DpsSequencia
    {
        $cfg = Configuracao::daEmpresa($empresa)->first();
        $serie = ltrim((string) $cfg?->serie_dps, '0');

        return $serie === '' ? null : $this->sequencias($empresa, preg_replace('/\D/', '', (string) $empresa->cnpj), $serie)->first();
    }

    /** Número informado à mão quando a SEFIN não permite descobrir: restrito a administradores e gerentes. */
    public function inicializarNumeracao(int $empresaId, string $ultimoNumero): DpsSequencia
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurar(), 403);
        $empresa = $this->acessos->empresaIndividual($empresaId, true);
        Validator::make(['ultimo_numero' => $ultimoNumero], ['ultimo_numero' => ['required', 'regex:/^(?:0|[1-9]\d{0,14})$/D']],
            ['regex' => 'Informe somente números, sem zeros à esquerda.'], ['ultimo_numero' => 'último número da DPS'])->validate();

        return $this->registrarNumeracao($empresa, (int) $ultimoNumero, 'informado');
    }

    /**
     * Liberação automática ao salvar o acesso. O último número vem da SEFIN, não é digitado, por isso quem configura
     * a empresa pode liberar; informar o número à mão continua restrito (inicializarNumeracao).
     *
     * @return array{situacao: string, serie: string, ultimo: ?int, mensagens: list<string>}
     */
    public function liberar(int $empresaId): array
    {
        $empresa = $this->acessos->empresaIndividual($empresaId, true);
        $serie = ltrim((string) Configuracao::withoutGlobalScope('operadora')->daEmpresa($empresa)->where('habilitado_preparo', true)->value('serie_dps'), '0');
        $liberada = fn (DpsSequencia $s) => ['situacao' => 'liberada', 'serie' => (string) $s->serie, 'ultimo' => (int) $s->ultimo_numero, 'mensagens' => []];
        if ($seq = $this->numeracao($empresa)) {
            return $liberada($seq);
        }
        try {
            $ultimo = $this->descobrir($empresa);
            if ($ultimo === null) {
                return ['situacao' => 'sem_resposta', 'serie' => $serie, 'ultimo' => null,
                    'mensagens' => ['A SEFIN não respondeu de forma conclusiva qual foi a última DPS usada por este CNPJ.']];
            }

            return $liberada($this->registrarNumeracao($empresa, $ultimo, 'sefin'));
        } catch (ValidationException $e) {
            // Outra liberação simultânea pode ter gravado a numeração primeiro.
            if ($seq = $this->numeracao($empresa)) {
                return $liberada($seq);
            }

            return ['situacao' => 'pendente', 'serie' => $serie, 'ultimo' => null, 'mensagens' => collect($e->errors())->flatten()->all()];
        }
    }

    private function registrarNumeracao(Empresa $empresa, int $ultimoNumero, string $origem): DpsSequencia
    {
        if ($ultimoNumero >= self::MAXIMO) {
            $this->falhar('Numeração da série esgotada.');
        }

        return DB::transaction(function () use ($empresa, $ultimoNumero, $origem) {
            $empresa = $this->bloquear($empresa);
            $cfg = Configuracao::daEmpresa($empresa)->where('habilitado_preparo', true)->lockForUpdate()->first();
            $serie = ltrim((string) $cfg?->serie_dps, '0');
            $documento = preg_replace('/\D/', '', (string) $empresa->cnpj);
            if (! preg_match('/^[1-9]\d{0,4}$/D', $serie)) {
                $this->falhar('Informe a série da DPS nas configurações da empresa.');
            }
            if ($this->sequencias($empresa, $documento, $serie)->lockForUpdate()->exists()) {
                $this->falhar('A numeração desta série já foi inicializada. Não é permitido reiniciar.');
            }
            $r = new DpsSequencia(['documento_prestador' => $documento, 'ambiente' => self::AMBIENTE, 'serie' => $serie,
                'numero_inicial' => $ultimoNumero, 'ultimo_numero' => $ultimoNumero, 'usuario_id' => auth()->id()]);
            $r->empresa_id = $empresa->id;
            $r->empresa_operadora_id = $empresa->empresa_operadora_id;
            $r->save();
            app(HistoricoNfse::class)->registrar($empresa, 'inicializar_numeracao_api', 'dps_sequencia', $r->id,
                ['serie' => $serie, 'ultimo_numero' => $ultimoNumero, 'origem' => $origem]);

            return $r;
        });
    }

    /**
     * Procura na SEFIN o último número de DPS desta série usado pelo CNPJ, por qualquer sistema emissor.
     * Dobra o número até não encontrar, estreita a busca e confere os números seguintes, porque uma DPS
     * rejeitada não fica registrada e deixa lacuna. Retorna null quando a SEFIN não permite concluir.
     */
    private function descobrir(Empresa $empresa): ?int
    {
        [$acesso, $cert] = $this->resolverAcesso($empresa);
        $documento = $acesso->documento_prestador;
        $serie = ltrim((string) Configuracao::daEmpresa($empresa)->where('habilitado_preparo', true)->value('serie_dps'), '0');
        $municipio = (string) $empresa->codigo_municipio_ibge;
        if (! preg_match('/^[1-9]\d{0,4}$/D', $serie)) {
            $this->falhar('Informe a série da DPS nas configurações da empresa.');
        }
        if (! preg_match('/^[1-9]\d{6}$/D', $municipio)) {
            $this->falhar('Informe o município (código IBGE) no cadastro da empresa.');
        }
        if ($this->sequencias($empresa, $documento, $serie)->exists()) {
            $this->falhar('A numeração desta série já foi inicializada. Não é permitido reiniciar.');
        }

        $consultas = 0;
        $limite = microtime(true) + 60;
        $existe = function (int $numero) use (&$consultas, $limite, $municipio, $documento, $serie, $cert): bool {
            if (++$consultas > 80 || microtime(true) > $limite) {
                throw new RuntimeException('Limite de consultas atingido.');
            }
            $res = $this->transporte->consultarDps(GeradorDps::id($municipio, $documento, $serie, (string) $numero), $cert, self::AMBIENTE);
            if ($res['http'] === 404) {
                return false;
            }
            $chave = RetornoSefinRestrita::json($res)['chaveAcesso'] ?? null;
            if ($res['http'] === 200 && is_string($chave) && RetornoSefinRestrita::chaveValida($chave)) {
                return true;
            }
            throw new RuntimeException('Resposta da SEFIN não permite concluir (HTTP '.$res['http'].').');
        };

        try {
            $usado = 0;
            do {
                $passo = 1;
                while ($usado + $passo < self::MAXIMO && $existe($usado + $passo)) {
                    $usado += $passo;
                    $passo *= 2;
                }
                $livre = min($usado + $passo, self::MAXIMO);
                while ($livre - $usado > 1) {
                    $meio = intdiv($usado + $livre, 2);
                    if ($existe($meio)) {
                        $usado = $meio;
                    } else {
                        $livre = $meio;
                    }
                }
                $adiante = null;
                for ($n = $usado + 2; $n <= min($usado + 5, self::MAXIMO - 1) && $adiante === null; $n++) {
                    $adiante = $existe($n) ? $n : null;
                }
                $usado = $adiante ?? $usado;
            } while ($adiante !== null);
        } catch (Throwable $e) {
            Log::warning('nfse.api.numeracao_indeterminada', ['empresa_id' => $empresa->id, 'serie' => $serie,
                'consultas' => $consultas, 'motivo' => mb_substr($e->getMessage(), 0, 300)]);

            return null;
        }

        return $usado;
    }

    /** Executada pelo worker do lote, já no contexto do usuário que solicitou a emissão. */
    public function emitir(int $empresaId, int $notaId, int $versao, int $loteId, string $token): Nota
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
        $empresa = $this->acessos->empresaIndividual($empresaId);
        $acessoHash = $this->hashAcesso($empresa);
        $operacao = (string) Str::uuid();

        [$nota, $dps, $cert] = DB::transaction(function () use ($empresa, $notaId, $versao, $loteId, $token, $acessoHash, $operacao) {
            $empresa = $this->bloquear($empresa);
            $lote = Lote::daEmpresa($empresa)->lockForUpdate()->findOrFail($loteId);
            $execucao = $lote->emissao ?? [];
            abort_unless($lote->status === 'emitindo' && ($execucao['token'] ?? '') === $token
                && (int) ($execucao['usuario_id'] ?? 0) === (int) auth()->id()
                && ($execucao['itens'][$notaId]['status'] ?? '') === 'processando'
                && hash_equals((string) ($execucao['acesso_hash'] ?? ''), $acessoHash), 422, 'A autorização ou o acesso do lote mudou.');
            $n = Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($notaId);
            $p = $n->portal ?? [];
            if ($n->status !== 'em_lote' || (int) $n->lote_id !== $loteId || (int) $n->versao !== $versao
                || in_array($p['estado'] ?? '', ['salvando', 'emitindo', 'emitida', 'incerta'], true) || ! empty($p['chave'])) {
                $this->falhar('Esta nota mudou ou já está em processamento. Confira a nota antes de emitir.');
            }
            $tributacaoOriginal = $n->snapshot['tributacao'] ?? [];
            $this->conferirCadastros($empresa, $n);
            $fiscal = $this->fiscal($empresa, $n);
            [$a, $cert] = $this->resolverAcesso($empresa, true);
            $cfg = Configuracao::daEmpresa($empresa)->where('habilitado_preparo', true)->lockForUpdate()->firstOrFail();
            $documento = $a->documento_prestador;
            $serie = ltrim((string) $cfg->serie_dps, '0');
            $seq = $this->sequencias($empresa, $documento, $serie)->lockForUpdate()->first();
            if (! $seq) {
                $this->falhar(self::PENDENCIA_LIBERACAO);
            }
            if ($seq->ultimo_numero >= self::MAXIMO) {
                $this->falhar('Numeração da série esgotada.');
            }
            $dps = DpsLocal::daEmpresa($empresa)->where('nota_id', $n->id)->where('versao_nota', $n->versao)
                ->where('ambiente', self::AMBIENTE)->lockForUpdate()->first();
            if ($dps && $dps->status !== 'rejeitada') {
                $this->falhar('Já existe uma transmissão desta versão da nota. Consulte o resultado na SEFIN antes de qualquer nova emissão.');
            }
            $numero = $seq->ultimo_numero + 1;
            $municipio = (string) data_get($n->snapshot, 'prestador.codigo_municipio_ibge');
            $id = GeradorDps::id($municipio, $documento, $serie, (string) $numero);
            $xml = $this->gerarAssinado($cert, $fiscal + [
                'ambiente' => (string) self::AMBIENTE, 'prestador' => $documento, 'municipio_emissor' => $municipio,
                'serie' => $serie, 'numero' => (string) $numero, 'opSimpNac' => $this->regime($cfg),
                'emissao' => self::momentoEmissao((string) ($fiscal['competencia'] ?? '')),
            ]);
            $this->conferirIdentidade($xml, $id, $documento);
            // Uma DPS rejeitada não gerou NFS-e: a nova tentativa usa outro número e substitui o registro local.
            $dps ??= new DpsLocal;
            $dps->fill(['sequencia_id' => $seq->id, 'nota_id' => $n->id, 'lote_id' => $loteId, 'certificado_id' => $cert->id,
                'versao_nota' => $n->versao, 'ambiente' => self::AMBIENTE, 'numero' => $numero, 'id_dps' => $id,
                'config_hash' => $acessoHash, 'xml_hash' => hash('sha256', $xml), 'xml_criptografado' => $xml,
                'status' => 'enviando', 'usuario_id' => auth()->id()]);
            $dps->empresa_id = $empresa->id;
            $dps->empresa_operadora_id = $empresa->empresa_operadora_id;
            $dps->save();
            $seq->ultimo_numero = $numero;
            $seq->save();
            unset($p['diagnostico_registrado'], $p['etapa'], $p['campo'], $p['codigo'], $p['mensagem'], $p['campo_progresso']);
            $p['dados_envio'] = ['acao' => 'emitir', 'data' => now()->toDateTimeString(), 'versao' => $versao, 'canal' => 'api',
                'nota' => ['competencia' => $n->competencia->toDateString(), 'descricao' => $n->descricao, 'valor' => $n->valor,
                    'snapshot' => $n->snapshot, 'tributacao' => $tributacaoOriginal]];
            // Registrado antes da rede: uma interrupção a partir daqui bloqueia o reenvio.
            $n->portal = [...$p, 'canal' => 'api', 'estado' => 'emitindo', 'operacao' => $operacao, 'acesso_hash' => $acessoHash,
                'tentativa_emissao' => true, 'comando_emissao_registrado' => true, 'dps_id' => $dps->id, 'id_dps' => $id, 'versao' => $versao];
            $n->save();
            DiagnosticoEmissaoNfse::registrar($empresa, $n, $operacao, 'emitir', 'inicio', ['etapa' => 'transmitir_api', 'versao' => $versao,
                'id_dps' => $id, 'certificado_id' => $cert->id, 'modo' => $a->modo]);

            return [$n, $dps, $cert];
        });

        $inicio = hrtime(true);
        $http = null;
        $codigos = [];
        $mensagem = '';
        $resultado = 'incerta';
        $confirmada = null;
        try {
            $res = $this->transporte->enviar($dps->xml_criptografado, $cert, self::AMBIENTE);
            $http = $res['http'];
            $json = RetornoSefinRestrita::json($res);
            $codigos = RetornoSefinRestrita::codigos($json);
            $mensagem = self::mensagens($json);
            if ($http === 201) {
                try {
                    $confirmada = RetornoSefinRestrita::confirmar($json, $dps->xml_criptografado, $dps->id_dps, null, self::AMBIENTE);
                    $resultado = 'emitida';
                } catch (Throwable $e) {
                    // A SEFIN autorizou, mas a resposta não passou na conferência: guarda para diagnóstico e nunca reenvia.
                    $guardada = DiagnosticoEmissaoNfse::guardarRespostaApi($empresa, $nota, $operacao, (string) ($res['body'] ?? ''));
                    $chave = is_string($json['chaveAcesso'] ?? null) && RetornoSefinRestrita::chaveValida($json['chaveAcesso']) ? $json['chaveAcesso'] : null;
                    $mensagem = 'A SEFIN informou que autorizou a nota (HTTP 201), mas a resposta não pôde ser conferida: '.$e->getMessage()
                        .($chave ? ' Chave informada: '.$chave.'.' : '').' Não emita novamente: confira a nota no Emissor Nacional e peça ao suporte o registro do XML autorizado.';
                    $codigos = ['RESPOSTA_NAO_CONFERIDA'.($guardada ? '' : '_SEM_COPIA')];
                }
            } elseif ($http === 400 && ($codigos !== [] || $mensagem !== '')) {
                $resultado = 'rejeitada';
            } elseif (in_array($http, [401, 403], true)) {
                // Recusa do certificado na conexão: a DPS não chegou a ser processada.
                $resultado = 'rejeitada';
                $mensagem = $mensagem !== '' ? $mensagem : 'A SEFIN recusou o certificado. Confira a validade do certificado e a procuração eletrônica para a empresa.';
            }
        } catch (Throwable) {
            // A SEFIN pode ter autorizado antes da falha. Nunca reenviar; consultar.
        }

        return $this->finalizar($empresa, $nota->id, $operacao, $dps->id, $resultado, $http, $codigos, $mensagem, $confirmada,
            (int) ((hrtime(true) - $inicio) / 1000000));
    }

    /**
     * Registra a NFS-e autorizada a partir do XML oficial (por exemplo, baixado no Emissor Nacional) quando a
     * resposta da API não pôde ser conferida e a consulta pelo certificado do procurador não é permitida.
     * Exige a assinatura da SEFIN e a DPS idêntica à assinada e transmitida por esta nota; nunca reenvia.
     */
    public function registrarXmlAutorizado(int $empresaId, int $notaId, string $xml): Nota
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurar(), 403);
        $empresa = $this->acessos->empresaIndividual($empresaId);
        $operacao = (string) Str::uuid();
        [$nota, $dps, $operacaoOriginal] = DB::transaction(function () use ($empresa, $notaId, $operacao) {
            $empresa = $this->bloquear($empresa);
            $n = Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($notaId);
            $p = $n->portal ?? [];
            if (($p['canal'] ?? null) !== 'api' || $n->status !== 'em_lote' || empty($p['dps_id']) || ($p['estado'] ?? '') !== 'incerta') {
                $this->falhar('Esta nota não tem transmissão pela API com resultado incerto.');
            }
            $dps = DpsLocal::daEmpresa($empresa)->where('ambiente', self::AMBIENTE)->where('nota_id', $n->id)
                ->whereIn('status', ['enviando', 'incerta'])->lockForUpdate()->findOrFail($p['dps_id']);
            if (! hash_equals($dps->xml_hash, hash('sha256', $dps->xml_criptografado))) {
                throw new RuntimeException('Integridade da DPS não confirmada.');
            }
            DiagnosticoEmissaoNfse::registrar($empresa, $n, $operacao, 'consultar', 'inicio', ['etapa' => 'registrar_xml_autorizado', 'id_dps' => $dps->id_dps]);

            return [$n, $dps, (string) ($p['operacao'] ?? '')];
        });
        if (strlen($xml) > 8388608 || ! RetornoSefinRestrita::assinaturaSefinValida($xml, self::AMBIENTE)) {
            $this->falhar('O XML não tem assinatura válida da SEFIN Nacional de produção. Baixe o XML da NFS-e no Emissor Nacional.');
        }
        $chave = preg_match('~<infNFSe[^>]*\sId="NFS([A-Z0-9]{50})"~', $xml, $m) ? $m[1] : '';
        try {
            $confirmada = RetornoSefinRestrita::confirmar(['chaveAcesso' => $chave, 'idDps' => $dps->id_dps, 'tipoAmbiente' => self::AMBIENTE,
                'nfseXmlGZipB64' => base64_encode(gzencode($xml))], $dps->xml_criptografado, $dps->id_dps, null, self::AMBIENTE);
        } catch (RuntimeException $e) {
            $this->falhar('Este XML não corresponde à DPS transmitida por esta nota: '.$e->getMessage());
        }

        return $this->finalizar($empresa, $nota->id, $operacaoOriginal, $dps->id, 'emitida', null, [], '', $confirmada, null, $operacao);
    }

    /** Consulta a DPS transmitida com resultado incerto; nunca reenvia. */
    public function reconciliar(int $empresaId, int $notaId): Nota
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
        $empresa = $this->acessos->empresaIndividual($empresaId);
        $operacao = (string) Str::uuid();
        [$nota, $dps, $cert, $operacaoOriginal] = DB::transaction(function () use ($empresa, $notaId, $operacao) {
            $empresa = $this->bloquear($empresa);
            $n = Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($notaId);
            $p = $n->portal ?? [];
            $enviadoEm = isset($p['dados_envio']['data']) ? \Illuminate\Support\Carbon::parse($p['dados_envio']['data']) : null;
            if (($p['canal'] ?? null) !== 'api' || $n->status !== 'em_lote' || empty($p['dps_id'])
                || ! in_array($p['estado'] ?? '', ['incerta', 'emitindo'], true)
                || (($p['estado'] ?? '') === 'emitindo' && (! $enviadoEm || $enviadoEm->gt(now()->subMinutes(2))))) {
                $this->falhar('Esta nota não tem transmissão pela API aguardando consulta.');
            }
            if (isset($p['ultima_consulta']) && \Illuminate\Support\Carbon::parse($p['ultima_consulta'])->gt(now()->subSeconds(30))) {
                $this->falhar('Aguarde 30 segundos entre consultas.');
            }
            $dps = DpsLocal::daEmpresa($empresa)->where('ambiente', self::AMBIENTE)->where('nota_id', $n->id)
                ->whereIn('status', ['enviando', 'incerta'])->lockForUpdate()->findOrFail($p['dps_id']);
            if (! hash_equals($dps->xml_hash, hash('sha256', $dps->xml_criptografado))) {
                throw new RuntimeException('Integridade da DPS não confirmada.');
            }
            // A consulta usa o mesmo certificado que assinou, mesmo que o acesso tenha mudado depois.
            $cert = CertificadoDigital::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
                ->where('ativo', true)->whereNotNull('fingerprint')->findOrFail($dps->certificado_id);
            $p['ultima_consulta'] = now()->toDateTimeString();
            $n->portal = $p;
            $n->save();
            DiagnosticoEmissaoNfse::registrar($empresa, $n, $operacao, 'consultar', 'inicio', ['etapa' => 'consultar_api', 'id_dps' => $dps->id_dps]);

            return [$n, $dps, $cert, (string) ($p['operacao'] ?? '')];
        });

        $http = null;
        $confirmada = null;
        $resultado = 'incerta';
        $mensagem = '';
        try {
            $res = $this->transporte->consultarDps($dps->id_dps, $cert, self::AMBIENTE);
            $http = $res['http'];
            $json = RetornoSefinRestrita::json($res);
            $chave = $json['chaveAcesso'] ?? null;
            if ($http === 200 && is_string($chave) && RetornoSefinRestrita::chaveValida($chave)
                && (! isset($json['idDps']) || $json['idDps'] === $dps->id_dps)) {
                $res = $this->transporte->consultarNfse($chave, $cert, self::AMBIENTE);
                $http = $res['http'];
                if ($http === 200) {
                    $confirmada = RetornoSefinRestrita::confirmar(RetornoSefinRestrita::json($res), $dps->xml_criptografado, $dps->id_dps, $chave, self::AMBIENTE);
                    $resultado = 'emitida';
                }
            } elseif ($http === 404) {
                $mensagem = 'A SEFIN ainda não localizou a DPS '.$dps->id_dps.'. Isso não comprova que a nota não foi emitida: consulte novamente mais tarde ou confira no Emissor Nacional.';
            }
        } catch (Throwable) {
            // Falha de consulta não autoriza reenvio.
        }

        return $this->finalizar($empresa, $nota->id, $operacaoOriginal, $dps->id, $resultado, $http, [], $mensagem, $confirmada, null, $operacao);
    }

    private function finalizar(Empresa $empresa, int $notaId, string $operacao, int $dpsId, string $resultado, ?int $http, array $codigos,
        string $mensagem, ?array $confirmada, ?int $duracaoMs, ?string $consulta = null): Nota
    {
        $nota = DB::transaction(function () use ($empresa, $notaId, $operacao, $dpsId, $resultado, $http, $codigos, $mensagem, $confirmada, $duracaoMs, $consulta) {
            $n = Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($notaId);
            $dps = DpsLocal::daEmpresa($empresa)->lockForUpdate()->findOrFail($dpsId);
            $p = $n->portal ?? [];
            if (($p['operacao'] ?? '') !== $operacao || (int) ($p['dps_id'] ?? 0) !== $dps->id || $n->status === 'emitida') {
                return $n;
            }
            if ($confirmada) {
                $dps->status = 'autorizada';
                $p['chave'] = $confirmada['chave'];
                $p['numero_nfse'] = self::numeroNfse($confirmada['xml']);
                $p['estado'] = 'emitida';
                $p['codigo'] = 'API_AUTORIZADA';
                $p['mensagem'] = 'NFS-e autorizada pela SEFIN Nacional.';
                $n->status = 'emitida';
            } elseif ($resultado === 'rejeitada') {
                $dps->status = 'rejeitada';
                $p['estado'] = 'erro';
                $p['tentativa_emissao'] = false;
                $p['comando_emissao_registrado'] = false;
                $p['codigo'] = 'API_REJEITADA';
                $p['mensagem'] = mb_substr('A SEFIN rejeitou a DPS'.($codigos ? ' ('.implode(', ', $codigos).')' : '').'. '
                    .($mensagem !== '' ? $mensagem : 'Confira os dados da nota.'), 0, 1500);
            } else {
                $dps->status = 'incerta';
                $p['estado'] = 'incerta';
                $p['codigo'] = 'API_INCERTA';
                $p['mensagem'] = $mensagem !== '' ? $mensagem
                    : 'A SEFIN não confirmou o resultado. Use “Consultar na SEFIN”; não emita novamente esta nota.';
            }
            $dps->save();
            if ($duracaoMs !== null) {
                $p['duracao_ms'] = $duracaoMs;
            }
            $p['diagnostico_registrado'] = true;
            $n->portal = $p;
            $n->save();
            DiagnosticoEmissaoNfse::registrar($empresa, $n, $consulta ?? $operacao, $consulta ? 'consultar' : 'emitir', 'resultado', [
                'estado' => $p['estado'], 'codigo' => $p['codigo'], 'mensagem' => $p['mensagem'], 'http' => $http,
                'codigos' => $codigos, 'id_dps' => $dps->id_dps, 'tentativa_emissao' => $p['tentativa_emissao'] ?? null,
                'duracao_ms' => $duracaoMs,
            ]);
            if ($consulta && $n->status === 'emitida') {
                $this->atualizarItemLote($empresa, $n);
            }

            return $n;
        });
        if ($confirmada && $nota->status === 'emitida' && ($nota->portal['chave'] ?? null) === $confirmada['chave']) {
            try {
                app(DocumentosAutorizadosNfse::class)->guardarOriginal($empresa, $nota, $confirmada['xml'], 'api_sefin');
            } catch (Throwable) {
                // A autorização já está registrada; o XML pode ser recuperado depois pela consulta oficial.
                DiagnosticoEmissaoNfse::registrar($empresa, $nota, $operacao, 'emitir', 'resultado', [
                    'estado' => 'emitida', 'codigo' => 'XML_NAO_ARMAZENADO', 'mensagem' => 'Nota autorizada, mas o XML não foi armazenado. Use o download para recuperá-lo.',
                ]);
            }
        }

        return $nota;
    }

    /** A consulta posterior conclui o item do lote que ficou incerto. */
    private function atualizarItemLote(Empresa $empresa, Nota $nota): void
    {
        $lote = Lote::daEmpresa($empresa)->lockForUpdate()->find($nota->lote_id);
        $e = $lote?->emissao ?? [];
        if (! $lote || $lote->status === 'emitindo' || ! isset($e['itens'][$nota->id])) {
            return;
        }
        $e['itens'][$nota->id] = ['status' => 'emitida', 'versao' => $e['itens'][$nota->id]['versao'] ?? $nota->versao,
            'finalizado_em' => now()->toDateTimeString()];
        $lote->update(['emissao' => $e, 'status' => collect($e['itens'])->every(fn ($i) => $i['status'] === 'emitida') ? 'concluido' : $lote->status]);
    }

    /** Converte a tributação conferida da nota nos dados da DPS, recusando o que o gerador não representa. */
    private function fiscal(Empresa $empresa, Nota $nota): array
    {
        $tributacao = $nota->snapshot['tributacao'] ?? [];
        app(PerfisTributariosNfse::class)->validarContextoPortal($empresa, $nota->servico_id, $nota->competencia->toDateString(), $tributacao);
        $t = array_map(fn ($v) => $v === null ? null : (string) $v, app(NotaPortalNfse::class)->validarTributacao($tributacao, true));
        foreach (self::CAMPOS_NAO_SUPORTADOS as $campo) {
            if (filled($t[$campo] ?? null) && ! in_array((string) $t[$campo], ['0', '0.0', '0.00'], true)) {
                $this->falhar('A emissão pela API ainda não envia retenções federais, PIS/COFINS ou alíquota de ISS informada. Emita esta nota pelo Emissor Web.');
            }
        }
        if ($t['iss_retido'] !== '0' || $t['regime_especial'] !== '0') {
            $this->falhar('A emissão pela API ainda não envia ISS retido nem regime especial de tributação. Emita esta nota pelo Emissor Web.');
        }
        $snap = $nota->snapshot;
        $tomador = preg_replace('/\D/', '', (string) data_get($snap, 'tomador.documento'));
        if (! preg_match('/^(?:\d{11}|\d{14})$/D', $tomador)) {
            $this->falhar('A emissão pela API exige tomador identificado por CPF ou CNPJ.');
        }
        $percentual = fn (string $campo) => number_format((float) $t[$campo], 2, '.', '');

        return [
            'municipio_prestacao' => (string) $t['municipio_prestacao'],
            'regApTribSN' => isset($t['regApTribSN']) ? (string) $t['regApTribSN'] : null,
            'escopo_confirmado' => true,
            'ibscbs_nao_exigido' => $t['ibscbs'] === '0',
            'ibscbs' => $t['ibscbs'] === '1' ? ['cIndOp' => (string) $t['ind_op'], 'CST' => (string) $t['cst'], 'cClassTrib' => (string) $t['cclass_trib']] : null,
            'percentuais_tributos' => ['pTotTribFed' => $percentual('percentual_federal'), 'pTotTribEst' => $percentual('percentual_estadual'),
                'pTotTribMun' => $percentual('percentual_municipal')],
            'tomador' => $tomador, 'nome_tomador' => (string) data_get($snap, 'tomador.nome'),
            'im_prestador' => preg_replace('/\D/', '', (string) data_get($snap, 'prestador.inscricao_municipal')) ?: null,
            'im_tomador' => preg_replace('/\D/', '', (string) data_get($snap, 'tomador.inscricao_municipal')) ?: null,
            // Endereço só completo (o leiaute recusa parcial); dispensável e incompleto, a DPS sai sem ele.
            'endereco_tomador' => ExigenciaEnderecoTomadorNfse::faltantes((array) data_get($snap, 'tomador', [])) !== [] ? [] : array_filter([
                'municipio' => data_get($snap, 'tomador.codigo_municipio_ibge'),
                'cep' => preg_replace('/\D/', '', (string) data_get($snap, 'tomador.cep')),
                'logradouro' => data_get($snap, 'tomador.logradouro'), 'numero' => data_get($snap, 'tomador.numero'),
                'complemento' => data_get($snap, 'tomador.complemento'), 'bairro' => data_get($snap, 'tomador.bairro'),
            ], fn ($x) => $x !== null && $x !== ''),
            'competencia' => $nota->competencia->toDateString(), 'valor' => (string) $nota->valor, 'descricao' => (string) $nota->descricao,
            'codigo_tributacao_nacional' => (string) data_get($snap, 'servico.codigo_tributacao_nacional'),
            'codigo_tributacao_municipal' => data_get($snap, 'servico.codigo_tributacao_municipal') ?: null,
            'nbs' => data_get($snap, 'servico.nbs') ?: null,
        ];
    }

    private function gerarAssinado(CertificadoDigital $cert, array $dados): string
    {
        try {
            $xml = $this->gerador->gerar($dados);
        } catch (\InvalidArgumentException $e) {
            $this->falhar('Dados da nota incompatíveis com a DPS: '.$e->getMessage());
        }
        $this->validador->garantirDisponivel(self::AMBIENTE);
        $pem = $this->certificados->extrairPem($cert);
        try {
            $fingerprint = openssl_x509_fingerprint($pem['cert'], 'sha256');
            if (! is_string($fingerprint) || ! hash_equals(strtolower($cert->fingerprint), strtolower($fingerprint))) {
                throw new RuntimeException('Arquivo do certificado difere da referência cadastrada.');
            }
            $assinado = $this->assinador->assinar($xml, $pem['cert'], $pem['key'], (string) config('automacao_fiscal.nfse_dps_algoritmo', ''));
        } finally {
            unset($pem);
        }
        try {
            $this->validador->validar($assinado);
        } catch (RuntimeException $e) {
            $this->falhar('A DPS gerada não passou no esquema oficial. '.$e->getMessage());
        }

        return $assinado;
    }

    private function conferirIdentidade(string $xml, string $id, string $documento): void
    {
        $xp = RetornoSefinRestrita::validarDps($xml, self::AMBIENTE);
        $tag = strlen($documento) === 14 ? 'CNPJ' : 'CPF';
        if ($xp->evaluate('string(/n:DPS/n:infDPS/@Id)') !== $id || $xp->evaluate('string(/n:DPS/n:infDPS/n:prest/n:'.$tag.')') !== $documento
            || $xp->evaluate('string(/n:DPS/s:Signature/s:SignedInfo/s:Reference/@URI)') !== '#'.$id) {
            throw new RuntimeException('Identidade da DPS não coincide com a reserva.');
        }
    }

    /** Mesmas conferências do Emissor Web: a nota precisa refletir os cadastros e perfis vigentes. */
    private function conferirCadastros(Empresa $empresa, Nota $n): void
    {
        $perfis = app(PerfisTributariosNfse::class)->referenciasParaNota($empresa, $n->servico_id, $n->competencia->toDateString());
        if (($n->snapshot['perfis_tributarios'] ?? ['empresa' => null, 'servico' => null]) != $perfis) {
            $this->falhar('A configuração tributária vigente mudou. Atualize a nota e confira novamente antes de emitir.');
        }
        $tomador = Tomador::daEmpresa($empresa)->where('ativo', true)->findOrFail($n->tomador_id);
        $servico = Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($n->servico_id);
        foreach (app(PreparacaoNfse::class)->snapshot($empresa, $tomador, $servico) as $campo => $dados) {
            $salvo = $n->snapshot[$campo] ?? [];
            if (is_array($salvo)) {
                ksort($salvo);
            }
            ksort($dados);
            if ($salvo !== $dados) {
                $this->falhar('O cadastro do prestador, tomador ou serviço mudou. Atualize a nota e confira novamente.');
            }
        }
    }

    /** @return array{0: AcessoEmissao, 1: CertificadoDigital} */
    public function resolverAcesso(Empresa $empresa, bool $bloquear = false): array
    {
        $documento = preg_replace('/\D/', '', (string) $empresa->cnpj);
        $q = AcessoEmissao::withoutGlobalScope('operadora')->daEmpresa($empresa);
        $a = ($bloquear ? $q->lockForUpdate() : $q)->first();
        if (! $a || $a->canal !== 'api' || ! in_array($a->modo, ['certificado_proprio', 'certificado_representante'], true)
            || $a->documento_prestador !== $documento) {
            $this->falhar('Configure o acesso da empresa com canal API nacional e certificado.');
        }
        if ($a->procuracao_ate && $a->procuracao_ate->toDateString() < now()->toDateString()) {
            $this->falhar('O vencimento informado da procuração já passou. Atualize o acesso da empresa.');
        }
        $q = CertificadoDigital::withoutGlobalScope('operadora')->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('ativo', true)->where('tipo', 'A1')->where('valido_de', '<=', now())->where('valido_ate', '>', now());
        $a->modo === 'certificado_proprio' ? $q->where('empresa_id', $empresa->id) : $q->whereNull('empresa_id');
        $c = ($bloquear ? $q->lockForUpdate() : $q)->find($a->certificado_digital_id);
        if (! $c || ! $c->fingerprint
            || ($a->modo === 'certificado_proprio' && preg_replace('/\D/', '', (string) $c->documento_titular) !== $documento)) {
            $this->falhar('O certificado configurado está vencido, inativo ou não pertence ao titular correto.');
        }

        return [$a, $c];
    }

    private function regime(Configuracao $cfg): string
    {
        return match ($cfg->regime_tributario) {
            'normal' => '1', 'mei' => '2', 'simples_nacional' => '3',
            default => $this->falhar('Regime tributário não configurado.'),
        };
    }

    private function sequencias(Empresa $empresa, string $documento, string $serie)
    {
        return DpsSequencia::withoutGlobalScope('operadora')->daEmpresa($empresa)->where('documento_prestador', $documento)
            ->where('ambiente', self::AMBIENTE)->where('serie', $serie);
    }

    private function bloquear(Empresa $empresa): Empresa
    {
        return Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
    }

    /**
     * A SEFIN recusa dhEmi posterior ao seu relógio (E0008), que chegou a ficar segundos atrás do horário oficial.
     * Recua um minuto, sem passar para antes do dia da competência.
     */
    public static function momentoEmissao(string $competencia): DateTimeImmutable
    {
        $agora = now()->subMinute();
        $inicio = $competencia !== '' ? \Illuminate\Support\Carbon::parse($competencia, $agora->getTimezone())->startOfDay() : null;

        return new DateTimeImmutable(($inicio && $agora->lt($inicio) ? $inicio : $agora)->toIso8601String());
    }

    /** Descrições das rejeições, sem HTML e limitadas. */
    public static function mensagens(array $json): string
    {
        $textos = [];
        foreach (array_slice(is_array($json['erros'] ?? null) ? $json['erros'] : [], 0, 5) as $erro) {
            if (! is_array($erro)) {
                continue;
            }
            $texto = $erro['descricao'] ?? $erro['Descricao'] ?? $erro['mensagem'] ?? null;
            if (is_string($texto) && ($texto = trim(strip_tags($texto))) !== '') {
                $codigo = $erro['codigo'] ?? $erro['Codigo'] ?? null;
                $complemento = $erro['complemento'] ?? $erro['Complemento'] ?? null;
                // O complemento traz o detalhe técnico (por exemplo, o elemento recusado pelo esquema).
                $complemento = is_string($complemento) ? trim(strip_tags($complemento)) : '';
                $textos[] = (is_string($codigo) && preg_match('/^[A-Z0-9_-]{1,20}$/D', $codigo) ? $codigo.': ' : '').mb_substr($texto, 0, 300)
                    .($complemento !== '' ? ' ('.mb_substr($complemento, 0, 500).')' : '');
            }
        }

        return implode(' ', $textos);
    }

    private static function numeroNfse(string $xml): ?string
    {
        $dom = new DOMDocument;
        if (! @$dom->loadXML($xml, LIBXML_NONET)) {
            return null;
        }
        $xp = new DOMXPath($dom);
        $xp->registerNamespace('n', GeradorDps::NS);
        $numero = $xp->evaluate('string(/n:NFSe/n:infNFSe/n:nNFSe)');

        return preg_match('/^\d{1,15}$/D', $numero) ? $numero : null;
    }

    private function falhar(string $mensagem): never
    {
        throw ValidationException::withMessages(['emissao_api' => $mensagem]);
    }
}
