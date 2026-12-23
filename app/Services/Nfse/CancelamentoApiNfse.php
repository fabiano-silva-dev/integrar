<?php

namespace App\Services\Nfse;

use App\Models\CertificadoDigital;
use App\Models\Empresa;
use App\Models\Nfse\Nota;
use App\Services\AutomacaoFiscal\CertificadoDigitalService;
use App\Services\Nfse\Dps\AssinadorDps;
use App\Services\Nfse\Dps\GeradorDps;
use App\Services\Nfse\Dps\RetornoSefinRestrita;
use App\Services\Nfse\Dps\TransporteSefinRestrita;
use App\Services\Nfse\Dps\ValidadorDps;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Cancelamento (evento e101101) de NFS-e emitida pela API SEFIN Nacional, assinado com o mesmo acesso da emissão.
 * Uma única transmissão por pedido: falha de comunicação deixa o cancelamento incerto, e só a consulta o conclui.
 */
class CancelamentoApiNfse
{
    public const TIPO = '101101';

    public const MOTIVOS = ['1' => 'Erro na emissão', '2' => 'Serviço não prestado', '9' => 'Outros'];

    public function __construct(
        private AcessoEmissaoNfse $acessos,
        private EmissaoApiNfse $emissao,
        private CertificadoDigitalService $certificados,
        private AssinadorDps $assinador,
        private ValidadorDps $validador,
        private TransporteSefinRestrita $transporte,
    ) {}

    /** Situação do cancelamento registrada na nota: null, enviando, incerto, rejeitado ou cancelada. */
    public static function estado(Nota $nota): ?string
    {
        $estado = $nota->portal['cancelamento']['estado'] ?? null;

        return is_string($estado) ? $estado : null;
    }

    public static function podeCancelar(Nota $nota): bool
    {
        $p = $nota->portal ?? [];

        return $nota->status === 'emitida' && ! $nota->trashed() && ($p['canal'] ?? null) === 'api'
            && is_string($p['chave'] ?? null) && RetornoSefinRestrita::chaveValida($p['chave'])
            && in_array(self::estado($nota), [null, 'rejeitado'], true);
    }

    public static function podeConsultar(Nota $nota): bool
    {
        $c = $nota->portal['cancelamento'] ?? [];
        $enviadoEm = isset($c['data']) ? \Illuminate\Support\Carbon::parse($c['data']) : null;

        return $nota->status === 'emitida' && (($c['estado'] ?? null) === 'incerto'
            || (($c['estado'] ?? null) === 'enviando' && $enviadoEm && $enviadoEm->lt(now()->subMinutes(2))));
    }

    public function cancelar(int $empresaId, int $notaId, string $motivo, string $justificativa): Nota
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurar(), 403);
        $justificativa = trim((string) preg_replace('/\s+/u', ' ', $justificativa));
        if (! array_key_exists($motivo, self::MOTIVOS)) {
            throw ValidationException::withMessages(['cancelamentoMotivo' => 'Escolha o motivo do cancelamento.']);
        }
        if (mb_strlen($justificativa) < 15 || mb_strlen($justificativa) > 255) {
            throw ValidationException::withMessages(['cancelamentoJustificativa' => 'Descreva o motivo com 15 a 255 caracteres.']);
        }
        // O leiaute oficial aceita apenas caracteres até o Latin-1 (sem aspas tipográficas, travessões ou emojis).
        if (! preg_match('/^[\x{20}-\x{7E}\x{A0}-\x{FF}]+$/uD', $justificativa)) {
            throw ValidationException::withMessages(['cancelamentoJustificativa' => 'Remova símbolos especiais, como aspas curvas, travessões ou emojis.']);
        }
        $empresa = $this->acessos->empresaIndividual($empresaId);
        $operacao = (string) Str::uuid();

        [$nota, $xml, $cert, $chave, $pedido] = DB::transaction(function () use ($empresa, $notaId, $motivo, $justificativa, $operacao) {
            $empresa = Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
                ->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            $n = Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($notaId);
            if (! self::podeCancelar($n)) {
                $this->falhar('Esta NFS-e não pode ser cancelada pela API: ela não foi emitida pela API ou já tem um cancelamento em andamento ou concluído.');
            }
            [$acesso, $cert] = $this->emissao->resolverAcesso($empresa, true);
            $documento = (string) $acesso->documento_prestador;
            $chave = (string) $n->portal['chave'];
            // A chave de acesso traz a inscrição do emitente (posições 10 a 23): o evento só vale para a própria empresa.
            if (substr($chave, 9, 14) !== str_pad($documento, 14, '0', STR_PAD_LEFT)) {
                $this->falhar('A chave da NFS-e não pertence ao prestador configurado para esta empresa.');
            }
            $id = 'PRE'.$chave.self::TIPO;
            $xml = $this->gerarAssinado($cert, $id, $chave, $documento, $motivo, $justificativa);
            $resumo = self::resumo($xml);
            $p = $n->portal ?? [];
            $anteriores = $p['cancelamento']['tentativas'] ?? [];
            if (isset($p['cancelamento'])) {
                $anteriores[] = array_intersect_key($p['cancelamento'], array_flip(['operacao', 'data', 'codigos', 'mensagem', 'http']));
            }
            // Registrado antes da rede: uma interrupção a partir daqui bloqueia novo pedido até a consulta.
            $p['cancelamento'] = ['estado' => 'enviando', 'operacao' => $operacao, 'id' => $id, 'resumo' => $resumo,
                'motivo' => $motivo, 'justificativa' => $justificativa, 'certificado_id' => $cert->id, 'usuario_id' => auth()->id(),
                'data' => now()->toDateTimeString(), 'tentativas' => array_slice($anteriores, -5)];
            $n->portal = $p;
            $n->save();
            app(HistoricoNfse::class)->registrar($empresa, 'cancelar_nfse_api', 'nfse_notas', $n->id,
                ['operacao' => $operacao, 'chave' => $chave, 'motivo' => $motivo, 'certificado_id' => $cert->id, 'modo' => $acesso->modo]);

            return [$n, $xml, $cert, $chave, ['id' => $id, 'resumo' => $resumo]];
        });

        $http = null;
        $codigos = [];
        $mensagem = '';
        $resultado = 'incerto';
        $evento = null;
        try {
            $res = $this->transporte->registrarEvento($chave, $xml, $cert, EmissaoApiNfse::AMBIENTE);
            $http = $res['http'];
            $json = RetornoSefinRestrita::json($res);
            $codigos = RetornoSefinRestrita::codigos($json);
            $mensagem = EmissaoApiNfse::mensagens($json);
            if ($http === 201) {
                try {
                    $evento = RetornoSefinRestrita::confirmarEvento($json, $pedido['id'], $pedido['resumo'], $chave, self::TIPO, EmissaoApiNfse::AMBIENTE);
                    $resultado = 'cancelada';
                } catch (Throwable $e) {
                    $guardada = DiagnosticoEmissaoNfse::guardarRespostaApi($empresa, $nota, $operacao, (string) ($res['body'] ?? ''));
                    $codigos = ['RESPOSTA_NAO_CONFERIDA'.($guardada ? '' : '_SEM_COPIA')];
                    $mensagem = 'A SEFIN informou que registrou o cancelamento (HTTP 201), mas a resposta não pôde ser conferida: '
                        .$e->getMessage().' Confira a nota no Emissor Nacional antes de qualquer nova ação.';
                }
            } elseif (in_array($http, [400, 422], true) && ($codigos !== [] || $mensagem !== '')) {
                $resultado = 'rejeitado';
            } elseif (in_array($http, [401, 403], true)) {
                // Recusa de acesso: o pedido não foi processado.
                $resultado = 'rejeitado';
                $mensagem = $mensagem !== '' ? $mensagem
                    : 'A SEFIN recusou o certificado para este evento. Confira se a procuração eletrônica do escritório inclui o cancelamento de NFS-e, ou cancele no Emissor Nacional.';
            }
        } catch (Throwable) {
            // A SEFIN pode ter registrado o evento antes da falha. Nunca reenviar; consultar.
        }

        return $this->finalizar($empresa, $nota->id, $operacao, $resultado, $http, $codigos, $mensagem, $evento);
    }

    /** Consulta o cancelamento com resultado incerto; nunca reenvia. */
    public function consultar(int $empresaId, int $notaId): Nota
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurar(), 403);
        $empresa = $this->acessos->empresaIndividual($empresaId);
        $nota = Nota::daEmpresa($empresa)->findOrFail($notaId);
        if (! self::podeConsultar($nota)) {
            $this->falhar('Esta nota não tem cancelamento aguardando consulta.');
        }
        $c = $nota->portal['cancelamento'];
        $cert = CertificadoDigital::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('ativo', true)->whereNotNull('fingerprint')->findOrFail($c['certificado_id']);
        $chave = (string) $nota->portal['chave'];
        $http = null;
        $resultado = 'incerto';
        $mensagem = '';
        $evento = null;
        try {
            $res = $this->transporte->consultarEvento($chave, self::TIPO, 1, $cert, EmissaoApiNfse::AMBIENTE);
            $http = $res['http'];
            if ($http === 200) {
                $evento = RetornoSefinRestrita::confirmarEvento(RetornoSefinRestrita::json($res), (string) $c['id'], (string) $c['resumo'],
                    $chave, self::TIPO, EmissaoApiNfse::AMBIENTE);
                $resultado = 'cancelada';
            } elseif ($http === 404) {
                // Passados dois minutos do envio, a ausência do evento permite novo pedido.
                $resultado = 'rejeitado';
                $mensagem = 'A SEFIN não registrou o cancelamento desta NFS-e. Você pode solicitar o cancelamento novamente.';
            }
        } catch (Throwable) {
            // Falha de consulta não autoriza novo pedido.
        }

        return $this->finalizar($empresa, $nota->id, (string) $c['operacao'], $resultado, $http, [], $mensagem, $evento);
    }

    private function finalizar(Empresa $empresa, int $notaId, string $operacao, string $resultado, ?int $http, array $codigos,
        string $mensagem, ?array $evento): Nota
    {
        $nota = DB::transaction(function () use ($empresa, $notaId, $operacao, $resultado, $http, $codigos, $mensagem, $evento) {
            $n = Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($notaId);
            $p = $n->portal ?? [];
            $c = $p['cancelamento'] ?? [];
            if (($c['operacao'] ?? '') !== $operacao || ($c['estado'] ?? '') === 'cancelada') {
                return $n;
            }
            $c['estado'] = $resultado;
            $c['http'] = $http;
            $c['codigos'] = array_slice($codigos, 0, 10);
            $c['mensagem'] = match ($resultado) {
                'cancelada' => 'NFS-e cancelada na SEFIN Nacional.',
                'rejeitado' => mb_substr('A SEFIN recusou o cancelamento'.($codigos ? ' ('.implode(', ', $codigos).')' : '').'. '
                    .($mensagem !== '' ? $mensagem : 'Confira a situação da nota no Emissor Nacional.'), 0, 1500),
                default => $mensagem !== '' ? mb_substr($mensagem, 0, 1500)
                    : 'A SEFIN não confirmou o cancelamento. Use “Consultar cancelamento”; não solicite novamente.',
            };
            if ($evento) {
                $c['evento_id'] = $evento['id'];
                $c['sequencia'] = $evento['sequencia'];
                $c['concluido_em'] = now()->toDateTimeString();
            }
            $p['cancelamento'] = $c;
            $n->portal = $p;
            $n->save();
            app(HistoricoNfse::class)->registrar($empresa, 'resultado_cancelamento_nfse_api', 'nfse_notas', $n->id,
                ['operacao' => $operacao, 'estado' => $resultado, 'http' => $http, 'codigos' => $c['codigos']]);

            return $n;
        });
        if ($evento && self::estado($nota) === 'cancelada') {
            try {
                app(DocumentosAutorizadosNfse::class)->guardarEvento($empresa, $nota, self::TIPO, $evento['xml']);
            } catch (Throwable) {
                // O cancelamento já está registrado; o XML do evento pode ser obtido depois pela consulta oficial.
            }
        }

        return $nota;
    }

    private function gerarAssinado(CertificadoDigital $cert, string $id, string $chave, string $documento, string $motivo, string $justificativa): string
    {
        $doc = new DOMDocument('1.0', 'UTF-8');
        $raiz = $doc->createElementNS(GeradorDps::NS, 'pedRegEvento');
        $raiz->setAttribute('versao', GeradorDps::VERSAO);
        $doc->appendChild($raiz);
        $inf = $this->no($raiz, 'infPedReg');
        $inf->setAttribute('Id', $id);
        $this->no($inf, 'tpAmb', (string) EmissaoApiNfse::AMBIENTE);
        $this->no($inf, 'verAplic', 'IntegraExpert-0.1');
        // Mesmo recuo da emissão: a SEFIN recusa horários à frente do seu relógio.
        $this->no($inf, 'dhEvento', now()->subMinute()->format('Y-m-d\TH:i:sP'));
        $this->no($inf, strlen($documento) === 14 ? 'CNPJAutor' : 'CPFAutor', $documento);
        $this->no($inf, 'chNFSe', $chave);
        $evento = $this->no($inf, 'e'.self::TIPO);
        $this->no($evento, 'xDesc', 'Cancelamento de NFS-e');
        $this->no($evento, 'cMotivo', $motivo);
        $this->no($evento, 'xMotivo', $justificativa);

        $this->validador->garantirDisponivel(EmissaoApiNfse::AMBIENTE);
        $pem = $this->certificados->extrairPem($cert);
        try {
            $fingerprint = openssl_x509_fingerprint($pem['cert'], 'sha256');
            if (! is_string($fingerprint) || ! hash_equals(strtolower($cert->fingerprint), strtolower($fingerprint))) {
                throw new RuntimeException('Arquivo do certificado difere da referência cadastrada.');
            }
            $assinado = $this->assinador->assinar($doc, $pem['cert'], $pem['key'], (string) config('automacao_fiscal.nfse_dps_algoritmo', ''));
        } finally {
            unset($pem);
        }
        try {
            $this->validador->validarPedidoEvento($assinado);
        } catch (RuntimeException $e) {
            $this->falhar('O pedido de cancelamento não passou no esquema oficial. '.$e->getMessage());
        }

        return $assinado;
    }

    private static function resumo(string $xml): string
    {
        $doc = new DOMDocument;
        $doc->loadXML($xml, LIBXML_NONET);
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('n', GeradorDps::NS);
        $xp->registerNamespace('s', AssinadorDps::NS);

        return $xp->evaluate('string(/n:pedRegEvento/s:Signature/s:SignedInfo/s:Reference/s:DigestValue)');
    }

    private function no(DOMElement $pai, string $tag, ?string $valor = null): DOMElement
    {
        $el = $pai->ownerDocument->createElementNS(GeradorDps::NS, $tag);
        if ($valor !== null) {
            $el->appendChild($pai->ownerDocument->createTextNode($valor));
        }
        $pai->appendChild($el);

        return $el;
    }

    private function falhar(string $mensagem): never
    {
        throw ValidationException::withMessages(['cancelamento' => $mensagem]);
    }
}
