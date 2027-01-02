<?php

namespace App\Services\Nfse;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;

/**
 * Percentuais aproximados de tributos (Lei 12.741/2012) a partir da tabela IBPT.
 * Serviços usam a NBS (tipo 1) e, na falta dela, o item da LC 116 (tipo 2).
 * Para serviços a alíquota federal é a "nacional"; a "importada" não se aplica.
 */
class TabelaIbptNfse
{
    public const CABECALHO = ['codigo', 'ex', 'tipo', 'descricao', 'nacionalfederal', 'importadosfederal', 'estadual', 'municipal',
        'vigenciainicio', 'vigenciafim', 'chave', 'versao', 'fonte'];

    /** Importa o CSV oficial do IBPT, mantendo só serviços (NBS e LC 116). Idempotente pelo hash. */
    public function importar(string $csv): object
    {
        if ($csv === '' || strlen($csv) > 20971520 || str_contains($csv, "\0")) {
            throw new InvalidArgumentException('CSV inválido ou maior que 20 MB.');
        }
        $sha = hash('sha256', $csv);
        if (! mb_check_encoding($csv, 'UTF-8')) {
            $csv = mb_convert_encoding($csv, 'UTF-8', 'Windows-1252');
        }
        $csv = str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv;
        $fp = fopen('php://temp', 'w+');
        fwrite($fp, $csv);
        rewind($fp);
        if (array_map('strtolower', (array) fgetcsv($fp, 0, ';', '"', '')) !== self::CABECALHO) {
            fclose($fp);
            throw new InvalidArgumentException('Cabeçalho fora do formato IBPT (codigo;ex;tipo;descricao;nacionalfederal;...).');
        }
        $linhas = [];
        $meta = null;
        while (($l = fgetcsv($fp, 0, ';', '"', '')) !== false) {
            if (count($l) !== count(self::CABECALHO) || ! in_array($l[2], ['1', '2'], true)) {
                continue;
            }
            $tipo = (int) $l[2];
            if (trim($l[1]) !== '' || ! preg_match($tipo === 1 ? '/^\d{9}$/D' : '/^\d{4}$/D', $l[0])) {
                continue;
            }
            $inicio = $this->data($l[8]);
            $fim = $this->data($l[9]);
            $meta ??= ['versao' => trim($l[11]), 'fonte' => trim($l[12]), 'inicio' => $inicio, 'fim' => $fim];
            if ($meta['inicio'] !== $inicio || $meta['fim'] !== $fim) {
                throw new InvalidArgumentException('O arquivo mistura vigências diferentes.');
            }
            $linhas[] = ['tipo' => $tipo, 'codigo' => $l[0], 'descricao' => mb_substr(trim($l[3]), 0, 500),
                'federal' => $this->percentual($l[4]), 'estadual' => $this->percentual($l[6]), 'municipal' => $this->percentual($l[7])];
        }
        fclose($fp);
        if (! $meta || ! $linhas || ! preg_match('/^[\pL\pN ._-]{1,40}$/uD', $meta['versao'])) {
            throw new InvalidArgumentException('Nenhum serviço (NBS/LC 116) válido encontrado no arquivo.');
        }

        return DB::transaction(function () use ($linhas, $meta, $sha) {
            $existente = DB::table('nfse_ibpt_versoes')->where('sha256', $sha)->first();
            if ($existente) {
                return $existente;
            }
            if (DB::table('nfse_ibpt_versoes')->where('versao', $meta['versao'])->where('vigencia_inicio', $meta['inicio'])->exists()) {
                throw new InvalidArgumentException('Versão já registrada com outro conteúdo. Não sobrescreva o histórico.');
            }
            $id = DB::table('nfse_ibpt_versoes')->insertGetId(['versao' => $meta['versao'], 'fonte' => mb_substr($meta['fonte'], 0, 120) ?: null,
                'vigencia_inicio' => $meta['inicio'], 'vigencia_fim' => $meta['fim'], 'sha256' => $sha, 'quantidade' => count($linhas),
                'created_at' => now(), 'updated_at' => now()]);
            foreach (array_chunk($linhas, 200) as $lote) {
                DB::table('nfse_ibpt_aliquotas')->insert(array_map(fn ($l) => ['versao_id' => $id] + $l, $lote));
            }

            return DB::table('nfse_ibpt_versoes')->find($id);
        });
    }

    /**
     * Percentuais para a competência (Y-m ou Y-m-d), no formato do DPS ("13.45"), ou null sem tabela vigente/código.
     * Entre versões vigentes na data usa a de início mais recente.
     *
     * @return array{pTotTribFed:string,pTotTribEst:string,pTotTribMun:string,origem:string}|null
     */
    public function percentuais(?string $nbs, ?string $codigoTribNacional, string $competencia): ?array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])(-(0[1-9]|[12]\d|3[01]))?$/D', $competencia)) {
            return null;
        }
        $data = CarbonImmutable::parse(strlen($competencia) === 7 ? $competencia.'-01' : $competencia)->toDateString();
        $versao = DB::table('nfse_ibpt_versoes')->where('vigencia_inicio', '<=', $data)->where('vigencia_fim', '>=', $data)
            ->orderByDesc('vigencia_inicio')->orderByDesc('id')->first();
        if (! $versao) {
            return null;
        }
        $nbs = preg_replace('/\D/', '', (string) $nbs);
        $item = substr(preg_replace('/\D/', '', (string) $codigoTribNacional), 0, 4);
        foreach ([[1, $nbs, 'NBS'], [2, $item, 'LC 116']] as [$tipo, $codigo, $rotulo]) {
            if ($codigo === '' || strlen($codigo) !== ($tipo === 1 ? 9 : 4)) {
                continue;
            }
            $a = DB::table('nfse_ibpt_aliquotas')->where('versao_id', $versao->id)->where('tipo', $tipo)->where('codigo', $codigo)->first();
            if ($a) {
                return ['pTotTribFed' => number_format((float) $a->federal, 2, '.', ''), 'pTotTribEst' => number_format((float) $a->estadual, 2, '.', ''),
                    'pTotTribMun' => number_format((float) $a->municipal, 2, '.', ''),
                    'origem' => 'IBPT '.$versao->versao.' ('.$rotulo.' '.$codigo.')'];
            }
        }

        return null;
    }

    /**
     * Percentuais para uma nota do serviço, na data de hoje (vigência da tabela na emissão, não a competência).
     * UF da empresa, ou derivada do município IBGE em cadastros antigos.
     * O IBPT pode publicar a tabela nova depois do fim da anterior: até lá vale a última conhecida, e 'vencida_em' (Y-m-d) avisa.
     */
    public function paraServico(\App\Models\Empresa $empresa, ?string $nbs, ?string $codigoTribNacional): ?array
    {
        $uf = $this->ufEmpresa($empresa);

        return $this->calcular($nbs, $codigoTribNacional, $uf, now()->toDateString())
            ?? $this->ultimaConhecida($nbs, $codigoTribNacional, $uf);
    }

    /** Aviso ao usuário quando os percentuais vêm de tabela vencida. */
    public static function aviso(?array $percentuais): ?string
    {
        return isset($percentuais['vencida_em'])
            ? 'Percentuais aproximados pela última tabela do IBPT ('.$percentuais['origem'].'), vencida em '.CarbonImmutable::parse($percentuais['vencida_em'])->format('d/m/Y').'. A nova ainda não está disponível e será usada assim que for publicada.'
            : null;
    }

    /** Por que paraServico() não devolveu percentuais. */
    public function motivoIndisponivel(\App\Models\Empresa $empresa, ?string $nbs, ?string $codigoTribNacional): string
    {
        return blank($this->ufEmpresa($empresa))
            ? 'informe a UF da empresa para consultar os percentuais aproximados no IBPT'
            : 'não foi possível obter os percentuais aproximados no IBPT; confira o código do serviço ou informe-os em cada nota';
    }

    private function ufEmpresa(\App\Models\Empresa $empresa): ?string
    {
        return filled($empresa->uf) ? strtoupper(trim($empresa->uf)) : self::ufPorIbge($empresa->codigo_municipio_ibge);
    }

    /** Última tabela conhecida (importada ou da API), a de fim mais recente. */
    private function ultimaConhecida(?string $nbs, ?string $codigoTribNacional, ?string $uf): ?array
    {
        $hoje = now()->toDateString();
        $achadas = [];
        $fim = DB::table('nfse_ibpt_versoes')->where('vigencia_fim', '<', $hoje)->max('vigencia_fim');
        if ($fim && $r = $this->percentuais($nbs, $codigoTribNacional, substr($fim, 0, 10))) {
            $achadas[] = $r + ['vencida_em' => substr($fim, 0, 10)];
        }
        foreach ($uf ? $this->codigosApi($nbs, $codigoTribNacional) : [] as $codigo) {
            $u = DB::table('nfse_ibpt_ultimas')->where('uf', $uf)->where('codigo', $codigo)->where('vigencia_fim', '<', $hoje)->first();
            if ($u) {
                $achadas[] = $this->formatarApi(['Nacional' => $u->federal, 'Estadual' => $u->estadual, 'Municipal' => $u->municipal, 'Versao' => $u->versao], $codigo, $uf)
                    + ['vencida_em' => substr((string) $u->vigencia_fim, 0, 10)];
                break;
            }
        }
        usort($achadas, fn ($a, $b) => $b['vencida_em'] <=> $a['vencida_em']);

        return $achadas[0] ?? null;
    }

    /** Guarda a resposta da API no banco, onde a limpeza do cache não alcança. Nunca troca uma tabela por outra mais antiga. */
    private function guardarUltima(array $r, string $codigo, string $uf, string $fim): void
    {
        $p = $this->formatarApi($r, $codigo, $uf);
        $dados = ['versao' => mb_substr((string) ($r['Versao'] ?? ''), 0, 40) ?: null, 'vigencia_fim' => $fim,
            'federal' => $p['pTotTribFed'], 'estadual' => $p['pTotTribEst'], 'municipal' => $p['pTotTribMun']];
        $atual = DB::table('nfse_ibpt_ultimas')->where('uf', $uf)->where('codigo', $codigo)->first(array_keys($dados));
        if ($atual && (substr((string) $atual->vigencia_fim, 0, 10) > $fim || (array) $atual == $dados)) {
            return;
        }
        DB::table('nfse_ibpt_ultimas')->upsert([['uf' => $uf, 'codigo' => $codigo, 'created_at' => now(), 'updated_at' => now()] + $dados],
            ['uf', 'codigo'], [...array_keys($dados), 'updated_at']);
    }

    /** NBS e, na falta dela, item da LC 116. */
    private function codigosApi(?string $nbs, ?string $codigoTribNacional): array
    {
        $nbs = preg_replace('/\D/', '', (string) $nbs);
        $item = substr(preg_replace('/\D/', '', (string) $codigoTribNacional), 0, 4);

        return array_values(array_filter([strlen($nbs) === 9 ? $nbs : null, strlen($item) === 4 ? $item : null]));
    }

    private function formatarApi(array $r, string $codigo, string $uf): array
    {
        return ['pTotTribFed' => $this->percentual((string) $r['Nacional']), 'pTotTribEst' => $this->percentual((string) $r['Estadual']),
            'pTotTribMun' => $this->percentual((string) $r['Municipal']),
            'origem' => 'IBPT API '.($r['Versao'] ?? '').' ('.(strlen($codigo) === 9 ? 'NBS' : 'LC 116').' '.$codigo.', '.$uf.')'];
    }

    /** Tabela importada primeiro; sem ela, API De Olho no Imposto (token/CNPJ do .env). */
    public function calcular(?string $nbs, ?string $codigoTribNacional, ?string $uf, string $competencia): ?array
    {
        return $this->percentuais($nbs, $codigoTribNacional, $competencia)
            ?? $this->percentuaisApi($nbs, $codigoTribNacional, $uf, $competencia);
    }

    /**
     * Consulta a API do IBPT (GET /api/v1/servicos). A API só devolve a vigência atual: competência fora dela retorna null.
     * Resultado em cache até o fim da vigência; falha de rede ou token inválido retorna null, sem presumir percentuais.
     */
    public function percentuaisApi(?string $nbs, ?string $codigoTribNacional, ?string $uf, string $competencia): ?array
    {
        $cfg = config('services.ibpt');
        $uf = strtoupper(trim((string) $uf));
        if (blank($cfg['token'] ?? null) || ! preg_match('/^\d{14}$/D', (string) ($cfg['cnpj'] ?? ''))
            || ! preg_match('/^[A-Z]{2}$/D', $uf) || ! preg_match('/^\d{4}-(0[1-9]|1[0-2])(-(0[1-9]|[12]\d|3[01]))?$/D', $competencia)) {
            return null;
        }
        $data = CarbonImmutable::parse(strlen($competencia) === 7 ? $competencia.'-01' : $competencia)->toDateString();
        foreach ($this->codigosApi($nbs, $codigoTribNacional) as $codigo) {
            if (Cache::has('ibpt:api:falha:'.$uf.':'.$codigo)) {
                continue; // API indisponível há instantes: não travar cada tela/nota com novo timeout
            }
            $fimGuardado = \DateTimeImmutable::createFromFormat('!d/m/Y', (string) (Cache::get('ibpt:api:'.$uf.':'.$codigo)['VigenciaFim'] ?? ''));
            if ($fimGuardado && $fimGuardado->format('Y-m-d') < now()->toDateString() && Cache::add('ibpt:api:vencida:'.$uf.':'.$codigo, 1, now()->addMinutes(30))) {
                Cache::forget('ibpt:api:'.$uf.':'.$codigo); // Tabela guardada venceu: procura a nova a cada 30 minutos.
            }
            $r = Cache::remember('ibpt:api:'.$uf.':'.$codigo, now()->addHours(12), function () use ($cfg, $uf, $codigo) {
                try {
                    $resp = Http::acceptJson()->timeout(8)->get(rtrim($cfg['url'], '/').'/api/v1/servicos', [
                        'token' => $cfg['token'], 'cnpj' => $cfg['cnpj'], 'codigo' => $codigo, 'uf' => $uf,
                        'descricao' => 'Servico', 'unidadeMedida' => 'UN', 'valor' => 100,
                    ]);
                } catch (\Throwable) {
                    return false;
                }
                $j = $resp->json();

                return $resp->successful() && is_array($j) && isset($j['Nacional'], $j['Estadual'], $j['Municipal']) ? $j : false;
            });
            if (! $r) {
                Cache::forget('ibpt:api:'.$uf.':'.$codigo);
                Cache::put('ibpt:api:falha:'.$uf.':'.$codigo, 1, now()->addMinutes(5));

                continue;
            }
            try {
                $ini = $this->data((string) ($r['VigenciaInicio'] ?? ''));
                $fim = $this->data((string) ($r['VigenciaFim'] ?? ''));
            } catch (InvalidArgumentException) {
                continue;
            }
            $this->guardarUltima($r, $codigo, $uf, $fim);
            if ($data < $ini || $data > $fim) {
                continue;
            }

            return $this->formatarApi($r, $codigo, $uf);
        }

        return null;
    }

    /** UF pelos 2 primeiros dígitos do código IBGE do município (cadastros sem UF). */
    public static function ufPorIbge(?string $codigoMunicipio): ?string
    {
        $mapa = ['11' => 'RO', '12' => 'AC', '13' => 'AM', '14' => 'RR', '15' => 'PA', '16' => 'AP', '17' => 'TO', '21' => 'MA', '22' => 'PI',
            '23' => 'CE', '24' => 'RN', '25' => 'PB', '26' => 'PE', '27' => 'AL', '28' => 'SE', '29' => 'BA', '31' => 'MG', '32' => 'ES',
            '33' => 'RJ', '35' => 'SP', '41' => 'PR', '42' => 'SC', '43' => 'RS', '50' => 'MS', '51' => 'MT', '52' => 'GO', '53' => 'DF'];

        return $mapa[substr(preg_replace('/\D/', '', (string) $codigoMunicipio), 0, 2)] ?? null;
    }

    private function data(string $d): string
    {
        if (! preg_match('#^(\d{2})/(\d{2})/(\d{4})$#D', trim($d), $m) || ! checkdate((int) $m[2], (int) $m[1], (int) $m[3])) {
            throw new InvalidArgumentException('Data de vigência inválida: '.$d);
        }

        return $m[3].'-'.$m[2].'-'.$m[1];
    }

    private function percentual(string $v): string
    {
        $v = str_replace(',', '.', trim($v));
        if (! is_numeric($v) || (float) $v < 0 || (float) $v > 100) {
            throw new InvalidArgumentException('Percentual IBPT inválido: '.$v);
        }

        return number_format((float) $v, 2, '.', '');
    }
}
