<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\Atividade;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\Nfse\PerfilTributario;
use App\Models\Nfse\Servico;
use App\Rules\MunicipioIbge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Configuração declarada pelo responsável fiscal, não motor de cálculo ou enquadramento. */
class PerfisTributariosNfse
{
    // Dados do prestador não devem ser substituídos pelo perfil de um serviço.
    public const CAMPOS_EMPRESA = ['regime', 'regApTribSN', 'regime_especial', 'regime_especial_codigo'];

    public const REGIMES_ESPECIAIS = [
        '0' => 'Nenhum', '1' => 'Ato cooperado', '2' => 'Estimativa',
        '3' => 'Microempresa municipal', '4' => 'Notário ou registrador',
        '5' => 'Profissional autônomo', '6' => 'Sociedade de profissionais',
    ];

    public const RETENCOES = ['irrf', 'pis', 'cofins', 'csll', 'inss'];

    /** Códigos oficiais de regApTribSN (TSRegimeApuracaoSimpNac). */
    public const REGIMES_APURACAO_SN = [
        '1' => 'Tributos federais e municipal pelo Simples Nacional',
        '2' => 'Tributos federais pelo Simples Nacional e ISS pelo município',
        '3' => 'Tributos federais e municipal fora do Simples Nacional',
    ];

    public function __construct(private AcessoEmissaoNfse $acessos) {}

    public function regimeCadastral(Empresa $empresa): ?string
    {
        return match (Str::lower(trim((string) $empresa->enquadramento_cadastral))) {
            'mei' => 'mei',
            'simples nacional' => 'simples_nacional',
            'regime normal' => 'normal',
            default => null,
        };
    }

    public function sincronizarRegimeVigente(Empresa $empresa, PerfilTributario $perfil): void
    {
        if (! app(SituacaoOnboardingFiscalNfse::class)->perfilEmpresa($empresa)?->is($perfil)) {
            return;
        }

        $cfg = Configuracao::daEmpresa($empresa)->first();
        if ($cfg?->regime_tributario !== $perfil->dados['regime']) {
            app(PreparacaoNfse::class)->salvarEmissao($empresa->id, [
                'regime_tributario' => $perfil->dados['regime'],
                'habilitado_preparo' => (bool) $cfg?->habilitado_preparo,
            ]);
        }
    }

    public function cadastrar(int $empresaId, ?int $servicoId, string $vigencia, array $dados, ?int $versaoRevisada = null, ?int $versaoIndopRevisada = null, bool $separarEscopos = false, bool $somenteEmpresa = false, ?int $editarId = null, ?string $revisaoOriginal = null): PerfilTributario
    {
        $empresa = $this->acessos->empresaIndividual($empresaId);
        $somenteEmpresa = $separarEscopos && $somenteEmpresa && $servicoId === null;
        Validator::make(['vigencia' => $vigencia], ['vigencia' => ['required', 'date_format:Y-m', 'regex:/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D']])->validate();
        if ($separarEscopos && $servicoId !== null) {
            $geral = $this->perfilEmpresa($empresa, $vigencia.'-01');
            if (! $geral) {
                $this->falhar('Cadastre primeiro o perfil tributário da empresa com vigência aplicável ao serviço.');
            }
            $dados = array_replace(array_diff_key($dados, array_flip(self::CAMPOS_EMPRESA)), array_intersect_key($geral->dados, array_flip(self::CAMPOS_EMPRESA)));
        }
        if (! $somenteEmpresa && blank($dados['municipio_prestacao'] ?? null)) {
            $dados['municipio_prestacao'] = $this->municipioEmitente($empresa);
        }
        $regras = [
            'vigencia' => ['required', 'date_format:Y-m', 'regex:/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D'],
            'regime' => 'required|in:mei,simples_nacional,normal',
            'regApTribSN' => 'nullable|required_if:regime,simples_nacional|prohibited_unless:regime,simples_nacional|in:1,2,3',
            'municipio_prestacao' => ['required', 'string', new MunicipioIbge()],
            'iss' => 'required|in:tributado,imune,isento,nao_incidente,exportacao,suspenso,outro',
            'iss_retido' => 'required|in:nao,tomador,intermediario,indefinido',
            'aliquota_iss' => $this->percentual(false),
            'regime_especial' => 'required|in:nao,sim,indefinido',
            'deducoes_beneficios' => 'required|in:nao,sim,indefinido',
            'regime_especial_codigo' => 'nullable|in:1,2,3,4,5,6'.($separarEscopos ? '|required_if:regime_especial,sim' : ''),
            'pis_cofins_situacao' => 'nullable|in:01,02,04,05,06,07,08,09,49',
            'aliquota_pis' => $this->percentual(false),
            'aliquota_cofins' => $this->percentual(false),
            'retencoes' => 'required|array:'.implode(',', self::RETENCOES),
            'retencoes.*' => 'required|in:nao,sim,indefinido',
            'ibscbs' => 'required|in:dispensado,exigido,indefinido',
            'cst' => 'nullable|string|digits:3|required_if:ibscbs,exigido',
            'cclass_trib' => 'nullable|string|digits:6|required_if:ibscbs,exigido',
            'ind_op' => 'nullable|string|digits:6',
            // Legado: os percentuais aproximados agora vêm do IBPT na geração de cada nota.
            'percentuais_tributos' => 'nullable|array:pTotTribFed,pTotTribEst,pTotTribMun',
            'percentuais_tributos.pTotTribFed' => $this->percentual(false),
            'percentuais_tributos.pTotTribEst' => $this->percentual(false),
            'percentuais_tributos.pTotTribMun' => $this->percentual(false),
            'fundamento' => ($separarEscopos ? 'nullable' : 'required').'|string|max:2000',
        ];
        if ($somenteEmpresa) {
            $regras = array_intersect_key($regras, array_flip([...self::CAMPOS_EMPRESA, 'vigencia', 'fundamento']));
        }
        $rotulos = [
            'vigencia' => 'vigência', 'regime' => 'regime tributário', 'regApTribSN' => 'regime de apuração do Simples Nacional',
            'municipio_prestacao' => 'município da prestação', 'iss' => 'tributação do ISSQN', 'iss_retido' => 'retenção do ISS',
            'aliquota_iss' => 'alíquota do ISS', 'regime_especial' => 'regime especial', 'regime_especial_codigo' => 'código do regime especial',
            'deducoes_beneficios' => 'deduções ou benefícios', 'pis_cofins_situacao' => 'CST do PIS/COFINS',
            'aliquota_pis' => 'alíquota do PIS', 'aliquota_cofins' => 'alíquota da COFINS',
            'ibscbs' => 'preenchimento do IBS/CBS', 'cst' => 'CST do IBS/CBS', 'cclass_trib' => 'classificação tributária (cClassTrib)',
            'ind_op' => 'indicador da operação (cIndOp)', 'fundamento' => 'orientações fiscais',
            'percentuais_tributos.pTotTribFed' => 'percentual aproximado federal',
            'percentuais_tributos.pTotTribEst' => 'percentual aproximado estadual',
            'percentuais_tributos.pTotTribMun' => 'percentual aproximado municipal',
        ];
        foreach (self::RETENCOES as $campo) {
            $rotulos['retencoes.'.$campo] = 'retenção de '.strtoupper($campo);
        }
        $v = Validator::make([...$dados, 'vigencia' => $vigencia], $regras, [
            'required' => 'Informe :attribute.', 'required_if' => 'Informe :attribute.',
            'in' => 'Selecione uma opção válida para :attribute.',
            'regex' => 'Confira o formato de :attribute.',
            'max.numeric' => 'O valor de :attribute não pode superar :max.',
        ], $rotulos)->validate();
        $v['fundamento'] = $v['fundamento'] ?? '';
        foreach ($somenteEmpresa ? [] : self::RETENCOES as $campo) {
            if (! array_key_exists($campo, $v['retencoes'])) {
                $this->falhar('Informe a situação de todas as retenções federais.');
            }
        }
        if (($v['regime_especial'] ?? null) !== 'sim') {
            $v['regime_especial_codigo'] = null;
        }
        $v['cst'] = $v['cst'] ?? null;
        $v['cclass_trib'] = $v['cclass_trib'] ?? null;
        $v['ind_op'] = $v['ind_op'] ?? null;
        if (($v['cst'] === null) !== ($v['cclass_trib'] === null)
            || ($v['cst'] !== null && substr((string) $v['cclass_trib'], 0, 3) !== (string) $v['cst'])) {
            $this->falhar('Informe CST e cClassTrib coerentes. A conferência na tabela oficial ainda é necessária.');
        }

        return DB::transaction(function () use ($empresa, $servicoId, $v, $versaoRevisada, $versaoIndopRevisada, $editarId, $revisaoOriginal) {
            $empresa = Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
                ->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            if ($servicoId !== null) {
                Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($servicoId);
            }
            $escopo = $servicoId === null ? 'empresa' : 'servico:'.$servicoId;
            $data = $v['vigencia'].'-01';
            $existente = PerfilTributario::daEmpresa($empresa)->where('escopo', $escopo)->where('vigencia', $data)->lockForUpdate()->first();
            if ($editarId !== null) {
                abort_unless($existente && (int) $existente->id === $editarId, 404);
                if ($v['vigencia'] !== now()->format('Y-m')) {
                    $this->falhar('Somente o perfil do mês atual pode ser editado. Para outra competência, registre uma nova vigência.');
                }
                if (! $revisaoOriginal || ! hash_equals($this->assinaturaEdicao($existente), $revisaoOriginal)) {
                    $this->falhar('O perfil foi alterado por outro usuário. Abra novamente antes de salvar.');
                }
                if (Lote::daEmpresa($empresa)->where('status', 'emitindo')->exists()
                    || Nota::daEmpresa($empresa)->whereIn('portal->estado', ['salvando', 'emitindo'])->exists()) {
                    $this->falhar('Há notas em processamento. Aguarde a conclusão antes de alterar a tributação.');
                }
            } elseif ($existente) {
                $this->falhar('Já existe um perfil para este mês e aplicação. Volte ao histórico e clique em Editar perfil do mês.');
            }
            $catalogo = app(CatalogoTributarioNfse::class);
            $versao = $catalogo->atual();
            if ($versaoRevisada !== null && $versaoRevisada !== (int) ($versao?->id ?? 0)) {
                $this->falhar('A versão do catálogo mudou. Atualize a seleção e confira novamente.');
            }
            $classificacao = null;
            if ($v['cclass_trib'] !== null && $versao) {
                $classificacao = $catalogo->consulta((int) $versao->id, $v['vigencia'])
                    ->where('cst', $v['cst'])->where('cclass_trib', $v['cclass_trib'])->first();
                if (! $classificacao) {
                    $this->falhar('CST/cClassTrib não localizado como permitido para NFS-e e vigente durante todo o mês no catálogo carregado.');
                }
            }
            $indop = app(CatalogoIndicadoresNfse::class);
            $versaoIndop = $indop->atual();
            if ($versaoIndopRevisada !== null && $versaoIndopRevisada !== (int) ($versaoIndop?->id ?? 0)) {
                $this->falhar('A edição de cIndOp mudou. Atualize a seleção e confira novamente.');
            }
            $indicador = null;
            if ($v['ind_op'] !== null && $versaoIndop) {
                $indicador = $indop->consulta((int) $versaoIndop->id, $v['vigencia'])->where('codigo', $v['ind_op'])->first();
                if (! $indicador) {
                    $this->falhar('Indicador de operação não localizado no catálogo aplicável à homologação e competência.');
                }
            }
            $perfil = $existente ?? new PerfilTributario;
            $antes = $existente?->only(['dados', 'classificacao_catalogo_id', 'indop_catalogo_id', 'usuario_id']);
            $perfil->fill([
                'indop_catalogo_id' => $indicador?->id,
                'classificacao_catalogo_id' => $classificacao?->id,
                'servico_id' => $servicoId, 'usuario_id' => auth()->id(), 'escopo' => $escopo, 'vigencia' => $data,
                'dados' => array_diff_key($v, ['vigencia' => true]),
            ]);
            $perfil->empresa_operadora_id = $empresa->empresa_operadora_id;
            $perfil->empresa_id = $empresa->id;
            $perfil->save();
            app(HistoricoNfse::class)->registrar($empresa, $editarId === null ? 'criar_perfil' : 'editar_perfil', 'perfil_tributario', $perfil->id, [
                'vigencia' => $data, 'escopo' => $escopo, 'dados' => $perfil->dados,
                ...($editarId !== null ? ['antes' => $antes, 'depois' => $perfil->only(['dados', 'classificacao_catalogo_id', 'indop_catalogo_id', 'usuario_id'])] : []),
            ]);

            return $perfil;
        });
    }

    public function assinaturaEdicao(PerfilTributario $perfil): string
    {
        return hash('sha256', json_encode($perfil->only(['id', 'dados', 'classificacao_catalogo_id', 'indop_catalogo_id', 'updated_at']), JSON_THROW_ON_ERROR));
    }

    private function perfilEmpresa(Empresa $empresa, string $data): ?PerfilTributario
    {
        return PerfilTributario::daEmpresa($empresa)->where('escopo', 'empresa')->whereNull('servico_id')
            ->where('vigencia', '<=', $data)->latest('vigencia')->first();
    }

    public function referenciasParaNota(Empresa $empresa, int $servicoId, string $competencia): array
    {
        [$geral, $servico] = $this->perfisAplicaveis($empresa, $servicoId, $competencia);

        $refs = ['empresa' => $geral?->id, 'servico' => $servico?->id];
        foreach (['empresa' => $geral, 'servico' => $servico] as $escopo => $perfil) {
            if ($perfil) {
                $revisao = Atividade::daEmpresa($empresa)->where('acao', 'editar_perfil')->where('entidade', 'perfil_tributario')
                    ->where('registro_id', $perfil->id)->max('id');
                if ($revisao !== null) {
                    $refs[$escopo.'_revisao'] = (int) $revisao;
                }
            }
        }
        return $refs;
    }

    public function municipioEmitente(Empresa $empresa): ?string
    {
        $municipios = app(MunicipiosIbge::class);
        $codigo = (string) ($empresa->codigo_municipio_ibge ?? '');
        if ($codigo !== '' && $municipios->rotulo($codigo) !== null) {
            return $codigo;
        }

        return $municipios->porNome((string) $empresa->municipio, (string) $empresa->uf);
    }

    /** Parâmetros declarados no perfil, não valores de retenção específicos de cada operação. */
    public const CAMPOS_PADRAO_NOTA = ['municipio_prestacao', 'regApTribSN', 'regime_especial', 'iss_retido', 'aliquota_iss',
        'ibscbs', 'cst', 'cclass_trib', 'ind_op', 'pis_cofins_situacao', 'aliquota_pis', 'aliquota_cofins',
        'percentual_federal', 'percentual_estadual', 'percentual_municipal'];

    public function completarTributacaoNota(Empresa $empresa, int $servicoId, string $competencia, array $tributacao, bool $recarregar = false): array
    {
        $padroes = $this->dadosParaNota($empresa, $servicoId, $competencia);
        // Sem perfil operacional completo, não apagar parâmetros individuais já declarados.
        if ($recarregar && isset($padroes['ibscbs'])) {
            $tributacao = array_diff_key($tributacao, array_flip(self::CAMPOS_PADRAO_NOTA));
        }
        foreach ($padroes as $campo => $valor) {
            if (in_array($campo, ['cst', 'cclass_trib', 'ind_op'], true) && ($tributacao['ibscbs'] ?? $padroes['ibscbs'] ?? null) !== '1') {
                continue;
            }
            if ($campo === 'cclass_trib' && filled($tributacao['cst'] ?? null) && substr((string) $valor, 0, 3) !== (string) $tributacao['cst']) {
                continue;
            }
            if ($campo === 'cst' && filled($tributacao['cclass_trib'] ?? null) && substr((string) $tributacao['cclass_trib'], 0, 3) !== (string) $valor) {
                continue;
            }
            if (blank($tributacao[$campo] ?? null)) {
                $tributacao[$campo] = $valor;
            }
        }

        return $tributacao;
    }

    public function completarMunicipioNota(Empresa $empresa, int $servicoId, string $competencia, array $tributacao): array
    {
        if (blank($tributacao['municipio_prestacao'] ?? null)) {
            $padroes = $this->dadosParaNota($empresa, $servicoId, $competencia);
            $municipio = $padroes['municipio_prestacao'] ?? $this->municipioEmitente($empresa);
            if ($municipio !== null) {
                $tributacao['municipio_prestacao'] = $municipio;
            }
        }

        return $tributacao;
    }

    /**
     * Resolve parâmetros declarados, sem presumir enquadramento nem calcular retenções.
     * O perfil específico substitui as regras do serviço, mas não o regime do prestador.
     */
    public function dadosParaNota(Empresa $empresa, int $servicoId, string $competencia): array
    {
        $empresa = app(PreparacaoNfse::class)->empresa($empresa->id);
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/D', $competencia)) {
            return [];
        }
        Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($servicoId);
        [$servico, $prestador, $operacional] = $this->perfilOperacional($empresa, $servicoId, $competencia);
        $municipio = filled($servico['municipio_prestacao'] ?? null)
            ? $servico['municipio_prestacao'] : $this->municipioEmitente($empresa);
        if (! $operacional) {
            return $municipio !== null ? ['municipio_prestacao' => $municipio] : [];
        }
        $ibscbs = self::ibscbs($servico);
        $regime = match ($prestador['regime_especial'] ?? null) {
            'nao' => '0', 'sim' => $prestador['regime_especial_codigo'] ?? null, default => null,
        };
        // IBPT vigente na emissão; se indisponível, mantém o valor legado do perfil (se houver).
        $servicoModelo = Servico::daEmpresa($empresa)->find($servicoId, ['nbs', 'codigo_tributacao_nacional']);
        $ibpt = app(TabelaIbptNfse::class)->paraServico($empresa, $servicoModelo?->nbs, $servicoModelo?->codigo_tributacao_nacional);
        $percentuais = $ibpt ?? $servico['percentuais_tributos'] ?? [];
        return array_filter([
            'municipio_prestacao' => $municipio,
            'regApTribSN' => ($prestador['regime'] ?? null) === 'simples_nacional' ? ($prestador['regApTribSN'] ?? null) : null,
            'regime_especial' => $regime,
            'iss_retido' => self::issRetido($servico),
            'aliquota_iss' => $servico['aliquota_iss'] ?? null,
            'ibscbs' => $ibscbs,
            'cst' => $ibscbs === '1' ? ($servico['cst'] ?? null) : null,
            'cclass_trib' => $ibscbs === '1' ? ($servico['cclass_trib'] ?? null) : null,
            'ind_op' => $ibscbs === '1' ? ($servico['ind_op'] ?? null) : null,
            'pis_cofins_situacao' => $servico['pis_cofins_situacao'] ?? null,
            'aliquota_pis' => $servico['aliquota_pis'] ?? null,
            'aliquota_cofins' => $servico['aliquota_cofins'] ?? null,
            'percentual_federal' => $percentuais['pTotTribFed'] ?? null,
            'percentual_estadual' => $percentuais['pTotTribEst'] ?? null,
            'percentual_municipal' => $percentuais['pTotTribMun'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Retenção do ISS e IBS/CBS declarados para o serviço na competência, para decidir se o endereço do tomador
     * é exigido (ExigenciaEnderecoTomadorNfse). Não depende de sessão: o chamador já conferiu que a empresa é do
     * escritório (Emissor Virtual). Sem perfil operacional completo, devolve vazio.
     *
     * @return array{iss_retido?: string, ibscbs?: string, ind_op?: string, indop_catalogo_id?: int}
     */
    public function parametrosEnderecoTomador(Empresa $empresa, int $servicoId, string $competencia): array
    {
        if (! preg_match('/^\d{4}-(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/D', $competencia)) {
            return [];
        }
        [$servico, , $operacional, $perfil] = $this->perfilOperacional($empresa, $servicoId, $competencia);
        if (! $operacional) {
            return [];
        }
        $ibscbs = self::ibscbs($servico);

        return array_filter([
            'iss_retido' => self::issRetido($servico),
            'ibscbs' => $ibscbs,
            'ind_op' => $ibscbs === '1' ? ($servico['ind_op'] ?? null) : null,
            'indop_catalogo_id' => $ibscbs === '1' && $perfil?->indop_catalogo_id ? (int) $perfil->indop_catalogo_id : null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Dados do serviço e do prestador vigentes na competência. Operacional quando os dois existem e o regime do
     * perfil bate com o da empresa; perfis antigos completos continuam valendo quando não há perfil geral.
     *
     * @return array{0: array, 1: array, 2: bool, 3: ?PerfilTributario}
     */
    private function perfilOperacional(Empresa $empresa, int $servicoId, string $competencia): array
    {
        [$geral, $especifico] = $this->perfisAplicaveis($empresa, $servicoId, $competencia);
        $servico = ($especifico ?? $geral)?->dados ?? [];
        $prestador = ($geral ?? $especifico)?->dados ?? [];
        $cfg = Configuracao::daEmpresa($empresa)->first();
        $operacional = $servico && $prestador && ! ($cfg?->regime_tributario && $cfg->regime_tributario !== ($prestador['regime'] ?? null));

        return [$servico, $prestador, $operacional, $especifico ?? $geral];
    }

    private static function ibscbs(array $servico): ?string
    {
        return match ($servico['ibscbs'] ?? null) {
            'exigido' => '1', 'dispensado' => '0', default => null,
        };
    }

    private static function issRetido(array $servico): ?string
    {
        return match ($servico['iss_retido'] ?? null) {
            'nao' => '0', 'tomador' => '2', 'intermediario' => '3', default => null,
        };
    }

    private function perfisAplicaveis(Empresa $empresa, int $servicoId, string $competencia): array
    {
        return [
            $this->perfilEmpresa($empresa, $competencia),
            PerfilTributario::daEmpresa($empresa)->where('escopo', 'servico:'.$servicoId)
                ->where('servico_id', $servicoId)->where('vigencia', '<=', $competencia)->latest('vigencia')->first(),
        ];
    }

    /** O robô atual não representa todos os tratamentos fiscais ou calcula retenções. */
    public function validarContextoPortal(Empresa $empresa, int $servicoId, string $competencia, array $tributacao): void
    {
        $empresa = app(PreparacaoNfse::class)->empresa($empresa->id);
        Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($servicoId);
        [$geral, $especifico] = $this->perfisAplicaveis($empresa, $servicoId, $competencia);
        $prestador = ($geral ?? $especifico)?->dados ?? [];
        $d = ($especifico ?? $geral)?->dados ?? [];
        $cfg = Configuracao::daEmpresa($empresa)->first();
        $erros = [];
        if (($tributacao['iss_retido'] ?? null) === '3') {
            $erros['iss_retido'] = 'Retenção pelo intermediário exige identificar o intermediário. Utilize a emissão manual no portal para esta operação.';
        }
        if ($prestador && $cfg?->regime_tributario && $cfg->regime_tributario !== ($prestador['regime'] ?? null)) {
            $erros['perfil_tributario'] = 'O regime do perfil diverge do cadastro da empresa. Revise o perfil tributário.';
        }
        if ($geral && ! $especifico && ! isset($d['iss'])) {
            $erros['perfil_tributario'] = 'Cadastre as regras tributárias deste serviço ou os padrões de serviços no perfil da empresa.';
        }
        if (isset($d['iss']) && $d['iss'] !== 'tributado') {
            $erros['perfil_tributario'] = 'O tratamento do ISS deste serviço exige conferência e emissão manual no portal. A automação ainda não representa este tratamento.';
        }
        if (isset($d['deducoes_beneficios']) && $d['deducoes_beneficios'] !== 'nao') {
            $erros['deducoes_beneficios'] = 'Deduções ou benefícios exigem revisão manual; o preenchimento automático do portal ainda não os contempla.';
        }
        foreach (['irrf' => ['irrf'], 'inss' => ['inss'], 'csll' => ['csll']] as $campo => $tipos) {
            foreach ($tipos as $tipo) {
                if (in_array($d['retencoes'][$tipo] ?? null, ['sim', 'indefinido'], true) && blank($tributacao[$campo] ?? null)) {
                    $erros[$campo] = 'Confira '.NotaPortalNfse::ROTULOS_TRIBUTARIOS[$campo].' para esta operação e informe o valor aplicável.';
                }
            }
        }
        if (in_array($d['retencoes']['pis'] ?? null, ['sim', 'indefinido'], true)
            || in_array($d['retencoes']['cofins'] ?? null, ['sim', 'indefinido'], true)
            || in_array($d['retencoes']['csll'] ?? null, ['sim', 'indefinido'], true)) {
            if (blank($tributacao['pis_cofins_retencao'] ?? null)) {
                $erros['pis_cofins_retencao'] = 'Confira a retenção de PIS/COFINS/CSLL para esta operação.';
            }
        }
        if ($cfg?->regime_tributario === 'simples_nacional' && blank($tributacao['regApTribSN'] ?? null)) {
            $erros['regApTribSN'] = 'Informe a apuração pelo Simples Nacional.';
        }
        if ($erros) {
            throw ValidationException::withMessages($erros);
        }
    }

    public function vigente(Empresa $empresa, Nota $nota): ?PerfilTributario
    {
        $empresa = $this->acessos->empresaIndividual($empresa->id);
        abort_unless((int) $nota->empresa_id === $empresa->id && (int) $nota->empresa_operadora_id === (int) $empresa->empresa_operadora_id, 403);
        $base = PerfilTributario::daEmpresa($empresa)->where('vigencia', '<=', $nota->competencia->toDateString());
        // Um perfil específico, mesmo incompleto/incompatível, nunca cai silenciosamente no geral.
        $perfil = (clone $base)->where('escopo', 'servico:'.$nota->servico_id)->where('servico_id', $nota->servico_id)->latest('vigencia')->first()
            ?? (clone $base)->where('escopo', 'empresa')->whereNull('servico_id')->latest('vigencia')->first();
        $geral = $this->perfilEmpresa($empresa, $nota->competencia->toDateString());
        if ($perfil && $geral) {
            // Combinação em memória; versões históricas permanecem imutáveis.
            $perfil->dados = array_replace($perfil->dados, array_intersect_key($geral->dados, array_flip(self::CAMPOS_EMPRESA)));
        }

        return $perfil;
    }

    public function conferirTributacaoDps(array $tributacao, array $fiscal): void
    {
        if ($tributacao === []) {
            return;
        }
        $permitidos = ['municipio_prestacao', 'regApTribSN', 'ibscbs', 'iss_retido', 'regime_especial', 'percentual_federal', 'percentual_estadual', 'percentual_municipal'];
        foreach ($tributacao as $campo => $valor) {
            if (filled($valor) && ! in_array($campo, $permitidos, true)) {
                $this->falhar('A tributação individual contém campos ainda não suportados pela DPS simplificada. Utilize o fluxo correspondente no portal.');
            }
        }
        if (($tributacao['ibscbs'] ?? null) !== '0' || ($tributacao['iss_retido'] ?? null) !== '0' || ($tributacao['regime_especial'] ?? null) !== '0') {
            $this->falhar('IBS/CBS, retenção ou regime especial fora do recorte da DPS simplificada.');
        }
        $esperado = [
            'municipio_prestacao' => $fiscal['municipio_prestacao'] ?? null,
            'regApTribSN' => $fiscal['regApTribSN'] ?? null,
            'percentual_federal' => $fiscal['percentuais_tributos']['pTotTribFed'] ?? null,
            'percentual_estadual' => $fiscal['percentuais_tributos']['pTotTribEst'] ?? null,
            'percentual_municipal' => $fiscal['percentuais_tributos']['pTotTribMun'] ?? null,
        ];
        foreach ($esperado as $campo => $valor) {
            if (($tributacao[$campo] ?? null) !== $valor) {
                $this->falhar('A tributação da nota diverge dos dados conferidos para a DPS. Revise antes de preparar.');
            }
        }
    }

    public function impedimentos(PerfilTributario $perfil, ?Configuracao $cfg): array
    {
        $d = $perfil->dados;
        $erros = [];
        if (! $cfg || $cfg->regime_tributario !== ($d['regime'] ?? null)) {
            $erros[] = 'Regime do perfil diverge da configuração da empresa.';
        }
        if (($d['iss'] ?? null) !== 'tributado' || ($d['iss_retido'] ?? null) !== 'nao'
            || ($d['regime_especial'] ?? null) !== 'nao' || ($d['deducoes_beneficios'] ?? null) !== 'nao'
            || filled($d['aliquota_iss'] ?? null)) {
            $erros[] = 'Tratamento do ISS fora do gerador simplificado (inclui alíquota explícita).';
        }
        foreach (self::RETENCOES as $campo) {
            if (($d['retencoes'][$campo] ?? null) !== 'nao') {
                $erros[] = 'Retenção federal exigida ou indefinida.';
                break;
            }
        }
        if (($d['ibscbs'] ?? null) !== 'dispensado' || filled($d['cst'] ?? null) || filled($d['cclass_trib'] ?? null) || filled($d['ind_op'] ?? null)) {
            $erros[] = 'IBS/CBS exige revisão ou leiaute ainda não implementado.';
        }

        return $erros;
    }

    public function sugestao(PerfilTributario $perfil): array
    {
        $d = $perfil->dados;

        $percentuais = (array) ($d['percentuais_tributos'] ?? []);
        $completo = count(array_filter($percentuais, fn ($v) => $v !== '' && $v !== null)) === 3;
        if (! $completo) {
            $empresa = Empresa::query()->find($perfil->empresa_id);
            $servico = $perfil->servico_id ? Servico::query()->find($perfil->servico_id, ['nbs', 'codigo_tributacao_nacional']) : null;
            $ibpt = $empresa && $servico ? app(TabelaIbptNfse::class)->paraServico($empresa, $servico->nbs, $servico->codigo_tributacao_nacional) : null;
            $percentuais = $ibpt ? array_intersect_key($ibpt, array_flip(['pTotTribFed', 'pTotTribEst', 'pTotTribMun'])) : ['pTotTribFed' => '', 'pTotTribEst' => '', 'pTotTribMun' => ''];
        }

        return [
            'municipio_prestacao' => (string) ($d['municipio_prestacao'] ?? ''),
            'regApTribSN' => isset($d['regApTribSN']) ? (string) $d['regApTribSN'] : null,
            'percentuais_tributos' => $percentuais,
            'escopo_confirmado' => false, 'ibscbs_nao_exigido' => false,
        ];
    }

    public function conferir(PerfilTributario $perfil, Configuracao $cfg, array $fiscal): void
    {
        $erros = $this->impedimentos($perfil, $cfg);
        if ($erros !== []) {
            $this->falhar(implode(' ', $erros));
        }
        $esperado = $this->sugestao($perfil);
        foreach (['municipio_prestacao', 'regApTribSN', 'percentuais_tributos'] as $campo) {
            $a = $esperado[$campo];
            $b = $fiscal[$campo] ?? null;
            if (is_array($a) && is_array($b)) {
                ksort($a);
                ksort($b);
            }
            if ($a !== $b) {
                $this->falhar('Os dados fiscais divergem do perfil vigente. Revise a configuração antes de preparar.');
            }
        }
    }

    private function percentual(bool $obrigatorio): array
    {
        return [$obrigatorio ? 'required' : 'nullable', 'string', 'regex:/^(?:0|[1-9]\d{0,2})\.\d{2}$/D', 'numeric', 'max:100'];
    }

    private function falhar(string $mensagem): never
    {
        throw ValidationException::withMessages(['perfil_tributario' => $mensagem]);
    }
}
