<?php

namespace App\Services\Nfse;

use App\Models\Nfse\PerfilTributario;
use App\Models\Nfse\Servico;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class GestaoPerfisNfse
{
    public function previa(int $origemEmpresa, int $origemId, int $destinoEmpresa, ?int $destinoServico, string $vigencia, string $acao, ?int $baseId): array
    {
        abort_unless(app(PreparacaoNfse::class)->podeGerenciarPerfis(), 403);
        $acessos = app(AcessoEmissaoNfse::class);
        $origem = $acessos->empresaIndividual($origemEmpresa, true);
        $destino = $acessos->empresaIndividual($destinoEmpresa, true);
        abort_unless((int) $origem->empresa_operadora_id === (int) $destino->empresa_operadora_id, 403);
        Validator::make(compact('vigencia', 'acao'), ['vigencia' => 'required|date_format:Y-m', 'acao' => 'required|in:copiar,duplicar,mesclar'])->validate();
        $perfil = PerfilTributario::daEmpresa($origem)->findOrFail($origemId);
        if ($destinoServico !== null) {
            Servico::daEmpresa($destino)->where('ativo', true)->findOrFail($destinoServico);
        }
        abort_unless(($perfil->servico_id === null) === ($destinoServico === null), 422, 'Mantenha o escopo da empresa ou selecione o serviço de destino.');
        if ($acao === 'duplicar') {
            abort_unless($origem->id === $destino->id && $perfil->servico_id === $destinoServico, 422);
        }
        $base = $acao === 'mesclar' ? PerfilTributario::daEmpresa($destino)->findOrFail($baseId) : null;
        if ($base) {
            abort_unless($base->servico_id === $destinoServico, 422, 'O perfil base deve pertencer ao serviço de destino.');
        }
        $antes = $base?->dados ?? [];
        $depois = array_replace_recursive($antes, $perfil->dados);
        if ($destinoServico !== null) {
            $geral = PerfilTributario::daEmpresa($destino)->where('escopo', 'empresa')->whereNull('servico_id')->where('vigencia', '<=', $vigencia.'-01')->latest('vigencia')->first();
            abort_unless($geral, 422, 'Cadastre primeiro o perfil da empresa de destino nesta vigência.');
            $depois = array_replace(array_diff_key($depois, array_flip(PerfisTributariosNfse::CAMPOS_EMPRESA)), array_intersect_key($geral->dados, array_flip(PerfisTributariosNfse::CAMPOS_EMPRESA)));
        }

        $escopo = $destinoServico === null ? 'empresa' : 'servico:'.$destinoServico;
        abort_if(PerfilTributario::daEmpresa($destino)->where('escopo', $escopo)->where('vigencia', $vigencia.'-01')->exists(), 422, 'Já existe versão nesta vigência e escopo. Escolha outra competência.');
        $vinculos = $base ? \App\Models\Nfse\Nota::daEmpresa($destino)->where(function ($q) use ($base) {
            $q->where('snapshot->perfis_tributarios->empresa', $base->id)
                ->orWhere('snapshot->perfis_tributarios->servico', $base->id);
        })->count() : 0;

        return ['origem_empresa' => $origem->id, 'origem_id' => $perfil->id, 'destino_empresa' => $destino->id,
            'destino_servico' => $destinoServico, 'vigencia' => $vigencia, 'acao' => $acao, 'base_id' => $base?->id,
            'antes' => $antes, 'depois' => $depois, 'notas_historicas' => $vinculos,
            'origem_catalogo' => $perfil->classificacao_catalogo_id, 'origem_indop' => $perfil->indop_catalogo_id];
    }

    public function executar(array $previa, string $hash): PerfilTributario
    {
        abort_unless(app(PreparacaoNfse::class)->podeGerenciarPerfis(), 403);

        return DB::transaction(function () use ($previa, $hash) {
            $ids = array_unique([$previa['origem_empresa'], $previa['destino_empresa']]);
            sort($ids);
            foreach ($ids as $id) {
                app(AcessoEmissaoNfse::class)->empresaIndividual($id, true)->newQuery()->whereKey($id)->lockForUpdate()->firstOrFail();
            }
            $atual = $this->previa($previa['origem_empresa'], $previa['origem_id'], $previa['destino_empresa'], $previa['destino_servico'], $previa['vigencia'], $previa['acao'], $previa['base_id']);
            abort_unless(hash_equals($hash, $this->hash($atual)), 409, 'Os perfis mudaram. Confira a prévia novamente.');
            $empresa = app(AcessoEmissaoNfse::class)->empresaIndividual($atual['destino_empresa'], true);
            $perfil = app(PerfisTributariosNfse::class)->cadastrar($empresa->id, $atual['destino_servico'], $atual['vigencia'], $atual['depois'], separarEscopos: true, somenteEmpresa: ! isset($atual['depois']['iss']));
            app(HistoricoNfse::class)->registrar($empresa, $atual['acao'].'_perfil', 'perfil_tributario', $perfil->id, $atual);

            return $perfil;
        });
    }

    public function hash(array $previa): string
    {
        return hash_hmac('sha256', json_encode($previa, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }
}
