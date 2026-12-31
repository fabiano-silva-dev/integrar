<?php

namespace App\Services\EmissorVirtual;

use App\Models\Empresa;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\Remetente;
use App\Models\EmissorVirtual\Solicitacao;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Tomador;
use App\Models\User;
use App\Services\Nfse\ConferenciaNfse;
use App\Services\Nfse\EmissaoApiNfse;
use App\Services\Nfse\EmissaoLoteNfse;
use App\Services\Nfse\ExigenciaEnderecoTomadorNfse;
use App\Services\Nfse\NotaPortalNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\SessaoPortalNfse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Executa a solicitação confirmada em nome do responsável da empresa. Revalida autorização,
 * configuração e resumo antes de qualquer gravação; uma solicitação gera no máximo uma nota.
 */
class EmissaoEmissorVirtual
{
    public function __construct(
        private readonly AutorizacaoEmissorVirtual $autorizacao,
        private readonly EventosEmissorVirtual $eventos,
        private readonly MensageiroEmissorVirtual $mensageiro,
    ) {}

    public function executar(int $solicitacaoId): void
    {
        $solicitacao = DB::transaction(function () use ($solicitacaoId) {
            $s = Solicitacao::withoutGlobalScopes()->lockForUpdate()->find($solicitacaoId);
            if (! $s || $s->simulacao || $s->estado !== 'confirmada' || ! $s->confirmada_hash || $s->confirmada_hash !== $s->resumo_hash) {
                return null;
            }
            $s->forceFill(['estado' => 'emitindo'])->save();

            return $s;
        });
        if (! $solicitacao) {
            return; // Já processada ou não confirmada: nunca repetir a emissão.
        }
        $operadoraId = (int) $solicitacao->empresa_operadora_id;
        $empresa = $this->autorizacao->empresa($operadoraId, (int) $solicitacao->empresa_id);
        $motivo = $this->revalidar($solicitacao, $empresa);
        if ($motivo !== null) {
            $this->finalizar($solicitacao, 'pendente', $motivo,
                'Não foi possível emitir pelo WhatsApp neste momento. O escritório vai verificar o pedido.');

            return;
        }
        $responsavel = User::query()->find((int) $solicitacao->responsavel_id);
        // Decidido uma vez por emissão: uma troca de liberação no meio não mistura rascunho e envio ao portal.
        $real = LiberacaoEmissorVirtual::emissaoReal($operadoraId);
        $nota = null;
        try {
            $nota = $this->autorizacao->comoResponsavel($responsavel, $operadoraId, (int) $empresa->id,
                fn () => $this->processar($solicitacao, $empresa, $real));
        } catch (ValidationException $e) {
            $mensagem = mb_substr((string) collect($e->errors())->flatten()->first(), 0, 500);
            $this->concluirFalha($solicitacao, $mensagem !== '' ? $mensagem : 'Dados não aceitos.');

            return;
        } catch (\Throwable $e) {
            // Exceções do portal podem conter credenciais: registra-se apenas o tipo.
            $this->concluirFalha($solicitacao, 'Falha técnica ('.class_basename($e).').');

            return;
        }
        if (is_string($nota)) {
            // Nada foi transmitido: quem pediu não viu essa nota no resumo e decide se faz outro pedido.
            $this->finalizar($solicitacao, 'rejeitada', $nota,
                'Enquanto eu emitia, surgiu outra nota igual para este cliente. Para não repetir, esta não foi emitida. Se quiser emitir mesmo assim, envie o pedido de novo.');

            return;
        }
        if ($nota === null) {
            // Pela API nacional a transmissão segue no lote, em segundo plano: o resultado é acompanhado à parte.
            $this->eventos->registrar($operadoraId, (int) $empresa->id, 'enviada_api',
                ['nota_id' => $solicitacao->nota_id, 'lote_id' => $solicitacao->refresh()->dados['lote_id'] ?? null], $solicitacao->id, (int) $solicitacao->responsavel_id);
            \App\Jobs\EmissorVirtual\AcompanharEmissaoApiEmissorVirtualJob::dispatch((int) $solicitacao->id, 1)
                ->delay(now()->addSeconds(\App\Jobs\EmissorVirtual\AcompanharEmissaoApiEmissorVirtualJob::intervalo(1)));

            return;
        }
        $this->concluir($solicitacao, $nota, $real);
    }

    /**
     * Resultado de uma nota enviada pela API nacional: lido da nota e do item do lote, como a Central mostra.
     * Devolve true quando a solicitação está encerrada e não precisa mais ser acompanhada.
     */
    public function acompanharApi(int $solicitacaoId): bool
    {
        $solicitacao = Solicitacao::withoutGlobalScopes()->find($solicitacaoId);
        if (! $solicitacao || $solicitacao->estado !== 'emitindo') {
            return true;
        }
        $nota = Nota::withoutGlobalScopes()->where('empresa_operadora_id', $solicitacao->empresa_operadora_id)
            ->where('empresa_id', $solicitacao->empresa_id)->find($solicitacao->nota_id);
        $loteId = (int) (($solicitacao->dados ?? [])['lote_id'] ?? 0);
        if (! $nota || $loteId === 0) {
            $this->concluirFalha($solicitacao, 'Emissão não localizada.');

            return true;
        }
        if ($nota->status === 'emitida') {
            $this->concluir($solicitacao, $nota);

            return true;
        }
        $lote = Lote::withoutGlobalScopes()->where('empresa_operadora_id', $solicitacao->empresa_operadora_id)
            ->where('empresa_id', $solicitacao->empresa_id)->find($loteId);
        $item = ($lote?->emissao['itens'] ?? [])[$nota->id] ?? [];
        if (in_array($item['status'] ?? '', ['erro', 'incerta'], true)) {
            $this->concluirFalha($solicitacao, mb_substr((string) ($item['mensagem'] ?? 'A emissão não foi concluída.'), 0, 500));

            return true;
        }
        if (! $lote || $lote->status !== 'emitindo') {
            $this->concluirFalha($solicitacao, 'A emissão foi interrompida antes de concluir.');

            return true;
        }

        return false;
    }

    /** O lote não respondeu no tempo de acompanhamento: o escritório confere antes de qualquer nova tentativa. */
    public function acompanhamentoEsgotado(int $solicitacaoId): void
    {
        $solicitacao = Solicitacao::withoutGlobalScopes()->find($solicitacaoId);
        if ($solicitacao?->estado === 'emitindo' && ! $this->acompanharApi($solicitacaoId)) {
            $this->finalizar($solicitacao, 'incerta', 'Emissão pela API sem resultado no tempo de acompanhamento.',
                'A emissão ainda não foi confirmada. O escritório vai conferir antes de qualquer nova tentativa.');
        }
    }

    /** Job encerrado por tempo ou erro inesperado com a solicitação ainda em emissão. */
    public function interrompida(int $solicitacaoId): void
    {
        $solicitacao = Solicitacao::withoutGlobalScopes()->find($solicitacaoId);
        if ($solicitacao?->estado === 'emitindo') {
            $this->concluirFalha($solicitacao, 'Processamento interrompido.');
        }
    }

    private function revalidar(Solicitacao $solicitacao, ?Empresa $empresa): ?string
    {
        if (! $empresa) {
            return 'empresa_indisponivel';
        }
        if ($solicitacao->remetente_id) {
            $remetente = Remetente::withoutGlobalScopes()->where('empresa_operadora_id', $solicitacao->empresa_operadora_id)
                ->where('empresa_id', $empresa->id)->find($solicitacao->remetente_id);
            $bloqueio = $remetente ? $this->autorizacao->motivoBloqueio($remetente) : 'remetente_revogado';
            if ($bloqueio !== null) {
                return $bloqueio;
            }
        }
        $config = Configuracao::withoutGlobalScopes()->where('empresa_operadora_id', $solicitacao->empresa_operadora_id)
            ->where('empresa_id', $empresa->id)->first();
        if (! $config || ! $config->ativo || (int) $config->versao !== (int) $solicitacao->versao_config) {
            return 'configuracao_alterada';
        }
        if ((int) $config->responsavel_id !== (int) $solicitacao->responsavel_id
            || ! $this->autorizacao->responsavelValido((int) $solicitacao->responsavel_id, $empresa)
            || $this->autorizacao->versaoAcesso((int) $solicitacao->responsavel_id) !== (int) $solicitacao->versao_acesso) {
            return 'responsavel_alterado';
        }
        if ($config->teto_valor !== null && (float) ($solicitacao->resumo['valor'] ?? 0) > (float) $config->teto_valor) {
            return 'acima_do_teto';
        }
        // O tomador confirmado precisa continuar sendo o mesmo cadastro (documento) e estar ativo.
        $tomadorId = (int) ($solicitacao->resumo['tomador_id'] ?? 0);
        if ($tomadorId > 0) {
            $tomador = Tomador::daEmpresa($empresa)->find($tomadorId);
            if (! $tomador || ! $tomador->ativo
                || preg_replace('/\D/', '', (string) $tomador->documento) !== preg_replace('/\D/', '', (string) ($solicitacao->resumo['documento'] ?? ''))) {
                return 'tomador_alterado';
            }
        }

        return null;
    }

    /** @return Nota|string|null  a nota concluída; o motivo de pendência; ou null quando seguiu para o lote da API */
    private function processar(Solicitacao $solicitacao, Empresa $empresa, bool $real): Nota|string|null
    {
        $resumo = (array) $solicitacao->resumo;
        $preparo = app(PreparacaoNfse::class);
        $tomadorId = $this->tomador($solicitacao, $empresa, $resumo);
        $nota = $preparo->salvarRascunho((int) $empresa->id, (string) $solicitacao->intencao, [
            'tomador_id' => $tomadorId, 'servico_id' => (int) $resumo['servico_id'], 'competencia' => (string) $resumo['competencia'],
            'descricao' => (string) $resumo['descricao'], 'valor' => (string) $resumo['valor'],
        ]);
        $solicitacao->forceFill(['nota_id' => $nota->id])->save();
        if (! $real) {
            return $nota;
        }
        if (app(NotaIgualEmissorVirtual::class)->novas($empresa, ['tomador_id' => $tomadorId] + $resumo, (int) $nota->id)) {
            return 'nota_igual_posterior';
        }
        // Mesma regra da emissão em lote: só bloqueia quando o endereço é exigido (ExigenciaEnderecoTomadorNfse).
        $exigencia = app(ExigenciaEnderecoTomadorNfse::class)->daNota($nota);
        $faltantes = ExigenciaEnderecoTomadorNfse::exige($exigencia) ? ExigenciaEnderecoTomadorNfse::faltantes((array) ($nota->snapshot['tomador'] ?? [])) : [];
        if ($faltantes) {
            throw ValidationException::withMessages(['endereco' => 'Endereço do tomador incompleto: '.implode(', ', $faltantes).'.']);
        }
        if (EmissaoApiNfse::canalApi($empresa)) {
            return $this->enviarParaApi($solicitacao, $empresa, $nota);
        }
        $portal = app(NotaPortalNfse::class);
        $sessao = new SessaoPortalNfse(300);
        try {
            $nota = $portal->executar((int) $empresa->id, (int) $nota->id, 'salvar', (int) $nota->versao, sessao: $sessao);
            if (($nota->portal['estado'] ?? '') === 'salva') {
                $nota = $portal->executar((int) $empresa->id, (int) $nota->id, 'emitir', (int) $nota->versao, sessao: $sessao);
            }
        } finally {
            $sessao->encerrar();
        }

        return $nota;
    }

    /**
     * Mesmo caminho da emissão individual da Central: um lote só com a nota, transmitido pelo worker da API
     * em nome do responsável. A justificativa de nota igual registra a decisão de quem pediu, avisado no resumo.
     */
    private function enviarParaApi(Solicitacao $solicitacao, Empresa $empresa, Nota $nota): ?string
    {
        $conferencia = app(ConferenciaNfse::class);
        $ids = $solicitacao->resumo['nota_igual']['ids'] ?? [];
        $justificativa = match (true) {
            $ids !== [] => mb_substr('Emissão confirmada pelo solicitante no WhatsApp, avisado das notas iguais (internas #'.implode(', #', $ids).').', 0, 1000),
            // Só restam iguais canceladas: as demais já foram barradas antes de chegar aqui.
            $conferencia->alertas($empresa, $nota) !== [] => 'As notas iguais desta competência estão canceladas.',
            default => '',
        };
        DB::transaction(function () use ($solicitacao, $empresa, $nota, $conferencia, $justificativa) {
            $lote = $conferencia->prepararLote((int) $empresa->id, $nota->competencia->format('Y-m'), [$nota->id => (int) $nota->versao], $justificativa);
            app(EmissaoLoteNfse::class)->iniciar((int) $empresa->id, (int) $lote->id);
            $solicitacao->forceFill(['dados' => [...(array) $solicitacao->dados, 'lote_id' => (int) $lote->id]])->save();
        });

        return null;
    }

    /** Usa o tomador existente; cadastra ou completa o endereço só quando o resumo confirmado previu isso. */
    private function tomador(Solicitacao $solicitacao, Empresa $empresa, array $resumo): int
    {
        $novo = $resumo['novo_tomador'] ?? null;
        if (! $novo) {
            return (int) $resumo['tomador_id'];
        }
        $preparo = app(PreparacaoNfse::class);
        $existente = Tomador::daEmpresa($empresa)->where('documento', $novo['documento'])->first();
        if ($existente && (int) $existente->id !== (int) ($novo['atualizar_id'] ?? 0) && ! $existente->enderecoIncompleto()) {
            return (int) $existente->id; // Cadastrado no intervalo: o cadastro do escritório prevalece.
        }
        $base = $existente ? $existente->only(['documento', 'nome', 'email', 'telefone', 'codigo_externo', 'inscricao_municipal', 'ativo']) : [
            'documento' => $novo['documento'], 'nome' => $novo['nome'], 'email' => $novo['email'] ?? null, 'ativo' => true,
        ];
        $tomador = $preparo->salvarTomador((int) $empresa->id, $existente?->id, array_merge($base, array_intersect_key((array) $novo['endereco'],
            array_flip(['cep', 'logradouro', 'numero', 'complemento', 'bairro', 'codigo_municipio_ibge', 'uf']))));
        $this->eventos->registrar((int) $solicitacao->empresa_operadora_id, (int) $empresa->id,
            $existente ? 'tomador_atualizado' : 'tomador_cadastrado', ['tomador_id' => $tomador->id], $solicitacao->id, (int) $solicitacao->responsavel_id);

        return (int) $tomador->id;
    }

    private function concluir(Solicitacao $solicitacao, Nota $nota, bool $real = true): void
    {
        if (! $real && $nota->status === 'rascunho') {
            $this->finalizar($solicitacao, 'rascunho_criado', null, null);

            return;
        }
        if ($nota->status === 'emitida') {
            $this->finalizar($solicitacao, 'emitida', null, 'Nota emitida com sucesso. Valor: R$ '.ConversaEmissorVirtual::moeda($nota->valor).'.');
            \App\Jobs\EmissorVirtual\EntregarNotaEmissorVirtualJob::dispatch((int) $solicitacao->id);

            return;
        }
        $this->concluirFalha($solicitacao, mb_substr((string) ($nota->portal['mensagem'] ?? 'O portal não concluiu a emissão.'), 0, 500));
    }

    /** Se houve tentativa de transmissão, o resultado é incerto: nunca sugerir nova emissão. */
    private function concluirFalha(Solicitacao $solicitacao, string $mensagem): void
    {
        $nota = $solicitacao->nota_id ? Nota::withoutGlobalScopes()->where('empresa_operadora_id', $solicitacao->empresa_operadora_id)
            ->where('empresa_id', $solicitacao->empresa_id)->find($solicitacao->nota_id) : null;
        $portal = $nota?->portal ?? [];
        if ($nota?->status === 'emitida') {
            $this->concluir($solicitacao, $nota);

            return;
        }
        if (in_array($portal['estado'] ?? '', ['incerta', 'salvando', 'emitindo', 'emitida'], true) || ! empty($portal['tentativa_emissao'])) {
            $this->finalizar($solicitacao, 'incerta', $mensagem,
                'Não consegui confirmar se a nota foi emitida. O escritório vai conferir no portal antes de qualquer nova tentativa.');

            return;
        }
        $this->finalizar($solicitacao, 'rejeitada', $mensagem,
            'A nota não foi emitida. O escritório vai verificar e entrar em contato.');
    }

    private function finalizar(Solicitacao $solicitacao, string $estado, ?string $erro, ?string $aviso): void
    {
        $solicitacao->forceFill(['estado' => $estado, 'erro' => $erro])->save();
        $this->eventos->registrar((int) $solicitacao->empresa_operadora_id, $solicitacao->empresa_id, $estado,
            array_filter(['nota_id' => $solicitacao->nota_id, 'motivo' => $erro]), $solicitacao->id, (int) $solicitacao->responsavel_id ?: null);
        if ($listaId = (int) ($solicitacao->dados['lista_id'] ?? 0)) {
            // Nota de uma lista: um só aviso no fim, com o resultado de todas.
            app(ListaEmissorVirtual::class)->avancar($listaId);

            return;
        }
        if ($aviso !== null) {
            $this->mensageiro->avisar($solicitacao, $aviso);
        }
    }
}
