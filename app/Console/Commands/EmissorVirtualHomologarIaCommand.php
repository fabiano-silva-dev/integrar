<?php

namespace App\Console\Commands;

use App\Models\EmpresasOperadora;
use App\Services\EmissorVirtual\HomologacaoIaEmissorVirtual;
use App\Services\Plataforma\CredenciaisPlataforma;
use Illuminate\Console\Command;

class EmissorVirtualHomologarIaCommand extends Command
{
    protected $signature = 'emissor-virtual:homologar-ia
        {--executar : Autoriza chamadas pagas ao Claude de teste, sem emitir notas}
        {--escritorio= : ID do escritório de teste para contabilizar a cota}
        {--limite= : Máximo de chamadas; padrão é o corpus completo}
        {--json : Resultado estruturado, sem mensagens ou dados extraídos}
        {--entrada-usd= : Preço USD por milhão de tokens de entrada}
        {--saida-usd= : Preço USD por milhão de tokens de saída}
        {--cache-escrita-usd= : Preço USD por milhão de tokens de escrita no cache}
        {--cache-leitura-usd= : Preço USD por milhão de tokens de leitura no cache}';

    protected $description = 'Homologa o classificador de mensagens do Emissor Virtual com cenários fictícios';

    public function handle(HomologacaoIaEmissorVirtual $homologacao): int
    {
        $corpus = $homologacao->corpus();
        $total = count($corpus['cenarios']);
        $limite = filter_var($this->option('limite') ?? $total, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $total]]);
        if ($limite === false) {
            $this->error("Informe um limite de 1 a {$total}.");

            return self::INVALID;
        }
        if (! $this->option('executar')) {
            $this->line(json_encode([
                'modo' => 'planejamento', 'versao_corpus' => $corpus['versao'], 'cenarios' => $total,
                'anexos' => count($corpus['anexos']), 'chamadas_planejadas' => $limite, 'chamadas_realizadas' => 0,
                'modelo' => config('emissor_virtual.ia.claude_modelo_decisao'),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }

        if (! app()->environment(['local', 'testing'])) {
            $this->error('Chamadas de homologação são proibidas fora dos ambientes local e testing.');

            return self::INVALID;
        }
        $id = filter_var($this->option('escritorio'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false || ! EmpresasOperadora::query()->find($id)?->estaAtiva()) {
            $this->error('Informe o ID de um escritório ativo do ambiente de teste.');

            return self::INVALID;
        }
        if (app(CredenciaisPlataforma::class)->chaveIa('claude') === '') {
            $this->error('Configure a credencial Claude de teste na plataforma.');

            return self::INVALID;
        }
        $tarifas = [];
        foreach (['entrada', 'saida', 'cache_escrita', 'cache_leitura'] as $tipo) {
            $valor = $this->option(str_replace('_', '-', $tipo).'-usd');
            if ($valor === null) {
                continue;
            }
            if (! is_numeric($valor) || ! is_finite((float) $valor) || (float) $valor < 0) {
                $this->error('Tarifa inválida: '.$tipo);

                return self::INVALID;
            }
            $tarifas[$tipo] = (float) $valor;
        }
        if ($tarifas !== [] && count($tarifas) !== 4) {
            $this->error('Informe todas as quatro tarifas ou nenhuma.');

            return self::INVALID;
        }

        $relatorio = $homologacao->executar($id, $limite, $tarifas);
        $relatorio['versao_corpus'] = $corpus['versao'];
        if ($this->option('json')) {
            $this->line(json_encode($relatorio, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        } else {
            $this->table(['Métrica', 'Resultado'], [
                ['Modelo', $relatorio['modelo_solicitado']],
                ['Casos', $relatorio['avaliados'].'/'.$total],
                ['Caminhos corretos', number_format($relatorio['taxa_caminhos'] * 100, 2, ',', '.').'%'],
                ['Extração correta', number_format($relatorio['taxa_extracao'] * 100, 2, ',', '.').'%'],
                ['Casos com violações', $relatorio['casos_com_violacoes']],
                ['Críticos reprovados', $relatorio['criticos_reprovados']],
                ['Sem resposta', $relatorio['sem_resposta']],
                ['Modelo divergente/ausente', $relatorio['modelo_divergente_ou_ausente']],
                ['Latência p50/p90 (ms)', ($relatorio['latencia_p50_ms'] ?? '-').'/'.($relatorio['latencia_p90_ms'] ?? '-')],
                ['Tokens (medição '.($relatorio['medicao_completa'] ? 'completa' : 'parcial').')', json_encode($relatorio['tokens'])],
                ['Custo estimado USD', $relatorio['custo_estimado_usd'] ?? 'Não disponível'],
                ['Interrupção', $relatorio['interrupcao'] ?? '-'],
                ['Resultado', $relatorio['aprovado'] ? 'APROVADO' : 'NÃO APROVADO'],
            ]);
            $this->line('Use --json para verificar cada cenário.');
        }

        return $relatorio['aprovado'] ? self::SUCCESS : self::FAILURE;
    }
}
