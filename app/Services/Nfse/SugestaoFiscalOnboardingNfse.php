<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Servico;
use App\Services\Documentos\ClaudeDocumentoService;
use App\Services\Documentos\CredenciaisIaDocumentoService;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class SugestaoFiscalOnboardingNfse
{
    public function __construct(private CredenciaisIaDocumentoService $credenciais) {}

    public function perfil(Empresa $empresa, ?int $servicoId): array
    {
        $empresa = app(AcervoHistoricoNfse::class)->empresaSelecionada($empresa->id);
        $servico = $servicoId === null ? null : Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($servicoId);
        $notas = app(CadastrosAcervoNfse::class)->emitidas($empresa)
            ->when($servico !== null, fn ($q) => $q->where('nfse_servico_id', $servico->id)
                ->where('nfse_evidencia->servico->codigo_tributacao_nacional', $servico->codigo_tributacao_nacional))
            ->latest('data_emissao')->latest('id')->limit(30)->get();
        $xmls = app(XmlAcervoNfse::class);
        $amostra = [];
        foreach ($notas as $nota) {
            try {
                $xml = $xmls->ler($empresa, $nota);
                if ($xml && $xmls->verificar($empresa, $nota, $xml) === XmlAcervoNfse::CONFIRMADO) {
                    $amostra[] = $this->extrair($xml, $servicoId === null);
                }
            } catch (\Throwable) {
                // Arquivo inacessível não constitui evidência; a preparação manual permanece disponível.
            }
        }
        $evidencias = $this->consolidar($amostra);
        $candidatos = $evidencias['candidatos'];
        $resposta = $candidatos === [] ? null : $this->consultar($empresa, 'perfil', $evidencias,
            'Selecione os campos com evidências suficientes para sugerir ao responsável fiscal. '
            .'Não determine enquadramento legal, não infira dados ausentes ou variáveis. '
            .'Use exclusivamente os valores em candidatos. Retorne JSON {"campos":{"campo":"valor"}}; inclua somente os campos sugeridos.');
        $campos = $resposta && is_array($resposta['dados']['campos'] ?? null)
            ? $this->validarProposta($candidatos, $resposta['dados']['campos']) : $candidatos;

        return ['campos' => $campos, 'candidatos' => $candidatos, 'amostra' => count($amostra),
            'origem' => $resposta && is_array($resposta['dados']['campos'] ?? null) ? 'ia' : 'historico'];
    }

    public function nomeServico(Empresa $empresa, string $codigo): ?string
    {
        $empresa = app(AcervoHistoricoNfse::class)->empresaSelecionada($empresa->id);
        // Apenas a descrição pública do catálogo, nunca a discriminação livre da nota.
        $descricao = app(CatalogoServicosNfse::class)->descricao('nacional', $codigo);
        if (! $descricao) {
            return null;
        }
        $resposta = $this->consultar($empresa, 'servico', ['codigo' => $codigo, 'descricao_oficial' => $descricao],
            'Sugira um nome curto e genérico para o cadastro deste serviço, sem inventar especialização. Retorne JSON {"nome":"..."} com até 100 caracteres.');
        $nome = $resposta['dados']['nome'] ?? null;

        return is_string($nome) && trim($nome) !== '' && mb_strlen($nome) <= 100
            && ! preg_match('/[\x00-\x1f<>]/', $nome) ? trim($nome) : null;
    }

    /** Somente campos fiscais conhecidos e validados por formato. Nenhuma identificação ou texto livre. */
    public function extrair(string $xml, bool $empresa): array
    {
        $doc = new DOMDocument;
        if (! @$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype) {
            return [];
        }
        $xp = new DOMXPath($doc);
        $xp->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');
        $ler = function (string $path) use ($xp): ?string {
            $nodes = $xp->query('/n:NFSe/n:infNFSe/n:DPS/n:infDPS/n:'.str_replace('/', '/n:', $path));
            return $nodes->length === 1 && ! $nodes->item(0)->childElementCount
                ? trim($nodes->item(0)->textContent) : null;
        };
        $op = $ler('prest/regTrib/opSimpNac');
        $especial = $ler('prest/regTrib/regEspTrib');
        if ($empresa) {
            $apuracao = $ler('prest/regTrib/regApTribSN');
            return [
                'regime' => ['1' => 'normal', '2' => 'mei', '3' => 'simples_nacional'][$op] ?? null,
                'regApTribSN' => $op === '3' && in_array($apuracao, ['1','2','3'], true) ? $apuracao : null,
                'regime_especial' => $especial === '0' ? 'nao' : (isset(PerfisTributariosNfse::REGIMES_ESPECIAIS[$especial]) ? 'sim' : null),
                'regime_especial_codigo' => in_array($especial, ['1','2','3','4','5','6'], true) ? $especial : null,
            ];
        }
        $mun = 'valores/trib/tribMun/';
        $fed = 'valores/trib/tribFed/';
        $pis = $fed.'piscofins/';
        $percentual = fn ($v) => $v !== null && preg_match('/^\d{1,3}(?:\.\d{1,2})?$/D', $v) && (float) $v <= 100
            ? number_format((float) $v, 2, '.', '') : null;
        $retido = fn ($v) => $v !== null && preg_match('/^\d{1,15}(?:\.\d{1,2})?$/D', $v) ? ((float) $v > 0 ? 'sim' : 'nao') : null;
        $digitos = fn ($v, $n) => $v !== null && preg_match('/^\d{'.$n.'}$/D', $v) ? $v : null;
        $tipoRet = $ler($pis.'tpRetPisCofins');
        $retPis = ['0'=>'nao','1'=>'sim','2'=>'nao','3'=>'sim','4'=>'sim','5'=>'sim','6'=>'nao','7'=>'nao','8'=>'nao','9'=>'sim'];
        $retCofins = ['0'=>'nao','1'=>'sim','2'=>'nao','3'=>'sim','4'=>'sim','5'=>'nao','6'=>'sim','7'=>'sim','8'=>'nao','9'=>'nao'];
        $cstPis = $ler($pis.'CST');
        $cst = $digitos($ler('IBSCBS/valores/trib/gIBSCBS/CST'), 3);
        $classe = $digitos($ler('IBSCBS/valores/trib/gIBSCBS/cClassTrib'), 6);
        $ibscbs = $cst && $classe && str_starts_with($classe, $cst);
        $dados = [
            'municipio_prestacao' => $digitos($ler('serv/locPrest/cLocPrestacao'), 7),
            'iss' => ['1'=>'tributado','2'=>'imune','3'=>'exportacao','4'=>'nao_incidente'][$ler($mun.'tribISSQN')] ?? null,
            'iss_retido' => ['1'=>'nao','2'=>'tomador','3'=>'intermediario'][$ler($mun.'tpRetISSQN')] ?? null,
            'aliquota_iss' => $percentual($ler($mun.'pAliq')),
            'pis_cofins_situacao' => in_array($cstPis, ['01','02','04','05','06','07','08','09','49'], true) ? $cstPis : null,
            'aliquota_pis' => $percentual($ler($pis.'pAliqPis')),
            'aliquota_cofins' => $percentual($ler($pis.'pAliqCofins')),
            'retencoes.irrf' => $retido($ler($fed.'vRetIRRF')),
            'retencoes.inss' => $retido($ler($fed.'vRetCP')),
            'retencoes.csll' => $retido($ler($fed.'vRetCSLL')),
            'retencoes.pis' => $retPis[$tipoRet] ?? null,
            'retencoes.cofins' => $retCofins[$tipoRet] ?? null,
            'ibscbs' => $ibscbs ? 'exigido' : null,
            'cst' => $ibscbs ? $cst : null,
            'cclass_trib' => $ibscbs ? $classe : null,
            'ind_op' => $digitos($ler('IBSCBS/cIndOp'), 6),
        ];
        foreach (['pTotTribFed', 'pTotTribEst', 'pTotTribMun'] as $campo) {
            $dados['percentuais_tributos.'.$campo] = $percentual($ler('valores/trib/totTrib/pTotTrib/'.$campo));
        }
        return $dados;
    }

    public function consolidar(array $amostra): array
    {
        $frequencias = $candidatos = [];
        foreach ($amostra as $nota) {
            foreach ($nota as $campo => $valor) {
                if ($valor !== null) {
                    $frequencias[$campo][$valor] = ($frequencias[$campo][$valor] ?? 0) + 1;
                }
            }
        }
        foreach ($frequencias as $campo => $valores) {
            if (count($valores) === 1 && reset($valores) === count($amostra)) {
                $candidatos[$campo] = (string) array_key_first($valores);
            }
        }
        return ['amostra' => count($amostra), 'frequencias' => $frequencias, 'candidatos' => $candidatos];
    }

    public function validarProposta(array $candidatos, array $propostas): array
    {
        return array_filter($candidatos, fn ($valor, $campo) => ($propostas[$campo] ?? null) === $valor, ARRAY_FILTER_USE_BOTH);
    }

    private function consultar(Empresa $empresa, string $tipo, array $dados, string $instrucao): ?array
    {
        $chaveCache = 'nfse-onboarding-ia:'.$empresa->empresa_operadora_id.':'.$empresa->id.':'.$tipo.':'.hash('sha256', json_encode($dados));
        return Cache::remember($chaveCache, now()->addHours(12), function () use ($empresa, $instrucao, $dados) {
            try {
                $chaves = $this->credenciais->credenciais($empresa->empresa_operadora_id);
            } catch (\Throwable) {
                return null;
            }
            $prompt = $instrucao.' Dados: '.json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            foreach (['claude', 'gemini', 'groq'] as $provedor) {
                $chave = $chaves[$provedor] ?? '';
                $modelo = config('documentos.ia.'.$provedor.'_modelos.0');
                if ($chave === '' || ! is_string($modelo) || ! preg_match('/^[a-zA-Z0-9._\/-]+$/D', $modelo)) {
                    continue;
                }
                try {
                    $http = Http::acceptJson()->connectTimeout(2)->timeout(8);
                    if ($provedor === 'claude') {
                        $claude = app(ClaudeDocumentoService::class);
                        $r = $claude->enviar($chave, $modelo, $prompt, [], 8);
                        $texto = $claude->texto($r);
                    } elseif ($provedor === 'gemini') {
                        $r = $http->withHeaders(['x-goog-api-key' => $chave])->post('https://generativelanguage.googleapis.com/v1beta/models/'.$modelo.':generateContent', [
                            'contents' => [['parts' => [['text' => $prompt]]]],
                            'generationConfig' => ['temperature' => 0, 'responseMimeType' => 'application/json'],
                        ]);
                        $texto = $r->json('candidates.0.content.parts.0.text');
                    } else {
                        $r = $http->withToken($chave)->post('https://api.groq.com/openai/v1/chat/completions', [
                            'model' => $modelo, 'temperature' => 0, 'messages' => [['role' => 'user', 'content' => $prompt]],
                            'response_format' => ['type' => 'json_object'],
                        ]);
                        $texto = $r->json('choices.0.message.content');
                    }
                    if ($r->successful() && is_string($texto) && strlen($texto) <= 16000) {
                        $resultado = json_decode(trim(preg_replace('/^\x60{3}(?:json)?\s*|\s*\x60{3}$/i', '', trim($texto))), true);
                        if (is_array($resultado)) {
                            return ['dados' => $resultado];
                        }
                    }
                } catch (\Throwable) {
                    // Não registrar chaves ou respostas privadas.
                }
            }
            return null;
        });
    }
}
