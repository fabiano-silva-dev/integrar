<?php

namespace App\Services\Nfse;

use App\Models\DocumentoFiscal;
use App\Models\Empresa;
use Illuminate\Database\Eloquent\Builder;

class AcervoHistoricoNfse
{
    public function empresaSelecionada(int $id): Empresa
    {
        $preparo = app(PreparacaoNfse::class);
        abort_unless($preparo->podeEmitir() && (int) session('empresa_selecionada_id') === $id, 403);

        return $preparo->empresaEmissora($id);
    }

    public function notas(Empresa $empresa): Builder
    {
        return DocumentoFiscal::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('empresa_id', $empresa->id)->where('tipo_documento', 'nfse')->where('entrada_saida', 'S');
    }

    public function resumo(Empresa $empresa): array
    {
        $q = $this->notas($empresa);
        $contagens = (clone $q)->selectRaw('nfse_enriquecimento_status, count(*) as quantidade')
            ->groupBy('nfse_enriquecimento_status')->pluck('quantidade', 'nfse_enriquecimento_status');

        return [
            'total' => (int) $contagens->sum(),
            'xml' => (int) (clone $q)->where('nfse_xml_validacao', XmlAcervoNfse::CONFIRMADO)->whereNotNull('xml_storage_path')->count(),
            'detalhes' => (int) $contagens->get('detalhes_portal', 0),
            'novas_tentativas' => (clone $q)->where('nfse_enriquecimento_status', 'detalhes_portal')
                ->where(fn ($q) => $q->where('nfse_enriquecimento_tentativas', 0)->orWhereNotNull('nfse_enriquecimento_repetir_em'))->count(),
            'proxima_tentativa' => (clone $q)->where('nfse_enriquecimento_status', 'detalhes_portal')->whereNotNull('nfse_enriquecimento_repetir_em')->min('nfse_enriquecimento_repetir_em'),
            'bloqueio_acesso' => (clone $q)->where('nfse_enriquecimento_status', 'acesso_pendente')
                ->where('nfse_enriquecimento_erro', 'CONFIGURACAO_INVALIDA')->count(),
            'aguardando' => (int) $contagens->only(['', 'pendente'])->sum(),
            'na_fila' => (int) $contagens->get('na_fila', 0),
            'executando' => (int) $contagens->get('executando', 0),
            'pendentes' => (int) $contagens->only(['', 'pendente', 'na_fila', 'executando'])->sum(),
            'acesso' => (int) $contagens->get('acesso_pendente', 0),
            'falhas' => (int) $contagens->get('falha', 0),
        ];
    }
}
