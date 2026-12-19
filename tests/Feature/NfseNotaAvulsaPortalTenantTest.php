<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Nota;
use App\Models\User;
use App\Services\Nfse\ConferenciaNfse;
use App\Services\Nfse\NotaPortalNfse;
use App\Services\Nfse\PortalWebNfseRunner;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\ValidacaoPortalNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class NfseNotaAvulsaPortalTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;

    private Nota $nota;

    private array $dados;

    protected function setUp(): void
    {
        parent::setUp();
        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $op->id, 'role' => 'admin', 'ativo' => true]));
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true]);
        $tomador = $preparo->salvarTomador($this->empresa->id, null, [
            'documento' => '52998224725', 'nome' => 'Cliente fictício', 'ativo' => true,
            'cep' => '97010000', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS',
            'logradouro' => 'Rua de Teste', 'numero' => '100', 'bairro' => 'Centro',
        ]);
        $servico = $preparo->salvarServico($this->empresa->id, null, ['codigo' => '1', 'nome' => 'Serviço fictício', 'descricao' => 'Serviço fictício', 'codigo_tributacao_nacional' => '171901', 'ativo' => true]);
        $this->dados = ['tomador_id' => $tomador->id, 'servico_id' => $servico->id, 'competencia' => '2026-11-29', 'descricao' => 'Serviço fictício', 'valor' => '10.00',
            'tributacao' => ['municipio_prestacao' => '4308003', 'ibscbs' => '1', 'ind_op' => '100301', 'cst' => '200', 'cclass_trib' => '200052',
                'iss_retido' => '0', 'regime_especial' => '0', 'percentual_federal' => '1.00', 'percentual_estadual' => '0.00', 'percentual_municipal' => '2.00']];
        $this->nota = $preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), $this->dados);
        $this->mock(ValidacaoPortalNfse::class)->shouldReceive('entradaParaNota')->andReturn(['fixture' => true]);
    }

    public function test_perfil_do_servico_usa_regime_vigente_da_empresa_e_preenche_importacoes(): void
    {
        $perfil = function (?int $servicoId, string $vigencia, array $dados) {
            $p = new \App\Models\Nfse\PerfilTributario([
                'escopo' => $servicoId === null ? 'empresa' : 'servico:'.$servicoId,
                'servico_id' => $servicoId, 'vigencia' => $vigencia, 'dados' => $dados,
                'usuario_id' => auth()->id(),
            ]);
            $p->empresa_id = $this->empresa->id;
            $p->empresa_operadora_id = $this->empresa->empresa_operadora_id;
            $p->save();
        };
        $perfil(null, '2026-11-01', ['regime' => 'normal', 'regime_especial' => 'nao']);
        $perfil($this->nota->servico_id, '2026-11-01', [
            'regime' => 'normal', 'regime_especial' => 'sim', 'regime_especial_codigo' => '6',
            'municipio_prestacao' => '4308003', 'iss_retido' => 'nao', 'ibscbs' => 'exigido',
            'cst' => '200', 'cclass_trib' => '200052', 'ind_op' => '100301',
            'percentuais_tributos' => ['pTotTribFed' => '1.00', 'pTotTribEst' => '0.00', 'pTotTribMun' => '2.00'],
        ]);
        $dados = $this->dados;
        unset($dados['tributacao']);
        $nota = app(PreparacaoNfse::class)->salvarRascunho($this->empresa->id, (string) Str::uuid(), $dados);
        $this->assertSame('0', $nota->snapshot['tributacao']['regime_especial']);
        $this->assertSame('200052', $nota->snapshot['tributacao']['cclass_trib']);
        $this->assertSame('0.00', $nota->snapshot['tributacao']['percentual_estadual']);
        $this->assertArrayNotHasKey('irrf', $nota->snapshot['tributacao']);
    }

    public function test_perfil_exclusivo_da_empresa_nao_exige_regras_de_servico(): void
    {
        $perfil = app(\App\Services\Nfse\PerfisTributariosNfse::class)->cadastrar($this->empresa->id, null, '2026-11', [
            'regime' => 'normal', 'regime_especial' => 'nao', 'fundamento' => 'Configuração de teste',
        ], null, null, true, true);
        $this->assertSame('normal', $perfil->dados['regime']);
        $this->assertArrayNotHasKey('iss', $perfil->dados);
    }

    public function test_tributos_incompletos_exibem_mensagens_em_portugues(): void
    {
        try {
            app(NotaPortalNfse::class)->validarTributacao(['ibscbs' => '1'], true);
            $this->fail('A validação deveria impedir o envio incompleto.');
        } catch (ValidationException $e) {
            $this->assertSame('Informe indicador da operação (cIndOp).', $e->errors()['ind_op'][0]);
            $this->assertSame('Informe classificação tributária (cClassTrib).', $e->errors()['cclass_trib'][0]);
        }
    }

    private function pronta(): void
    {
        $this->nota->portal = ['idr' => 'rascunho-fixture-123', 'estado' => 'salva', 'versao' => (int) $this->nota->versao,
            'hash' => str_repeat('a', 64), 'resumo' => 'Resumo aprovado',
            'acesso_hash' => hash_hmac('sha256', json_encode(['fixture' => true], JSON_THROW_ON_ERROR), (string) config('app.key'))];
        $this->nota->save();
    }

    public function test_operador_emite_apenas_com_resumo_revisado_em_transporte_simulado(): void
    {
        auth()->user()->update(['role' => 'operador']);
        $this->assertTrue(app(PreparacaoNfse::class)->podeEmitir());
        $this->assertFalse(app(PreparacaoNfse::class)->podeConfigurar());
        $this->pronta();
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->once()->andReturn(['ok' => true, 'code' => 'ACCESS_CONFIRMED', 'issued' => true, 'key' => str_repeat('1', 50)]);
        $nota = app(NotaPortalNfse::class)->executar($this->empresa->id, $this->nota->id, 'emitir', (int) $this->nota->versao);
        $this->assertSame('emitida', $nota->portal['estado']);
    }

    public function test_salvar_confirma_rascunho_externo_e_preserva_identificador(): void
    {
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->once()->andReturnUsing(function ($entrada, $evento) {
            $this->assertSame('salvar', $entrada['action']);
            $this->assertNull($entrada['draftId']);
            $this->assertSame('200052', $entrada['note']['tributacao']['cclass_trib']);
            $evento(['event' => 'draft', 'id' => 'rascunho-fixture-123']);

            return ['ok' => true, 'code' => 'ACCESS_CONFIRMED', 'hash' => str_repeat('a', 64), 'summary' => 'Resumo do portal'];
        });
        $n = app(NotaPortalNfse::class)->executar($this->empresa->id, $this->nota->id, 'salvar', (int) $this->nota->versao);
        $this->assertSame('salva', $n->portal['estado']);
        $this->assertSame('rascunho-fixture-123', $n->portal['idr']);
        $this->assertSame('Resumo do portal', $n->portal['resumo']);
        $this->assertSame('rascunho', $n->status);
    }

    public function test_emitir_sem_resumo_salvo_nao_chama_o_portal(): void
    {
        $this->mock(PortalWebNfseRunner::class)->shouldNotReceive('executarNota');
        $this->expectException(ValidationException::class);
        app(NotaPortalNfse::class)->executar($this->empresa->id, $this->nota->id, 'emitir', (int) $this->nota->versao);
    }

    public function test_emissao_sem_resposta_fica_incerta_e_nao_pode_ser_repetida(): void
    {
        $this->pronta();
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->once()->andReturnUsing(function ($entrada, $evento) {
            $this->assertSame('emitir', $entrada['action']);
            $this->assertSame('rascunho-fixture-123', $entrada['draftId']);
            $this->assertSame(str_repeat('a', 64), $entrada['expectedHash']);
            $evento(['event' => 'issuing']);

            return ['ok' => false, 'code' => 'UNAVAILABLE'];
        });
        $service = app(NotaPortalNfse::class);
        $n = $service->executar($this->empresa->id, $this->nota->id, 'emitir', (int) $this->nota->versao);
        $this->assertSame('incerta', $n->portal['estado']);
        $this->expectException(ValidationException::class);
        $service->executar($this->empresa->id, $n->id, 'emitir', (int) $n->versao);
    }

    public function test_resumo_alterado_antes_do_envio_permanece_editavel(): void
    {
        $this->pronta();
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->once()->andReturn(['ok' => false, 'code' => 'SUMMARY_CHANGED', 'attempted' => false]);
        $n = app(NotaPortalNfse::class)->executar($this->empresa->id, $this->nota->id, 'emitir', (int) $this->nota->versao);
        $this->assertSame('erro', $n->portal['estado']);
        $this->assertFalse($n->portal['tentativa_emissao']);
    }

    public function test_processo_sem_retorno_nao_libera_nova_tentativa_de_emissao(): void
    {
        $this->pronta();
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->once()->andReturn(['ok' => false, 'code' => 'UNAVAILABLE']);
        $n = app(NotaPortalNfse::class)->executar($this->empresa->id, $this->nota->id, 'emitir', (int) $this->nota->versao);
        $this->assertSame('incerta', $n->portal['estado']);
        $this->assertTrue($n->portal['tentativa_emissao']);
        $this->expectException(ValidationException::class);
        app(NotaPortalNfse::class)->executar($this->empresa->id, $this->nota->id, 'emitir', (int) $this->nota->versao);
    }

    public function test_editar_mesma_nota_invalida_resumo_anterior_e_detecta_versao_antiga(): void
    {
        $this->pronta();
        $dados = [...$this->dados, 'valor' => '20.00'];
        $n = app(PreparacaoNfse::class)->salvarRascunho($this->empresa->id, $this->nota->intencao, $dados, $this->nota->id, (int) $this->nota->versao);
        $this->assertSame($this->nota->id, $n->id);
        $this->assertSame('20.00', $n->valor);
        $this->assertArrayNotHasKey('hash', $n->portal);
        $this->assertArrayNotHasKey('resumo', $n->portal);
        $this->assertSame('rascunho-fixture-123', $n->portal['idr']);
        $this->expectException(ValidationException::class);
        app(PreparacaoNfse::class)->salvarRascunho($this->empresa->id, $this->nota->intencao, $dados, $this->nota->id, (int) $this->nota->versao);
    }

    public function test_conferencia_preserva_tributacao_individual_ao_editar_e_preparar_lote(): void
    {
        $conf = app(ConferenciaNfse::class);
        $conf->editar($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao], ['valor' => '25.00']);
        $n = $this->nota->fresh();
        $this->assertSame('200052', $n->snapshot['tributacao']['cclass_trib']);
        $lote = $conf->prepararLote($this->empresa->id, '2026-11', [$n->id => $n->versao], '');
        $this->assertSame('200052', $lote->snapshot[0]['snapshot']['tributacao']['cclass_trib']);
    }

    public function test_edicao_nao_aceita_nota_de_outra_empresa(): void
    {
        $outra = Empresa::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'ativo' => true]);
        app(PreparacaoNfse::class)->salvarConfiguracao($outra->id, ['habilitado_preparo' => true]);
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        app(PreparacaoNfse::class)->salvarRascunho($outra->id, $this->nota->intencao, $this->dados, $this->nota->id, (int) $this->nota->versao);
    }
    public function test_troca_de_acesso_depois_do_resumo_exige_nova_conferencia(): void
    {
        $this->pronta();
        $this->mock(ValidacaoPortalNfse::class)->shouldReceive('entradaParaNota')->andReturn(['fixture' => 'credencial alterada']);
        $this->mock(PortalWebNfseRunner::class)->shouldNotReceive('executarNota');
        $this->expectException(ValidationException::class);
        app(NotaPortalNfse::class)->executar($this->empresa->id, $this->nota->id, 'emitir', (int) $this->nota->versao);
    }

    public function test_nova_vigencia_nao_modifica_snapshot_e_bloqueia_resumo_antigo(): void
    {
        $this->pronta();
        $antes = $this->nota->snapshot;
        $p = new \App\Models\Nfse\PerfilTributario([
            'escopo' => 'empresa', 'vigencia' => '2026-11-01', 'usuario_id' => auth()->id(),
            'dados' => ['regime' => 'normal', 'regime_especial' => 'nao'],
        ]);
        $p->empresa_id = $this->empresa->id;
        $p->empresa_operadora_id = $this->empresa->empresa_operadora_id;
        $p->save();
        $this->assertSame($antes, $this->nota->refresh()->snapshot);
        $this->mock(PortalWebNfseRunner::class)->shouldNotReceive('executarNota');
        $this->expectException(ValidationException::class);
        app(NotaPortalNfse::class)->executar($this->empresa->id, $this->nota->id, 'emitir', (int) $this->nota->versao);
    }

    public function test_edicao_de_valor_preserva_tributos_mas_troca_de_servico_limpa_regra_antiga(): void
    {
        $svc = app(ConferenciaNfse::class);
        $svc->editar($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao], ['valor' => '20.00']);
        $this->assertSame('200052', $this->nota->refresh()->snapshot['tributacao']['cclass_trib']);
        $novo = app(PreparacaoNfse::class)->salvarServico($this->empresa->id, null, [
            'codigo' => 'NOVO', 'nome' => 'Outro serviço fictício', 'descricao' => 'Outra atividade',
            'codigo_tributacao_nacional' => '170101', 'ativo' => true,
        ]);
        $svc->editar($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao], ['servico_id' => $novo->id]);
        $this->assertSame([], $this->nota->refresh()->snapshot['tributacao']);
    }

    public function test_situacao_incerta_e_processamento_sao_visiveis_sem_habilitar_reenvio(): void
    {
        $this->nota->portal = ['estado' => 'incerta'];
        $this->assertSame('Emissão pendente de confirmação', $this->nota->situacaoOperacional());
        $this->nota->portal = ['estado' => 'emitindo'];
        $this->assertSame('Nota em processamento', $this->nota->situacaoOperacional());
    }

    public function test_cadastro_alterado_depois_do_resumo_impede_emitir_dados_antigos(): void
    {
        $this->pronta();
        $t = \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->findOrFail($this->nota->tomador_id);
        $t->update(['nome' => 'Cadastro revisado']);
        $this->mock(PortalWebNfseRunner::class)->shouldNotReceive('executarNota');
        $this->expectException(ValidationException::class);
        app(NotaPortalNfse::class)->executar($this->empresa->id, $this->nota->id, 'emitir', (int) $this->nota->versao);
    }


    public function test_emissao_lote_processa_notas_sequencialmente_e_nao_repete_emitidas(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Queue::fake();
        $segunda = app(PreparacaoNfse::class)->salvarRascunho($this->empresa->id, (string) Str::uuid(), array_replace($this->dados, ['valor' => '20.00']));
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao, $segunda->id => $segunda->versao], '');
        $runner = $this->mock(PortalWebNfseRunner::class);
        $sessoes = [];
        $runner->shouldReceive('executarNota')->twice()->withArgs(fn ($entrada, $evento) => $entrada['action'] === 'salvar')->andReturnUsing(function ($entrada, $evento, $sessao) use (&$sessoes) {
            $this->assertInstanceOf(\App\Services\Nfse\SessaoPortalNfse::class, $sessao);
            $sessoes[] = $sessao;
            $evento(['event' => 'draft', 'id' => 'rascunho-fixture-123']);
            return ['ok' => true, 'code' => 'ACCESS_CONFIRMED', 'hash' => str_repeat('a', 64), 'summary' => 'Resumo'];
        });
        $runner->shouldReceive('executarNota')->twice()->withArgs(fn ($entrada, $evento) => $entrada['action'] === 'emitir')->andReturnUsing(function ($entrada, $evento, $sessao) use (&$sessoes) {
            $sessoes[] = $sessao;
            return ['ok' => true, 'code' => 'ACCESS_CONFIRMED', 'key' => str_repeat('1', 50), 'sessionReused' => true];
        });
        $svc = app(\App\Services\Nfse\EmissaoLoteNfse::class);
        $svc->iniciar($this->empresa->id, $lote->id);
        $token = $lote->fresh()->emissao['token'];
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $this->nota->id, $token);
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $this->nota->id, $token);
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $segunda->id, $token);
        $this->assertSame('concluido', $lote->fresh()->status);
        $this->assertSame('emitida', $this->nota->fresh()->status);
        $this->assertSame('emitida', $segunda->fresh()->status);
        $this->assertSame($sessoes[0], $sessoes[1]);
        $this->assertSame($sessoes[2], $sessoes[3]);
        $this->assertNotSame($sessoes[0], $sessoes[2]);
        $this->assertTrue($segunda->fresh()->portal['sessao_reutilizada']);
        $this->assertIsInt($segunda->fresh()->portal['duracao_ms']);
        $historico = \App\Services\Nfse\DiagnosticoEmissaoNfse::historico($this->empresa->id, $segunda->id);
        $this->assertTrue($historico->last()->dados['sessao_reutilizada']);
        $this->assertIsInt($historico->last()->dados['duracao_ms']);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\Nfse\EmitirNotaLoteJob::class, 2);
    }

    public function test_emissao_individual_preserva_lote_e_nao_processa_as_demais_notas(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Queue::fake();
        \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->findOrFail($this->nota->tomador_id)
            ->update(['logradouro' => 'Rua de teste', 'numero' => '10', 'bairro' => 'Centro',
                'uf' => 'RS', 'cep' => '97010000', 'codigo_municipio_ibge' => '4316907']);
        $segunda = app(PreparacaoNfse::class)->salvarRascunho($this->empresa->id, (string) Str::uuid(), array_replace($this->dados, ['valor' => '20.00']));
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao, $segunda->id => $segunda->versao], '');
        $svc = app(\App\Services\Nfse\EmissaoLoteNfse::class);
        $runner = $this->mock(PortalWebNfseRunner::class);
        $runner->shouldReceive('executarNota')->once()->withArgs(fn ($entrada, $evento) => $entrada['action'] === 'salvar')->andReturnUsing(function ($entrada, $evento) {
            $evento(['event' => 'draft', 'id' => 'rascunho-fixture-123']);
            return ['ok' => true, 'code' => 'ACCESS_CONFIRMED', 'hash' => str_repeat('a', 64), 'summary' => 'Resumo'];
        });
        $runner->shouldReceive('executarNota')->once()->withArgs(fn ($entrada, $evento) => $entrada['action'] === 'emitir')
            ->andReturn(['ok' => true, 'code' => 'ACCESS_CONFIRMED', 'key' => str_repeat('1', 50)]);
        $svc->iniciar($this->empresa->id, $lote->id, $segunda->id, $segunda->fresh()->versao);
        $token = $lote->fresh()->emissao['token'];
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $this->nota->id, $token);
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $segunda->id, $token);
        $this->assertSame('emitida', $segunda->fresh()->status);
        $this->assertSame('em_lote', $this->nota->fresh()->status);
        $this->assertSame($lote->id, $segunda->fresh()->lote_id);
        $this->assertSame($lote->id, $this->nota->fresh()->lote_id);
        $this->assertSame('com_pendencias', $lote->fresh()->status);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\Nfse\EmitirNotaLoteJob::class, 1);
        $this->expectException(ValidationException::class);
        $svc->iniciar($this->empresa->id, $lote->id, $segunda->id, $segunda->fresh()->versao);
    }

    public function test_sessao_do_lote_revalida_cadastro_antes_de_autorizar_emissao(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Queue::fake();
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao], '');
        $runner = $this->mock(PortalWebNfseRunner::class);
        $runner->shouldReceive('executarNota')->once()->withArgs(fn ($entrada, $evento, $sessao) => $entrada['action'] === 'salvar' && $sessao instanceof \App\Services\Nfse\SessaoPortalNfse)
            ->andReturnUsing(function ($entrada, $evento) {
                $evento(['event' => 'draft', 'id' => 'rascunho-fixture-123']);
                \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->findOrFail($this->nota->tomador_id)->update(['nome' => 'Cadastro alterado durante o preparo']);
                return ['ok' => true, 'code' => 'ACCESS_CONFIRMED', 'hash' => str_repeat('a', 64), 'summary' => 'Resumo'];
            });
        $svc = app(\App\Services\Nfse\EmissaoLoteNfse::class);
        $svc->iniciar($this->empresa->id, $lote->id);
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $this->nota->id, $lote->fresh()->emissao['token']);
        $this->assertSame('erro', $lote->fresh()->emissao['itens'][$this->nota->id]['status']);
        $this->assertSame('em_lote', $this->nota->fresh()->status);
        $this->assertFalse($this->nota->refresh()->portal['tentativa_emissao']);
    }

    public function test_lote_reaproveita_sessao_entre_notas_e_confere_contexto_em_cada_comando(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Queue::fake();
        $segunda = app(PreparacaoNfse::class)->salvarRascunho($this->empresa->id, (string) Str::uuid(), array_replace($this->dados, ['valor'=>'20.00']));
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao, $segunda->id => $segunda->versao], '');
        $sessoes = [];
        $notas = [];
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->times(4)->andReturnUsing(function ($entrada, $evento, $sessao) use (&$sessoes, &$notas, $lote) {
            $sessoes[] = $sessao;
            $notas[] = $entrada['session']['notaId'];
            $this->assertSame((int) $this->empresa->empresa_operadora_id, $entrada['session']['operadoraId']);
            $this->assertSame($this->empresa->id, $entrada['session']['empresaId']);
            $this->assertSame($lote->id, $entrada['session']['loteId']);
            $this->assertSame($lote->fresh()->emissao['token'], $entrada['session']['token']);
            if ($entrada['action'] === 'salvar') {
                $evento(['event'=>'draft','id'=>'rascunho-fixture-'.$entrada['session']['notaId']]);
                return ['ok'=>true,'code'=>'ACCESS_CONFIRMED','hash'=>str_repeat('a',64),'summary'=>'Resumo'];
            }
            return ['ok'=>true,'code'=>'ACCESS_CONFIRMED','key'=>str_repeat('1',50),'sessionReused'=>true];
        });
        $svc = app(\App\Services\Nfse\EmissaoLoteNfse::class);
        $svc->iniciar($this->empresa->id, $lote->id);
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $this->nota->id, $lote->fresh()->emissao['token'], 900);
        $this->assertSame('concluido', $lote->fresh()->status);
        $this->assertSame([$this->nota->id,$this->nota->id,$segunda->id,$segunda->id], $notas);
        foreach ($sessoes as $sessao) $this->assertSame($sessoes[0], $sessao);
        $this->assertFalse($sessoes[0]->podeReutilizar());
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\Nfse\EmitirNotaLoteJob::class, 1);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\Nfse\EmitirNotaLoteJob::class,
            fn ($job) => $job->timeout === 900 && $job->timeout < config('queue.connections.database.retry_after'));
    }

    public function test_reaproveitamento_do_lote_revalida_usuario_antes_da_proxima_nota(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Queue::fake();
        $segunda = app(PreparacaoNfse::class)->salvarRascunho($this->empresa->id, (string) Str::uuid(), array_replace($this->dados, ['valor'=>'20.00']));
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao, $segunda->id => $segunda->versao], '');
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->twice()->andReturnUsing(function ($entrada, $evento) {
            if ($entrada['action'] === 'salvar') {
                $evento(['event'=>'draft','id'=>'rascunho-fixture-123']);
                return ['ok'=>true,'code'=>'ACCESS_CONFIRMED','hash'=>str_repeat('a',64),'summary'=>'Resumo'];
            }
            auth()->user()->update(['ativo'=>false]);
            return ['ok'=>true,'code'=>'ACCESS_CONFIRMED','key'=>str_repeat('1',50)];
        });
        $svc = app(\App\Services\Nfse\EmissaoLoteNfse::class);
        $svc->iniciar($this->empresa->id, $lote->id);
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $this->nota->id, $lote->fresh()->emissao['token'], 900);
        $this->assertSame('emitida', $this->nota->fresh()->status);
        $this->assertSame('em_lote', $segunda->fresh()->status);
        $this->assertSame('erro', $lote->fresh()->emissao['itens'][$segunda->id]['status']);
    }

    public function test_reinicio_da_fila_encerra_sessao_apos_nota_e_preserva_continuacao(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Queue::fake();
        $segunda = app(PreparacaoNfse::class)->salvarRascunho($this->empresa->id, (string) Str::uuid(), array_replace($this->dados, ['valor'=>'20.00']));
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao, $segunda->id => $segunda->versao], '');
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->twice()->andReturnUsing(function ($entrada, $evento) {
            if ($entrada['action'] === 'salvar') {
                $evento(['event'=>'draft','id'=>'rascunho-fixture-123']);
                return ['ok'=>true,'code'=>'ACCESS_CONFIRMED','hash'=>str_repeat('a',64),'summary'=>'Resumo'];
            }
            \Illuminate\Support\Facades\Cache::forever('illuminate:queue:restart', 'reinicio-simulado');
            return ['ok'=>true,'code'=>'ACCESS_CONFIRMED','key'=>str_repeat('1',50)];
        });
        $svc = app(\App\Services\Nfse\EmissaoLoteNfse::class);
        $svc->iniciar($this->empresa->id, $lote->id);
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $this->nota->id, $lote->fresh()->emissao['token'], 900);
        $this->assertSame('emitida', $this->nota->fresh()->status);
        $this->assertSame('pendente', $lote->fresh()->emissao['itens'][$segunda->id]['status']);
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\Nfse\EmitirNotaLoteJob::class, 2);
    }

    public function test_timeout_do_bloco_protege_nota_em_execucao_e_preserva_primeira_emitida(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Queue::fake();
        $segunda = app(PreparacaoNfse::class)->salvarRascunho($this->empresa->id, (string) Str::uuid(), array_replace($this->dados, ['valor'=>'20.00']));
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao, $segunda->id => $segunda->versao], '');
        $svc = app(\App\Services\Nfse\EmissaoLoteNfse::class);
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->times(3)->andReturnUsing(function ($entrada, $evento) use ($lote, $segunda, $svc) {
            if ($entrada['action'] === 'salvar') {
                $evento(['event'=>'draft','id'=>'rascunho-fixture-'.$entrada['session']['notaId']]);
                if ($entrada['session']['notaId'] === $segunda->id)
                    $svc->interromper($this->empresa->empresa_operadora_id,$this->empresa->id,$lote->id,$this->nota->id,$lote->fresh()->emissao['token']);
                return ['ok'=>true,'code'=>'ACCESS_CONFIRMED','hash'=>str_repeat('a',64),'summary'=>'Resumo'];
            }
            return ['ok'=>true,'code'=>'ACCESS_CONFIRMED','key'=>str_repeat('1',50)];
        });
        $svc->iniciar($this->empresa->id, $lote->id);
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $this->nota->id, $lote->fresh()->emissao['token'], 900);
        $this->assertSame('interrompido', $lote->fresh()->status);
        $this->assertSame('emitida', $lote->fresh()->emissao['itens'][$this->nota->id]['status']);
        $this->assertSame('incerta', $lote->fresh()->emissao['itens'][$segunda->id]['status']);
        $execucao = $lote->fresh()->emissao;
        $execucao['itens'][$segunda->id] = ['status'=>'processando','job_origem'=>$segunda->id];
        $lote->update(['status'=>'emitindo','emissao'=>$execucao]);
        $svc->interromper($this->empresa->empresa_operadora_id,$this->empresa->id,$lote->id,$this->nota->id,$execucao['token']);
        $this->assertSame('emitindo', $lote->fresh()->status, 'Falha de um job anterior não interrompe a continuação.');
    }

    public function test_lote_com_tomador_sem_endereco_nao_chama_portal(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Queue::fake();
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao], '');
        \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->findOrFail($this->nota->tomador_id)->update(['cep' => null]);
        $this->mock(PortalWebNfseRunner::class)->shouldNotReceive('executarNota');
        app(\App\Services\Nfse\EmissaoLoteNfse::class)->iniciar($this->empresa->id, $lote->id);
        $this->assertSame('ENDERECO_INCOMPLETO', $lote->fresh()->emissao['itens'][$this->nota->id]['codigo']);
    }

    public function test_emissao_incerta_do_lote_nao_e_reenviada(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Queue::fake();
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao], '');
        $runner = $this->mock(PortalWebNfseRunner::class);
        $runner->shouldReceive('executarNota')->once()->withArgs(fn ($entrada, $evento) => $entrada['action'] === 'salvar')->andReturnUsing(function ($entrada, $evento) {
            $evento(['event' => 'draft', 'id' => 'rascunho-fixture-123']);
            return ['ok' => true, 'code' => 'ACCESS_CONFIRMED', 'hash' => str_repeat('a', 64), 'summary' => 'Resumo'];
        });
        $runner->shouldReceive('executarNota')->once()->withArgs(fn ($entrada, $evento) => $entrada['action'] === 'emitir')->andReturn(['ok' => false, 'code' => 'UNAVAILABLE', 'attempted' => true]);
        $svc = app(\App\Services\Nfse\EmissaoLoteNfse::class);
        $svc->iniciar($this->empresa->id, $lote->id);
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $this->nota->id, $lote->fresh()->emissao['token']);
        $this->assertSame('com_pendencias', $lote->fresh()->status);
        $this->assertSame('incerta', $lote->fresh()->emissao['itens'][$this->nota->id]['status']);
        $this->expectException(ValidationException::class);
        $svc->iniciar($this->empresa->id, $lote->id);
    }

    public function test_erro_seguro_pode_ser_liberado_sem_reemitir(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Queue::fake();
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao], '');
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->once()->andReturn(['ok' => false, 'code' => 'LOGIN_REJECTED', 'started' => false]);
        $svc = app(\App\Services\Nfse\EmissaoLoteNfse::class);
        $svc->iniciar($this->empresa->id, $lote->id);
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $this->nota->id, $lote->fresh()->emissao['token']);
        $this->assertSame('erro', $lote->fresh()->emissao['itens'][$this->nota->id]['status']);
        $svc->liberarParaCorrecao($this->empresa->id, $lote->id, $this->nota->id);
        $this->assertSame('rascunho', $this->nota->fresh()->status);
        $this->assertNull($this->nota->fresh()->lote_id);
        $this->assertSame('liberada', $lote->fresh()->emissao['itens'][$this->nota->id]['status']);
    }

    public function test_municipio_do_emitente_completa_nota_sem_perfil_e_preserva_excecao(): void
    {
        $this->empresa->forceFill(['codigo_municipio_ibge' => null, 'municipio' => 'Santa Maria', 'uf' => 'RS'])->save();
        $preparo = app(PreparacaoNfse::class);
        $dados = $this->dados;
        unset($dados['tributacao']['municipio_prestacao']);
        $nota = $preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), $dados);
        $this->assertSame('4316907', $nota->snapshot['tributacao']['municipio_prestacao']);
        $outra = $preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), $this->dados);
        $this->assertSame('4308003', $outra->snapshot['tributacao']['municipio_prestacao']);
        $semTributos = $dados;
        unset($semTributos['tributacao']);
        $nova = $preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), $semTributos);
        $this->assertSame('4316907', $nova->snapshot['tributacao']['municipio_prestacao']);
    }

    public function test_municipio_faltante_em_rascunho_antigo_e_completado_antes_do_portal(): void
    {
        $this->empresa->forceFill(['codigo_municipio_ibge' => '4316907', 'municipio' => 'Santa Maria', 'uf' => 'RS'])->save();
        $nota = app(PreparacaoNfse::class)->salvarRascunho($this->empresa->id, (string) Str::uuid(), $this->dados);
        $snapshot = $nota->snapshot;
        unset($snapshot['tributacao']['municipio_prestacao']);
        $nota->snapshot = $snapshot;
        $nota->save();
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->once()->andReturnUsing(function ($entrada, $evento) {
            $this->assertSame('4316907', $entrada['note']['tributacao']['municipio_prestacao']);
            $evento(['event' => 'draft', 'id' => 'rascunho-fixture-123']);
            return ['ok' => true, 'code' => 'ACCESS_CONFIRMED', 'hash' => str_repeat('a', 64), 'summary' => 'Resumo'];
        });
        $registro = app(NotaPortalNfse::class)->executar($this->empresa->id, $nota->id, 'salvar', $nota->versao);
        $this->assertSame('4316907', $registro->snapshot['tributacao']['municipio_prestacao']);
        $this->assertSame('salva', $registro->portal['estado']);
    }

    public function test_lote_com_tributacao_incompleta_recupera_perfil_vigente_e_registra_dados_de_envio(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Queue::fake();
        $snapshot = $this->nota->snapshot;
        $snapshot['tributacao'] = ['municipio_prestacao' => '4308003'];
        $this->nota->snapshot = $snapshot;
        $this->nota->save();
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao], '');
        $perfil = new \App\Models\Nfse\PerfilTributario([
            'escopo' => 'servico:'.$this->nota->servico_id, 'servico_id' => $this->nota->servico_id,
            'vigencia' => '2026-11-01', 'usuario_id' => auth()->id(),
            'dados' => ['regime' => 'normal', 'regime_especial' => 'nao', 'iss' => 'tributado', 'iss_retido' => 'nao',
                'municipio_prestacao' => '4308003', 'ibscbs' => 'exigido', 'cst' => '200', 'cclass_trib' => '200052', 'ind_op' => '100301',
                'percentuais_tributos' => ['pTotTribFed' => '1.00', 'pTotTribEst' => '0.00', 'pTotTribMun' => '2.00']],
        ]);
        $perfil->empresa_id = $this->empresa->id;
        $perfil->empresa_operadora_id = $this->empresa->empresa_operadora_id;
        $perfil->save();
        $svc = app(\App\Services\Nfse\EmissaoLoteNfse::class);
        $svc->atualizarNota($this->empresa->id, $lote->id, $this->nota->id, $this->nota->fresh()->versao);
        $this->assertSame('1', $this->nota->fresh()->snapshot['tributacao']['ibscbs']);
        $this->assertSame($perfil->id, $this->nota->fresh()->snapshot['perfis_tributarios']['servico']);
        $runner = $this->mock(PortalWebNfseRunner::class);
        $runner->shouldReceive('executarNota')->once()->withArgs(fn ($entrada, $evento) => $entrada['action'] === 'salvar' && $entrada['note']['tributacao']['cclass_trib'] === '200052')->andReturnUsing(function ($entrada, $evento) {
            $evento(['event' => 'draft', 'id' => 'rascunho-fixture-123']);
            return ['ok' => true, 'code' => 'ACCESS_CONFIRMED', 'hash' => str_repeat('a', 64), 'summary' => 'Resumo'];
        });
        $runner->shouldReceive('executarNota')->once()->withArgs(fn ($entrada, $evento) => $entrada['action'] === 'emitir')->andReturn(['ok' => true, 'code' => 'ACCESS_CONFIRMED', 'key' => str_repeat('1', 50)]);
        $svc->iniciar($this->empresa->id, $lote->id);
        $svc->processar($this->empresa->empresa_operadora_id, $this->empresa->id, $lote->id, $this->nota->id, $lote->fresh()->emissao['token']);
        $this->assertSame('concluido', $lote->fresh()->status);
        $this->assertSame('200052', $this->nota->fresh()->portal['dados_envio']['nota']['tributacao']['cclass_trib']);
        $this->assertArrayNotHasKey('access', $this->nota->fresh()->portal['dados_envio']);
    }

    public function test_visualizar_nota_do_lote_exibe_tributacao_sem_transmitir(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao], '');
        $this->mock(PortalWebNfseRunner::class)->shouldNotReceive('executarNota');
        \Livewire\Livewire::test(\App\Livewire\Nfse\Conferencia::class, ['empresaId' => $this->empresa->id, 'mesInicial' => '2026-11'])
            ->call('visualizarLote', $lote->id)->call('visualizarNota', $this->nota->id, $lote->id)
            ->assertSee('Tributação da nota')->assertSee('200052')->assertSee('Cliente fictício')->assertSee('Dados técnicos encaminhados ao robô');
    }

    public function test_andamento_da_nota_usa_etapas_reais_do_portal(): void
    {
        $etapas = [];
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->once()->andReturnUsing(function ($entrada, $evento) {
            foreach (['pessoas', 'servico', 'tributacao', 'resumo'] as $etapa) {
                $evento(['event' => 'started']);
                $this->assertSame($etapa, $this->nota->fresh()->portal['progresso']);
            }
            $evento(['event' => 'draft', 'id' => 'rascunho-fixture-123']);
            return ['ok' => true, 'code' => 'ACCESS_CONFIRMED', 'hash' => str_repeat('a', 64), 'summary' => 'Resumo'];
        });
        $nota = app(NotaPortalNfse::class)->executar($this->empresa->id, $this->nota->id, 'salvar', (int) $this->nota->versao,
            progresso: function ($etapa) use (&$etapas) { $etapas[] = $etapa; });
        $this->assertSame(['acessar_portal', 'pessoas', 'servico', 'tributacao', 'resumo', 'resumo'], $etapas);
        $this->assertArrayNotHasKey('progresso', $nota->portal);
        $this->assertSame('salva', $nota->portal['estado']);
    }

    public function test_andamento_de_importacao_nao_expoe_outro_usuario(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $token = 'teste-andamento-123';
        \App\Services\Nfse\AndamentoNfse::informar($this->empresa->id, $token, 'Consultando endereços', 2, 10);
        $url = route('nfse.andamento', ['empresa' => $this->empresa->id, 'token' => $token]);
        $this->getJson($url)->assertOk()->assertJsonPath('etapa', 'Consultando endereços')->assertJsonPath('concluidos', 2);
        \App\Services\Nfse\AndamentoNfse::limpar($this->empresa->id, $token);
        \App\Services\Nfse\AndamentoNfse::informar($this->empresa->id, $token, 'Lendo arquivo');
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'role' => 'admin', 'ativo' => true]));
        $this->getJson($url)->assertOk()->assertExactJson([]);
    }

    public function test_rejeicao_ao_salvar_nao_bloqueia_como_emissao_incerta_e_preserva_diagnostico(): void
    {
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->once()->andReturnUsing(function ($entrada, $evento) {
            $evento(['event'=>'started','stage'=>'pessoas']);
            return ['ok'=>false,'code'=>'PORTAL_REJECTED','stage'=>'pessoas','field'=>'Prestador_InscricaoMunicipal','started'=>true,'attempted'=>false];
        });
        $nota = app(NotaPortalNfse::class)->executar($this->empresa->id,$this->nota->id,'salvar',(int) $this->nota->versao);
        $this->assertSame('erro',$nota->portal['estado']);
        $this->assertSame('Inscrição municipal do prestador',$nota->portal['campo']);
        $historico = \App\Services\Nfse\DiagnosticoEmissaoNfse::historico($this->empresa->id,$nota->id);
        $this->assertSame(['inicio','etapa','resultado'],$historico->map(fn ($ev) => $ev->dados['tipo'])->all());
        $this->assertFalse($historico->last()->dados['tentativa_emissao']);
    }

    public function test_libera_lote_legado_rejeitado_antes_da_transmissao(): void
    {
        session(['empresa_selecionada_id'=>$this->empresa->id]);
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id,'2026-11',[$this->nota->id=>$this->nota->versao],'');
        $nota = $this->nota->fresh();
        $nota->portal = ['estado'=>'incerta','codigo'=>'PORTAL_REJECTED','tentativa_emissao'=>false,'dados_envio'=>['acao'=>'salvar']];
        $nota->save();
        $lote->update(['status'=>'com_pendencias','emissao'=>['itens'=>[$nota->id=>['status'=>'incerta']]]]);
        app(\App\Services\Nfse\EmissaoLoteNfse::class)->liberarParaCorrecao($this->empresa->id,$lote->id,$nota->id);
        $this->assertSame('rascunho',$nota->fresh()->status);
        $this->assertSame('erro',$nota->fresh()->portal['estado']);
    }

    public function test_nao_libera_lote_com_transmissao_incerta(): void
    {
        session(['empresa_selecionada_id'=>$this->empresa->id]);
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id,'2026-11',[$this->nota->id=>$this->nota->versao],'');
        $nota = $this->nota->fresh();
        $nota->portal = ['estado'=>'incerta','codigo'=>'PORTAL_REJECTED','tentativa_emissao'=>true,'dados_envio'=>['acao'=>'emitir']];
        $nota->save();
        $lote->update(['status'=>'com_pendencias','emissao'=>['itens'=>[$nota->id=>['status'=>'incerta']]]]);
        $this->expectException(ValidationException::class);
        app(\App\Services\Nfse\EmissaoLoteNfse::class)->liberarParaCorrecao($this->empresa->id,$lote->id,$nota->id);
    }

    public function test_timeout_ajax_preserva_campo_e_motivo_da_captura_no_historico(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $this->mock(PortalWebNfseRunner::class)->shouldReceive('executarNota')->once()->andReturnUsing(function ($entrada, $evento) {
            $evento(['event'=>'started', 'stage'=>'tributacao', 'field'=>'ISSQN_RegimeEspecial']);
            return ['ok'=>false, 'code'=>'PORTAL_AJAX_TIMEOUT', 'stage'=>'tributacao', 'attempted'=>false, 'screenshotReason'=>'IDENTITY_NOT_CONFIRMED'];
        });
        $nota = app(NotaPortalNfse::class)->executar($this->empresa->id, $this->nota->id, 'salvar', $this->nota->versao);
        $this->assertSame('erro', $nota->portal['estado']);
        $this->assertSame('PORTAL_AJAX_TIMEOUT', $nota->portal['codigo']);
        $this->assertSame('Regime especial do ISS', $nota->portal['campo']);
        $this->assertFalse($nota->portal['tentativa_emissao']);
        $historico = \App\Services\Nfse\DiagnosticoEmissaoNfse::historico($this->empresa->id, $nota->id);
        $this->assertSame('Regime especial do ISS', $historico->firstWhere('dados.tipo', 'etapa')->dados['campo']);
        $this->assertFalse($historico->last()->dados['captura']);
        $this->assertStringContainsString('identidade da empresa', $historico->last()->dados['captura_motivo']);
    }

    public function test_captura_de_falha_e_privada_e_restrita_a_empresa(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Storage::fake('local');
        $bytes = "\xff\xd8\xff"."fixture";
        $op = (string) Str::uuid();
        $svc = \App\Services\Nfse\DiagnosticoEmissaoNfse::class;
        $this->assertTrue($svc::guardarCaptura($this->empresa,$this->nota,$op,base64_encode($bytes)));
        $svc::registrar($this->empresa,$this->nota,$op,'salvar','resultado',['captura'=>true,'estado'=>'erro']);
        $ev = $svc::historico($this->empresa->id,$this->nota->id)->last();
        $url = route('nfse.diagnostico.captura',['empresa'=>$this->empresa->id,'nota'=>$this->nota->id,'atividade'=>$ev->id]);
        $this->get($url)->assertOk()->assertHeader('Content-Type','image/jpeg')->assertContent($bytes);
        session()->forget('empresa_selecionada_id');
        $this->get($url)->assertOk()->assertContent($bytes);
        $this->assertNull(session('empresa_selecionada_id'));
        $outraEmpresa = Empresa::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'ativo' => true]);
        session(['empresa_selecionada_id' => $outraEmpresa->id]);
        $this->get($url)->assertOk()->assertContent($bytes);
        $this->assertSame($outraEmpresa->id, session('empresa_selecionada_id'));
        $this->get(route('nfse.diagnostico.captura', ['empresa' => $outraEmpresa->id, 'nota' => $this->nota->id, 'atividade' => $ev->id]))->assertNotFound();
        $path = \App\Services\OperadoraStorage::diskPath('nfse/diagnosticos/'.$this->empresa->id.'/'.$this->nota->id,$this->empresa->empresa_operadora_id).'/'.$op.'.enc';
        $this->assertNotSame($bytes,\Illuminate\Support\Facades\Storage::disk('local')->get($path));
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $original = $disk->get($path);
        $disk->put($path, 'arquivo corrompido');
        $this->get($url)->assertStatus(422)->assertSee('Não foi possível decifrar a captura');
        $disk->delete($path);
        $this->get($url)->assertNotFound()->assertSee('A captura desta tentativa não foi localizada');
        $disk->put($path, $original);
        $outro = EmpresasOperadora::factory()->create(['ativo'=>true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id'=>$outro->id,'role'=>'admin','ativo'=>true]));
        session()->forget('empresa_selecionada_id');
        $this->get($url)->assertForbidden();
    }

    public function test_compila_view_de_conferencia_e_historico_sem_erro_de_sintaxe(): void
    {
        foreach (['livewire.nfse.conferencia', 'livewire.nfse.partials.detalhes-nota-lote', 'livewire.nfse.partials.historico-processamento'] as $view) {
            $fonte = file_get_contents(view($view)->getPath());
            $compilado = app('blade.compiler')->compileString($fonte);
            // O parser do PHP verifica a sintaxe sem executar a view nem transmitir notas.
            token_get_all($compilado, TOKEN_PARSE);
            $this->assertStringContainsString('<?php', $compilado);
        }
    }

    public function test_inicio_emissao_lote_atualiza_cadastro_alterado_apos_preparacao(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Queue::fake();
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-11', [$this->nota->id => $this->nota->versao], '');
        $nota = $this->nota->fresh();
        $tributacao = $nota->snapshot['tributacao'];
        $versao = $nota->versao;
        $tomador = \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->findOrFail($nota->tomador_id);
        $tomador->update(['nome' => 'Tomador atualizado após preparar']);
        $this->mock(PortalWebNfseRunner::class)->shouldNotReceive('executarNota');
        app(\App\Services\Nfse\EmissaoLoteNfse::class)->iniciar($this->empresa->id, $lote->id);
        $nota->refresh();
        $this->assertSame('Tomador atualizado após preparar', $nota->snapshot['tomador']['nome']);
        $this->assertEquals($tributacao, $nota->snapshot['tributacao']);
        $this->assertSame($versao + 1, $nota->versao);
        $this->assertSame($nota->versao, $lote->fresh()->emissao['itens'][$nota->id]['versao']);
        $this->assertSame('emitindo', $lote->fresh()->status);
    }
}
