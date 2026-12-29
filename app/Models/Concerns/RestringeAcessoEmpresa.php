<?php

namespace App\Models\Concerns;

use App\Models\AjusteLancamentoLote;
use App\Models\AutomacaoExecucao;
use App\Models\Documentos\DocumentoRecebido;
use App\Models\EmpresaIntegracao;
use App\Models\HistoricoPadraoLayout;
use App\Models\Lancamento;
use App\Models\LayoutImportacao;
use App\Models\Nfse\RegistroNfse;
use App\Services\AcessoEmpresas;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

trait RestringeAcessoEmpresa
{
    private const EMPRESAS_DIRETAS = [
        'ajuste_lancamento_lotes', 'automacao_consultas_salvas', 'automacao_execucoes',
        'certificados_digitais', 'conversoes_extrato', 'documentos_fiscais', 'documentos_fiscais_coletas',
        'documentos_recebidos', 'empresa_integracoes', 'empresa_pastas_drive', 'grupos_whatsapp',
        'historicos_padrao_layout', 'importacoes', 'importacoes_plano_contas', 'lancamentos',
        'layouts_importacao', 'plano_contas', 'regras_amarracoes_descricoes', 'terceiros',
    ];

    private const VINCULOS_EMPRESA = [
        'ajuste_lancamento_itens' => ['ajuste_lancamento_lote_id', AjusteLancamentoLote::class],
        'alteracao_logs' => ['lancamento_id', Lancamento::class],
        'automacao_artefatos' => ['automacao_execucao_id', AutomacaoExecucao::class],
        'automacao_execucao_logs' => ['automacao_execucao_id', AutomacaoExecucao::class],
        'empresa_integracao_credenciais' => ['empresa_integracao_id', EmpresaIntegracao::class],
        'empresa_integracao_recursos' => ['empresa_integracao_id', EmpresaIntegracao::class],
        'historicos_padrao_descricoes' => ['historico_padrao_layout_id', HistoricoPadraoLayout::class],
        'layouts_colunas' => ['layout_importacao_id', LayoutImportacao::class],
        'regras_amarracao_importacao' => ['layout_importacao_id', LayoutImportacao::class],
        'documentos_processo_logs' => ['documento_recebido_id', DocumentoRecebido::class],
    ];

    private const SOMENTE_ACESSO_INTEGRAL = [
        'amarracoes', 'importacoes_empresas', 'importacao_empresa_itens', 'eventos_webhook_whatsapp',
    ];

    public static function bootRestringeAcessoEmpresa(): void
    {
        // O escopo de usuário é independente do escopo de escritório; remover este último
        // em um fluxo da fila não deve desativar a política do usuário autenticado.
        static::addGlobalScope('acesso_empresa', function (Builder $query) {
            if (! AcessoEmpresas::restrito()) {
                return;
            }

            $model = $query->getModel();
            $table = $model->getTable();
            $user = Auth::user();
            $permitidas = fn () => AcessoEmpresas::idsPermitidos($user);

            if ($table === 'empresas') {
                $query->where('empresas.empresa_operadora_id', $user->empresa_operadora_id);
                $vinculos = DB::table('usuario_empresa_acessos')->select('empresa_id')->where('user_id', $user->id);
                match ($user->modoAcessoEmpresas()) {
                    'somente' => $query->whereIn('empresas.id', $vinculos),
                    'exceto' => $query->whereNotIn('empresas.id', $vinculos),
                    default => $query->whereRaw('1 = 0'),
                };
            } elseif (isset(self::VINCULOS_EMPRESA[$table])) {
                [$chave, $pai] = self::VINCULOS_EMPRESA[$table];
                $query->whereIn($model->qualifyColumn($chave), $pai::query()->select((new $pai)->qualifyColumn('id')));
            } elseif (in_array($table, self::SOMENTE_ACESSO_INTEGRAL, true)) {
                $query->whereRaw('1 = 0');
            } elseif ($model instanceof RegistroNfse || in_array($table, self::EMPRESAS_DIRETAS, true)) {
                $query->where($model->qualifyColumn('empresa_operadora_id'), $user->empresa_operadora_id)
                    ->where(function ($q) use ($model, $table, $permitidas, $user) {
                        $coluna = $model->qualifyColumn('empresa_id');
                        $q->whereIn($coluna, $permitidas());

                        if (in_array($table, ['certificados_digitais', 'layouts_importacao'], true)) {
                            // Certificado do escritório e layouts compartilhados são recursos comuns,
                            // não registros de uma empresa cliente.
                            $q->orWhereNull($coluna);
                        } elseif ($table === 'conversoes_extrato') {
                            $q->orWhere(fn ($q) => $q->whereNull($coluna)->where('conversoes_extrato.user_id', $user->id));
                        }
                    });

                if (in_array($table, ['grupos_whatsapp', 'documentos_recebidos'], true)) {
                    $grupo = $table === 'grupos_whatsapp' ? 'grupos_whatsapp.id' : 'documentos_recebidos.grupo_whatsapp_id';
                    $query->whereNotExists(fn ($q) => $q->selectRaw('1')->from('grupo_whatsapp_empresas as vinculo')
                        ->whereColumn('vinculo.grupo_whatsapp_id', $grupo)
                        ->whereNotIn('vinculo.empresa_id', $permitidas()));
                }
            }
        });

        static::saving(function (Model $model) {
            if (! AcessoEmpresas::restrito()) {
                return;
            }
            if ($model->exists) {
                abort_unless($model->newQuery()->whereKey($model->getKey())->exists(), 403);
            }
            self::validarVinculoEmpresa($model, $model->getAttributes());
        });

        static::deleting(function (Model $model) {
            if (AcessoEmpresas::restrito()) {
                abort_unless($model->newQuery()->whereKey($model->getKey())->exists(), 403);
                self::validarVinculoEmpresa($model, $model->getAttributes());
            }
        });
    }

    protected static function validarVinculoEmpresa(Model $model, array $dados): void
    {
        if (! AcessoEmpresas::restrito()) {
            return;
        }

        $table = $model->getTable();
        $user = Auth::user();
        if (isset($dados['empresa_operadora_id'])) {
            abort_unless((int) $dados['empresa_operadora_id'] === (int) $user->empresa_operadora_id, 403);
        }

        if (in_array($table, self::SOMENTE_ACESSO_INTEGRAL, true) || $table === 'grupos_whatsapp') {
            abort(403, 'Esta operação exige acesso integral às empresas.');
        }
        if ($table === 'empresas') {
            // Quem pode cadastrar inclui empresas mesmo com acesso restrito; a nova empresa
            // fica liberada para o autor (AcessoEmpresas::liberarEmpresaCriada).
            abort_unless($model->exists || $user->podeCadastrarEmpresas(), 403, 'Sem permissão para cadastrar empresas.');
        } elseif (isset(self::VINCULOS_EMPRESA[$table])) {
            [$chave, $pai] = self::VINCULOS_EMPRESA[$table];
            if ($table === 'documentos_processo_logs' && empty($dados[$chave])) {
                // Logs técnicos automáticos podem não estar associados a um documento.
                return;
            }
            abort_unless($pai::query()->whereKey((int) ($dados[$chave] ?? 0))->exists(), 403);
        } elseif ($model instanceof RegistroNfse || in_array($table, self::EMPRESAS_DIRETAS, true)) {
            $id = (int) ($dados['empresa_id'] ?? 0);
            if ($table === 'conversoes_extrato' && $id === 0 && (int) ($dados['user_id'] ?? 0) === (int) $user->id) {
                return;
            }
            abort_unless($id > 0 && AcessoEmpresas::idsPermitidos($user)->where('empresas.id', $id)->exists(), 403);
            if ($table === 'documentos_recebidos' && ! empty($dados['grupo_whatsapp_id'])) {
                abort_if(DB::table('grupo_whatsapp_empresas')->where('grupo_whatsapp_id', $dados['grupo_whatsapp_id'])
                    ->whereNotIn('empresa_id', AcessoEmpresas::idsPermitidos($user))->exists(), 403);
            }
        }
    }
}
