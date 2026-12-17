<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Rules\MunicipioIbge;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class NotaPortalNfse
{
    public const ROTULOS_TRIBUTARIOS = [
        'municipio_prestacao' => 'município da prestação', 'regApTribSN' => 'apuração pelo Simples Nacional',
        'ibscbs' => 'preenchimento de IBS/CBS', 'ind_op' => 'indicador da operação (cIndOp)',
        'cst' => 'CST de IBS/CBS', 'cclass_trib' => 'classificação tributária (cClassTrib)',
        'iss_retido' => 'retenção do ISS', 'regime_especial' => 'regime especial de tributação',
        'aliquota_iss' => 'alíquota do ISS', 'irrf' => 'IRRF retido', 'csll' => 'contribuições sociais retidas',
        'inss' => 'contribuição previdenciária retida', 'bc_pis_cofins' => 'base do PIS/COFINS',
        'aliquota_pis' => 'alíquota do PIS', 'aliquota_cofins' => 'alíquota da COFINS',
        'pis_cofins_situacao' => 'CST do PIS/COFINS', 'pis_cofins_retencao' => 'retenção do PIS/COFINS/CSLL',
        'percentual_federal' => 'percentual aproximado federal', 'percentual_estadual' => 'percentual aproximado estadual',
        'percentual_municipal' => 'percentual aproximado municipal',
    ];

    public const CAMPOS_MONETARIOS = ['irrf', 'csll', 'inss', 'bc_pis_cofins'];

    public const CAMPOS_PERCENTUAIS = ['aliquota_iss', 'aliquota_pis', 'aliquota_cofins', 'percentual_federal', 'percentual_estadual', 'percentual_municipal'];

    public function validarTributacao(array $dados, bool $completa = false): array
    {
        $regras = [
            'municipio_prestacao' => ['nullable', new MunicipioIbge],
            'regApTribSN' => 'nullable|in:1,2,3', 'ibscbs' => 'nullable|in:0,1',
            'ind_op' => 'nullable|digits:6', 'cst' => 'nullable|digits:3', 'cclass_trib' => 'nullable|digits:6',
            'iss_retido' => 'nullable|in:0,2,3', 'regime_especial' => 'nullable|in:0,1,2,3,4,5,6',
            'pis_cofins_situacao' => 'nullable|regex:/^\d{2}$/D', 'pis_cofins_retencao' => 'nullable|in:0,3,4,5,6,7,8,9',
        ];
        foreach (self::CAMPOS_MONETARIOS as $campo) {
            $regras[$campo] = ['nullable', 'regex:/^\d{1,13}(\.\d{1,2})?$/D'];
        }
        foreach (self::CAMPOS_PERCENTUAIS as $campo) {
            $regras[$campo] = ['nullable', 'numeric', 'between:0,100', 'regex:/^\d{1,3}(\.\d{1,2})?$/D'];
        }
        $dados = array_map(fn ($v) => $v === '' ? null : $v, $dados);
        if ($completa) {
            foreach (['municipio_prestacao', 'ibscbs', 'iss_retido', 'regime_especial', 'percentual_federal', 'percentual_estadual', 'percentual_municipal'] as $campo) {
                $regras[$campo] = array_merge(['required'], is_array($regras[$campo]) ? $regras[$campo] : explode('|', $regras[$campo]));
            }
            if (($dados['ibscbs'] ?? null) === '1') {
                foreach (['ind_op', 'cst', 'cclass_trib'] as $campo) {
                    $regras[$campo] = 'required|'.$regras[$campo];
                }
            }
        }
        $v = Validator::make($dados, $regras, [
            'required' => 'Informe :attribute.',
            'in' => 'Selecione uma opção válida para :attribute.',
            'digits' => 'O campo :attribute deve ter :digits dígitos.',
            'regex' => 'Informe :attribute no formato válido.',
            'numeric' => 'Informe um número válido para :attribute.',
            'between' => 'O campo :attribute deve estar entre :min e :max.',
        ], self::ROTULOS_TRIBUTARIOS)->validate();
        if (filled($v['cclass_trib'] ?? null) && substr($v['cclass_trib'], 0, 3) !== ($v['cst'] ?? null)) {
            throw ValidationException::withMessages(['tributacao' => 'CST e classificação tributária devem corresponder.']);
        }

        return $v;
    }

    public function executar(int $empresaId, int $notaId, string $acao, int $versao, ?int $loteId = null, ?string $tokenLote = null, ?callable $progresso = null, ?SessaoPortalNfse $sessao = null): Nota
    {
        abort_unless(in_array($acao, ['salvar', 'emitir'], true), 422);
        abort_unless(app(PreparacaoNfse::class)->podeEmitir(), 403);
        $empresa = app(AcessoEmissaoNfse::class)->empresaIndividual($empresaId);
        $nota = Nota::daEmpresa($empresa)->findOrFail($notaId);
        $tributacaoOriginal = $nota->snapshot['tributacao'] ?? [];
        $tributacaoCompleta = $acao === 'salvar'
            ? app(PerfisTributariosNfse::class)->completarMunicipioNota($empresa, $nota->servico_id, $nota->competencia->toDateString(), $tributacaoOriginal)
            : $tributacaoOriginal;
        $erros = [];
        try {
            app(PerfisTributariosNfse::class)->validarContextoPortal($empresa, $nota->servico_id, $nota->competencia->toDateString(), $tributacaoCompleta);
        } catch (ValidationException $e) {
            $erros = $e->errors();
        }
        try {
            $tributacao = $this->validarTributacao($tributacaoCompleta, true);
        } catch (ValidationException $e) {
            $erros = array_merge($erros, $e->errors());
        }
        if ($erros) {
            throw ValidationException::withMessages($erros);
        }
        $tributacao['municipio_nome'] = app(MunicipiosIbge::class)->rotulo($tributacao['municipio_prestacao']);
        $entrada = app(ValidacaoPortalNfse::class)->entradaParaNota($empresaId);
        $acessoHash = hash_hmac('sha256', json_encode($entrada, JSON_THROW_ON_ERROR), (string) config('app.key'));
        $operacao = (string) Str::uuid();
        $nota = DB::transaction(function () use ($empresa, $notaId, $versao, $acao, $operacao, $acessoHash, $loteId, $tokenLote, $tributacaoOriginal, $tributacaoCompleta, $tributacao) {
            $empresa = Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
                ->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            if ($loteId !== null) {
                $lote = Lote::daEmpresa($empresa)->lockForUpdate()->findOrFail($loteId);
                $execucao = $lote->emissao ?? [];
                abort_unless($lote->status === 'emitindo' && $tokenLote && ($execucao['token'] ?? '') === $tokenLote
                    && (int) ($execucao['usuario_id'] ?? 0) === (int) auth()->id()
                    && ($execucao['itens'][$notaId]['status'] ?? '') === 'processando'
                    && hash_equals((string) ($execucao['acesso_hash'] ?? ''), $acessoHash), 422, 'A autorização ou o acesso do lote mudou.');
            }
            $n = Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($notaId);
            $p = $n->portal ?? [];
            $situacaoValida = $loteId === null ? $n->status === 'rascunho' && $n->lote_id === null
                : $n->status === 'em_lote' && (int) $n->lote_id === $loteId;
            if (! $situacaoValida || (int) $n->versao !== $versao
                || in_array($p['estado'] ?? '', ['salvando', 'emitindo', 'emitida', 'incerta'], true)) {
                throw ValidationException::withMessages(['nota' => 'Esta nota mudou ou já está em processamento. Abra novamente para conferir.']);
            }
            if ($acao === 'emitir' && (($p['estado'] ?? '') !== 'salva' || ($p['versao'] ?? null) !== $versao || empty($p['idr']) || empty($p['hash']))) {
                throw ValidationException::withMessages(['nota' => 'Salve a nota e confira o resumo antes de emitir.']);
            }
            $perfis = app(PerfisTributariosNfse::class)->referenciasParaNota($empresa, $n->servico_id, $n->competencia->toDateString());
            if (($n->snapshot['perfis_tributarios'] ?? ['empresa' => null, 'servico' => null]) != $perfis) {
                throw ValidationException::withMessages(['perfil_tributario' => 'A configuração tributária vigente mudou. Edite a nota e confira novamente antes de continuar.']);
            }
            $tomador = Tomador::daEmpresa($empresa)->where('ativo', true)->findOrFail($n->tomador_id);
            $servico = Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($n->servico_id);
            $cadastros = app(PreparacaoNfse::class)->snapshot($empresa, $tomador, $servico);
            foreach ($cadastros as $campo => $dados) {
                $salvo = $n->snapshot[$campo] ?? [];
                if (is_array($salvo)) {
                    // MySQL pode reordenar chaves de objetos JSON na persistência.
                    ksort($salvo);
                }
                ksort($dados);
                if ($salvo !== $dados) {
                    throw ValidationException::withMessages(['nota' => 'O cadastro do prestador, tomador ou serviço mudou. Edite e salve a nota para conferir os dados atualizados.']);
                }
            }
            if ($acao === 'emitir' && ! hash_equals((string) ($p['acesso_hash'] ?? ''), $acessoHash)) {
                throw ValidationException::withMessages(['nota' => 'A configuração de acesso mudou. Salve e confira novamente o resumo no portal.']);
            }
            if (($n->snapshot['tributacao'] ?? []) != $tributacaoOriginal) {
                throw ValidationException::withMessages(['nota' => 'A tributação mudou. Confira a nota novamente.']);
            }
            if ($acao === 'salvar' && blank($tributacaoOriginal['municipio_prestacao'] ?? null)
                && filled($tributacaoCompleta['municipio_prestacao'] ?? null)) {
                $atual = app(PerfisTributariosNfse::class)->completarMunicipioNota($empresa, $n->servico_id, $n->competencia->toDateString(), $tributacaoOriginal);
                if (($atual['municipio_prestacao'] ?? null) !== $tributacaoCompleta['municipio_prestacao']) {
                    throw ValidationException::withMessages(['nota' => 'O município padrão mudou. Confira a nota novamente.']);
                }
                $n->snapshot = array_replace($n->snapshot, ['tributacao' => $tributacaoCompleta]);
                app(HistoricoNfse::class)->registrar($empresa, 'completar_municipio_nota', 'nota', $n->id, [
                    'municipio_prestacao' => $tributacaoCompleta['municipio_prestacao'], 'lote_id' => $loteId,
                ]);
            }
            if (isset($p['codigo'], $p['dados_envio']['acao']) && empty($p['diagnostico_registrado'])) {
                DiagnosticoEmissaoNfse::registrar($empresa,$n,(string) ($p['operacao'] ?? 'legado'),$p['dados_envio']['acao'],'resultado',[
                    'estado'=>$p['estado'] ?? '', 'codigo'=>$p['codigo'], 'mensagem'=>$p['mensagem'] ?? '',
                    'etapa'=>$p['etapa'] ?? '', 'campo'=>$p['campo'] ?? '', 'tentativa_emissao'=>$p['tentativa_emissao'] ?? null,
                    'data_original'=>$p['dados_envio']['data'] ?? null,
                ]);
            }
            unset($p['diagnostico_registrado'],$p['etapa'],$p['campo'],$p['codigo'],$p['mensagem'],$p['campo_progresso']);
            DiagnosticoEmissaoNfse::registrar($empresa,$n,$operacao,$acao,'inicio',['etapa'=>'acessar_portal','versao'=>$versao]);
            $p['dados_envio'] = ['acao' => $acao, 'data' => now()->toDateTimeString(), 'versao' => $versao,
                'nota' => ['competencia' => $n->competencia->toDateString(), 'descricao' => $n->descricao, 'valor' => $n->valor,
                    'snapshot' => $n->snapshot, 'tributacao' => $tributacao]];
            $p['acesso_hash'] = $acessoHash;
            $n->portal = [...$p, 'estado' => $acao === 'emitir' ? 'emitindo' : 'salvando', 'progresso' => 'acessar_portal', 'operacao' => $operacao, 'tentativa_emissao' => $acao === 'emitir', 'comando_emissao_registrado' => false];
            $n->save();

            return $n;
        });
        $p = $nota->portal;
        if ($progresso) {
            $progresso('acessar_portal');
        }
        $entrada = ['access' => $entrada, 'action' => $acao, 'draftId' => $p['idr'] ?? null, 'expectedHash' => $p['hash'] ?? null,
            'note' => $p['dados_envio']['nota']];
        if ($sessao !== null && $loteId !== null) {
            $entrada['session'] = ['operadoraId' => (int) $empresa->empresa_operadora_id,
                'empresaId' => $empresaId, 'loteId' => $loteId, 'token' => $tokenLote, 'notaId' => $notaId];
        }
        $passo = 0;
        $inicioExecucao = hrtime(true);
        $resultado = app(PortalWebNfseRunner::class)->executarNota($entrada, function (array $evento) use ($empresa, $notaId, $operacao, $acao, $progresso, &$passo) {
            $etapa = null;
            if (($evento['event'] ?? '') === 'started') {
                // O emissor informa estes quatro momentos reais, nesta ordem.
                $etapa = in_array($evento['stage'] ?? null, ['pessoas','servico','tributacao','resumo'], true)
                    ? $evento['stage'] : ['pessoas','servico','tributacao','resumo'][min($passo++,3)];
            } elseif (($evento['event'] ?? '') === 'issuing') {
                $etapa = 'enviar';
            }
            DB::transaction(function () use ($empresa, $notaId, $operacao, $evento, $etapa, $acao) {
                $n = Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($notaId);
                if (($n->portal['operacao'] ?? '') !== $operacao) {
                    return;
                }
                $p = $n->portal;
                if ($evento['event'] === 'draft') {
                    $p['idr'] = $evento['id'];
                } elseif ($evento['event'] === 'issuing') {
                    $p['tentativa_emissao'] = true;
                    $p['comando_emissao_registrado'] = true;
                }
                if ($etapa !== null) {
                    $p['progresso'] = $etapa;
                    $p['campo_progresso'] = DiagnosticoEmissaoNfse::campo(is_string($evento['field'] ?? null) ? $evento['field'] : null);
                    DiagnosticoEmissaoNfse::registrar($empresa,$n,$operacao,$acao,'etapa',['etapa'=>$etapa,'campo'=>$p['campo_progresso']]);
                }
                $n->portal = $p;
                $n->save();
            });
            if ($etapa !== null && $progresso) {
                $progresso($etapa);
            }
        }, $sessao);
        $duracaoMs = (int) round((hrtime(true) - $inicioExecucao) / 1000000);
        if ($progresso) {
            $progresso($acao === 'emitir' ? 'confirmar' : 'resumo');
        }
        unset($entrada);

        return DB::transaction(function () use ($empresa, $notaId, $operacao, $versao, $acao, $resultado, $duracaoMs) {
            $n = Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($notaId);
            if (($n->portal['operacao'] ?? '') !== $operacao) {
                return $n;
            }
            $ok = ($resultado['ok'] ?? false) === true;
            $p = $n->portal;
            if ($acao === 'emitir') {
                $p['tentativa_emissao'] = ! empty($p['comando_emissao_registrado']) || ($resultado['attempted'] ?? true) !== false;
            }
            $p['estado'] = $ok ? ($acao === 'emitir' ? 'emitida' : 'salva') : (! empty($p['tentativa_emissao']) ? 'incerta' : 'erro');
            $etapa = (string) ($resultado['stage'] ?? $p['progresso'] ?? '');
            $p['etapa'] = preg_match('/^[a-z_]{1,50}$/D',$etapa) ? $etapa : '';
            $p['campo'] = DiagnosticoEmissaoNfse::campo(is_string($resultado['field'] ?? null) ? $resultado['field'] : null);
            if (! $ok && $p['campo'] === '') $p['campo'] = $p['campo_progresso'] ?? '';
            unset($p['progresso'], $p['campo_progresso']);
            $p['versao'] = $versao;
            $p['duracao_ms'] = $duracaoMs;
            $p['sessao_reutilizada'] = ($resultado['sessionReused'] ?? false) === true;
            $p['codigo'] = in_array($resultado['code'] ?? '', [...PortalWebNfseRunner::CODIGOS, 'PORTAL_REJECTED', 'SUMMARY_CHANGED', 'MUNICIPALITIES_UNAVAILABLE', 'PORTAL_AJAX_TIMEOUT', 'PORTAL_TIMEOUT'], true) ? $resultado['code'] : 'UNAVAILABLE';
            $p['mensagem'] = trim(mb_substr((string) ($resultado['message'] ?? ''), 0, 1500));
            if (! $ok && $p['mensagem'] === '') {
                $p['mensagem'] = match ($p['codigo']) {
                    'MANUAL_REQUIRED' => 'O portal exige uma verificação ou assinatura manual. Abra a nota no portal para continuar.',
                    'LOGIN_REJECTED' => 'O portal recusou o acesso salvo. Confira as credenciais da empresa.',
                    'REPRESENTATION_NOT_CONFIRMED', 'IDENTITY_MISMATCH' => 'O portal não confirmou a representação da empresa selecionada.',
                    'SUMMARY_CHANGED' => 'Os dados foram alterados no portal. Confira o resumo antes de emitir.',
                    'MUNICIPALITIES_UNAVAILABLE' => 'O Portal Nacional não conseguiu recuperar a lista de municípios. Reprocesse a pendência sem alterar os cadastros.',
                    'PORTAL_REJECTED' => 'O portal não aceitou '.($p['campo'] !== '' ? $p['campo'] : 'os dados desta etapa').'. Confira e corrija antes de tentar novamente.',
                    'PORTAL_AJAX_TIMEOUT' => 'Tempo limite de 30 segundos excedido ao aguardar as consultas AJAX do Portal Nacional.',
                    'PORTAL_TIMEOUT' => 'O navegador excedeu o tempo de espera nesta etapa do Portal Nacional.',
                    'LAYOUT_CHANGED' => 'A tela do portal não apresentou os campos esperados. Confira o histórico de processamento.',
                    'INVALID_INPUT' => 'As informações enviadas não foram aceitas para processamento. Confira os dados da nota.',
                    default => 'Não foi possível concluir a operação no portal. Confira o histórico de processamento.',
                };
            }
            if ($ok && is_string($resultado['hash'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $resultado['hash'])) {
                $p['hash'] = $resultado['hash'];
                $p['resumo'] = mb_substr((string) ($resultado['summary'] ?? ''), 0, 50000);
            }
            if ($ok && $acao === 'emitir' && preg_match('/^[A-Za-z0-9]{50}$/D', $resultado['key'] ?? '')) {
                $p['chave'] = $resultado['key'];
                $n->status = 'emitida';
            } elseif ($ok && $acao === 'emitir') {
                $p['estado'] = 'incerta';
            }
            $consultas = [];
            foreach (array_slice(is_array($resultado['network'] ?? null) ? $resultado['network'] : [], 0, 8) as $consulta) {
                if (! is_array($consulta)
                    || ! preg_match('~^/EmissorNacional/[A-Za-z_]{1,45}/[A-Za-z_]{1,65}$~D', (string) ($consulta['route'] ?? ''))
                    || ! in_array($consulta['method'] ?? '', ['GET','POST','HEAD','OPTIONS','PUT','DELETE','PATCH'], true)
                    || ! preg_match('/^(?:[45]\d{2}|BLOCKED_BY_CLIENT|NETWORK_ERROR)$/D', (string) ($consulta['status'] ?? ''))) {
                    continue;
                }
                $consultas[] = ['rota' => $consulta['route'], 'metodo' => $consulta['method'], 'resultado' => $consulta['status']];
            }
            // Aceitar apenas métricas numéricas e chaves conhecidas; nunca URLs ou dados fiscais.
            $metricas = [];
            foreach (['timingsMs' => ['abrir_nota','pessoas','cep','servico','tributacao','resumo','transmissao','confirmacao'],
                'accessTimingsMs' => ['iniciar_navegador','abrir_portal','autenticar','confirmar_identidade','selecionar_representacao'],
                'counters' => ['requests','navigations','cepQueries']] as $grupo => $chaves) {
                foreach ($chaves as $chave) {
                    $valor = $resultado[$grupo][$chave] ?? null;
                    if (is_int($valor) && $valor >= 0 && $valor <= 1000000) $metricas[$grupo][$chave] = $valor;
                }
            }
            if (is_int($resultado['operationMs'] ?? null) && $resultado['operationMs'] >= 0 && $resultado['operationMs'] <= 1000000) {
                $metricas['operationMs'] = $resultado['operationMs'];
            }
            $captura = ! $ok && DiagnosticoEmissaoNfse::guardarCaptura($empresa,$n,$operacao,$resultado['screenshot'] ?? null);
            $motivoCaptura = ! $ok && ! $captura ? DiagnosticoEmissaoNfse::motivoCaptura($resultado) : null;
            DiagnosticoEmissaoNfse::registrar($empresa,$n,$operacao,$acao,'resultado',[
                'estado'=>$p['estado'], 'codigo'=>$p['codigo'], 'mensagem'=>$p['mensagem'],
                'etapa'=>$p['etapa'], 'campo'=>$p['campo'], 'captura'=>$captura, 'captura_motivo'=>$motivoCaptura, 'consultas'=>$consultas,
                'tentativa_emissao'=>$p['tentativa_emissao'] ?? null,
                'duracao_ms'=>$duracaoMs, 'sessao_reutilizada'=>$p['sessao_reutilizada'], 'metricas'=>$metricas,
            ]);
            $p['diagnostico_registrado'] = true;
            $n->portal = $p;
            $n->save();

            return $n;
        });
    }
}
