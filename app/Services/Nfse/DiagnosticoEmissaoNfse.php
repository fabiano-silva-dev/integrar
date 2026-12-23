<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Atividade;
use App\Models\Nfse\Nota;
use App\Services\OperadoraStorage;
use App\Services\OperadoraContext;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

class DiagnosticoEmissaoNfse
{
    public static function etapa(?string $etapa): string
    {
        return match ($etapa) {
            'acesso', 'acessar_portal', 'iniciar_navegador', 'entrada_runner', 'login' => 'Acesso ao Portal Nacional',
            'pessoas' => 'Dados do prestador e do cliente',
            'servico' => 'Dados do serviço',
            'tributacao' => 'Valores e tributos',
            'resumo' => 'Conferência do resumo',
            'enviar', 'emitir', 'confirmar' => 'Transmissão e confirmação da nota',
            'conferir_nota' => 'Conferência dos dados no IntegraExpert',
            default => 'Etapa não identificada',
        };
    }

    public static function campo(?string $campo): string
    {
        $rotulos = [
            'PreencherInfoIBSCBS'=>'Preenchimento do IBS/CBS', 'DataCompetencia'=>'Data de competência',
            'TipoEmitente'=>'Tipo de emitente', 'Prestador_EnderecoNacional_CodigoMunicipio'=>'Município do prestador',
            'Prestador_InscricaoMunicipal'=>'Inscrição municipal do prestador', 'SimplesNacional_RegimeApuracaoTributosSN'=>'Apuração do Simples Nacional',
            'EhCompraGovernamental'=>'Compra governamental', 'Tomador.LocalDomicilio'=>'Domicílio do cliente',
            'Tomador_Inscricao'=>'CPF/CNPJ do cliente', 'Tomador_Nome'=>'Nome do cliente', 'Tomador_Telefone'=>'Telefone do cliente',
            'Tomador_Email'=>'E-mail do cliente', 'Tomador_InscricaoMunicipal'=>'Inscrição municipal do cliente',
            'Tomador_InformarEndereco'=>'Endereço do cliente', 'Tomador_EnderecoNacional_CEP'=>'CEP do cliente',
            'Tomador_EnderecoNacional_Logradouro'=>'Logradouro do cliente', 'Tomador_EnderecoNacional_Numero'=>'Número do endereço do cliente',
            'Tomador_EnderecoNacional_Bairro'=>'Bairro do cliente', 'Tomador_EnderecoNacional_Complemento'=>'Complemento do endereço do cliente',
            'DestinatarioEhOAdquirente'=>'Destinatário do serviço', 'Intermediario.LocalDomicilio'=>'Intermediário',
            'LocalPrestacao_CodigoPaisPrestacao'=>'País da prestação', 'LocalPrestacao_CodigoMunicipioPrestacao'=>'Município da prestação',
            'ServicoPrestado_CodigoTributacaoNacional'=>'Código nacional do serviço', 'ServicoPrestado_CodigoComplementarMunicipal'=>'Código municipal do serviço',
            'ServicoPrestado_CodigoNBS'=>'NBS', 'ServicoPrestado_CodigoIndOp'=>'Indicador da operação (cIndOp)',
            'ServicoPrestado_Descricao'=>'Descrição do serviço', 'Valores_ValorServico'=>'Valor do serviço',
            'ISSQN_RegimeEspecial'=>'Regime especial do ISS', 'ISSQN.HaRetencao'=>'Retenção do ISS',
            'ISSQN.TipoRetencao'=>'Responsável pela retenção do ISS', 'ISSQN_AliquotaInformada'=>'Alíquota do ISS',
            'ValorTributos_CodigoSituacaoTributaria'=>'CST do IBS/CBS', 'ValorTributos_CodigoClassificacaoTributaria'=>'cClassTrib',
            'ValorTributos.TipoValorTributos'=>'Forma de informar tributos aproximados',
            'ValorTributos_PercentualTotalFederal'=>'Percentual aproximado federal', 'ValorTributos_PercentualTotalEstadual'=>'Percentual aproximado estadual',
            'ValorTributos_PercentualTotalMunicipal'=>'Percentual aproximado municipal', 'TributacaoFederal_ValorIRRF'=>'IRRF',
            'TributacaoFederal_ValorCSLL'=>'CSLL', 'TributacaoFederal_ValorCP'=>'Contribuição previdenciária',
            'TributacaoFederal_PISCofins_SituacaoTributaria'=>'CST do PIS/COFINS', 'TributacaoFederal_PISCofins_TipoRetencao'=>'Retenção do PIS/COFINS',
            'TributacaoFederal_PISCofins_BaseDeCalculo'=>'Base do PIS/COFINS',
            'TributacaoFederal_PISCofins_AliquotaPIS'=>'Alíquota do PIS', 'TributacaoFederal_PISCofins_AliquotaCOFINS'=>'Alíquota da COFINS',
            'avancar_Servico'=>'Confirmação dos dados do prestador e cliente', 'avancar_Tributacao'=>'Confirmação dos dados do serviço',
            'avancar_EmitirNFSe'=>'Confirmação dos valores e tributos',
        ];
        $encontrados = [];
        foreach (explode(',', (string) $campo) as $id) {
            $id = preg_replace('/_(?:ambiguous|mismatch)$/', '', trim($id));
            $rotulo = $rotulos[$id] ?? $rotulos[str_replace('.', '_', $id)] ?? null;
            if ($rotulo) $encontrados[] = $rotulo;
        }
        return implode(', ', array_unique($encontrados));
    }

    public static function registrar(Empresa $empresa, Nota $nota, string $operacao, string $acao, string $tipo, array $dados = []): void
    {
        app(HistoricoNfse::class)->registrar($empresa, 'processamento_nfse', 'nota', $nota->id, [
            'operacao'=>$operacao, 'acao'=>$acao, 'tipo'=>$tipo, 'lote_id'=>$nota->lote_id, ...$dados,
        ]);
    }

    public static function historico(int $empresaId, int $notaId): \Illuminate\Support\Collection
    {
        $empresa = app(PreparacaoNfse::class)->empresa($empresaId);
        return Atividade::daEmpresa($empresa)->where('entidade','nota')->where('registro_id',$notaId)
            ->where('acao','processamento_nfse')->orderBy('id')->get();
    }

    public static function recuperavel(Nota $nota): bool
    {
        $p = $nota->portal ?? [];
        return $nota->status === 'em_lote' && ($p['estado'] ?? null) === 'incerta'
            && ($p['dados_envio']['acao'] ?? null) === 'salvar'
            && ($p['tentativa_emissao'] ?? null) === false && empty($p['chave'])
            && ($p['codigo'] ?? null) === 'PORTAL_REJECTED';
    }

    private static function caminho(Empresa $empresa, int $nota, string $operacao): string
    {
        return OperadoraStorage::diskPath('nfse/diagnosticos/'.$empresa->id.'/'.$nota, $empresa->empresa_operadora_id).'/'.$operacao.'.enc';
    }

    public static function motivoCaptura(array $resultado): string
    {
        return match ($resultado['screenshotReason'] ?? null) {
            'OUTSIDE_DPS' => 'A página não era uma tela de DPS autorizada para captura.',
            'IDENTITY_NOT_CONFIRMED' => 'Não foi possível confirmar a identidade da empresa para capturar a tela.',
            'PAGE_CHANGED' => 'A página mudou durante a captura; a imagem foi descartada por segurança.',
            'PAGE_CLOSED' => 'O navegador fechou a página antes da captura.',
            'IMAGE_TOO_LARGE' => 'A imagem excedeu o limite mesmo após compressão.',
            'CAPTURE_FAILED' => 'O navegador não conseguiu capturar a tela dentro do limite de espera.',
            'CAPTURED' => 'A captura retornou, mas não foi possível validá-la ou armazená-la.',
            default => 'O runner não retornou uma captura nem informou o motivo.',
        };
    }

    public static function guardarCaptura(Empresa $empresa, Nota $nota, string $operacao, mixed $base64): bool
    {
        if (! is_string($base64) || strlen($base64) > 600000 || ! preg_match('/^[a-f0-9-]{36}$/D', $operacao)) return false;
        $bytes = base64_decode($base64, true);
        if ($bytes === false || ! str_starts_with($bytes, "\xff\xd8\xff")) return false;
        try {
            return Storage::disk('local')->put(self::caminho($empresa,$nota->id,$operacao), Crypt::encryptString($bytes));
        } catch (\Throwable) {
            return false;
        }
    }

    /** Guarda, cifrada, a resposta da API que autorizou a nota mas não pôde ser conferida. */
    public static function guardarRespostaApi(Empresa $empresa, Nota $nota, string $operacao, string $corpo): bool
    {
        if (! preg_match('/^[a-f0-9-]{36}$/D', $operacao) || $corpo === '' || strlen($corpo) > 12582912) return false;
        try {
            return Storage::disk('local')->put(substr(self::caminho($empresa,$nota->id,$operacao), 0, -4).'-resposta-api.enc', Crypt::encryptString($corpo));
        } catch (\Throwable) {
            return false;
        }
    }

    public static function abrirCaptura(int $empresaId, int $notaId, int $atividadeId)
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
        // A consulta de uma captura não altera a empresa selecionada na sessão.
        // A autorização continua vinculada ao escritório e à empresa indicados no recurso.
        $operadora = OperadoraContext::requireId();
        abort_unless(Empresa::query()->where('empresa_operadora_id', $operadora)->where('ativo', true)->whereKey($empresaId)->exists(), 403);
        $empresa = app(AcessoEmissaoNfse::class)->empresaIndividual($empresaId, true);
        Nota::daEmpresa($empresa)->findOrFail($notaId);
        $evento = Atividade::daEmpresa($empresa)->where('entidade','nota')->where('registro_id',$notaId)
            ->where('acao','processamento_nfse')->findOrFail($atividadeId);
        $op = $evento->dados['operacao'] ?? '';
        abort_unless(($evento->dados['captura'] ?? false) === true && preg_match('/^[a-f0-9-]{36}$/D', $op), 404);
        $path = self::caminho($empresa,$notaId,$op);
        $disk = Storage::disk('local');
        $headers = ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        try {
            if (! $disk->exists($path)) {
                return response('A captura desta tentativa não foi localizada no servidor.', 404, $headers);
            }
            $conteudo = $disk->get($path);
            if (! is_string($conteudo) || $conteudo === '') {
                return response('Não foi possível ler a captura. Solicite ao suporte a conferência das permissões do armazenamento.', 503, $headers);
            }
        } catch (\Throwable) {
            return response('Não foi possível acessar o armazenamento da captura. Solicite ao suporte a conferência das permissões.', 503, $headers);
        }
        try {
            $bytes = Crypt::decryptString($conteudo);
        } catch (\Throwable) {
            return response('Não foi possível decifrar a captura. Solicite ao suporte a conferência da chave da aplicação.', 422, $headers);
        }
        if (! str_starts_with($bytes, "\xff\xd8\xff")) {
            return response('O arquivo da captura está inválido.', 422, $headers);
        }
        return response($bytes,200,['Content-Type'=>'image/jpeg','Cache-Control'=>'private, no-store',
            'X-Content-Type-Options'=>'nosniff','Content-Disposition'=>'inline; filename="portal-nfse.jpg"']);
    }
}
