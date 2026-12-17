<?php

namespace App\Services\Nfse;

use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Atividade;
use App\Models\Nfse\Tomador;
use App\Models\User;
use App\Rules\CnpjOuCpfValido;
use App\Services\AutomacaoFiscal\NfseXmlDownloadService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CompletarEnderecoTomadorNfse
{
    private const CAMPOS = ['cep', 'logradouro', 'numero', 'bairro', 'codigo_municipio_ibge', 'uf', 'complemento'];

    public function __construct(private NfseXmlDownloadService $xmls, private MunicipiosIbge $municipios) {}

    public function processar(int $operadora, int $empresaId, int $usuarioId, int $tomadorId, ?callable $onProgress = null): string
    {
        $informar = $onProgress ?? static function (string $etapa, string $mensagem): void {};
        $usuario = User::find($usuarioId);
        if (! $usuario || ! $usuario->podeAcessarSistema() || ! in_array($usuario->role, ['operador', 'gerente', 'admin', 'super_admin'], true)
            || (! $usuario->isSuperAdmin() && (int) $usuario->empresa_operadora_id !== $operadora)
            || ! EmpresasOperadora::whereKey($operadora)->where('ativo', true)->exists()) return 'sem_permissao';
        $empresa = Empresa::withoutGlobalScope('operadora')->where('empresa_operadora_id', $operadora)->where('ativo', true)->find($empresaId);
        if (! $empresa) return 'sem_permissao';
        $tomador = Tomador::withoutGlobalScope('operadora')->daEmpresa($empresa)->find($tomadorId);
        if (! $tomador) return 'sem_permissao';
        if (! $tomador->enderecoIncompleto()) return 'ja_completo';
        $resultado = $this->localizar($empresa, $operadora, $empresaId, $usuarioId, $tomador, $informar);
        if ($resultado['status'] !== 'localizado') return $resultado['status'];
        $documento = self::digitos($tomador->documento);
        $melhor = $resultado['faltantes'];
        $notaMelhor = $resultado['nota'];
        $fonteMelhor = $resultado['fonte'];
        $informar('atualizando', 'Preenchendo os campos faltantes e registrando o histórico.');
        return DB::transaction(function () use ($empresa, $operadora, $empresaId, $usuarioId, $tomador, $documento, $melhor, $notaMelhor, $fonteMelhor) {
            $usuario = User::find($usuarioId);
            if (! $usuario || ! $usuario->podeAcessarSistema() || ! in_array($usuario->role, ['operador', 'gerente', 'admin', 'super_admin'], true)
                || (! $usuario->isSuperAdmin() && (int) $usuario->empresa_operadora_id !== $operadora)) return 'sem_permissao';
            $atual = Tomador::withoutGlobalScope('operadora')->daEmpresa($empresa)->lockForUpdate()->find($tomador->id);
            if (! $atual || self::digitos($atual->documento) !== $documento) return 'sem_identidade';
            foreach (self::CAMPOS as $campo) {
                if ((string) $atual->{$campo} !== (string) $tomador->{$campo}) return 'divergencia';
            }
            $atual->fill($melhor)->save();
            $atividade = new Atividade(['usuario_id' => $usuarioId, 'acao' => $fonteMelhor === 'portal' ? 'completar_endereco_portal' : 'completar_endereco_xml', 'entidade' => 'nfse_tomadores',
                'registro_id' => $atual->id, 'dados' => ['documento_fiscal_id' => $notaMelhor->id, 'chave_acesso' => $notaMelhor->chave_acesso, 'campos' => array_keys($melhor)]]);
            $atividade->empresa_operadora_id = $operadora;
            $atividade->empresa_id = $empresaId;
            $atividade->save();
            return $atual->enderecoIncompleto() ? 'parcial' : 'completo';
        });
    }

    /**
     * Consulta um documento da planilha sem criar um cadastro de tomador.
     * O endereço retornado pertence exclusivamente ao documento validado na nota.
     */
    public function processarDocumento(int $operadora, int $empresaId, int $usuarioId, string $documento, string $nome, array $campos, ?callable $onProgress = null): array
    {
        $usuario = User::find($usuarioId);
        if (! $usuario || ! $usuario->podeAcessarSistema() || ! in_array($usuario->role, ['operador', 'gerente', 'admin', 'super_admin'], true)
            || (! $usuario->isSuperAdmin() && (int) $usuario->empresa_operadora_id !== $operadora)
            || ! EmpresasOperadora::whereKey($operadora)->where('ativo', true)->exists()) return ['status' => 'sem_permissao'];
        $empresa = Empresa::withoutGlobalScope('operadora')->where('empresa_operadora_id', $operadora)->where('ativo', true)->find($empresaId);
        if (! $empresa) return ['status' => 'sem_permissao'];
        $tomador = new Tomador(array_intersect_key($campos, array_flip(self::CAMPOS)) + ['documento' => $documento, 'nome' => $nome]);
        if (! $tomador->enderecoIncompleto()) return ['status' => 'ja_completo'];
        $informar = $onProgress ?? static function (string $etapa, string $mensagem): void {};
        $resultado = $this->localizar($empresa, $operadora, $empresaId, $usuarioId, $tomador, $informar);
        if ($resultado['status'] !== 'localizado') return ['status' => $resultado['status']];
        $mesclado = $this->mesclarEnderecoPlanilha($campos, $resultado['endereco']);
        if ($mesclado === null) return ['status' => 'divergencia'];
        if (! array_filter($mesclado, fn ($v, $c) => filled($v) && blank($campos[$c] ?? null), ARRAY_FILTER_USE_BOTH)) return ['status' => 'xml_sem_endereco'];
        $informar('atualizando', 'Endereço confirmado; preparando os dados para a planilha.');
        return ['status' => array_filter(Tomador::CAMPOS_ENDERECO, fn ($c) => blank($mesclado[$c] ?? null)) ? 'parcial' : 'completo',
            'endereco' => $resultado['endereco']];
    }

    public function mesclarEnderecoPlanilha(array $atual, array $encontrado): ?array
    {
        $tomador = new Tomador(array_intersect_key($atual, array_flip(self::CAMPOS)));
        if (! $this->compativel($tomador, $encontrado)) return null;
        $rotulo = $this->municipios->rotulo((string) ($encontrado['codigo_municipio_ibge'] ?? ''));
        $cidade = $rotulo ? explode('/', $rotulo, 2)[0] : trim((string) ($encontrado['municipio'] ?? ''));
        if (filled($atual['municipio'] ?? null) && $cidade !== ''
            && Str::lower(Str::ascii(trim($atual['municipio']))) !== Str::lower(Str::ascii(trim($cidade)))) return null;
        $dados = array_replace(array_fill_keys(EnderecoImportacaoNfse::CAMPOS, ''), array_intersect_key($atual, array_flip(EnderecoImportacaoNfse::CAMPOS)));
        $encontrado = array_intersect_key($encontrado, array_flip(self::CAMPOS)) + ['municipio' => $cidade];
        foreach ($encontrado as $campo => $valor) {
            if ($campo === 'bairro' && mb_strlen($valor) > 60 || $campo === 'complemento' && mb_strlen($valor) > 156) continue;
            if (blank($dados[$campo]) && filled($valor)) $dados[$campo] = $valor;
        }
        return $dados;
    }

    private function localizar(Empresa $empresa, int $operadora, int $empresaId, int $usuarioId, Tomador $tomador, callable $informar): array
    {
        $documento = self::digitos($tomador->documento);
        if (Validator::make(['doc' => $documento], ['doc' => ['required', new CnpjOuCpfValido]])->fails()) return ['status' => 'sem_identidade'];
        $formatado = CnpjOuCpfValido::format($documento);
        $informar('pesquisando', 'Pesquisando notas emitidas pelo CPF/CNPJ ou nome no banco de dados.');
        $notas = DocumentoFiscal::withoutGlobalScope('operadora')->where('empresa_operadora_id', $operadora)
            ->where('empresa_id', $empresaId)->where('tipo_documento', 'nfse')->where('entrada_saida', 'S')
            ->where(function ($q) use ($documento, $formatado, $tomador) {
                $q->whereIn('cnpj_destinatario', [$documento, $formatado]);
                if (filled($tomador->nome)) $q->orWhere('nome_destinatario', trim((string) $tomador->nome));
            })->orderByDesc('data_emissao')->orderByDesc('id')->cursor();
        $melhor = [];
        $notaMelhor = null;
        $enderecoMelhor = [];
        $fonteMelhor = 'xml';
        $downloads = 0;
        $encontrou = $confirmou = $falhouDownload = $divergencia = false;
        foreach ($notas as $nota) {
            $docListagem = self::digitos($nota->cnpj_destinatario);
            if (in_array(strlen($docListagem), [11, 14], true) && $docListagem !== $documento) continue;
            $encontrou = true;
            try {
                $fonteNota = 'xml';
                if ($nota->temXmlPersistido()) {
                    $informar('xml_local', 'Nota localizada; lendo XML já armazenado.');
                    $xml = Storage::get($nota->xml_storage_path);
                    if (! is_string($xml)) continue;
                    $informar('validando', 'Conferindo chave, CPF/CNPJ e endereço do tomador no XML.');
                    $endereco = $this->extrair($xml, (string) $nota->chave_acesso, $documento, self::digitos($empresa->cnpj));
                } else {
                    if ($downloads >= 3) {
                        $falhouDownload = true;
                        continue;
                    }
                    $downloads++;
                    $portal = $this->enderecoNaVisualizacao($nota, $documento, self::digitos($empresa->cnpj), $usuarioId, $informar);
                    if ($portal === null) {
                        $informar('download', 'Nota localizada; solicitando download do XML (tentativa '.$downloads.' de 3).');
                        $xml = $this->xmls->baixar($nota, static function (array $evento) use ($informar): void {
                            $mensagem = match ($evento['eventType'] ?? '') {
                                'AUTHENTICATION_CONFIRMED' => 'Identidade da empresa confirmada no portal.',
                                'ROLE_SELECTION_CONFIRMED' => 'Representação da empresa confirmada.',
                                'RUN_FINISHED' => 'XML recebido.',
                                default => 'Consultando o serviço de download do XML.',
                            };
                            $informar('download', $mensagem);
                        }, false, $usuarioId)['xml'];
                        if (! is_string($xml)) continue;
                        $informar('validando', 'Conferindo chave, CPF/CNPJ e endereço do tomador no XML.');
                        $endereco = $this->extrair($xml, (string) $nota->chave_acesso, $documento, self::digitos($empresa->cnpj));
                    } elseif ($portal['status'] === 'outro_tomador') {
                        continue;
                    } else {
                        $fonteNota = 'portal';
                        $informar('validando', 'Conferindo CPF/CNPJ e endereço do tomador na visualização da nota.');
                        $endereco = $portal['endereco'];
                    }
                }
                if ($endereco === null) continue;
                $confirmou = true;
            } catch (\Throwable) {
                $falhouDownload = true;
                continue;
            }
            if (! in_array(strlen($docListagem), [11, 14], true)) {
                DocumentoFiscal::withoutGlobalScope('operadora')->where('empresa_operadora_id', $operadora)
                    ->where('empresa_id', $empresaId)->whereKey($nota->id)
                    ->where(function ($q) use ($nota) {
                        $nota->cnpj_destinatario === null ? $q->whereNull('cnpj_destinatario') : $q->where('cnpj_destinatario', $nota->cnpj_destinatario);
                    })->update(['cnpj_destinatario' => $formatado]);
            }
            if (! $this->compativel($tomador, $endereco)) {
                $divergencia = true;
                continue;
            }
            $faltantes = array_filter($endereco, fn ($valor, $campo) => filled($valor) && blank($tomador->{$campo}), ARRAY_FILTER_USE_BOTH);
            $quantidade = count(array_intersect(array_keys($faltantes), Tomador::CAMPOS_ENDERECO));
            $anterior = count(array_intersect(array_keys($melhor), Tomador::CAMPOS_ENDERECO));
            if ($quantidade > $anterior || ($melhor === [] && $faltantes !== [])) {
                $melhor = $faltantes;
                $notaMelhor = $nota;
                $enderecoMelhor = $endereco;
                $fonteMelhor = $fonteNota;
            }
            if ($quantidade === count(array_filter(Tomador::CAMPOS_ENDERECO, fn ($campo) => blank($tomador->{$campo})))) break;
        }
        if ($melhor === [] || ! $notaMelhor) {
            return ['status' => $divergencia ? 'divergencia' : ($falhouDownload ? 'download_pendente' : ($confirmou ? 'xml_sem_endereco' : ($encontrou ? 'sem_identidade' : 'sem_nota')))];
        }
        return ['status' => 'localizado', 'faltantes' => $melhor, 'endereco' => $enderecoMelhor, 'nota' => $notaMelhor, 'fonte' => $fonteMelhor];
    }

    public function extrair(string $xml, string $chave, string $documento, string $prestador): ?array
    {
        if ($xml === '' || strlen($xml) > 8388608 || stripos($xml, '<!DOCTYPE') !== false) return null;
        $dom = new \DOMDocument;
        if (! @$dom->loadXML($xml, LIBXML_NONET) || $dom->doctype) return null;
        $xp = new \DOMXPath($dom);
        $xp->registerNamespace('n', 'http://www.sped.fazenda.gov.br/nfse');
        $root = '/n:NFSe/n:infNFSe';
        $inf = $root.'/n:DPS/n:infDPS';
        if (! preg_match('/^\d{50}$/D', $chave) || $xp->evaluate('string('.$root.'/@Id)') !== 'NFS'.$chave
            || $xp->evaluate('string('.$inf.'/n:tpAmb)') !== '1') return null;
        $p = $xp->evaluate('string('.$root.'/n:emit/*[self::n:CNPJ or self::n:CPF])');
        if ($prestador === '' || self::digitos($p) !== $prestador) return null;
        $toma = $inf.'/n:toma';
        $ids = $xp->query($toma.'/*[self::n:CNPJ or self::n:CPF]');
        if (! $ids || $ids->length !== 1 || self::digitos($ids->item(0)->nodeValue) !== $documento) return null;
        $end = $toma.'/n:end';
        $ler = fn ($path) => trim((string) $xp->evaluate('string('.$end.'/'.$path.')'));
        $ibge = $ler('n:endNac/n:cMun');
        $uf = $this->municipios->uf($ibge);
        $cep = $ler('n:endNac/n:CEP');
        if (! $uf) $ibge = '';
        $dados = ['cep' => preg_match('/^\d{8}$/D', $cep) ? $cep : '',
            'logradouro' => $ler('n:xLgr'), 'numero' => $ler('n:nro'), 'bairro' => $ler('n:xBairro'),
            'complemento' => $ler('n:xCpl'), 'codigo_municipio_ibge' => $ibge, 'uf' => $uf ?? ''];
        foreach (['logradouro' => 255, 'numero' => 30, 'bairro' => 255, 'complemento' => 255] as $campo => $max) {
            if (mb_strlen($dados[$campo]) > $max) $dados[$campo] = '';
        }
        return $xp->query($end.'/n:endNac')->length === 1 ? $dados : [];
    }

    /**
     * Separa a linha única da página Visualizar:
     * logradouro , número [/ complemento] , bairro , CEP 00000000 , Município/UF.
     *
     * @return array{cep: string, logradouro: string, numero: string, bairro: string, complemento: string, codigo_municipio_ibge: string, uf: string}|null
     */
    public function interpretarEnderecoVisualizado(string $linha): ?array
    {
        $linha = trim(preg_replace('/\s+/', ' ', $linha) ?? '');
        if ($linha === '' || mb_strlen($linha) > 500) {
            return null;
        }
        $partes = array_values(array_filter(array_map('trim', explode(' , ', $linha)), fn ($parte) => $parte !== ''));
        if (count($partes) < 4) {
            return null;
        }
        $cidadeUf = (string) array_pop($partes);
        if (! preg_match('/^(.+)\/([A-Za-z]{2})$/u', $cidadeUf, $municipio)) {
            return null;
        }
        $cepParte = (string) array_pop($partes);
        if (! preg_match('/^CEP\s+(\d{5})-?(\d{3})$/i', $cepParte, $cep)) {
            return null;
        }
        if (count($partes) < 2) {
            return null;
        }
        $logradouro = (string) array_shift($partes);
        $numeroParte = (string) array_shift($partes);
        $numero = $numeroParte;
        $complemento = '';
        if (preg_match('/^(.*?)\s+\/\s*(.+)$/u', $numeroParte, $numeroComplemento)) {
            $numero = trim($numeroComplemento[1]);
            $complemento = trim($numeroComplemento[2]);
        }
        $uf = strtoupper($municipio[2]);
        $ibge = $this->municipios->porNome(trim($municipio[1]), $uf) ?? '';
        $dados = [
            'cep' => $cep[1].$cep[2],
            'logradouro' => $logradouro,
            'numero' => $numero,
            'bairro' => trim(implode(', ', $partes)),
            'complemento' => $complemento,
            'codigo_municipio_ibge' => $ibge,
            'uf' => $uf,
        ];
        foreach (['logradouro' => 255, 'numero' => 30, 'bairro' => 255, 'complemento' => 255] as $campo => $max) {
            if (mb_strlen($dados[$campo]) > $max) {
                $dados[$campo] = '';
            }
        }
        if ($dados['logradouro'] === '' || $dados['numero'] === '') {
            return null;
        }

        return $dados;
    }

    /**
     * @param  callable(string, string): void  $informar
     * @return array{status: 'lido', endereco: array<string, string>}|array{status: 'outro_tomador'}|null
     */
    private function enderecoNaVisualizacao(DocumentoFiscal $nota, string $documento, string $prestador, int $usuarioId, callable $informar): ?array
    {
        try {
            $entrada = app(ValidacaoPortalNfse::class)->entradaParaConsulta(
                (int) $nota->empresa_operadora_id,
                (int) $nota->empresa_id,
                $usuarioId,
                true,
            );
        } catch (ValidationException) {
            return null;
        }
        $informar('download', 'Lendo o tomador na visualização da nota.');
        $ret = app(PortalWebNfseRunner::class)->lerVisualizacao([
            'access' => $entrada,
            'chave' => (string) $nota->chave_acesso,
        ]);
        unset($entrada);
        if (($ret['code'] ?? '') === 'UNAVAILABLE') {
            return null;
        }
        if (($ret['code'] ?? '') !== 'ACCESS_CONFIRMED' || ($ret['identityConfirmed'] ?? false) !== true) {
            throw new \RuntimeException('Não foi possível ler a nota na visualização do Emissor Nacional.');
        }
        if (self::digitos($ret['emitenteDocumento'] ?? '') !== $prestador || self::digitos($ret['tomadorDocumento'] ?? '') !== $documento) {
            return ['status' => 'outro_tomador'];
        }
        $endereco = $this->interpretarEnderecoVisualizado((string) ($ret['endereco'] ?? ''));

        return ['status' => 'lido', 'endereco' => $endereco ?? []];
    }

    private function compativel(Tomador $tomador, array $endereco): bool
    {
        foreach (self::CAMPOS as $campo) {
            if (blank($tomador->{$campo}) || blank($endereco[$campo] ?? null)) continue;
            $normalizar = fn ($v) => $campo === 'cep' ? self::digitos($v) : Str::lower(Str::ascii(trim(preg_replace('/\s+/', ' ', (string) $v))));
            if ($normalizar($tomador->{$campo}) !== $normalizar($endereco[$campo])) return false;
        }
        return true;
    }

    private static function digitos(mixed $valor): string
    {
        return preg_replace('/\D/', '', (string) $valor) ?? '';
    }
}
