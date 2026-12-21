<?php

namespace App\Services\Nfse;

use App\Models\AutomacaoExecucao;
use App\Models\Empresa;
use App\Services\AutomacaoFiscal\MonitorOperacionalAutomacoes;
use Illuminate\Support\Facades\Cache;

class MonitorAcervo
{
    private static function chave(int $op, int $empresa): string
    {
        return "nfse:acervo:eventos:$op:$empresa";
    }

    public static function registrar($registro, string $evento, ?string $motivo = null): void
    {
        try {
            $key = self::chave($registro->empresa_operadora_id, $registro->empresa_id);
            Cache::lock($key.':lock', 5)->get(function () use ($key, $registro, $evento, $motivo) {
                $itens = Cache::get($key, []);
                array_unshift($itens, ['em'=>time(), 'id'=>$registro->id, 'evento'=>$evento, 'motivo'=>$motivo]);
                Cache::put($key, array_slice($itens, 0, 50), now()->addDays(7));
            });
        } catch (\Throwable) {
            // O monitor auxiliar não pode interromper o processamento fiscal.
        }
    }

    public function consultar(Empresa $empresa, array $tarefas): array
    {
        $op = (int) $empresa->empresa_operadora_id;
        $notas = app(AcervoHistoricoNfse::class)->notas($empresa);
        $totais = (clone $notas)->selectRaw('nfse_enriquecimento_status, count(*) as total')
            ->groupBy('nfse_enriquecimento_status')->pluck('total', 'nfse_enriquecimento_status');
        $ultima = (clone $notas)->whereNotNull('nfse_enriquecimento_em')
            ->orderByDesc('nfse_enriquecimento_em')->first(['id','nfse_enriquecimento_em']);
        $jobs = collect($tarefas)->where('empresa_id', $empresa->id)->where('tipo', 'acervo');
        $fila = $jobs->sum('aguardando');
        $execucao = $jobs->sum('processando');
        $pendentes = $totais->get('pendente', 0);
        $ativos = $totais->get('na_fila', 0) + $totais->get('executando', 0);
        $falhas = $totais->get('falha', 0) + $totais->get('acesso_pendente', 0);
        $periodos = AutomacaoExecucao::withoutGlobalScope('operadora')->where('empresa_operadora_id', $op);
        $janelas = (clone $periodos)->where('empresa_id', $empresa->id)->where('gatilho', CargaInicialNfse::GATILHO);
        $historico = (clone $janelas)->latest('updated_at')->limit(7)->get();
        $sinais = app(MonitorOperacionalAutomacoes::class)->consultar();
        try {
            $eventos = collect(Cache::get(self::chave($op, $empresa->id), []));
        } catch (\Throwable) {
            $eventos = collect();
        }
        $despacho = $eventos->firstWhere('evento', 'XML enfileirado')['em'] ?? $jobs->max('criada');
        $base = max($ultima?->nfse_enriquecimento_em?->timestamp ?? 0,
            (clone $janelas)->whereNotNull('finalizada_em')->latest('finalizada_em')->first()?->finalizada_em?->timestamp ?? 0);
        if (!$base) {
            $base = (clone $notas)->whereIn('nfse_enriquecimento_status', ['pendente','na_fila','executando'])
                ->oldest()->first()?->created_at?->timestamp;
        }
        $minutos = $base ? max(0, intdiv(time() - $base, 60)) : null;
        $alerta = ($ativos || $pendentes) && $minutos >= 15;
        $motivo = match (true) {
            $ativos !== $fila + $execucao => 'Divergência entre o acervo e a fila. Confira a próxima atualização antes de intervir.',
            $execucao > 0 => 'Tarefa reservada pelo processador.',
            $fila > 0 => 'XML na fila de automações.',
            !$pendentes && !$falhas && $totais->get('detalhes_portal', 0) > 0 => 'Há notas com detalhes parciais sem XML conferido. Confira as novas tentativas no acervo.',
            !$pendentes && !$falhas => 'Sem XML pendente de despacho.',
            (bool) config('automacao_fiscal.fake_mode', true) => 'Modo simulado ativo.',
            (clone $notas)->where('nfse_enriquecimento_status', 'acesso_pendente')->where('nfse_enriquecimento_erro', 'CONFIGURACAO_INVALIDA')->exists() => 'Confira a configuração de acesso antes de retomar.',
            !$pendentes => 'Há falhas de consulta para revisar.',
            $periodos->whereIn('status', ['na_fila','executando'])->exists() => 'Outra automação do escritório está na fila ou em execução.',
            app(EnriquecimentoAcervoNfse::class)->ocupado($op) => 'Outro XML do escritório ocupa a vez.',
            !app(EnriquecimentoAcervoNfse::class)->habilitada($empresa) => 'Confira empresa, acesso, integração e agenda automática.',
            default => 'Aguardando despacho. Nenhum bloqueio confirmado.',
        };
        $proxima = now()->startOfMinute();
        $proxima->addMinutes(5 - $proxima->minute % 5);
        return compact('totais','ultima','fila','execucao','pendentes','falhas','historico','sinais',
            'eventos','despacho','minutos','alerta','motivo','proxima');
    }
}
