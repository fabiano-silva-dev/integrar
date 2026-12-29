<?php

namespace App\Services\Nfse;

use App\Jobs\Nfse\EmitirNotaLoteJob;
use App\Models\Empresa;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\ConferenciaEvento;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmissaoLoteNfse
{
    public static function podeEmitirNota(Lote $lote, Nota $nota): bool
    {
        $item = $lote->emissao['itens'][$nota->id] ?? [];
        $portal = $nota->portal ?? [];

        return (int) $nota->lote_id === $lote->id && $nota->status === 'em_lote'
            && in_array($lote->status, ['preparado', 'com_pendencias', 'interrompido'], true)
            && in_array($item['status'] ?? 'pendente', ['pendente', 'erro'], true)
            && ! in_array($portal['estado'] ?? '', ['incerta', 'salvando', 'emitindo', 'emitida'], true)
            && empty($portal['tentativa_emissao']) && empty($portal['comando_emissao_registrado']) && empty($portal['chave']);
    }

    public function iniciar(int $empresaId, int $loteId, ?int $notaId = null, ?int $versao = null): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir() && (int) session('empresa_selecionada_id') === $empresaId, 403);
        $empresa = app(AcessoEmissaoNfse::class)->empresaIndividual($empresaId);
        if (EmissaoApiNfse::canalApi($empresa)) {
            $hash = app(EmissaoApiNfse::class)->hashAcesso($empresa);
        } else {
            $entrada = app(ValidacaoPortalNfse::class)->entradaParaNota($empresaId);
            $hash = hash_hmac('sha256', json_encode($entrada, JSON_THROW_ON_ERROR), (string) config('app.key'));
            unset($entrada);
        }
        DB::transaction(function () use ($empresa, $loteId, $hash, $notaId, $versao) {
            $empresa = Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            $lote = Lote::daEmpresa($empresa)->lockForUpdate()->findOrFail($loteId);
            if (! in_array($lote->status, ['preparado', 'com_pendencias', 'interrompido'], true)
                || Lote::daEmpresa($empresa)->where('status', 'emitindo')->exists()
                || ! Configuracao::daEmpresa($empresa)->where('habilitado_preparo', true)->exists()) {
                $this->falhar('Lote indisponível ou outra emissão em andamento nesta empresa.');
            }
            $itens = $lote->emissao['itens'] ?? [];
            $notas = Nota::daEmpresa($empresa)->where('lote_id', $lote->id)->orderBy('id')->lockForUpdate()->get();
            $liberadas = collect($itens)->where('status', 'liberada')->count();
            if ($notas->count() + $liberadas !== (int) $lote->quantidade) {
                $this->falhar('Os itens do lote mudaram. Confira antes de emitir.');
            }
            $versoes = collect($lote->snapshot)->keyBy('id');
            if ($notaId !== null) {
                $selecionada = $notas->find($notaId);
                if (! $selecionada || ! self::podeEmitirNota($lote, $selecionada)
                    || (int) $selecionada->versao !== $versao
                    || ! $versoes->has($notaId)
                    || (int) $selecionada->versao !== (int) ($itens[$notaId]['versao'] ?? ((int) $versoes->get($notaId)['versao'] + 1))) {
                    $this->falhar('Nota indisponível ou alterada. Confira antes de emitir.');
                }
            }
            foreach ($notas as $nota) {
                if ($notaId !== null && $nota->id !== $notaId) {
                    // Preservar o estado das outras notas, sem colocá-las nesta execução.
                    $itens[$nota->id] = $nota->status === 'emitida' ? ['status' => 'emitida']
                        : ($itens[$nota->id] ?? ['status' => 'pendente', 'versao' => (int) $versoes->get($nota->id, ['versao' => 0])['versao'] + 1]);
                    continue;
                }
                $anterior = $itens[$nota->id]['status'] ?? '';
                $portal = $nota->portal ?? [];
                if ($nota->status === 'emitida') {
                    $itens[$nota->id] = ['status' => 'emitida'];
                } elseif (in_array($anterior, ['incerta', 'processando'], true) || in_array($portal['estado'] ?? '', ['incerta', 'salvando', 'emitindo', 'emitida'], true) || ! empty($portal['tentativa_emissao']) || ! empty($portal['comando_emissao_registrado']) || ! empty($portal['chave'])) {
                    $itens[$nota->id] = ['status' => 'incerta', 'mensagem' => 'Confira a emissão diretamente no portal. Reenvio bloqueado.'];
                } elseif ($nota->status !== 'em_lote' || ! $versoes->has($nota->id) || (int) $nota->versao !== (int) ($itens[$nota->id]['versao'] ?? ((int) $versoes->get($nota->id)['versao'] + 1))) {
                    $itens[$nota->id] = ['status' => 'erro', 'mensagem' => 'Nota alterada após a preparação do lote.', 'versao' => $itens[$nota->id]['versao'] ?? ((int) $versoes->get($nota->id, ['versao' => 0])['versao'] + 1)];
                } else {
                    try {
                        app(ConferenciaNfse::class)->atualizarNotaParaEmissao($empresa, $nota, atualizarCadastros: true);
                        $faltantes = $this->enderecoPendente($nota);
                        $itens[$nota->id] = $faltantes
                            ? ['status' => 'erro', 'versao' => (int) $nota->versao, 'codigo' => 'ENDERECO_INCOMPLETO', 'mensagem' => $faltantes]
                            : ['status' => 'pendente', 'versao' => (int) $nota->versao];
                    } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
                        $itens[$nota->id] = ['status' => 'erro', 'versao' => (int) $nota->versao, 'mensagem' => 'Tomador ou serviço indisponível. Confira os cadastros da nota.'];
                    }
                }
            }
            $token = (string) Str::uuid();
            $execucao = ['token' => $token, 'usuario_id' => (int) auth()->id(), 'acesso_hash' => $hash,
                'inicio' => now()->toDateTimeString(), 'itens' => $itens];
            if ($notaId !== null) {
                $execucao['nota_individual_id'] = $notaId;
            }
            $proxima = $this->proxima($execucao);
            if ($proxima === null) {
                if (collect($itens)->contains('status', 'incerta') && $lote->status === 'com_pendencias') {
                    $this->falhar('Nenhuma nota disponível para reenvio. Confira as emissões incertas diretamente no portal.');
                }
                $execucao['fim'] = now()->toDateTimeString();
                $lote->update(['status' => 'com_pendencias', 'emissao' => $execucao]);
                return;
            }
            $lote->update(['status' => 'emitindo', 'emissao' => $execucao]);
            $this->despachar((int) $empresa->empresa_operadora_id, $empresa->id, $lote->id, $proxima, $token);
        });
    }

    public function atualizarNota(int $empresaId, int $loteId, int $notaId, int $versao): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir() && (int) session('empresa_selecionada_id') === $empresaId, 403);
        $empresa = app(AcessoEmissaoNfse::class)->empresaIndividual($empresaId);
        DB::transaction(function () use ($empresa, $loteId, $notaId, $versao) {
            $empresa = Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            $lote = Lote::daEmpresa($empresa)->lockForUpdate()->findOrFail($loteId);
            $execucao = $lote->emissao ?? [];
            $nota = Nota::daEmpresa($empresa)->where('lote_id', $loteId)->where('status', 'em_lote')->lockForUpdate()->findOrFail($notaId);
            if (! in_array($lote->status, ['preparado', 'com_pendencias', 'interrompido'], true)
                || ! in_array($execucao['itens'][$notaId]['status'] ?? 'pendente', ['erro', 'pendente'], true)
                || (int) $nota->versao !== $versao) {
                $this->falhar('Nota indisponível para atualizar. Confira a situação do lote.');
            }
            app(ConferenciaNfse::class)->atualizarNotaParaEmissao($empresa, $nota, true, true);
            $execucao['itens'][$notaId] = ['status' => 'pendente', 'versao' => (int) $nota->versao, 'mensagem' => 'Configurações recarregadas. Confira a nota antes de emitir.'];
            $lote->update(['emissao' => $execucao]);
        });
    }

    public function liberarParaCorrecao(int $empresaId, int $loteId, int $notaId): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir() && (int) session('empresa_selecionada_id') === $empresaId, 403);
        $empresa = app(AcessoEmissaoNfse::class)->empresaIndividual($empresaId);
        DB::transaction(function () use ($empresa, $loteId, $notaId) {
            Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            $lote = Lote::daEmpresa($empresa)->lockForUpdate()->findOrFail($loteId);
            $e = $lote->emissao ?? [];
            $nota = Nota::daEmpresa($empresa)->where('lote_id', $loteId)->lockForUpdate()->findOrFail($notaId);
            $recuperavel = DiagnosticoEmissaoNfse::recuperavel($nota) && ($e['itens'][$notaId]['status'] ?? '') === 'incerta';
            if (! in_array($lote->status, ['com_pendencias', 'interrompido'], true)
                || Lote::daEmpresa($empresa)->where('status', 'emitindo')->exists()
                || (! $recuperavel && ! in_array($e['itens'][$notaId]['status'] ?? '', ['erro', 'pendente'], true))
                || $nota->status !== 'em_lote' || ! empty($nota->portal['tentativa_emissao'])
                || (! $recuperavel && in_array($nota->portal['estado'] ?? '', ['salvando', 'emitindo', 'emitida', 'incerta'], true))) {
                $this->falhar('Não é possível liberar esta nota com segurança.');
            }
            $antes = $nota->only(['status', 'lote_id', 'versao', 'snapshot']);
            if ($recuperavel) {
                $p = $nota->portal;
                DiagnosticoEmissaoNfse::registrar($empresa,$nota,(string) ($p['operacao'] ?? 'legado'),'salvar','resultado',[
                    'estado'=>'erro', 'codigo'=>$p['codigo'], 'mensagem'=>$p['mensagem'] ?? '', 'tentativa_emissao'=>false,
                    'data_original'=>$p['dados_envio']['data'] ?? null,
                ]);
                DiagnosticoEmissaoNfse::registrar($empresa,$nota,(string) ($p['operacao'] ?? 'legado'),'salvar','recuperacao',[
                    'mensagem'=>'Bloqueio anterior corrigido: falha ao salvar, sem transmissão registrada.',
                ]);
                $p['estado'] = 'erro';
                $p['diagnostico_registrado'] = true;
                $nota->portal = $p;
            }
            $nota->status = 'rascunho';
            $nota->lote_id = null;
            $nota->versao++;
            $nota->save();
            $evento = new ConferenciaEvento(['nota_id' => $nota->id, 'usuario_id' => auth()->id(),
                'acao' => 'liberar_correcao_lote', 'antes' => $antes, 'depois' => $nota->only(['status', 'lote_id', 'versao', 'snapshot'])]);
            $evento->empresa_id = $empresa->id;
            $evento->empresa_operadora_id = $empresa->empresa_operadora_id;
            $evento->save();
            $e['itens'][$notaId] = ['status' => 'liberada', 'mensagem' => 'Liberada para correção e nova conferência.', 'registro' => $antes, 'dados_envio' => $nota->portal['dados_envio'] ?? null];
            $lote->update(['emissao' => $e]);
        });
    }

    private function despachar(int $operadoraId, int $empresaId, int $loteId, int $notaId, string $token): void
    {
        EmitirNotaLoteJob::dispatch($operadoraId, $empresaId, $loteId, $notaId, $token)->beforeCommit();
    }

    private function query(int $operadoraId, int $empresaId, int $loteId)
    {
        return Lote::withoutGlobalScope('operadora')->where('empresa_operadora_id', $operadoraId)->where('empresa_id', $empresaId)->whereKey($loteId);
    }

    /**
     * Mensagem de bloqueio quando o endereço do tomador é exigido e está incompleto; null quando a nota pode seguir.
     * Endereço dispensável não bloqueia: a DPS sai sem o grupo do endereço (ExigenciaEnderecoTomadorNfse).
     */
    private function enderecoPendente(Nota $nota): ?string
    {
        $avaliacao = app(ExigenciaEnderecoTomadorNfse::class)->daNota($nota);
        $faltantes = ExigenciaEnderecoTomadorNfse::exige($avaliacao) ? ExigenciaEnderecoTomadorNfse::faltantes((array) ($nota->snapshot['tomador'] ?? [])) : [];

        return $faltantes ? 'Endereço do tomador incompleto: '.implode(', ', $faltantes).'. Exigido por: '.ExigenciaEnderecoTomadorNfse::descreverMotivos($avaliacao).'.' : null;
    }

    private function proxima(array $execucao): ?int
    {
        foreach ($execucao['itens'] as $id => $item) {
            if ($item['status'] === 'pendente' && (! isset($execucao['nota_individual_id']) || (int) $id === (int) $execucao['nota_individual_id'])) {
                return (int) $id;
            }
        }
        return null;
    }

    public function processar(int $operadoraId, int $empresaId, int $loteId, int $notaId, string $token, int $tempoMaximo = 340): void
    {
        $inicio = hrtime(true);
        $reinicioFila = Cache::get('illuminate:queue:restart');
        $notaInicial = $notaId;
        $sessao = new SessaoPortalNfse($tempoMaximo - 20);
        try {
            do {
                $notaId = $this->processarNota($operadoraId, $empresaId, $loteId, $notaId, $token, $sessao, $notaInicial,
                    fn () => $sessao->podeReutilizar() && (hrtime(true) - $inicio) / 1000000000 < $tempoMaximo - 360
                        && Cache::get('illuminate:queue:restart') === $reinicioFila);
            } while ($notaId !== null);
        } finally {
            $sessao->encerrar();
        }
    }

    private function processarNota(int $operadoraId, int $empresaId, int $loteId, int $notaId, string $token, SessaoPortalNfse $sessao, int $notaInicial, callable $continuar): ?int
    {
        $execucao = DB::transaction(function () use ($operadoraId, $empresaId, $loteId, $notaId, $token, $notaInicial) {
            $lote = $this->query($operadoraId, $empresaId, $loteId)->lockForUpdate()->first();
            $e = $lote?->emissao ?? [];
            if (! $lote || $lote->status !== 'emitindo' || ($e['token'] ?? '') !== $token
                || ($e['itens'][$notaId]['status'] ?? '') !== 'pendente' || $this->proxima($e) !== $notaId
                || collect($e['itens'])->contains(fn ($i) => $i['status'] === 'processando')) {
                return null;
            }
            if (! empty($e['parar_solicitado'])) {
                $lote->update(['status'=>'interrompido']);
                return null;
            }
            $e['itens'][$notaId]['status'] = 'processando';
            $e['itens'][$notaId]['job_origem'] = $notaInicial;
            $lote->update(['emissao' => $e]);

            return $e;
        });
        if (! $execucao) {
            return null;
        }

        $guard = Auth::guard();
        $usuarioAnterior = $guard->user();
        $sessaoAnterior = session()->only(['operadora_context_id', 'empresa_selecionada_id']);
        $resultado = ['status' => 'erro', 'mensagem' => 'Não foi possível processar a nota. Confira os dados.'];
        try {
            $usuario = User::find($execucao['usuario_id']);
            if (! $usuario || ! $usuario->podeAcessarSistema() || (! $usuario->isSuperAdmin() && (int) $usuario->empresa_operadora_id !== $operadoraId)) {
                throw ValidationException::withMessages(['lote' => 'O usuário responsável não possui mais acesso à empresa.']);
            }
            $guard->setUser($usuario);
            session(['operadora_context_id' => $operadoraId, 'empresa_selecionada_id' => $empresaId]);
            $empresa = app(AcessoEmissaoNfse::class)->empresaIndividual($empresaId);
            abort_unless((int) $empresa->empresa_operadora_id === $operadoraId && Configuracao::daEmpresa($empresa)->where('habilitado_preparo', true)->exists(), 403);
            $nota = Nota::daEmpresa($empresa)->where('lote_id', $loteId)->findOrFail($notaId);
            $versao = (int) $execucao['itens'][$notaId]['versao'];
            $pendente = $this->enderecoPendente($nota);
            if ($pendente !== null) {
                throw ValidationException::withMessages(['endereco' => $pendente]);
            }
            if (EmissaoApiNfse::canalApi($empresa)) {
                $nota = app(EmissaoApiNfse::class)->emitir($empresaId, $notaId, $versao, $loteId, $token);
            } else {
                $portal = app(NotaPortalNfse::class);
                $nota = $portal->executar($empresaId, $notaId, 'salvar', $versao, $loteId, $token, sessao: $sessao);
                if (($nota->portal['estado'] ?? '') === 'salva') {
                    $nota = $portal->executar($empresaId, $notaId, 'emitir', $versao, $loteId, $token, sessao: $sessao);
                }
            }
            $resultado = $this->resultadoNota($nota);
        } catch (ValidationException $e) {
            $resultado['erros'] = collect($e->errors())->flatten()->map(fn ($mensagem) => mb_substr((string) $mensagem, 0, 1000))->values()->all();
            $resultado['mensagem'] = $resultado['erros'][0] ?? 'Confira os dados fiscais.';
            $resultado['etapa'] = 'conferir_nota';
            if (isset($empresa, $nota)) {
                DiagnosticoEmissaoNfse::registrar($empresa, $nota, (string) Str::uuid(), 'salvar', 'resultado', [
                    'estado' => 'erro', 'codigo' => 'VALIDACAO_LOCAL', 'etapa' => 'conferir_nota',
                    'mensagem' => mb_substr(implode(' ', $resultado['erros']), 0, 2500),
                    'tentativa_emissao' => false,
                ]);
            }
        } catch (\Throwable) {
            // Não registrar exceções que possam incluir credenciais.
        } finally {
            $nota = Nota::withoutGlobalScope('operadora')->where('empresa_operadora_id', $operadoraId)->where('empresa_id', $empresaId)->where('lote_id', $loteId)->find($notaId);
            if ($nota && ($nota->status === 'emitida' || in_array($nota->portal['estado'] ?? '', ['incerta', 'salvando', 'emitindo', 'emitida'], true) || ! empty($nota->portal['tentativa_emissao']))) {
                $resultado = $this->resultadoNota($nota);
            }
            session()->forget(['operadora_context_id', 'empresa_selecionada_id']);
            session($sessaoAnterior);
            $usuarioAnterior ? $guard->setUser($usuarioAnterior) : $guard->forgetUser();
        }
        if ($nota && $resultado['status'] === 'erro') {
            try {
                // Fora da transação: a conferência do CEP consulta serviços externos.
                $cep = app(CepRejeitadoNfse::class)->diagnosticar($nota, (string) ($resultado['mensagem'] ?? ''));
                if ($cep) {
                    $resultado['cep'] = $cep;
                }
            } catch (\Throwable) {
                // O diagnóstico é auxiliar: a rejeição continua registrada sem ele.
            }
        }
        return DB::transaction(function () use ($operadoraId, $empresaId, $loteId, $notaId, $token, $resultado, $continuar) {
            $lote = $this->query($operadoraId, $empresaId, $loteId)->lockForUpdate()->first();
            $e = $lote?->emissao ?? [];
            if (! $lote || $lote->status !== 'emitindo' || ($e['token'] ?? '') !== $token || ($e['itens'][$notaId]['status'] ?? '') !== 'processando') {
                return null;
            }
            $e['itens'][$notaId] = $resultado + ['versao' => $e['itens'][$notaId]['versao'], 'finalizado_em' => now()->toDateTimeString()];
            $proxima = $this->proxima($e);
            if ($proxima !== null) {
                if (! empty($e['parar_solicitado'])) {
                    $e['fim'] = now()->toDateTimeString();
                    $lote->update(['emissao'=>$e, 'status'=>'interrompido']);
                    return null;
                }
                $lote->update(['emissao' => $e]);
                // Reservar até 300s de portal e margem para concluir outra nota antes do timeout da fila.
                if ($continuar()) {
                    return $proxima;
                }
                $this->despachar($operadoraId, $empresaId, $loteId, $proxima, $token);
            } else {
                $e['fim'] = now()->toDateTimeString();
                $lote->update(['emissao' => $e, 'status' => collect($e['itens'])->every(fn ($i) => $i['status'] === 'emitida') ? 'concluido' : 'com_pendencias']);
            }
            return null;
        });
    }

    private function resultadoNota(Nota $nota): array
    {
        if ($nota->status === 'emitida') {
            return ['status' => 'emitida'];
        }
        $p = $nota->portal ?? [];
        $diagnostico = ['etapa'=>$p['etapa'] ?? '', 'campo'=>$p['campo'] ?? '', 'codigo'=>$p['codigo'] ?? ''];
        if (in_array($p['estado'] ?? '', ['incerta','salvando','emitindo','emitida'], true) || ! empty($p['tentativa_emissao'])) {
            return ['status'=>'incerta','mensagem'=>($p['canal'] ?? null) === 'api'
                ? (string) ($p['mensagem'] ?? 'Resultado não confirmado pela SEFIN. Use “Consultar na SEFIN”; não emita novamente.')
                : 'Resultado não confirmado. Consulte o portal antes de qualquer nova emissão. '.($p['mensagem'] ?? '')] + $diagnostico;
        }
        return ['status'=>'erro','mensagem'=>mb_substr((string) ($p['mensagem'] ?? 'Confira os dados da nota e o acesso ao portal.'),0,1000)] + $diagnostico;
    }

    public function interromper(int $operadoraId, int $empresaId, int $loteId, int $notaId, string $token): void
    {
        DB::transaction(function () use ($operadoraId, $empresaId, $loteId, $notaId, $token) {
            $lote = $this->query($operadoraId, $empresaId, $loteId)->lockForUpdate()->first();
            $e = $lote?->emissao ?? [];
            // Um timeout no bloco deve proteger a nota que estava em execução, não a primeira já concluída.
            foreach ($e['itens'] ?? [] as $id => $item) {
                if (($item['status'] ?? '') === 'processando' && (int) ($item['job_origem'] ?? $id) === $notaId) {
                    $notaId = (int) $id;
                    break;
                }
            }
            if (! $lote || $lote->status !== 'emitindo' || ($e['token'] ?? '') !== $token || ! in_array($e['itens'][$notaId]['status'] ?? '', ['processando', 'pendente'], true)) {
                return;
            }
            if ($e['itens'][$notaId]['status'] === 'processando') {
                $nota = Nota::withoutGlobalScope('operadora')->where('empresa_operadora_id', $operadoraId)->where('empresa_id', $empresaId)->where('lote_id', $loteId)->find($notaId);
                $e['itens'][$notaId] = $nota?->status === 'emitida' ? ['status' => 'emitida'] : ['status' => 'incerta', 'mensagem' => 'Worker interrompido. Confira no portal; reenvio bloqueado.'];
            }
            $lote->update(['status' => 'interrompido', 'emissao' => $e]);
        });
    }

    private function falhar(string $mensagem): never
    {
        throw ValidationException::withMessages(['lote' => $mensagem]);
    }
}
