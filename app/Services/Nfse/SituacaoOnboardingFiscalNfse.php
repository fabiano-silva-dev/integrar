<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\PerfilTributario;
use App\Models\Nfse\Servico;
use Illuminate\Support\Collection;

class SituacaoOnboardingFiscalNfse
{
    public function perfilEmpresa(Empresa $empresa): ?PerfilTributario
    {
        return PerfilTributario::daEmpresa($empresa)->where('escopo', 'empresa')->whereNull('servico_id')
            ->where('vigencia', '<=', now()->startOfMonth()->toDateString())->latest('vigencia')->first();
    }

    public function perfilPronto(Empresa $empresa): bool
    {
        return app(ChecklistPreparacaoNfse::class)->pendenciasPerfil($this->perfilEmpresa($empresa),
            Configuracao::daEmpresa($empresa)->first()) === [];
    }

    /** Uma configuração declarada não equivale à homologação ou à aptidão para emissão automática. */
    public function servicosPendentes(Empresa $empresa): Collection
    {
        $geral = $this->perfilEmpresa($empresa);
        $servicos = Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get();
        $perfis = PerfilTributario::daEmpresa($empresa)->whereIn('servico_id', $servicos->modelKeys())
            ->where('vigencia', '<=', now()->startOfMonth()->toDateString())->latest('vigencia')->get()
            ->filter(fn ($p) => $p->escopo === 'servico:'.$p->servico_id)->unique('servico_id')->keyBy('servico_id');

        return $servicos->filter(fn ($s) => ! $this->regrasDefinidas(($perfis->get($s->id) ?? $geral)?->dados ?? []))->values();
    }

    public function regrasDefinidas(array $dados): bool
    {
        if (! in_array($dados['iss'] ?? null, ['tributado','imune','isento','nao_incidente','exportacao','suspenso','outro'], true)
            || ! in_array($dados['iss_retido'] ?? null, ['nao','tomador','intermediario'], true)
            || ! in_array($dados['deducoes_beneficios'] ?? null, ['nao','sim'], true)
            || ! in_array($dados['ibscbs'] ?? null, ['dispensado','exigido'], true)) {
            return false;
        }
        foreach (PerfisTributariosNfse::RETENCOES as $campo) {
            if (! in_array($dados['retencoes'][$campo] ?? null, ['sim','nao'], true)) {
                return false;
            }
        }
        foreach (['pTotTribFed','pTotTribEst','pTotTribMun'] as $campo) {
            if (! isset($dados['percentuais_tributos'][$campo]) || ! is_numeric($dados['percentuais_tributos'][$campo])) {
                return false;
            }
        }
        if ($dados['ibscbs'] === 'exigido') {
            $mes = now()->format('Y-m');
            $catalogo = app(CatalogoTributarioNfse::class);
            $versao = $catalogo->atual();
            $indicadores = app(CatalogoIndicadoresNfse::class);
            $edicao = $indicadores->atual();
            return $versao && $edicao
                && $catalogo->consulta((int) $versao->id, $mes)->where('cst', $dados['cst'] ?? '')->where('cclass_trib', $dados['cclass_trib'] ?? '')->exists()
                && $indicadores->consulta((int) $edicao->id, $mes)->where('codigo', $dados['ind_op'] ?? '')->exists();
        }

        return true;
    }
}
