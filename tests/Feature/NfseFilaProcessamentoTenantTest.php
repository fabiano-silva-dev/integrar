<?php

namespace Tests\Feature;

use App\Jobs\Nfse\CompletarEnderecoTomadorJob;
use App\Jobs\Nfse\EmitirNotaLoteJob;
use App\Livewire\Nfse\FilaProcessamento as TelaFila;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Lote;
use App\Models\User;
use App\Services\FilaProcessamento;
use App\Services\MonitorFila;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class NfseFilaProcessamentoTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private Empresa $externa;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $op = EmpresasOperadora::factory()->create(['ativo'=>true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id'=>$op->id,'nome'=>'Empresa da fila','razao_social'=>'Empresa da fila']);
        $this->externa = Empresa::factory()->create(['empresa_operadora_id'=>EmpresasOperadora::factory()->create(['ativo'=>true])->id,'nome'=>'Empresa externa secreta']);
        $this->admin = User::factory()->admin()->create(['empresa_operadora_id'=>$op->id,'ativo'=>true]);
        $this->actingAs($this->admin)->withSession(['empresa_selecionada_id'=>$this->empresa->id]);
        \App\Models\Nfse\Configuracao::forceCreate(['empresa_id' => $this->empresa->id, 'empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'habilitado_preparo' => true, 'serie_dps' => '1']);
    }

    private function payload(object $job): string
    {
        return json_encode(['uuid'=>(string) Str::uuid(),'displayName'=>$job::class,'data'=>['command'=>serialize($job)],'segredo'=>'senha-que-nao-pode-aparecer'], JSON_THROW_ON_ERROR);
    }

    private function job(Empresa $empresa, bool $reservado = false, ?string $batch = null): int
    {
        $job = new CompletarEnderecoTomadorJob($empresa->empresa_operadora_id,$empresa->id,$this->admin->id,1);
        if ($batch) $job->withBatchId($batch);
        return DB::table('jobs')->insertGetId(['queue'=>'automacoes','payload'=>$this->payload($job),'attempts'=>$reservado ? 1 : 0,
            'reserved_at'=>$reservado ? time() : null,'available_at'=>time(),'created_at'=>time()-60]);
    }

    public function test_acervo_distingue_pendente_de_job_real_e_impede_retomada_externa(): void
    {
        $nota = \App\Models\DocumentoFiscal::create([
            'empresa_operadora_id'=>$this->empresa->empresa_operadora_id, 'empresa_id'=>$this->empresa->id,
            'tipo_documento'=>'nfse', 'entrada_saida'=>'S', 'situacao'=>'P100_GERADA',
            'numero'=>'123', 'data_emissao'=>'2026-10-10', 'valor_total'=>150, 'nfse_enriquecimento_status'=>'pendente',
        ]);
        $tela = Livewire::test(TelaFila::class)->set('empresaFiltro', (string) $this->empresa->id);
        $tela->assertViewHas('monitor', fn ($m) => (int) $m['pendentes'] === 1 && $m['fila'] === 0);
        $nota->update(['nfse_enriquecimento_status'=>'na_fila']);
        foreach ([$this->empresa, $this->externa] as $empresa) {
            $job = new \App\Jobs\AutomacaoFiscal\EnriquecerAcervoNfseJob($nota->id, $empresa->empresa_operadora_id);
            DB::table('jobs')->insert(['queue'=>'automacoes','payload'=>$this->payload($job),
                'attempts'=>0,'available_at'=>time(),'created_at'=>time()]);
        }
        $tela->call('$refresh')->assertSee('Recuperar XML do acervo')
            ->assertViewHas('monitor', fn ($m) => !$m['pendentes'] && $m['fila'] === 1);
        $tela->set('empresaFiltro', (string) $this->externa->id)->assertViewHas('monitor', fn ($m) => $m === null)
            ->call('retomarXml', $this->externa->id)->assertForbidden();
    }

    private function batch(): string
    {
        $id = (string) Str::uuid();
        DB::table('job_batches')->insert(['id'=>$id,'name'=>'Completar endereços NFS-e','total_jobs'=>2,'pending_jobs'=>2,
            'failed_jobs'=>0,'failed_job_ids'=>'[]','options'=>serialize([]),'cancelled_at'=>null,'created_at'=>time(),'finished_at'=>null]);
        return $id;
    }

    public function test_listagem_agrupa_buscas_mostra_posicao_e_isola_escritorio(): void
    {
        $batch = $this->batch();
        $this->job($this->empresa, false, $batch);
        $this->job($this->empresa, true, $batch);
        $this->job($this->empresa);
        $this->job($this->externa);
        $dados = app(FilaProcessamento::class)->consultar();
        $this->assertSame(2,$dados['totais']['aguardando']);
        $this->assertSame(1,$dados['totais']['processando']);
        $this->assertCount(2,$dados['tarefas']);
        $this->assertSame(2,$dados['tarefas'][1]['posicao']);
        $this->assertStringNotContainsString('senha-que-nao-pode-aparecer',json_encode($dados));
        $this->assertStringNotContainsString('Empresa externa secreta',json_encode($dados));
        $this->get('/nfse/fila-processamento')->assertOk()->assertSee('Empresa da fila')->assertSee('Cancelar busca')->assertDontSee('Reinício seguro');
    }

    public function test_cancelamento_de_busca_preserva_trabalho_atual_e_isolamento(): void
    {
        $batch = $this->batch();
        $id = $this->job($this->empresa, true, $batch);
        $this->job($this->empresa, false, $batch);
        Livewire::test(TelaFila::class)->call('cancelar','enderecos',$batch)->assertHasNoErrors();
        $this->assertTrue(Bus::findBatch($batch)->cancelled());
        $this->assertDatabaseHas('jobs',['id'=>$id]);
        $dados = app(FilaProcessamento::class)->consultar();
        $this->assertSame(0,$dados['totais']['aguardando']);
        $this->assertSame(1,$dados['totais']['processando']);
        $this->assertTrue($dados['tarefas'][0]['cancelado']);
    }

    public function test_nao_cancela_batch_de_outro_escritorio(): void
    {
        $batch = $this->batch();
        $this->job($this->externa,false,$batch);
        Livewire::test(TelaFila::class)->call('cancelar','enderecos',$batch)->assertForbidden();
        $this->assertFalse(Bus::findBatch($batch)->cancelled());
    }

    public function test_cancelamento_individual_so_remove_tarefa_pendente_autorizada(): void
    {
        $id = $this->job($this->empresa);
        $emExecucao = $this->job($this->empresa,true);
        $externa = $this->job($this->externa);
        Livewire::test(TelaFila::class)->call('cancelar','job',(string) $id)->assertHasNoErrors();
        $this->assertDatabaseMissing('jobs',['id'=>$id]);
        Livewire::test(TelaFila::class)->call('cancelar','job',(string) $emExecucao)->assertHasErrors('fila');
        Livewire::test(TelaFila::class)->call('cancelar','job',(string) $externa)->assertForbidden();
        $this->assertDatabaseHas('jobs',['id'=>$emExecucao]);
        $this->assertDatabaseHas('jobs',['id'=>$externa]);
    }

    public function test_reinicio_global_restrito_ao_superadministrador(): void
    {
        Artisan::shouldReceive('call')->once()->with('queue:restart')->andReturn(0);
        Livewire::test(TelaFila::class)->call('reiniciar')->assertForbidden();
        $this->actingAs(User::factory()->superAdmin()->create(['ativo'=>true]));
        Livewire::test(TelaFila::class)->assertSee('Reinício seguro')->call('reiniciar')->assertHasNoErrors();
        $this->assertNotNull(Cache::get('fila:ultimo-reinicio'));
    }

    public function test_operador_e_usuario_desativado_nao_acessam_painel_nem_acoes(): void
    {
        $this->actingAs(User::factory()->create(['role'=>'operador','empresa_operadora_id'=>$this->empresa->empresa_operadora_id]));
        $this->getJson('/nfse/fila-processamento')->assertForbidden();
        Livewire::test(TelaFila::class)->assertForbidden();
        $this->admin->update(['ativo'=>false]);
        $this->actingAs($this->admin);
        $this->getJson('/nfse/fila-processamento')->assertForbidden();
    }

    public function test_interrupcao_lote_preserva_nota_em_processamento(): void
    {
        $lote = new Lote(['competencia'=>'2026-11-01','valor_total'=>'20.00','usuario_id'=>$this->admin->id,'status'=>'emitindo','quantidade'=>2,'snapshot'=>[], 'emissao'=>[
            'token'=>(string) Str::uuid(),'itens'=>[1=>['status'=>'processando'],2=>['status'=>'pendente']]]]);
        $lote->empresa_id=$this->empresa->id;$lote->empresa_operadora_id=$this->empresa->empresa_operadora_id;$lote->save();
        app(FilaProcessamento::class)->cancelar('emissao',(string) $lote->id);
        $lote->refresh();
        $this->assertSame('emitindo',$lote->status);
        $this->assertTrue($lote->emissao['parar_solicitado']);
        $this->assertSame('processando',$lote->emissao['itens'][1]['status']);
        $this->assertSame('pendente',$lote->emissao['itens'][2]['status']);
    }

    public function test_falhas_nao_expoem_excecao_ou_payload(): void
    {
        $job = new CompletarEnderecoTomadorJob($this->empresa->empresa_operadora_id,$this->empresa->id,$this->admin->id,1);
        DB::table('failed_jobs')->insert(['uuid'=>(string) Str::uuid(),'connection'=>'database','queue'=>'automacoes',
            'payload'=>$this->payload($job),'exception'=>'TimeoutExceededException senha-super-secreta','failed_at'=>now()]);
        Livewire::test(TelaFila::class)->assertSee('Tempo de execução excedido.')->assertDontSee('senha-super-secreta')->assertDontSee('senha-que-nao-pode-aparecer');
    }

    public function test_monitor_distingue_disponivel_ocupado_e_sinal_expirado(): void
    {
        MonitorFila::sinalizar('database','automacoes');
        $this->assertFalse(MonitorFila::consultar()[0]['ocupado']);
        MonitorFila::sinalizar('database','automacoes',true,850);
        $this->assertTrue(MonitorFila::consultar()[0]['ocupado']);
        Cache::put('fila:monitor',[['expira'=>time()-1]],100);
        $this->assertSame([],MonitorFila::consultar());
    }

    private function lotePronto(): array
    {
        $p = app(\App\Services\Nfse\PreparacaoNfse::class);
        $p->salvarConfiguracao($this->empresa->id,['habilitado_preparo'=>true]);
        $tomador = $p->salvarTomador($this->empresa->id,null,['documento'=>'52998224725','nome'=>'Cliente da fila','ativo'=>true,
            'cep'=>'97010000','logradouro'=>'Rua de teste','numero'=>'1','bairro'=>'Centro','codigo_municipio_ibge'=>'4316907','uf'=>'RS']);
        $servico = $p->salvarServico($this->empresa->id,null,['codigo'=>'1','nome'=>'Serviço da fila','descricao'=>'Serviço de teste','codigo_tributacao_nacional'=>'171901','ativo'=>true]);
        $dados = ['tomador_id'=>$tomador->id,'servico_id'=>$servico->id,'competencia'=>'2026-11-30','descricao'=>'Serviço de teste','valor'=>'10.00',
            'tributacao'=>['municipio_prestacao'=>'4316907','ibscbs'=>'0','iss_retido'=>'0','regime_especial'=>'0',
                'percentual_federal'=>'1.00','percentual_estadual'=>'0.00','percentual_municipal'=>'2.00']];
        $primeira = $p->salvarRascunho($this->empresa->id,(string) Str::uuid(),$dados);
        $segunda = $p->salvarRascunho($this->empresa->id,(string) Str::uuid(),array_replace($dados,['valor'=>'20.00']));
        $lote = app(\App\Services\Nfse\ConferenciaNfse::class)->prepararLote($this->empresa->id,'2026-11',[$primeira->id=>$primeira->versao,$segunda->id=>$segunda->versao],'');
        $this->mock(\App\Services\Nfse\ValidacaoPortalNfse::class)->shouldReceive('entradaParaNota')->andReturn(['fixture'=>true]);
        \Illuminate\Support\Facades\Queue::fake();
        app(\App\Services\Nfse\EmissaoLoteNfse::class)->iniciar($this->empresa->id,$lote->id);
        return [$lote->fresh(),$primeira,$segunda];
    }

    public function test_cancelamento_aguarda_nota_atual_e_impede_inicio_da_seguinte(): void
    {
        [$lote,$primeira,$segunda] = $this->lotePronto();
        $this->mock(\App\Services\Nfse\PortalWebNfseRunner::class)->shouldReceive('executarNota')->twice()->andReturnUsing(function ($entrada,$evento) use ($lote) {
            if ($entrada['action']==='salvar') {
                $evento(['event'=>'draft','id'=>'rascunho-fixture-123']);
                return ['ok'=>true,'code'=>'ACCESS_CONFIRMED','hash'=>str_repeat('a',64),'summary'=>'Resumo'];
            }
            app(FilaProcessamento::class)->cancelar('emissao',(string) $lote->id);
            return ['ok'=>true,'code'=>'ACCESS_CONFIRMED','key'=>str_repeat('1',50),'sessionReused'=>true];
        });
        app(\App\Services\Nfse\EmissaoLoteNfse::class)->processar($this->empresa->empresa_operadora_id,$this->empresa->id,$lote->id,$primeira->id,$lote->emissao['token'],900);
        $this->assertSame('emitida',$primeira->fresh()->status);
        $this->assertSame('em_lote',$segunda->fresh()->status);
        $this->assertSame('interrompido',$lote->fresh()->status);
        $this->assertSame('pendente',$lote->fresh()->emissao['itens'][$segunda->id]['status']);
        \Illuminate\Support\Facades\Queue::assertPushed(EmitirNotaLoteJob::class,1);
    }

    public function test_lote_cancelado_antes_de_comecar_nao_acessa_portal(): void
    {
        [$lote,$primeira] = $this->lotePronto();
        $this->mock(\App\Services\Nfse\PortalWebNfseRunner::class)->shouldNotReceive('executarNota');
        app(FilaProcessamento::class)->cancelar('emissao',(string) $lote->id);
        app(\App\Services\Nfse\EmissaoLoteNfse::class)->processar($this->empresa->empresa_operadora_id,$this->empresa->id,$lote->id,$primeira->id,$lote->emissao['token'],900);
        $this->assertSame('interrompido',$lote->fresh()->status);
        $this->assertSame('em_lote',$primeira->fresh()->status);
    }

    public function test_inspecao_de_payload_nao_executa_objetos_serializados(): void
    {
        FilaPayloadTeste::$executou = false;
        DB::table('jobs')->insert(['queue'=>'automacoes','payload'=>json_encode(['displayName'=>CompletarEnderecoTomadorJob::class,
            'data'=>['command'=>serialize(new FilaPayloadTeste)]]),'attempts'=>0,'reserved_at'=>null,'available_at'=>time(),'created_at'=>time()]);
        $this->assertSame(0,app(FilaProcessamento::class)->consultar()['totais']['aguardando']);
        $this->assertFalse(FilaPayloadTeste::$executou);
    }
}

class FilaPayloadTeste
{
    public static bool $executou = false;
    public function __wakeup(): void { self::$executou = true; }
}
