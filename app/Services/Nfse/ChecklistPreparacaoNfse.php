<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\PerfilTributario;
use App\Models\Nfse\Servico;
use App\Rules\CnpjOuCpfValido;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ChecklistPreparacaoNfse
{
    private const SEM_SERVICO = 'Cadastre pelo menos um serviço ativo.';

    public function etapas(int $empresaId, string $competencia): array
    {
        $empresa = app(PreparacaoNfse::class)->empresa($empresaId);
        $cfg = Configuracao::daEmpresa($empresa)->first();
        $perfis = app(PerfisTributariosNfse::class);
        $geral = PerfilTributario::daEmpresa($empresa)->where('escopo', 'empresa')->whereNull('servico_id')
            ->where('vigencia', '<=', $competencia)->latest('vigencia')->first();
        $cadastro = [];
        $documento = preg_replace('/\D/', '', (string) $empresa->cnpj);
        if (Validator::make(['documento' => $documento], ['documento' => ['required', 'digits:14', new CnpjOuCpfValido]])->fails()) {
            $cadastro[] = 'Informe um CNPJ válido.';
        }
        if (blank($empresa->razao_social ?: $empresa->nome)) {
            $cadastro[] = 'Informe a identificação da empresa.';
        }
        if ($perfis->municipioEmitente($empresa) === null) {
            $cadastro[] = 'Informe o município IBGE do prestador.';
        }

        if (! $cfg?->habilitado_preparo) {
            $cadastro[] = 'Habilite a emissão de NFS-e.';
        }

        $perfil = $this->pendenciasPerfil($geral, $cfg);
        $servicos = $this->pendenciasServicos($empresa, $geral, $competencia, $perfis);
        $etapaServicos = $this->etapa('Serviços', route('nfse.central', ['aba' => 'servicos']), $servicos);
        $etapaServicos[4] = $this->situacaoDispensa($cfg, $servicos);
        if ($etapaServicos[4]['dispensada']) {
            $etapaServicos[1] = true;
        }
        $ibpt = app(TabelaIbptNfse::class);
        $etapaServicos[4]['aviso'] = Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('id')->get(['id', 'nbs', 'codigo_tributacao_nacional'])
            ->map(fn ($s) => TabelaIbptNfse::aviso($ibpt->paraServico($empresa, $s->nbs, $s->codigo_tributacao_nacional)))->filter()->first();

        $ficha = $cfg?->habilitado_preparo
            ? route('nfse.empresas', ['empresa' => $empresa->id])
            : route('empresas', ['empresa' => $empresa->id, 'aba' => 'nfse', 'ativar_nfse' => 1]);

        return [
            $this->etapa('Cadastro da empresa', $ficha, $cadastro),
            $this->etapa('Certificados e acessos', route('nfse.acessos'), app(ValidacaoPortalNfse::class)->pendenciasPreparacao($empresa->id)),
            $this->etapa('Configuração tributária da empresa', route('nfse.perfis-tributarios', [
                'configurar' => 1, 'empresa' => $empresa->id, 'mes' => substr($competencia, 0, 7),
            ]), $perfil),
            $etapaServicos,
        ];
    }

    private function etapa(string $rotulo, string $url, array $pendencias): array
    {
        return [$rotulo, $pendencias === [], $url, $pendencias, ['dispensavel' => false, 'dispensada' => false, 'assinatura' => null]];
    }

    /**
     * A empresa pode emitir com serviços ainda sem tributação: os tributos são informados em cada nota.
     * O escritório pode deixar essas pendências para depois; elas voltam quando a lista muda.
     * Sem nenhum serviço ativo não há como emitir, e a etapa não pode ser dispensada.
     */
    private function situacaoDispensa(?Configuracao $cfg, array $pendencias): array
    {
        $dispensavel = $cfg !== null && $pendencias !== [] && $pendencias !== [self::SEM_SERVICO];
        $assinatura = $dispensavel ? hash('sha256', json_encode(array_values($pendencias), JSON_THROW_ON_ERROR)) : null;
        $dispensa = $cfg?->checklist_dispensas['servicos'] ?? null;

        return ['dispensavel' => $dispensavel, 'assinatura' => $assinatura,
            'dispensada' => $dispensavel && is_array($dispensa) && hash_equals((string) ($dispensa['assinatura'] ?? ''), $assinatura),
            'em' => $dispensa['em'] ?? null];
    }

    /** Deixa para depois as pendências da etapa Serviços exatamente como o usuário as viu. */
    public function dispensarServicos(int $empresaId, string $competencia, string $assinatura): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        $empresa = app(PreparacaoNfse::class)->empresa($empresaId);
        DB::transaction(function () use ($empresa, $competencia, $assinatura) {
            $cfg = Configuracao::daEmpresa($empresa)->lockForUpdate()->first();
            $situacao = collect($this->etapas($empresa->id, $competencia))->firstWhere(0, 'Serviços')[4] ?? [];
            if (! $cfg || ! ($situacao['dispensavel'] ?? false) || ! hash_equals((string) $situacao['assinatura'], $assinatura)) {
                throw ValidationException::withMessages(['servicos' => 'As pendências dos serviços mudaram. Confira a lista antes de deixar para depois.']);
            }
            $cfg->checklist_dispensas = array_replace($cfg->checklist_dispensas ?? [],
                ['servicos' => ['assinatura' => $assinatura, 'usuario_id' => auth()->id(), 'em' => now()->toIso8601String()]]);
            $cfg->save();
            app(HistoricoNfse::class)->registrar($empresa, 'dispensar_pendencias_servicos', 'nfse_configuracao', $cfg->id, ['competencia' => $competencia]);
        });
    }

    public function retomarServicos(int $empresaId): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        $empresa = app(PreparacaoNfse::class)->empresa($empresaId);
        DB::transaction(function () use ($empresa) {
            $cfg = Configuracao::daEmpresa($empresa)->lockForUpdate()->first();
            if (! isset($cfg?->checklist_dispensas['servicos'])) {
                return;
            }
            $dispensas = $cfg->checklist_dispensas;
            unset($dispensas['servicos']);
            $cfg->checklist_dispensas = $dispensas ?: null;
            $cfg->save();
            app(HistoricoNfse::class)->registrar($empresa, 'retomar_pendencias_servicos', 'nfse_configuracao', $cfg->id);
        });
    }

    public function pendenciasPerfil(?PerfilTributario $perfil, ?Configuracao $cfg): array
    {
        if (! $perfil) {
            return ['Cadastre o perfil tributário vigente na competência.'];
        }
        $dados = $perfil->dados ?? [];
        $erros = [];
        if (! in_array($dados['regime'] ?? null, ['mei', 'simples_nacional', 'normal'], true)
            || ($dados['regime'] ?? null) !== $cfg?->regime_tributario) {
            $erros[] = 'Revise e confirme o regime no perfil tributário da empresa.';
        }
        if (($dados['regime'] ?? null) === 'simples_nacional' && ! in_array((string) ($dados['regApTribSN'] ?? ''), ['1', '2', '3'], true)) {
            $erros[] = 'Defina a apuração pelo Simples Nacional.';
        }
        if (! in_array($dados['regime_especial'] ?? null, ['nao', 'sim'], true)
            || (($dados['regime_especial'] ?? null) === 'sim' && ! in_array((string) ($dados['regime_especial_codigo'] ?? ''), ['1', '2', '3', '4', '5', '6'], true))) {
            $erros[] = 'Defina o regime especial e seu código, quando aplicável.';
        }

        return $erros;
    }

    private function pendenciasServicos(Empresa $empresa, ?PerfilTributario $geral, string $competencia, PerfisTributariosNfse $perfis): array
    {
        $servicos = Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('id')->get();
        if ($servicos->isEmpty()) {
            return [self::SEM_SERVICO];
        }
        $catalogo = app(CatalogoServicosNfse::class);
        $especificos = PerfilTributario::daEmpresa($empresa)->whereIn('servico_id', $servicos->modelKeys())
            ->where('vigencia', '<=', $competencia)->orderByDesc('vigencia')->orderByDesc('id')->get()
            ->filter(fn ($p) => $p->escopo === 'servico:'.$p->servico_id)->groupBy('servico_id');
        $pendencias = [];
        foreach ($servicos as $servico) {
            $erros = [];
            $codigo = (string) $servico->codigo_tributacao_nacional;
            if (blank($servico->codigo) || blank($servico->nome) || blank($servico->descricao)) {
                $erros[] = 'complete a identificação e descrição';
            }
            if ($catalogo->descricao('nacional', $codigo) === null) {
                $erros[] = 'código nacional inválido';
            } elseif (filled($servico->codigo_tributacao_municipal) && ! collect(app(CatalogoMunicipalNfse::class)->consultar($empresa->id, $codigo))->contains('municipal', $servico->codigo_tributacao_municipal)) {
                $erros[] = 'código municipal incompatível';
            }
            if (filled($servico->nbs) && $catalogo->descricao('nbs', (string) $servico->nbs) === null) {
                $erros[] = 'NBS inválida';
            }
            $dados = ($especificos->get($servico->id)?->first() ?? $geral)?->dados ?? [];
            if (! isset($dados['iss'])) {
                $erros[] = 'cadastre a tributação do serviço ou os padrões da empresa';
            } else {
                // Valores de retenção pertencem à nota, não ao cadastro do serviço.
                foreach (PerfisTributariosNfse::RETENCOES as $campo) {
                    if (! in_array($dados['retencoes'][$campo] ?? null, ['sim', 'nao'], true)) {
                        $erros[] = 'defina a retenção de '.strtoupper($campo);
                    }
                }
                $tributacao = $perfis->dadosParaNota($empresa, $servico->id, $competencia);
                try {
                    app(NotaPortalNfse::class)->validarTributacao($tributacao, true);
                } catch (ValidationException $e) {
                    $mensagens = $e->errors();
                    $percentuais = ['percentual_federal', 'percentual_estadual', 'percentual_municipal'];
                    if (array_filter($percentuais, fn ($campo) => blank($tributacao[$campo] ?? null))) {
                        $mensagens = array_diff_key($mensagens, array_flip($percentuais));
                        $mensagens[] = [app(TabelaIbptNfse::class)->motivoIndisponivel($empresa, $servico->nbs, $codigo)];
                    }
                    $erros = array_merge($erros, array_merge([], ...array_values($mensagens)));
                }
                try {
                    $perfis->validarContextoPortal($empresa, $servico->id, $competencia, $tributacao);
                } catch (ValidationException $e) {
                    $contexto = array_diff_key($e->errors(), array_flip(['irrf', 'inss', 'csll', 'pis_cofins_retencao']));
                    $erros = array_merge($erros, array_merge([], ...array_values($contexto)));
                }
                if (($dados['deducoes_beneficios'] ?? null) !== 'nao') {
                    $erros[] = 'deduções ou benefícios exigem revisão para emissão automatizada';
                }
                if (($tributacao['ibscbs'] ?? null) === '1') {
                    $mes = substr($competencia, 0, 7);
                    $classificacoes = app(CatalogoTributarioNfse::class);
                    $versao = $classificacoes->atual();
                    if (! $versao || ! $classificacoes->consulta((int) $versao->id, $mes)->where('cst', $tributacao['cst'] ?? '')->where('cclass_trib', $tributacao['cclass_trib'] ?? '')->exists()) {
                        $erros[] = 'confira CST/cClassTrib no catálogo vigente';
                    }
                    $indicadores = app(CatalogoIndicadoresNfse::class);
                    $versao = $indicadores->atual();
                    if (! $versao || ! $indicadores->consulta((int) $versao->id, $mes)->where('codigo', $tributacao['ind_op'] ?? '')->exists()) {
                        $erros[] = 'confira cIndOp no catálogo vigente';
                    }
                }
            }
            if ($erros) {
                $pendencias[] = $servico->codigo.' - '.$servico->nome.': '.implode('; ', array_unique($erros));
            }
        }

        return $pendencias;
    }
}
