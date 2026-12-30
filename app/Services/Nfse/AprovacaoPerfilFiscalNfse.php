<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\Nfse\PerfilTributario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AprovacaoPerfilFiscalNfse
{
    public const ACAO = 'aprovar_perfil_por_acervo_e_ia';

    public function __construct(private PerfisTributariosNfse $perfis, private SugestaoFiscalOnboardingNfse $analise) {}

    /** @return array{perfil: ?PerfilTributario, pendencia: ?string} */
    public function tentar(Empresa $empresa, string $vigencia, array $resultado): array
    {
        $empresa = app(AcervoHistoricoNfse::class)->empresaSelecionada($empresa->id);
        $pendente = static fn (string $pendencia) => ['perfil' => null, 'pendencia' => $pendencia];
        if ($pendencia = $this->pendenciaEvidencia($resultado)) {
            return $pendente($pendencia);
        }
        if (($resultado['parecer_ia'] ?? null) !== 'consistente' || $resultado['campos'] !== $resultado['candidatos']) {
            return $pendente('A análise da IA não confirmou todos os dados do perfil. Confira a tributação.');
        }

        return DB::transaction(function () use ($empresa, $vigencia, $resultado, $pendente) {
            $empresa = Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
                ->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            if ($vigencia !== now()->format('Y-m') || app(SituacaoOnboardingFiscalNfse::class)->perfilEmpresa($empresa)) {
                return $pendente('Já existe um perfil vigente ou a competência mudou. Confira antes de salvar.');
            }

            $regime = $resultado['campos']['regime'];
            $cfg = Configuracao::daEmpresa($empresa)->firstOrFail();
            $cadastral = $this->perfis->regimeCadastral($empresa);
            $naoOptante = Str::lower(trim((string) $empresa->enquadramento_cadastral)) === 'não optante pelo simples';
            if (($cfg->regime_tributario && $cfg->regime_tributario !== $regime) || ($cadastral && $cadastral !== $regime)
                || ($naoOptante && in_array($regime, ['simples_nacional', 'mei'], true))) {
                return $pendente('O regime do acervo diverge do cadastro da empresa. Confira antes de salvar.');
            }
            if (Lote::daEmpresa($empresa)->where('status', 'emitindo')->exists()
                || Nota::daEmpresa($empresa)->whereIn('portal->estado', ['salvando', 'emitindo'])->exists()) {
                return $pendente('Há notas em processamento. Aguarde a conclusão para atualizar a análise.');
            }

            // A IA roda antes da transação. Reconfere a evidência local antes de gravar.
            $atual = $this->analise->perfil($empresa, null, consultarIa: false);
            if ($this->pendenciaEvidencia($atual) || $atual['candidatos'] !== $resultado['candidatos']
                || $atual['periodo'] !== $resultado['periodo'] || $atual['amostra'] !== $resultado['amostra']
                || $atual['notas_competencia'] !== $resultado['notas_competencia']) {
                return $pendente('O acervo mudou durante a análise. Atualize a sugestão.');
            }

            $perfil = $this->perfis->cadastrar($empresa->id, null, $vigencia, $atual['candidatos'],
                separarEscopos: true, somenteEmpresa: true);
            $this->perfis->sincronizarRegimeVigente($empresa, $perfil);
            app(HistoricoNfse::class)->registrar($empresa, self::ACAO, 'perfil_tributario', $perfil->id, [
                'vigencia' => $vigencia,
                'periodo' => $atual['periodo'],
                'notas_analisadas' => $atual['amostra'],
                'notas_da_competencia' => $atual['notas_competencia'],
                'parecer_ia' => 'consistente',
            ]);

            return ['perfil' => $perfil, 'pendencia' => null];
        }, 3);
    }

    private function pendenciaEvidencia(array $analise): ?string
    {
        if ($analise['base_parcial']) {
            return 'A recuperação e a conferência do acervo precisam estar concluídas para aprovar automaticamente.';
        }
        if ($analise['amostra'] < 2 || $analise['notas_competencia'] === 0) {
            return 'A aprovação automática exige pelo menos duas notas conferidas, incluindo uma da competência atual.';
        }

        $campos = $analise['candidatos'];
        $obrigatorios = ['regime', 'regime_especial'];
        if (($campos['regime'] ?? null) === 'simples_nacional') {
            $obrigatorios[] = 'regApTribSN';
        }
        if (($campos['regime_especial'] ?? null) === 'sim') {
            $obrigatorios[] = 'regime_especial_codigo';
        }
        if (! in_array($campos['regime_especial'] ?? null, ['sim', 'nao'], true)
            || $analise['divergencias'] || $analise['pendencias'] || array_diff($obrigatorios, array_keys($campos))
            || array_diff(array_keys($campos), $obrigatorios)) {
            return 'Há dados ausentes, divergentes ou incompatíveis no perfil fiscal. Confira antes de salvar.';
        }

        return null;
    }
}
