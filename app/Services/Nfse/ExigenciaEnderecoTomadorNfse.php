<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Decide se o endereço do tomador é exigido na DPS (docs/INVESTIGACAO_ENDERECO_TOMADOR_NFSE.md).
 * Pelas regras do Anexo I (v1.01 e v1.02), o endereço só é obrigatório com:
 * ISS retido (E0237/E0241); código de tributação 17.05.01 (E0241/E1321); ou IBS/CBS informado com o local da
 * operação no endereço do tomador ou do destinatário, que o sistema sempre declara igual ao tomador (E0239/E0243).
 * Sem perfil tributário operacional ou com cIndOp desconhecido, não presume a dispensa (decisão E-2).
 * Decisão só por regras: a IA não participa e não há configuração por empresa.
 */
class ExigenciaEnderecoTomadorNfse
{
    public const OBRIGATORIO = 'obrigatorio';

    public const DISPENSAVEL = 'dispensavel';

    public const INDETERMINADO = 'indeterminado';

    /** Única ocorrência de incidência do ISS no município do tomador na tabela oficial (aba MUN.INCID_INFO.SERV_ISSQN). */
    public const INCIDENCIA_NO_TOMADOR = ['170501'];

    public const MOTIVOS = [
        'iss_retido' => 'ISS retido pelo tomador',
        'incidencia_tomador' => 'ISS devido no município do tomador (17.05.01)',
        'ibscbs_local_adquirente' => 'IBS/CBS devido no endereço do tomador',
        'ibscbs_local_destinatario' => 'IBS/CBS devido no endereço do destinatário (o próprio tomador)',
        'sem_perfil' => 'perfil tributário do serviço incompleto para a competência',
        'sem_codigo_tributacao' => 'serviço sem código de tributação nacional',
        'cindop_desconhecido' => 'indicador da operação (cIndOp) fora do catálogo',
        'servico_nao_identificado' => 'serviço não identificado',
    ];

    /** Nota preparada: tributação e serviço gravados no snapshot. */
    public function daNota(Nota $nota): array
    {
        $snapshot = (array) $nota->snapshot;

        return $this->avaliar((array) ($snapshot['tributacao'] ?? []),
            (string) data_get($snapshot, 'servico.codigo_tributacao_nacional'), $nota->competencia->toDateString());
    }

    /** Pedido sem nota (Emissor Virtual): perfil vigente do serviço na competência; a empresa já foi autorizada pelo chamador. */
    public function doServico(Empresa $empresa, int $servicoId, string $competencia): array
    {
        $codigo = (string) Servico::daEmpresa($empresa)->whereKey($servicoId)->value('codigo_tributacao_nacional');

        return $this->avaliar(app(PerfisTributariosNfse::class)->parametrosEnderecoTomador($empresa, $servicoId, $competencia),
            $codigo, $competencia);
    }

    /**
     * @param  array{iss_retido?: ?string, ibscbs?: ?string, ind_op?: ?string, indop_catalogo_id?: ?int}  $tributacao
     * @return array{exigencia: string, motivos: list<string>}
     */
    public function avaliar(array $tributacao, string $codigoTributacao, string $competencia): array
    {
        $codigo = (string) preg_replace('/\D/', '', $codigoTributacao);
        // Campo vazio (formulário sem escolha) conta como não informado, nunca como retenção.
        $retencao = filled($tributacao['iss_retido'] ?? null) ? (string) $tributacao['iss_retido'] : null;
        $ibscbs = filled($tributacao['ibscbs'] ?? null) ? (string) $tributacao['ibscbs'] : null;
        $obrigatorio = [];
        if ($retencao !== null && $retencao !== '0') {
            $obrigatorio[] = 'iss_retido';
        }
        if (in_array($codigo, self::INCIDENCIA_NO_TOMADOR, true)) {
            $obrigatorio[] = 'incidencia_tomador';
        }
        $indeterminado = [];
        if ($retencao === null || $ibscbs === null) {
            $indeterminado[] = 'sem_perfil';
        }
        if (strlen($codigo) !== 6) {
            $indeterminado[] = 'sem_codigo_tributacao';
        }
        if ($ibscbs === '1') {
            $local = $this->localDaOperacao((string) ($tributacao['ind_op'] ?? ''), $competencia, $tributacao['indop_catalogo_id'] ?? null);
            match ($local) {
                'adquirente' => $obrigatorio[] = 'ibscbs_local_adquirente',
                'destinatario' => $obrigatorio[] = 'ibscbs_local_destinatario',
                null => $indeterminado[] = 'cindop_desconhecido',
                default => null,
            };
        }

        return match (true) {
            $obrigatorio !== [] => ['exigencia' => self::OBRIGATORIO, 'motivos' => $obrigatorio],
            $indeterminado !== [] => ['exigencia' => self::INDETERMINADO, 'motivos' => $indeterminado],
            default => ['exigencia' => self::DISPENSAVEL, 'motivos' => []],
        };
    }

    /**
     * Serviços ativos da empresa cujas notas exigem endereço do tomador na data, com o motivo (avisos de cadastro).
     *
     * @return array<int, array{nome: string, exigencia: string, motivos: list<string>}>
     */
    public function servicosQueExigem(Empresa $empresa, string $data): array
    {
        $exigem = [];
        foreach (Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome']) as $servico) {
            $avaliacao = $this->doServico($empresa, (int) $servico->id, $data);
            if (self::exige($avaliacao)) {
                $exigem[(int) $servico->id] = ['nome' => (string) $servico->nome] + $avaliacao;
            }
        }

        return $exigem;
    }

    /** Aviso do tomador com endereço incompleto: quais serviços ficam impedidos de emitir para ele. */
    public static function avisoCadastro(array $servicosQueExigem): string
    {
        if ($servicosQueExigem === []) {
            return 'Endereço incompleto · não impede a emissão';
        }
        $nomes = array_column($servicosQueExigem, 'nome');
        $resto = count($nomes) - 3;

        return 'Endereço incompleto · impede notas de '.implode(', ', array_slice($nomes, 0, 3)).($resto > 0 ? ' e mais '.$resto : '');
    }

    /** Aviso de uma nota (ou linha de planilha) com endereço incompleto. */
    public static function avisoNota(array $avaliacao): string
    {
        return self::exige($avaliacao)
            ? 'Endereço exigido: '.self::descreverMotivos($avaliacao)
            : 'Endereço não exigido para este serviço; a nota sai sem ele';
    }

    /** Obrigatório ou indeterminado: o endereço precisa estar completo (decisão E-2). */
    public static function exige(array $avaliacao): bool
    {
        return $avaliacao['exigencia'] !== self::DISPENSAVEL;
    }

    public static function descreverMotivos(array $avaliacao): string
    {
        return implode('; ', array_map(fn ($m) => self::MOTIVOS[$m] ?? $m, $avaliacao['motivos']));
    }

    /** Campos que faltam para o endereço nacional completo exigido pelo leiaute (logradouro, número, bairro, UF, CEP e município). */
    public static function faltantes(array $endereco): array
    {
        $faltantes = [];
        foreach (['logradouro' => 'logradouro', 'numero' => 'número', 'bairro' => 'bairro', 'uf' => 'UF'] as $campo => $rotulo) {
            if (blank($endereco[$campo] ?? null)) {
                $faltantes[] = $rotulo;
            }
        }
        if (! preg_match('/^\d{8}$/D', (string) preg_replace('/\D/', '', (string) ($endereco['cep'] ?? '')))) {
            $faltantes[] = 'CEP';
        }
        if (! preg_match('/^\d{7}$/D', (string) ($endereco['codigo_municipio_ibge'] ?? ''))) {
            $faltantes[] = 'município';
        }

        return $faltantes;
    }

    /**
     * Local da operação do IBS/CBS lido no catálogo de cIndOp: adquirente, destinatario, outro ou null (desconhecido).
     * O mesmo código muda de sentido entre versões (030102 no Anexo C v1.01 e na NT 009), por isso vale a linha
     * do catálogo vinculada ao perfil e, sem ela, a versão liberada para a competência.
     */
    public function localDaOperacao(string $codigo, string $competencia, ?int $catalogoId = null): ?string
    {
        if (! preg_match('/^\d{6}$/D', $codigo)) {
            return null;
        }
        $linha = $catalogoId ? DB::table('nfse_indop_codigos')->where('id', $catalogoId)->where('codigo', $codigo)->first() : null;
        if (! $linha) {
            $catalogo = app(CatalogoIndicadoresNfse::class);
            $versao = $catalogo->atual();
            $linha = $versao && preg_match('/^\d{4}-\d{2}/', $competencia)
                ? $catalogo->consulta((int) $versao->id, substr($competencia, 0, 7))->where('codigo', $codigo)->first() : null;
        }

        return $linha ? self::classificarLocal((string) $linha->descricao) : null;
    }

    /** O Anexo C separa natureza | característica | local | instruções; o local decide. */
    public static function classificarLocal(string $descricao): ?string
    {
        $partes = explode('|', $descricao);
        $local = Str::of(Str::ascii(trim($partes[2] ?? '')))->lower()->squish()->toString();
        if ($local === '') {
            return null;
        }
        // Estabelecimento do fornecedor, local da prestação/evento/retirada, imóvel ou endereço diverso: não é o do tomador.
        if (str_contains($local, 'diverso') || str_starts_with($local, 'estabelecimento do fornecedor') || str_contains($local, 'imovel')
            || (str_starts_with($local, 'local') && ! str_contains($local, 'domicilio')) || str_starts_with($local, 'endereco fornecido para entrega')) {
            return 'outro';
        }
        if (str_contains($local, 'destinatario')) {
            return 'destinatario';
        }
        if (str_contains($local, 'adquirente')) {
            return 'adquirente';
        }

        return null;
    }
}
