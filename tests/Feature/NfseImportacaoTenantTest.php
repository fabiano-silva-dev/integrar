<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Nota;
use App\Models\User;
use App\Services\Nfse\ImportacaoPlanilha;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class NfseImportacaoTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;
    private Empresa $outra;
    private ImportacaoPlanilha $service;
    private array $config = [
        'cabecalho' => 1, 'aba' => 0, 'delimitador' => 'ponto_virgula', 'identificacao' => 'documento',
        'formato_valor' => 'br', 'coluna_tomador' => 0, 'coluna_valor' => 1, 'coluna_servico' => 2, 'coluna_descricao' => null, 'servico_fixo' => null,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'ativo' => true]);
        $this->outra = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $op->id, 'role' => 'admin', 'ativo' => true]));
        $preparo = app(PreparacaoNfse::class);
        foreach ([$this->empresa, $this->outra] as $empresa) {
            $preparo->salvarConfiguracao($empresa->id, ['habilitado_preparo' => true]);
            $preparo->salvarTomador($empresa->id, null, ['documento' => '52998224725', 'nome' => 'Tomador fictício', 'ativo' => true]);
            $preparo->salvarServico($empresa->id, null, ['codigo' => 'S1', 'nome' => 'Serviço fictício', 'descricao' => 'Mensalidade', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        }
        $this->service = app(ImportacaoPlanilha::class);
    }

    private function arquivo(string $conteudo = "CPF;Valor;Serviço\n52998224725;123,45;S1\n00000000000;50,00;S1\n"): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('cliente.csv', $conteudo);
    }

    private function importarPrimeiro(): \App\Models\Nfse\Importacao
    {
        $arquivo = $this->arquivo();
        $previa = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $this->config);
        $this->assertSame(1, $previa['aptas']);
        $this->assertSame(1, $previa['pendentes']);
        $this->assertSame('123.45', $previa['total']);
        return $this->service->importar($this->empresa->id, $arquivo, '2026-11-01', null, $this->config, 'Cliente', $previa['conferencia']);
    }

    public function test_admin_exclui_importacao_e_notas_locais_preservando_tomadores_e_layout(): void
    {
        $registro = $this->importarPrimeiro();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $registro->id)->sole();
        $tomadorId = $nota->tomador_id;
        $nota->update(['status' => 'descartada']);

        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->call('abrirHistorico', $registro->id)->call('excluirImportacao', $registro->id)
            ->assertHasNoErrors()->assertSet('historicoId', null);

        $this->assertDatabaseMissing('nfse_importacoes', ['id' => $registro->id]);
        $this->assertDatabaseMissing('nfse_notas', ['id' => $nota->id]);
        $this->assertDatabaseHas('nfse_tomadores', ['id' => $tomadorId]);
        $this->assertDatabaseHas('nfse_layouts_importacao', ['id' => $registro->layout_id]);
        $this->assertDatabaseHas('nfse_atividades', ['acao' => 'excluir_importacao', 'registro_id' => $registro->id]);
        $previa = $this->service->previa($this->empresa->id, $this->arquivo(), '2026-11-01', $registro->layout_id, []);
        $this->assertSame(1, $previa['aptas']);
    }

    public function test_exclusao_importacao_bloqueia_nota_transmitida_ou_em_processamento(): void
    {
        $registro = $this->importarPrimeiro();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $registro->id)->sole();
        foreach ([['rascunho', ['estado' => 'emitindo']], ['rascunho', ['estado' => 'incerta']],
            ['emitida', ['estado' => 'emitida', 'chave' => str_repeat('1', 50)]]] as [$status, $portal]) {
            $nota->status = $status;
            $nota->portal = $portal;
            $nota->save();
            try {
                $this->service->excluir($this->empresa->id, $registro->id);
                $this->fail('Exclusão deveria ser bloqueada.');
            } catch (ValidationException $e) {
                $this->assertStringContainsString('Não é possível excluir', $e->errors()['arquivo'][0]);
            }
            $this->assertDatabaseHas('nfse_importacoes', ['id' => $registro->id]);
            $this->assertDatabaseHas('nfse_notas', ['id' => $nota->id, 'status' => $status]);
            Storage::disk('local')->assertExists($registro->storage_path);
        }
    }

    public function test_exclusao_importacao_nao_permite_operador(): void
    {
        $registro = $this->importarPrimeiro();
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'role' => 'operador', 'ativo' => true]));
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->assertDontSee('excluirImportacao', false)->call('excluirImportacao', $registro->id)->assertForbidden();
        $this->assertDatabaseHas('nfse_importacoes', ['id' => $registro->id]);
    }

    public function test_exclusao_importacao_respeita_empresa_do_registro(): void
    {
        $registro = $this->importarPrimeiro();
        $this->expectException(ModelNotFoundException::class);
        $this->service->excluir($this->outra->id, $registro->id);
    }

    public function test_busca_nfs_e_na_planilha_limita_tomadores_e_nao_duplica_documentos(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        $arquivo = $this->arquivo("CPF;Valor;Serviço;Nome\n52998224725;10,00;S1;Tomador fictício\n52998224725;20,00;S1;Tomador fictício\n11144477735;30,00;S1;Novo cliente\n00000000000;40,00;S1;Inválido\n");
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('arquivo', $arquivo)->set('config.coluna_tomador', 0)->set('config.coluna_valor', 1)
            ->set('config.coluna_servico', 2)->set('config.coluna_nome', 3);
        $tela->assertSee('2 clientes estão sem endereço completo')->assertSee('Procurar endereços')->call('buscarEnderecosNfse');
        \Illuminate\Support\Facades\Bus::assertBatched(function ($batch) {
            $jobs = $batch->jobs;
            return $jobs->count() === 2 && $jobs->every(fn ($job) => $job->empresaId === $this->empresa->id)
                && $jobs->contains(fn ($job) => $job->documento === '11144477735')
                && $jobs->contains(fn ($job) => $job->documento === null && $job->tomadorId > 0);
        });
    }

    public function test_descricao_padrao_renderiza_referencia_e_preserva_descricao_da_planilha(): void
    {
        \App\Models\Nfse\Servico::daEmpresa($this->empresa)->where('codigo', 'S1')->update(['descricao' => 'Mensalidade {mes}/{ano}']);
        $arquivo = $this->arquivo("CPF;Valor;Serviço;Descrição\n52998224725;10,00;S1;\n52998224725;20,00;S1;Descrição informada\n");
        $config = array_replace($this->config, ['coluna_descricao' => 3]);
        $previa = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $config);
        $this->assertSame(2, $previa['aptas']);
        $this->assertSame(['Mensalidade 11/2026', 'Descrição informada'], array_column($previa['linhas'], 'descricao'));
        $registro = $this->service->importar($this->empresa->id, $arquivo, '2026-11-01', null, $config, 'Cliente', $previa['conferencia']);
        $this->assertSame(['Mensalidade 11/2026', 'Descrição informada'], Nota::daEmpresa($this->empresa)->where('importacao_id', $registro->id)->orderBy('linha_importacao')->pluck('descricao')->all());
    }

    public function test_notas_semelhantes_na_competencia_nao_glosam_linhas_da_planilha(): void
    {
        $this->importarPrimeiro();
        $arquivo = $this->arquivo("CPF;Valor;Serviço\n52998224725;123,45;S1\n52998224725;123,45;S1\n");
        $previa = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $this->config);
        $this->assertSame(2, $previa['aptas']);
        $this->assertSame(0, $previa['pendentes']);
        $this->assertSame('246.90', $previa['total']);
        $registro = $this->service->importar($this->empresa->id, $arquivo, '2026-11-01', null, $this->config, 'Cliente', $previa['conferencia']);
        $this->assertSame(2, Nota::daEmpresa($this->empresa)->where('importacao_id', $registro->id)->count());
        $this->expectException(ValidationException::class);
        $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $this->config);
    }

    public function test_layout_reutilizado_e_pendencias_preservadas_sem_transmissao(): void
    {
        $registro = $this->importarPrimeiro();
        Storage::disk('local')->assertExists($registro->storage_path);
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $registro->id)->sole();
        $this->assertSame('rascunho', $nota->status);
        $this->assertSame(2, (int) $nota->linha_importacao);
        $this->assertNotNull($registro->relatorio[1]['erro']);
        $previa = $this->service->previa($this->empresa->id, $this->arquivo(), '2026-12-01', $registro->layout_id, []);
        $this->assertSame(1, $previa['aptas']);
    }

    public function test_conferencia_exclui_rascunho_importado_preservando_origem(): void
    {
        $importacao = $this->importarPrimeiro();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $importacao->id)->sole();
        \Livewire\Livewire::test(\App\Livewire\Nfse\Conferencia::class, ['empresaId' => $this->empresa->id])
            ->set('mes', '2026-11')->assertSee('Excluir')
            ->call('excluirRascunho', $nota->id, $nota->versao)->assertHasNoErrors()
            ->assertSee('Nenhuma nota encontrada.');
        $nota->refresh();
        $this->assertSame('descartada', $nota->status);
        $this->assertEquals($importacao->id, $nota->importacao_id);
        $this->assertSame(2, (int) $nota->linha_importacao);
        Storage::disk('local')->assertExists($importacao->storage_path);
        $this->assertDatabaseHas('nfse_conferencia_eventos', ['nota_id' => $nota->id, 'acao' => 'descartar']);
    }

    public function test_listagem_filtra_notas_importadas_e_preserva_isolamento(): void
    {
        $importacao = $this->importarPrimeiro();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $importacao->id)->sole();
        $consulta = app(\App\Services\Nfse\ListagemNotasNfse::class);
        $dados = $consulta->consultar($this->empresa, '2026-11', '529.982.247-25', 'rascunhos', 'planilha', 'valor', 'asc', 20);
        $this->assertSame(1, $dados['registros']->total());
        $this->assertSame($nota->id, $dados['registros']->first()->id);
        $this->assertSame(1, $dados['resumo']['rascunhos']);
        $this->assertSame(0, $consulta->consultar($this->outra, '2026-11', '', '', '', 'id', 'desc', 20)['resumo']['total']);
        $this->assertSame(0, $consulta->consultar($this->empresa, '2026-12', '', '', '', 'id', 'desc', 20)['resumo']['total']);
        $this->assertSame(0, $consulta->consultar($this->empresa, '2026-11', '', '', 'avulsa', 'id', 'desc', 20)['registros']->total());

        $nota->portal = ['estado' => 'erro', 'codigo' => 'PORTAL_REJECTED'];
        $nota->save();
        $dados = $consulta->consultar($this->empresa, '2026-11', '', 'pendencias', 'planilha', 'id', 'desc', 20);
        $this->assertSame(1, $dados['resumo']['pendencias']);
        $this->assertSame(0, $dados['resumo']['rascunhos']);
        $this->assertSame($nota->id, $dados['registros']->first()->id);

        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)
            ->call('selecionarPeriodoNotas', 'mensal')->set('competencia', '2026-11')->set('situacaoNota', 'pendencias')
            ->call('visualizarNota', $nota->id)->assertSet('notaConsultaId', $nota->id)
            ->assertSee('Detalhes do registro #'.$nota->id)->assertSet('notaId', null)
            ->call('limparFiltrosNotas')->assertSet('notaConsultaId', null);
        session(['empresa_selecionada_id' => $this->outra->id]);
        \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)
            ->call('visualizarNota', $nota->id)->assertStatus(404);
    }

    public function test_detalhes_de_nota_avulsa_em_lote_abre_em_modal(): void
    {
        $importacao = $this->importarPrimeiro();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $importacao->id)->sole();
        $lote = new \App\Models\Nfse\Lote(['competencia' => '2026-11-01', 'valor_total' => $nota->valor, 'usuario_id' => auth()->id(), 'status' => 'com_pendencias', 'quantidade' => 1, 'snapshot' => [], 'emissao' => ['itens' => [$nota->id => ['status' => 'erro', 'mensagem' => 'Rejeição de teste']]]]);
        $lote->empresa_id = $this->empresa->id;
        $lote->empresa_operadora_id = $this->empresa->empresa_operadora_id;
        $lote->save();
        $nota->forceFill(['importacao_id' => null, 'lote_id' => $lote->id, 'status' => 'em_lote'])->saveQuietly();

        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)
            ->call('selecionarPeriodoNotas', 'mensal')->set('competencia', '2026-11')->set('situacaoNota', 'pendencias')
            ->assertSee('visualizarNota('.$nota->id.')')
            ->call('visualizarNota', $nota->id)->assertOk()->assertSet('notaConsultaId', $nota->id)
            ->assertSee('Detalhes do registro #'.$nota->id)->assertSee('aria-modal="true"', false)
            ->call('fecharConsultaNota')->assertSet('notaConsultaId', null)
            ->assertDontSee('Detalhes do registro #'.$nota->id);
    }

    public function test_listagem_pesquisa_sem_distinguir_maiusculas_e_minusculas(): void
    {
        $importacao = $this->importarPrimeiro();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $importacao->id)->sole();
        $snapshot = $nota->snapshot;
        $snapshot['tomador']['nome'] = 'JOSÉ FICTÍCIO';
        $snapshot['servico']['nome'] = 'CONSULTORIA TÉCNICA';
        $nota->snapshot = $snapshot;
        $nota->descricao = 'Assessoria Contábil';
        $nota->save();

        $consulta = app(\App\Services\Nfse\ListagemNotasNfse::class);
        foreach (['josé', 'JOSÉ', 'JoSé', 'consultoria', 'CONSULTORIA', 'CoNsUlToRiA', 'assessoria', 'ASSESSORIA', 'AsSeSsOrIa', 'contábil', 'CONTÁBIL', '529.982.247-25', (string) $nota->id] as $busca) {
            $dados = $consulta->consultar($this->empresa, '2026-11', $busca, 'rascunhos', 'planilha', 'id', 'desc', 20);
            $this->assertSame(1, $dados['registros']->total(), $busca);
            $this->assertSame($nota->id, $dados['registros']->first()->id);
            $this->assertSame([$nota->id], $dados['consulta']->pluck('nfse_notas.id')->all());
        }

        $this->assertSame(0, $consulta->consultar($this->outra, '2026-11', 'josé', '', '', 'id', 'desc', 20)['registros']->total());
        $this->assertSame(0, $consulta->consultar($this->empresa, '2026-11', 'inexistente', '', '', 'id', 'desc', 20)['registros']->total());
    }

    public function test_navegacao_mensal_e_periodo_personalizado_da_listagem(): void
    {
        $this->travelTo(\Carbon\Carbon::parse('2026-12-01 10:00:00'));
        $importacao = $this->importarPrimeiro();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $importacao->id)->sole();
        $nota->competencia = '2026-11-30';
        $nota->save();
        $consulta = app(\App\Services\Nfse\ListagemNotasNfse::class);
        $buscar = fn ($inicio, $fim) => $consulta->consultar($this->empresa, '2026-11', '', '', '', 'id', 'desc', 20, $inicio, $fim);
        $this->assertSame(1, $buscar('2026-11-30', '2026-12-05')['resumo']['total']);
        $this->assertSame(1, $buscar('2026-11-01', '2026-11-30')['registros']->total());
        $this->assertSame(0, $buscar('2026-12-01', '2026-12-31')['registros']->total());
        $this->assertSame(0, $buscar('2026-12-01', '2026-11-30')['resumo']['total']);
        $this->assertSame(0, $buscar('2026-02-30', '2026-12-31')['resumo']['total']);
        $this->assertSame(0, $buscar('', '2026-12-31')['resumo']['total']);

        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)
            ->assertSet('modoPeriodoNota', 'personalizado')
            ->assertSet('situacaoNota', 'a_emitir')
            ->assertSet('dataInicialNota', '2026-11-01')->assertSet('dataFinalNota', '2026-12-01')
            ->assertSee('1 nota(s) encontrada(s)')
            ->set('situacaoNota', '')
            ->call('selecionarPeriodoNotas', 'mensal')
            ->set('competencia', '2026-12')
            ->set('origemNota', 'planilha')
            ->call('navegarCompetencia', 1)->assertSet('competencia', '2027-01')
            ->call('navegarCompetencia', -1)->assertSet('competencia', '2026-12')
            ->call('navegarCompetencia', -1)->assertSet('competencia', '2026-11')
            ->assertSet('origemNota', 'planilha')
            ->call('selecionarPeriodoNotas', 'personalizado')
            ->assertSet('dataInicialNota', '2026-11-01')->assertSet('dataFinalNota', '2026-12-01')
            ->set('dataInicialNota', '2026-11-30')->set('dataFinalNota', '2026-12-05')
            ->assertSee('1 nota(s) encontrada(s)')
            ->set('dataFinalNota', '2026-11-01')->assertSee('Informe datas válidas')
            ->call('selecionarPeriodoNotas', 'mensal')->assertSet('competencia', '2026-11')
            ->assertSee('1 nota(s) encontrada(s)');
    }

    public function test_exportacao_excel_respeita_filtros_todas_as_paginas_e_usuario(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $importacao = $this->importarPrimeiro();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $importacao->id)->sole();
        for ($i = 0; $i < 21; $i++) {
            $copia = $nota->replicate();
            $copia->importacao_id = null;
            $copia->linha_importacao = null;
            $copia->intencao = (string) \Illuminate\Support\Str::uuid();
            $copia->save();
        }
        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)
            ->call('selecionarPeriodoNotas', 'mensal')->set('competencia', '2026-11')
            ->set('situacaoNota', '')
            ->set('busca', '529.982.247-25')
            ->set('origemNota', 'avulsa')
            ->call('exportarNotas', 'xls')->assertHasNoErrors();
        $e = \App\Models\Nfse\Exportacao::daEmpresa($this->empresa)->sole();
        $this->assertSame(21, (int) $e->total);
        $this->assertNotContains($nota->id, $e->notas);
        \Illuminate\Support\Facades\Bus::assertDispatched(\App\Jobs\Nfse\GerarArquivoExportacaoJob::class);
        $service = app(\App\Services\Nfse\ExportacaoNotasNfse::class);
        $service->finalizar((int) $this->empresa->empresa_operadora_id, (int) $e->id);
        $e->refresh();
        $this->assertSame('concluido', $e->status);
        $this->assertSame(21, (int) $e->sucesso);
        Storage::assertExists($e->arquivo());
        $this->assertPastasExportacaoCompartilhadas($e);
        $livro = \PhpOffice\PhpSpreadsheet\IOFactory::load(Storage::path($e->arquivo()));
        try {
            $this->assertSame(22, $livro->getActiveSheet()->getHighestRow());
            $this->assertSame('52998224725', $livro->getActiveSheet()->getCell('C2')->getValue());
            $this->assertSame(123.45, $livro->getActiveSheet()->getCell('G2')->getValue());
        } finally {
            $livro->disconnectWorksheets();
        }
        $url = route('nfse.exportacoes.download', $e->id);
        $this->get($url)->assertOk()->assertDownload('nfse-'.$e->empresa_id.'-'.$e->id.'.xls');
        $this->assertNotNull($e->fresh()->lida_em);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $this->empresa->empresa_operadora_id, 'role' => 'admin', 'ativo' => true]));
        $this->get($url)->assertNotFound();
        \Livewire\Livewire::test(\App\Livewire\Nfse\NotificacoesExportacao::class)->call('alternar')->assertSee('Nenhuma exportação recente.');
    }

    public function test_zip_exporta_apenas_emitidas_e_informa_pdf_indisponivel(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $importacao = $this->importarPrimeiro();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $importacao->id)->sole();
        $nota->status = 'emitida';
        $nota->portal = ['chave' => str_repeat('1', 50)];
        $nota->save();
        $segunda = $nota->replicate();
        $segunda->importacao_id = null;
        $segunda->linha_importacao = null;
        $segunda->intencao = (string) \Illuminate\Support\Str::uuid();
        $segunda->portal = ['chave' => str_repeat('2', 50)];
        $segunda->save();
        $rascunho = $segunda->replicate();
        $rascunho->intencao = (string) \Illuminate\Support\Str::uuid();
        $rascunho->status = 'rascunho';
        $rascunho->portal = null;
        $rascunho->save();
        \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)
            ->call('selecionarPeriodoNotas', 'mensal')->set('competencia', '2026-11')->call('exportarNotas', 'pdf')->assertHasNoErrors();
        $e = \App\Models\Nfse\Exportacao::daEmpresa($this->empresa)->sole();
        $this->assertSame(2, (int) $e->total);
        $this->assertNotContains($rascunho->id, $e->notas);
        \Illuminate\Support\Facades\Bus::assertBatched(fn ($batch) => count($batch->jobs) === 2);
        $this->mock(\App\Services\Nfse\DanfseNotaNfse::class, function ($mock) {
            $mock->shouldReceive('gerar')->once()->andReturn('%PDF-1.4 fake');
        });
        $service = app(\App\Services\Nfse\ExportacaoNotasNfse::class);
        $service->gerarPdf((int) $this->empresa->empresa_operadora_id, (int) $e->id, (int) $nota->id);
        $this->assertPastasExportacaoCompartilhadas($e);
        $pdfPath = Storage::path($e->diretorio().'/'.$nota->id.'.pdf');
        clearstatcache(true, $pdfPath);
        $this->assertSame(0660, fileperms($pdfPath) & 0777);
        $service->finalizar((int) $this->empresa->empresa_operadora_id, (int) $e->id);
        $e->refresh();
        $this->assertSame('parcial', $e->status);
        $this->assertSame(1, (int) $e->sucesso);
        $this->assertPastasExportacaoCompartilhadas($e);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Storage::path($e->arquivo())));
        $this->assertSame('%PDF-1.4 fake', $zip->getFromName('nota-'.$nota->id.'.pdf'));
        $this->assertStringContainsString((string) $segunda->id, $zip->getFromName('notas-nao-exportadas.txt'));
        $zip->close();
        \Livewire\Livewire::test(\App\Livewire\Nfse\NotificacoesExportacao::class)->call('alternar')
            ->assertSee('com pendências')->assertSee('Baixar ZIP');
    }

    public function test_zip_de_xmls_exporta_apenas_emitidas_nao_canceladas(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $importacao = $this->importarPrimeiro();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $importacao->id)->sole();
        $nota->status = 'emitida';
        $nota->portal = ['chave' => str_repeat('1', 50)];
        $nota->save();
        $clonar = function (array $atributos) use ($nota) {
            $copia = $nota->replicate();
            $copia->importacao_id = null;
            $copia->linha_importacao = null;
            $copia->intencao = (string) \Illuminate\Support\Str::uuid();
            foreach ($atributos as $campo => $valor) $copia->{$campo} = $valor;
            $copia->save();
            return $copia;
        };
        $semXml = $clonar(['portal' => ['chave' => str_repeat('2', 50), 'cancelamento' => ['estado' => 'rejeitado']]]);
        $cancelada = $clonar(['portal' => ['chave' => str_repeat('3', 50), 'cancelamento' => ['estado' => 'cancelada']]]);
        $pendente = $clonar(['portal' => ['chave' => str_repeat('4', 50), 'cancelamento' => ['estado' => 'incerto']]]);
        $rascunho = $clonar(['status' => 'rascunho', 'portal' => null]);
        \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)
            ->call('selecionarPeriodoNotas', 'mensal')->set('competencia', '2026-11')->call('exportarNotas', 'xml')->assertHasNoErrors();
        $e = \App\Models\Nfse\Exportacao::daEmpresa($this->empresa)->sole();
        $this->assertSame('xml', $e->formato);
        $this->assertEqualsCanonicalizing([$nota->id, $semXml->id], $e->notas);
        \Illuminate\Support\Facades\Bus::assertBatched(fn ($batch) => count($batch->jobs) === 2
            && $batch->jobs->every(fn ($job) => $job instanceof \App\Jobs\Nfse\GerarXmlExportacaoJob));
        $this->mock(\App\Services\Nfse\DocumentosAutorizadosNfse::class, function ($mock) {
            $mock->shouldReceive('xml')->once()->andReturn('<NFSe xmlns="http://www.sped.fazenda.gov.br/nfse"/>');
        });
        $service = app(\App\Services\Nfse\ExportacaoNotasNfse::class);
        $service->gerarXml((int) $this->empresa->empresa_operadora_id, (int) $e->id, (int) $nota->id);
        $service->gerarXml((int) $this->empresa->empresa_operadora_id, (int) $e->id, (int) $cancelada->id);
        $service->finalizar((int) $this->empresa->empresa_operadora_id, (int) $e->id);
        $e->refresh();
        $this->assertSame('parcial', $e->status);
        $this->assertSame(1, (int) $e->sucesso);
        $this->assertPastasExportacaoCompartilhadas($e);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open(Storage::path($e->arquivo())));
        $this->assertStringContainsString('<NFSe', $zip->getFromName(str_repeat('1', 50).'.xml'));
        $this->assertStringContainsString((string) $semXml->id, $zip->getFromName('notas-nao-exportadas.txt'));
        $zip->close();
        $this->get(route('nfse.exportacoes.download', $e->id))->assertOk()->assertDownload('nfse-'.$e->empresa_id.'-'.$e->id.'.zip');
        \Livewire\Livewire::test(\App\Livewire\Nfse\NotificacoesExportacao::class)->call('alternar')
            ->assertSee('XMLs das NFS-e');
    }

    private function assertPastasExportacaoCompartilhadas(\App\Models\Nfse\Exportacao $exportacao): void
    {
        $diretorio = '';
        foreach (explode('/', $exportacao->diretorio()) as $parte) {
            $diretorio = ltrim($diretorio.'/'.$parte, '/');
            $path = Storage::path($diretorio);
            clearstatcache(true, $path);
            $this->assertSame(02770, fileperms($path) & 07777, $diretorio);
        }
        if (Storage::exists($exportacao->arquivo())) {
            $path = Storage::path($exportacao->arquivo());
            clearstatcache(true, $path);
            $this->assertSame(0660, fileperms($path) & 0777);
        }
    }

    public function test_mesmo_arquivo_na_mesma_competencia_nao_reimporta(): void
    {
        $registro = $this->importarPrimeiro();
        $this->expectException(ValidationException::class);
        $this->service->previa($this->empresa->id, $this->arquivo(), '2026-11-15', $registro->layout_id, []);
    }

    public function test_layout_de_outro_prestador_nao_pode_ser_usado(): void
    {
        $registro = $this->importarPrimeiro();
        $this->expectException(ModelNotFoundException::class);
        $this->service->previa($this->outra->id, $this->arquivo(), '2026-12-01', $registro->layout_id, []);
    }

    public function test_cabecalho_modificado_exige_novo_layout(): void
    {
        $registro = $this->importarPrimeiro();
        $this->expectException(ValidationException::class);
        $this->service->previa($this->empresa->id, $this->arquivo("Valor;CPF;Serviço\n123,45;52998224725;S1\n"), '2026-12-01', $registro->layout_id, []);
    }

    public function test_alteracao_da_planilha_apos_conferencia_bloqueia_importacao(): void
    {
        $previa = $this->service->previa($this->empresa->id, $this->arquivo(), '2026-11-01', null, $this->config);
        $this->expectException(ValidationException::class);
        $this->service->importar($this->empresa->id, $this->arquivo("CPF;Valor;Serviço\n52998224725;150,00;S1\n"), '2026-11-01', null, $this->config, 'Cliente', $previa['conferencia']);
    }

    public function test_excel_com_total_e_novo_tomador_sem_alterar_existente(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        try {
            $book->getActiveSheet()->setTitle('Clientes')->fromArray([
                ['Nome completo', 'Endereço completo', 'CPF', 'Valor pago'],
                ['Nome diferente do cadastrado', 'Endereço fictício A', '529.982.247-25', 934.16],
                ['Novo cliente', 'Endereço fictício B', '111.444.777-35', 200],
                ['Total', null, null, '=SUM(D2:D3)'],
            ]);
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            $arquivo = new UploadedFile($path, 'clientes.xlsx', null, null, true);
            $r = $this->service->detectar($this->empresa->id, $arquivo);
            $this->assertSame(['Nome completo', 'Endereço completo', 'CPF', 'Valor pago'], $r['colunas']);
            $config = array_replace($this->config, $r['sugestoes'], [
                'coluna_servico' => null, 'servico_fixo' => 'S1', 'cadastrar_tomadores' => true,
            ]);
            $p = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $config);
            $this->assertSame(2, $p['aptas']);
            $this->assertSame('1134.16', $p['total']);
            $this->assertSame([4], $p['ignoradas']);
            $this->assertSame(1, $p['novos_tomadores']);
            $this->assertSame(1, \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->count());
            $importacao = $this->service->importar($this->empresa->id, $arquivo, '2026-11-01', null, $config, 'Clientes', $p['conferencia']);
            $this->assertSame(2, $importacao->quantidade_gerada);
            $this->assertSame(2, \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->count());
            $this->assertSame('Tomador fictício', \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->where('documento', '52998224725')->value('nome'));
            $this->assertSame('Endereço fictício B', $importacao->relatorio[1]['cadastro']['endereco_integral']);
            $this->assertSame(2, Nota::daEmpresa($this->empresa)->where('status', 'rascunho')->count());
            $this->assertSame(0, Nota::daEmpresa($this->outra)->count());
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_interface_detecta_colunas_no_upload(): void
    {
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('arquivo', $this->arquivo("Nome completo;CPF;Valor pago\nCliente fictício;52998224725;123,45\nTotal;;123,45\n"))
            ->assertSet('colunas', ['Nome completo', 'CPF', 'Valor pago'])
            ->assertSet('config.coluna_nome', 0)->assertSet('config.coluna_tomador', 1)
            ->assertSet('config.coluna_valor', 2)->assertSet('config.servico_fixo', 'S1')
            ->assertSee('Colunas da planilha')->assertSee('Alterar colunas')->assertSee('Linhas de total ignoradas')
            ->assertDontSee('Mapeamento de colunas')->assertDontSee('Geoapify')->assertDontSee('Completar próximos endereços agora');
    }

    public function test_planilha_localiza_tomador_pelos_zeros_iniciais_exibidos_no_excel(): void
    {
        $tomador = app(PreparacaoNfse::class)->salvarTomador($this->empresa->id, null, [
            'documento' => '00123456797', 'nome' => 'Tomador fictício com CPF formatado', 'ativo' => true,
        ]);
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        try {
            $aba = $book->getActiveSheet();
            $aba->fromArray([['CPF / CNPJ', 'Valor pago'], [123456797, 30]]);
            $aba->getStyle('A2')->getNumberFormat()->setFormatCode('00000000000');
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            $arquivo = UploadedFile::fake()->createWithContent('clientes.xlsx', file_get_contents($path));

            \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
                ->set('arquivo', $arquivo)
                ->assertSet('amostra.2.0', '00123456797')
                ->assertSee($tomador->nome)
                ->call('conferir')
                ->assertSet('previa.tomadores_existentes', 1)
                ->assertSet('previa.aptas', 1)
                ->call('importar')
                ->assertHasNoErrors();

            $this->assertSame($tomador->id, Nota::daEmpresa($this->empresa)->sole()->tomador_id);
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_interface_sinaliza_nome_ambiguo_e_importa_valores_monetarios_apos_escolha(): void
    {
        $arquivo = $this->arquivo(<<<'CSV'
            Nome completo;Cliente (contratante);CPF;Valor pago
            Pessoa A;Cliente escolhido;11144477735;R$ 1.234,56
            Pessoa B;Outro cliente;52998224725;35.44
            CSV);

        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('arquivo', $arquivo)
            ->assertSet('config.coluna_nome', null)
            ->assertSeeHtml('aria-describedby="mapa-orientacao-nome"')
            ->assertSee('Selecione a coluna do nome para cadastrar novos tomadores.')
            ->set('config.coluna_nome', '1')
            ->assertDontSee('Selecione a coluna do nome para cadastrar novos tomadores.')
            ->call('conferir')
            ->assertSet('previa.total', '1270.00')
            ->assertSet('previa.aptas', 2)
            ->call('importar')
            ->assertHasNoErrors();

        $tomador = \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->where('documento', '11144477735')->sole();
        $this->assertSame('Cliente escolhido', $tomador->nome);
        $this->assertSame('1234.56', Nota::daEmpresa($this->empresa)->where('tomador_id', $tomador->id)->sole()->valor);
    }

    public function test_editar_valor_recalcula_previa_e_registra_ajuste_no_historico(): void
    {
        $arquivo = $this->arquivo("CPF;Valor;Serviço\n52998224725;123,45;S1\n");
        $original = file_get_contents($arquivo->getRealPath());
        $ajustes = [2 => [1 => '150,25']];
        $p = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $this->config, $ajustes);
        $this->assertSame('150.25', $p['total']);
        $this->assertSame('123,45', $p['linhas'][0]['ajustes'][1]['original']);
        $registro = $this->service->importar($this->empresa->id, $arquivo, '2026-11-01', null, $this->config, 'Cliente', $p['conferencia'], $ajustes);
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $registro->id)->sole();
        $this->assertSame('150.25', $nota->valor);
        $this->assertSame('150,25', $registro->relatorio[0]['ajustes'][1]['ajustado']);
        $this->assertSame($original, Storage::disk('local')->get($registro->storage_path));
        $this->assertArrayNotHasKey('ajustes', \App\Models\Nfse\LayoutImportacao::daEmpresa($this->empresa)->findOrFail($registro->layout_id)->configuracao);
    }

    public function test_nao_aceita_edicao_de_linha_excluida_ou_inexistente(): void
    {
        $arquivo = $this->arquivo("CPF;Valor;Serviço\n52998224725;123,45;S1\nTotal;123,45;\n");
        $this->expectException(ValidationException::class);
        $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $this->config, [3 => [1 => '200']]);
    }

    public function test_edicao_depois_da_conferencia_exige_novo_hash(): void
    {
        $arquivo = $this->arquivo("CPF;Valor;Serviço\n52998224725;123,45;S1\n");
        $p = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $this->config);
        $this->expectException(ValidationException::class);
        $this->service->importar($this->empresa->id, $arquivo, '2026-11-01', null, $this->config, 'Cliente', $p['conferencia'], [2 => [1 => '150']]);
    }

    public function test_interface_mostra_todas_as_linhas_edita_e_desfaz(): void
    {
        $csv = "CPF;Valor pago\n";
        for ($i = 1; $i <= 10; $i++) {
            $csv .= "52998224725;".$i.",00\n";
        }
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('competencia', '2026-11-01')
            ->set('arquivo', $this->arquivo($csv))
            ->assertSet('amostra.11.1', '10,00')
            ->assertSee('10 linhas')
            // A conferência é automática: sem botão "Conferir dados", refeita a cada linha salva ou desfeita.
            ->assertSet('previa.total', '55.00')->assertDontSee('Conferir dados')->assertSee('Gerar 10 notas')
            ->call('editarLinha', 11)->assertSet('edicao.1', '10,00')
            ->set('edicao.1', '20,50')->call('salvarEdicao')
            ->assertSet('amostra.11.1', '20,50')->assertSet('previa.total', '65.50')
            ->call('desfazerLinha', 11)->assertSet('amostra.11.1', '10,00')
            ->assertSet('previa.total', '55.00')->assertSet('ajustes', []);
    }

    public function test_emite_notas_da_planilha_pela_listagem_com_lote_interno(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $registro = $this->importarPrimeiro();
        $iniciado = null;
        $this->partialMock(\App\Services\Nfse\EmissaoLoteNfse::class, function ($mock) use (&$iniciado) {
            $mock->shouldReceive('iniciar')->once()->andReturnUsing(function ($empresaId, $loteId) use (&$iniciado) {
                $iniciado = [$empresaId, $loteId];
            });
        });
        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->assertSee('1 a emitir')->assertSeeHtml('abrirEmissao('.$registro->id.')')
            // Depois de gerar as notas, o modal de emissão abre sozinho com o resumo.
            ->set('competencia', '2026-12-01')->set('layoutId', $registro->layout_id)->set('arquivo', $this->arquivo())
            ->call('conferir')->call('importar')->assertHasNoErrors()
            ->assertSee('Emitir NFS-e da planilha')->assertSee('R$ 123,45')->assertSee('1 linha da planilha ainda não virou nota')
            ->assertSee('Emitir 1 nota')->call('fecharEmissao')->assertSet('emissao', []);
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->where('status', '!=', 'rascunho')->count(), 'Nada é transmitido antes da confirmação.');

        $tela->call('abrirEmissao', $registro->id)->assertHasNoErrors()->assertSee('Emitir 1 nota')
            ->call('confirmarEmissao')->assertHasNoErrors()->assertSee('Emitindo NFS-e da planilha')->assertSeeHtml('wire:poll.2s');
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $registro->id)->sole();
        $this->assertSame('em_lote', $nota->status);
        $this->assertSame([$this->empresa->id, $nota->lote_id], $iniciado);
        $this->assertSame(1, Nota::daEmpresa($this->empresa)->whereDate('competencia', '2026-12-01')->where('status', 'rascunho')->count(), 'A outra planilha não é emitida.');

        $nota->forceFill(['status' => 'emitida', 'portal' => ['estado' => 'emitida', 'numero_nfse' => '77']])->saveQuietly();
        $tela->call('$refresh')->assertSee('NFS-e emitidas')->assertSee('1 de 1 emitidas')->assertDontSeeHtml('wire:poll.2s')
            ->call('fecharEmissao')->assertDontSeeHtml('abrirEmissao('.$registro->id.')')
            ->call('abrirHistorico', $registro->id)->assertSee('Notas da planilha')->assertSee('NFS-e nº 77')->assertSee('Não gerou nota');
    }

    public function test_emissao_da_planilha_revalida_notas_e_respeita_empresa(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $registro = $this->importarPrimeiro();
        $this->partialMock(\App\Services\Nfse\EmissaoLoteNfse::class, fn ($mock) => $mock->shouldNotReceive('iniciar'));
        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->call('abrirEmissao', $registro->id)->assertHasNoErrors();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $registro->id)->sole();
        $nota->forceFill(['versao' => $nota->versao + 1])->saveQuietly();
        $tela->call('confirmarEmissao')->assertHasErrors('emissao')->assertSee('mudaram desde a confirmação')->assertSet('acompanhamento', []);
        $this->assertSame('rascunho', $nota->fresh()->status);

        $this->expectException(ModelNotFoundException::class);
        app(\App\Services\Nfse\EmissaoImportacaoNfse::class)->preparar($this->outra->id, $registro->id);
    }

    public function test_layout_salvo_exibe_grade_editavel_sem_modificar_configuracao(): void
    {
        $registro = $this->importarPrimeiro();
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('competencia', '2026-12-01')->set('layoutId', $registro->layout_id)
            ->set('arquivo', $this->arquivo())
            ->assertSet('amostra.2.1', '123,45')
            ->call('editarLinha', 2)->set('edicao.1', '180,00')->call('salvarEdicao')
            ->call('conferir')->assertSet('previa.total', '180.00')
            ->call('importar')->assertHasNoErrors();
        $this->assertSame(1, \App\Models\Nfse\LayoutImportacao::daEmpresa($this->empresa)->count());
        $this->assertSame('180.00', Nota::daEmpresa($this->empresa)->whereDate('competencia', '2026-12-01')->sole()->valor);
    }


    public function test_endereco_integral_aparece_separado_e_e_gravado_no_novo_tomador(): void
    {
        \Illuminate\Support\Facades\Cache::forget('nfse:cep:v1:97010000');
        config(['documentos.ia.gemini_api_key' => '', 'documentos.ia.groq_api_key' => '']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['https://viacep.com.br/ws/97010000/json/' => \Illuminate\Support\Facades\Http::response([
            'cep' => '97010-000', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
            'logradouro' => 'Rua das Flores', 'bairro' => 'Centro',
        ])]);
        $csv = "Nome completo;CPF;Endereço completo;Valor pago\nCliente fictício;11144477735;Rua das Flores, 120, apto 21, Centro, Santa Maria – RS, CEP 97010-000;200,00\n";
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('competencia', '2026-11-01')->set('arquivo', $this->arquivo($csv))
            ->assertSet('enderecos.2.cep', '97010000')
            ->assertSet('enderecos.2.codigo_municipio_ibge', '4316907')
            ->assertSet('enderecos.2.numero', '120')
            ->assertSet('enderecos.2.bairro', 'Centro')
            ->assertSee('Município / UF')
            ->assertSee('Rua das Flores')
            ->set('config.cadastrar_tomadores', true)
            ->call('editarLinha', 2)->set('edicaoEndereco.numero', '125')->call('salvarEdicao')
            ->assertSet('enderecos.2.numero', '125')
            ->call('conferir')->assertSet('previa.aptas', 1)->assertSet('previa.total', '200.00')
            ->call('importar')->assertHasNoErrors();
        $t = \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->where('documento', '11144477735')->sole();
        $this->assertSame('97010000', $t->cep);
        $this->assertSame('4316907', $t->codigo_municipio_ibge);
        $this->assertSame('Rua das Flores', $t->logradouro);
        $this->assertSame('125', $t->numero);
        $this->assertSame('Centro', $t->bairro);
        $this->assertSame('apto 21', $t->complemento);
        $this->assertSame('RS', $t->uf);
        $this->assertSame(0, \App\Models\Nfse\Tomador::daEmpresa($this->outra)->where('documento', '11144477735')->count());
        \Illuminate\Support\Facades\Cache::forget('nfse:cep:v1:97010000');
    }

    public function test_endereco_incompleto_permite_cadastro_e_alteracao_invalida_conferencia(): void
    {
        $arquivo = $this->arquivo("Nome;CPF;Endereço completo;Valor\nNovo cliente;11144477735;Rua das Flores, 120;200,00\n");
        $config = array_replace($this->config, [
            'coluna_nome' => 0, 'coluna_tomador' => 1, 'coluna_endereco' => 2, 'coluna_valor' => 3,
            'coluna_servico' => null, 'servico_fixo' => 'S1', 'cadastrar_tomadores' => true,
        ]);
        $svc = app(\App\Services\Nfse\EnderecoImportacaoNfse::class);
        $incompleto = $svc->local('Rua das Flores, 120');
        $p = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $config, [], [2 => $incompleto]);
        $this->assertSame(1, $p['aptas']);
        $this->assertSame(1, $p['novos_tomadores']);
        $this->assertNull($p['linhas'][0]['erro']);
        $this->assertSame('120', $p['linhas'][0]['novo_tomador']['numero']);
        $this->assertArrayNotHasKey('cep', $p['linhas'][0]['novo_tomador']);
        $this->assertSame(1, $this->service->cadastrarTomadores($this->empresa->id, $arquivo, '2026-11-01', null, $config, $p['conferencia'], [], [2 => $incompleto]));
        $tomador = \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->where('documento', '11144477735')->sole();
        $this->assertSame('120', $tomador->numero);
        $this->assertNull($tomador->cep);
        $completo = array_replace($incompleto, ['cep' => '97010000', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS', 'municipio' => 'Santa Maria', 'bairro' => 'Centro', 'origem' => 'ajuste manual']);
        $p = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $config, [], [2 => $completo]);
        $this->assertSame(1, $p['aptas']);
        $this->expectException(ValidationException::class);
        $this->service->importar($this->empresa->id, $arquivo, '2026-11-01', null, $config, 'Cliente', $p['conferencia'], [], [2 => array_replace($completo, ['numero' => '130'])]);
    }

    public function test_grade_e_conferencia_exibem_valor_brasileiro_sem_alterar_decimal(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'nfse-');
        $book = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        try {
            $book->getActiveSheet()->fromArray([
                ['CPF', 'Valor pago'],
                ['529.982.247-25', 934.16],
                ['529.982.247-25', 2000],
            ]);
            (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            $arquivo = UploadedFile::fake()->createWithContent('valores.xlsx', file_get_contents($path));
            \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
                ->set('competencia', '2026-11-01')->set('arquivo', $arquivo)
                ->assertSee('934,16')->assertSee('2.000,00')
                ->call('conferir')->assertSet('previa.total', '2934.16')
                ->assertSet('previa.linhas.0.valor', '934.16')
                ->assertSet('previa.linhas.0.valor_formatado', '934,16')
                ->assertSee('2.934,16');
        } finally {
            $book->disconnectWorksheets();
            unlink($path);
        }
    }

    public function test_cadastra_tomadores_validos_mesmo_com_notas_pendentes(): void
    {
        $arquivo = $this->arquivo("CPF;Valor;Serviço;Nome\n111.444.777-35;inválido;S1;Novo cliente\n11144477735;30,00;S1;Novo cliente\n11222333000181;20,00;inexistente;Outra empresa\n52998224725;40,00;S1;Nome divergente\n00000000000;10,00;S1;Inválido\n");
        $config = array_replace($this->config, ['coluna_nome' => 3, 'cadastrar_tomadores' => false]);
        $p = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $config);
        $this->assertSame(2, $p['novos_tomadores']);
        $this->assertSame(1, $p['tomadores_existentes']);
        $this->assertSame(1, $p['tomadores_pendentes']);
        $this->assertSame(2, $p['aptas']);
        $r = $this->service->importar($this->empresa->id, $arquivo, '2026-11-01', null, $config, 'Cliente', $p['conferencia']);
        $this->assertSame(2, $r->quantidade_gerada);
        $this->assertSame(3, \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->count());
        $this->assertSame(1, \App\Models\Nfse\Tomador::daEmpresa($this->outra)->count());
        $this->assertSame('Tomador fictício', \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->where('documento', '52998224725')->value('nome'));
    }

    public function test_cadastro_antecipado_nao_gera_notas_e_atualiza_previa(): void
    {
        $arquivo = $this->arquivo("CPF;Valor;Serviço;Nome\n11144477735;inválido;S1;Novo cliente\n");
        $config = array_replace($this->config, ['coluna_nome' => 3]);
        $p = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $config);
        $this->assertSame(0, $p['aptas']);
        $this->assertSame(1, $p['novos_tomadores']);
        $this->assertSame(1, $this->service->cadastrarTomadores($this->empresa->id, $arquivo, '2026-11-01', null, $config, $p['conferencia']));
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count());
        $p = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $config);
        $this->assertSame(0, $p['novos_tomadores']);
        $this->assertSame(1, $p['tomadores_existentes']);
        $this->assertSame(0, $this->service->cadastrarTomadores($this->empresa->id, $arquivo, '2026-11-01', null, $config, $p['conferencia']));
    }

    public function test_documento_com_cadastros_conflitantes_nao_e_cadastrado(): void
    {
        $arquivo = $this->arquivo("CPF;Valor;Serviço;Nome\n11144477735;20,00;S1;Nome A\n111.444.777-35;30,00;S1;Nome B\n");
        $config = array_replace($this->config, ['coluna_nome' => 3]);
        $p = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $config);
        $this->assertSame(0, $p['novos_tomadores']);
        $this->assertSame(1, $p['tomadores_pendentes']);
        $this->assertSame(0, $p['aptas']);
        $this->assertSame(0, $this->service->cadastrarTomadores($this->empresa->id, $arquivo, '2026-11-01', null, $config, $p['conferencia']));
    }


    public function test_confirma_planilha_com_tomadores_validos_sem_notas_aptas(): void
    {
        $arquivo = $this->arquivo("CPF;Valor;Serviço;Nome\n11144477735;20,00;inexistente;Novo cliente\n");
        $config = array_replace($this->config, ['coluna_nome' => 3]);
        $p = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $config);
        $this->assertSame(0, $p['aptas']);
        $this->assertSame(1, $p['novos_tomadores']);
        $registro = $this->service->importar($this->empresa->id, $arquivo, '2026-11-01', null, $config, 'Cliente', $p['conferencia']);
        $this->assertSame(0, (int) $registro->quantidade_gerada);
        $this->assertSame(1, (int) $registro->quantidade_pendente);
        $this->assertSame(1, \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->where('documento', '11144477735')->count());
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count());
    }

    public function test_interface_gera_notas_e_cadastra_clientes_numa_unica_confirmacao(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('competencia', '2026-11-01')
            ->set('arquivo', $this->arquivo("Nome completo;CPF;Valor pago\nNovo cliente;11144477735;20,00\nSem documento;;30,00\n"))
            ->assertSet('previa.novos_tomadores', 1)->assertSet('previa.aptas', 1)->assertSet('previa.pendentes', 1)
            ->assertDontSee('Cadastrar todos os tomadores válidos')->assertDontSee('Salvar layout como')
            ->assertSee('Conferência da planilha')->assertSee('Cliente novo, cadastrado ao gerar')->assertDontSee('Conferência para gerar rascunhos')
            ->assertSee('Gerar 1 nota de 11/2026, no total de R$ 20,00? 1 cliente novo será cadastrado. 1 linha com pendência fica salva')
            ->set('filtroGrade', 'pendencias')->assertDontSee('Novo cliente')->assertSee('Sem documento')->assertSet('previa.aptas', 1);
        $this->assertSame(0, \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->where('documento', '11144477735')->count(), 'Nada é cadastrado antes da confirmação.');

        $tela->call('importar')->assertHasNoErrors()->assertSee('Emitir NFS-e da planilha');
        $this->assertSame(1, Nota::daEmpresa($this->empresa)->where('status', 'rascunho')->count());
        $this->assertSame(1, \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->where('documento', '11144477735')->count());
        $this->assertSame('Planilha de serviços', \App\Models\Nfse\LayoutImportacao::daEmpresa($this->empresa)->sole()->nome);
    }

    public function test_upload_aplica_mapeamento_ia_e_preserva_ajustes_se_refazer_falhar(): void
    {
        $mapeamento = \Mockery::mock(\App\Services\Nfse\MapeamentoIaPlanilhaNfse::class);
        $mapeamento->shouldReceive('sugerir')->once()->with((int) $this->empresa->empresa_operadora_id, \Mockery::type('array'), false)
            ->andReturn(['mapa' => ['coluna_nome' => 0, 'coluna_tomador' => 1, 'coluna_valor' => 2], 'origem' => 'ia', 'campos_ia' => ['coluna_nome', 'coluna_tomador', 'coluna_valor']]);
        $mapeamento->shouldReceive('sugerir')->once()->with((int) $this->empresa->empresa_operadora_id, \Mockery::type('array'), true)
            ->andReturn(['mapa' => [], 'origem' => 'ia', 'campos_ia' => []]);
        $this->app->instance(\App\Services\Nfse\MapeamentoIaPlanilhaNfse::class, $mapeamento);
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('arquivo', $this->arquivo("Beneficiário;Identificação;Pagamento\nCliente fictício;52998224725;20,00\n"))
            ->assertSet('origemMapeamento', 'ia')
            ->assertSet('config.coluna_tomador', 1)
            ->assertSet('config.coluna_valor', 2)
            ->assertSee('Sugerir colunas novamente com IA')
            ->call('refazerMapeamentoIa')
            ->assertSet('config.coluna_tomador', 1)
            ->assertSee('As colunas escolhidas foram mantidas')
            ->call('conferir')->assertSet('previa.aptas', 1);
    }

    public function test_layout_selecionado_nao_consulta_ia_para_mapear(): void
    {
        $registro = $this->importarPrimeiro();
        $mapeamento = \Mockery::mock(\App\Services\Nfse\MapeamentoIaPlanilhaNfse::class);
        $mapeamento->shouldNotReceive('sugerir');
        $this->app->instance(\App\Services\Nfse\MapeamentoIaPlanilhaNfse::class, $mapeamento);
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('competencia', '2026-12-01')->set('layoutId', $registro->layout_id)
            ->set('arquivo', $this->arquivo())
            ->assertSet('origemMapeamento', 'layout')
            ->call('conferir')->assertSet('previa.aptas', 1);
    }

    public function test_busca_nacional_reutiliza_endereco_do_mesmo_documento_no_escritorio(): void
    {
        config(['services.geoapify.key' => null]);
        $tomador = \App\Models\Nfse\Tomador::daEmpresa($this->outra)->where('documento', '52998224725')->sole();
        $tomador->update(['logradouro' => 'Rua do Sol', 'bairro' => 'Centro', 'numero' => '120',
            'cep' => '97010000', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([
            'https://viacep.com.br/ws/97010000/json/' => \Illuminate\Support\Facades\Http::response([
                'cep' => '97010-000', 'logradouro' => 'Rua do Sol', 'bairro' => 'Centro', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
            ]),
        ]);
        $r = app(\App\Services\Nfse\EnderecoImportacaoNfse::class)->localizarCeps((int) $this->empresa->empresa_operadora_id,
            [2 => ['logradouro' => 'R. do Sol', 'bairro' => 'Centro', 'numero' => '120']], [2 => '52998224725'])[2];
        $this->assertSame('97010000', $r['seguro']['cep']);
        $this->assertSame('Cadastro do escritório', $r['seguro']['fonte']);
    }

    public function test_completa_localizacao_do_tomador_sem_sobrescrever_dados_existentes(): void
    {
        $tomador = \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->where('documento', '52998224725')->sole();
        $tomador->update(['logradouro' => 'R. do Sol', 'bairro' => 'Centro', 'numero' => '120']);
        \Illuminate\Support\Facades\Cache::forget('nfse:cep:form:v1:97010000');
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake([
            'https://viacep.com.br/ws/97010000/json/' => \Illuminate\Support\Facades\Http::response([
                'cep' => '97010-000', 'logradouro' => 'Rua do Sol', 'bairro' => 'Centro', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
            ]),
        ]);
        $r = app(PreparacaoNfse::class)->completarLocalizacaoTomador($this->empresa->id, $tomador->id, [
            'cep' => '97010000', 'logradouro' => 'Rua do Sol', 'bairro' => 'Centro', 'numero' => '120', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS',
        ]);
        $this->assertSame('97010000', $r->cep);
        $this->assertSame('4316907', $r->codigo_municipio_ibge);
        $this->assertSame('R. do Sol', $r->logradouro);
        $this->assertSame('Tomador fictício', $r->nome);
        \Illuminate\Support\Facades\Cache::forget('nfse:cep:form:v1:97010000');
    }

    public function test_reprocessa_somente_pendencias_e_preserva_nota_alterada_ou_descartada(): void
    {
        $registro = $this->importarPrimeiro();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $registro->id)->sole();
        $nota->update(['valor' => '999.00', 'descricao' => 'Alterada', 'status' => 'descartada']);
        $arquivo = $this->service->arquivoHistorico($this->empresa->id, $registro->id);
        $ajustes = [3 => [0 => '52998224725']];
        $p = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', $registro->layout_id, [], $ajustes, [], $registro->id);
        $this->assertSame(1, $p['ja_geradas']);
        $this->assertSame(1, $p['aptas']);
        $this->assertSame([3], array_column($p['linhas'], 'linha'));
        $r = $this->service->reprocessar($this->empresa->id, $registro->id, '2026-11-01', $p['conferencia'], $ajustes);
        $this->assertSame($registro->id, $r->id);
        $this->assertSame(2, $r->quantidade_gerada);
        $this->assertSame(0, $r->quantidade_pendente);
        $this->assertSame('999.00', $nota->fresh()->valor);
        $this->assertSame('descartada', $nota->fresh()->status);
        $this->assertSame(2, Nota::daEmpresa($this->empresa)->where('importacao_id', $registro->id)->count());
        $nova = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', $registro->layout_id, [], [], [], $registro->id);
        $this->assertSame(0, $nova['aptas']);
        $this->assertSame(2, $nova['ja_geradas']);
        $this->expectException(ValidationException::class);
        $this->service->reprocessar($this->empresa->id, $registro->id, '2026-11-01', $p['conferencia'], $ajustes);
    }

    public function test_revisar_planilha_com_nota_gerada_salva_so_endereco_e_bloqueia_importacao(): void
    {
        \Illuminate\Support\Facades\Cache::forget('nfse:cep:v1:97010000');
        config(['documentos.ia.gemini_api_key' => '', 'documentos.ia.groq_api_key' => '']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['https://viacep.com.br/ws/97010000/json/' => \Illuminate\Support\Facades\Http::response([
            'cep' => '97010-000', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
            'logradouro' => 'Rua das Flores', 'bairro' => 'Centro',
        ])]);
        $arquivo = $this->arquivo("CPF;Valor;Serviço;Endereço completo com CEP / situação\n52998224725;123,45;S1;Rua das Flores, 120 - SANTA MARIA/RS - CEP 97010000\n");
        // Simula layout histórico em que a coluna de endereço não foi reconhecida.
        $config = array_replace($this->config, ['coluna_endereco' => null]);
        $previa = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $config);
        $registro = $this->service->importar($this->empresa->id, $arquivo, '2026-11-01', null, $config, 'Cliente', $previa['conferencia']);
        $this->assertSame(0, (int) $registro->quantidade_pendente);
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $registro->id)->sole();
        $antes = $nota->getRawOriginal();
        $relatorio = $registro->relatorio;
        $tomador = \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->findOrFail($nota->tomador_id);
        $this->assertTrue($tomador->enderecoIncompleto());
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->call('revisarPlanilha', $registro->id)->assertSet('revisaoCadastral', true)
            ->assertSet('linhasProtegidas', [2])->assertSee('Nota já gerada')
            ->assertSet('config.coluna_endereco', 3)
            ->assertSet('enderecosOriginais.2', 'Rua das Flores, 120 - SANTA MARIA/RS - CEP 97010000')
            ->assertSet('enderecos.2.cep', '97010000')
            ->assertSee('Endereço original da planilha')->assertSee('Rua das Flores')
            ->assertDontSeeHtml('wire:click="importar"');
        $tela->call('salvarEnderecosRevisao')->assertHasNoErrors();
        $this->assertSame('97010000', $tomador->fresh()->cep);
        $this->assertSame('120', $tomador->fresh()->numero);
        $this->assertSame('Centro', $tomador->fresh()->bairro);
        $this->assertSame($antes, $nota->fresh()->getRawOriginal());
        $this->assertSame($this->normalizarObjetoJson($relatorio), $this->normalizarObjetoJson($registro->fresh()->relatorio));
        $this->assertSame(1, Nota::daEmpresa($this->empresa)->count());
        $tela->call('importar')->assertStatus(422);
        $this->assertSame(1, Nota::daEmpresa($this->empresa)->count());
    }

    public function test_coluna_mista_de_endereco_preserva_observacao_sem_interpreta_la(): void
    {
        $arquivo = $this->arquivo("CPF;Valor;Serviço;Endereço completo com CEP / situação\n52998224725;123,45;S1;Cliente já consta no emissor: só CPF, nome e valor.\n");
        $config = array_replace($this->config, ['coluna_endereco' => null]);
        $previa = $this->service->previa($this->empresa->id, $arquivo, '2026-11-01', null, $config);
        $registro = $this->service->importar($this->empresa->id, $arquivo, '2026-11-01', null, $config, 'Cliente', $previa['conferencia']);
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->call('revisarPlanilha', $registro->id)->assertSet('config.coluna_endereco', 3)
            ->assertSet('enderecos', [])->assertSee('Cliente já consta no emissor');
        $this->assertSame(1, Nota::daEmpresa($this->empresa)->count());
    }

    public function test_revisao_individual_salva_endereco_e_bloqueia_conferencia_fiscal(): void
    {
        $registro = $this->importarPrimeiro();
        $nota = Nota::daEmpresa($this->empresa)->where('importacao_id', $registro->id)->sole();
        $antes = $nota->getRawOriginal();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->call('revisarPlanilha', $registro->id)->assertSee('Nota já gerada')
            ->call('editarLinha', 2);
        \Illuminate\Support\Facades\Cache::forget('nfse:cep:v1:97010000');
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake(['https://viacep.com.br/ws/97010000/json/' => \Illuminate\Support\Facades\Http::response([
            'cep' => '97010-000', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
            'logradouro' => 'Rua das Flores', 'bairro' => 'Centro',
        ])]);
        $tela->set('edicao.0', '11144477735')
            ->set('edicaoEndereco.cep', '97010000')
            ->set('edicaoEndereco.logradouro', 'Rua das Flores')
            ->set('edicaoEndereco.numero', '120')
            ->set('edicaoEndereco.bairro', 'Bairro incorreto')
            ->set('edicaoEndereco.codigo_municipio_ibge', '4316907')
            ->set('edicaoEndereco.uf', 'RS')
            ->call('salvarEnderecoRevisao')->assertHasErrors('endereco.cep')
            ->assertSet('linhaEdicao', 2)
            ->assertSet('edicaoEndereco.logradouro', 'Rua das Flores')
            ->assertSet('edicaoEndereco.numero', '120')
            ->assertSet('edicaoEndereco.bairro', 'Bairro incorreto')
            ->assertSet('edicaoEndereco.cep', '97010000')
            ->call('fecharEdicao')->assertHasNoErrors()
            ->assertSet('linhaEdicao', null)->assertSet('edicaoEndereco', [])
            ->assertSet('revisaoCadastral', true)->assertSet('reprocessamentoId', $registro->id)
            ->call('editarLinha', 2)->assertHasNoErrors()
            ->set('edicao.0', '11144477735')
            ->set('edicaoEndereco.cep', '97010000')
            ->set('edicaoEndereco.logradouro', 'Rua das Flores')
            ->set('edicaoEndereco.numero', '120')
            ->set('edicaoEndereco.bairro', 'Centro')
            ->set('edicaoEndereco.codigo_municipio_ibge', '4316907')
            ->set('edicaoEndereco.uf', 'RS')
            ->call('salvarEnderecoRevisao')->assertHasNoErrors()
            ->assertSet('linhaEdicao', null);
        $tomador = \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->findOrFail($nota->tomador_id);
        $this->assertSame('52998224725', $tomador->documento);
        $this->assertSame('97010000', $tomador->cep);
        $this->assertSame($antes, $nota->fresh()->getRawOriginal());
        $this->assertSame(1, Nota::daEmpresa($this->empresa)->count());
        $tela->call('conferir')->assertStatus(422);
    }

    public function test_reprocessamento_pelo_historico_abre_somente_linhas_pendentes(): void
    {
        $registro = $this->importarPrimeiro();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->call('reprocessarPendencias', $registro->id)
            ->assertSet('reprocessamentoId', $registro->id)->assertSet('linhasProtegidas', [2])
            ->call('conferir')->assertSet('previa.ja_geradas', 1)->assertSet('previa.pendentes', 1)
            ->assertSee('Reprocessar pendências da importação');
        $this->assertSame(1, Nota::daEmpresa($this->empresa)->count());
    }

    public function test_reprocessamento_nao_acessa_arquivo_de_outra_empresa(): void
    {
        $registro = $this->importarPrimeiro();
        $this->expectException(ModelNotFoundException::class);
        $this->service->arquivoHistorico($this->outra->id, $registro->id);
    }

    public function test_salvar_confirma_endereco_e_completa_cadastro_do_cliente_existente(): void
    {
        config(['documentos.ia.gemini_api_key' => '', 'documentos.ia.groq_api_key' => '']);
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Illuminate\Support\Facades\Cache::forget('nfse:cep:v1:97010000');
        \Illuminate\Support\Facades\Cache::forget('nfse:cep:form:v1:97010000');
        \Illuminate\Support\Facades\Http::fake([
            'https://viacep.com.br/ws/97010000/json/' => \Illuminate\Support\Facades\Http::response([
                'cep' => '97010-000', 'logradouro' => 'Rua das Flores', 'bairro' => 'Centro', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907',
            ]),
            '*' => \Illuminate\Support\Facades\Http::response([], 404),
        ]);
        $tomador = \App\Models\Nfse\Tomador::daEmpresa($this->empresa)->where('documento', '52998224725')->sole();
        $this->assertTrue($tomador->enderecoIncompleto());
        $editor = \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('competencia', '2026-11-01')
            ->set('arquivo', $this->arquivo("CPF;Valor;Serviço\n52998224725;123,45;S1\n"))
            ->call('editarLinha', 2)
            ->assertDontSee('Conferi o CEP')->assertDontSee('Completar endereço no cadastro do tomador')
            ->set('edicaoEndereco.cep', '97010000')
            ->set('edicaoEndereco.codigo_municipio_ibge', '4316907')
            ->set('edicaoEndereco.uf', 'RS')
            ->set('edicaoEndereco.logradouro', 'Rua das Flores')
            ->set('edicaoEndereco.bairro', 'Bairro incorreto')
            ->set('edicaoEndereco.numero', '120')
            // O CEP não confirma o bairro: a linha é salva, mas o cadastro não muda e o editor continua aberto.
            ->call('salvarEdicao')->assertHasErrors('endereco.cep')->assertSee('Os ajustes da linha foram salvos')
            ->assertSet('linhaEdicao', 2)->assertSet('enderecos.2.bairro', 'Bairro incorreto');
        $this->assertNull($tomador->fresh()->cep);

        // Salvar é a confirmação: sem caixa de seleção e sem botão separado para o cadastro.
        $editor->set('edicaoEndereco.bairro', 'Centro')->call('salvarEdicao')->assertHasNoErrors()
            ->assertSet('linhaEdicao', null)
            ->assertSet('enderecos.2.cep', '97010000')
            ->assertSet('enderecos.2.aviso', '')
            ->assertSet('enderecos.2.origem', 'ajuste manual')
            ->assertSet('enderecosProcessados.2', true)
            ->assertSee('foi completado no cadastro');
        $tomador->refresh();
        $this->assertSame(['97010000', 'Rua das Flores', 'Centro', '120', '4316907', 'RS'],
            [$tomador->cep, $tomador->logradouro, $tomador->bairro, $tomador->numero, $tomador->codigo_municipio_ibge, $tomador->uf]);

        // Com o cadastro completo, um endereço diferente na linha não sobrescreve o cliente.
        $editor->call('editarLinha', 2)->set('edicaoEndereco.numero', '999')->call('salvarEdicao')->assertHasNoErrors()
            ->assertSet('enderecos.2.numero', '999');
        $this->assertSame('120', $tomador->fresh()->numero);
    }

    public function test_planilha_com_as_mesmas_colunas_reaproveita_a_importacao_anterior(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $registro = $this->importarPrimeiro();
        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('competencia', '2026-12-01')->set('arquivo', $this->arquivo())
            ->assertHasNoErrors()->assertSet('layoutId', $registro->layout_id)->assertSet('origemMapeamento', 'layout')
            ->assertSee('Mesmas colunas da planilha "Cliente" importada antes.', false)->assertSee('Alterar colunas');
        $this->assertNotEmpty($tela->get('previa'), 'A conferência roda sozinha com as colunas reaproveitadas.');

        // Alterar as colunas desvincula a importação anterior; a confirmação grava uma nova versão.
        $tela->call('abrirMapeamento')->assertSet('layoutId', null)->assertSet('mapeamentoAberto', true)
            ->assertSee('Escolha as colunas que faltam para continuar.')->assertSee('Selecione a coluna do nome');

        // Um cabeçalho diferente não reaproveita nada.
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('arquivo', $this->arquivo("Documento;Total;Serviço\n52998224725;10,00;S1\n"))
            ->assertSet('layoutId', null)->assertDontSee('Mesmas colunas da planilha');
    }

    public function test_busca_de_enderecos_em_notas_emitidas_comeca_sozinha_com_fila_ativa(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        config(['queue.default' => 'database']);
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $csv = "Nome;CPF;Valor;Serviço\nTomador fictício;52998224725;10,00;S1\nNovo cliente;11144477735;30,00;S1\n";
        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('arquivo', $this->arquivo($csv))
            ->assertSet('buscaNfseAutomatica', true)->assertSet('modalEnderecosAberto', true)
            ->assertSee('Procurando endereços em notas emitidas')
            ->assertDontSee('A procura não começou sozinha');
        \Illuminate\Support\Facades\Bus::assertBatchCount(1);
        \Illuminate\Support\Facades\Bus::assertBatched(fn ($batch) => count($batch->jobs) === 2);

        // Novas atualizações da tela não repetem a procura para a mesma leitura.
        $tela->call('fecharModalEnderecos')->call('$refresh');
        \Illuminate\Support\Facades\Bus::assertBatchCount(1);
    }

    public function test_sem_fila_de_processamento_a_busca_de_enderecos_fica_manual(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('arquivo', $this->arquivo("Nome;CPF;Valor;Serviço\nTomador fictício;52998224725;10,00;S1\n"))
            ->assertSet('buscaNfseAutomatica', false)->assertSet('modalEnderecosAberto', false)
            ->assertSee('A procura não começou sozinha porque a fila de processamento está parada.')
            ->assertSee('Procurar endereços');
        \Illuminate\Support\Facades\Bus::assertNothingBatched();
    }

    public function test_editor_altera_a_descricao_da_nota_so_na_linha(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('competencia', '2026-11-01')
            ->set('arquivo', $this->arquivo("Nome;CPF;Valor;Serviço\nCliente um;52998224725;10,00;S1\nCliente dois;11144477735;20,00;S1\n"))
            // Sem coluna de descrição, o editor começa com a descrição padrão do serviço.
            ->call('editarLinha', 2)->assertSet('edicaoDescricao', 'Mensalidade')->assertSee('Descrição do serviço na nota')
            ->set('edicaoDescricao', str_repeat('x', 2001))->call('salvarEdicao')->assertHasErrors('edicaoDescricao')->assertSet('linhaEdicao', 2)
            ->set('edicaoDescricao', '  Consultoria extra de novembro  ')->call('salvarEdicao')->assertHasNoErrors()
            ->assertSet('linhaEdicao', null)->assertSet('ajustes.2.descricao', 'Consultoria extra de novembro')
            ->assertSee('Consultoria extra de novembro');
        $linhas = collect($tela->get('previa')['linhas'])->keyBy('linha');
        $this->assertSame('Consultoria extra de novembro', $linhas[2]['descricao']);
        $this->assertSame('Mensalidade', $linhas[3]['descricao'], 'As outras linhas mantêm a descrição padrão.');

        // Em branco volta ao padrão; salvar sem mudar o padrão não cria ajuste.
        $tela->call('editarLinha', 2)->assertSet('edicaoDescricao', 'Consultoria extra de novembro')
            ->set('edicaoDescricao', '')->call('salvarEdicao')->assertHasNoErrors();
        $this->assertArrayNotHasKey(2, $tela->get('ajustes'));
        $tela->call('editarLinha', 2)->assertSet('edicaoDescricao', 'Mensalidade')->call('salvarEdicao');
        $this->assertArrayNotHasKey(2, $tela->get('ajustes'));

        $tela->call('editarLinha', 3)->set('edicaoDescricao', 'Serviço avulso')->call('salvarEdicao')->assertHasNoErrors()
            ->call('importar')->assertHasNoErrors();
        $importacao = \App\Models\Nfse\Importacao::daEmpresa($this->empresa)->latest('id')->firstOrFail();
        $notas = Nota::daEmpresa($this->empresa)->where('importacao_id', $importacao->id)->get()->keyBy('linha_importacao');
        $this->assertSame('Mensalidade', $notas[2]->descricao);
        $this->assertSame('Serviço avulso', $notas[3]->descricao);
        $relatorio = collect($importacao->relatorio)->keyBy('linha');
        $this->assertSame('Serviço avulso', $relatorio[3]['ajustes']['descricao']['ajustado'], 'O ajuste fica no histórico da importação.');

        // Reabrir a importação recupera o ajuste de descrição sem confundi-lo com a primeira coluna.
        $dados = $this->service->dadosReprocessamento($this->empresa->id, $importacao->id, true);
        $this->assertSame(['descricao' => 'Serviço avulso'], $dados['ajustes'][3] ?? null);
    }

    public function test_editor_altera_a_coluna_de_descricao_da_planilha(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('competencia', '2026-11-01')
            ->set('arquivo', $this->arquivo("Nome;CPF;Valor;Serviço;Descrição\nCliente um;52998224725;10,00;S1;Texto da planilha\n"))
            ->set('config.coluna_descricao', 4)
            ->call('editarLinha', 2)->assertSet('edicaoDescricao', 'Texto da planilha')
            ->set('edicaoDescricao', 'Texto corrigido')->call('salvarEdicao')->assertHasNoErrors()
            ->assertSet('ajustes.2.4', 'Texto corrigido');
        $this->assertArrayNotHasKey('descricao', $tela->get('ajustes')[2]);
        $this->assertSame('Texto corrigido', collect($tela->get('previa')['linhas'])->firstWhere('linha', 2)['descricao']);
    }

    /** PDF com a leitura da IA simulada; $texto é o que o PDF traz escrito. */
    private function pdf(array $itens, string $texto, string $total = ''): UploadedFile
    {
        app(\App\Services\Plataforma\CredenciaisPlataforma::class)->definir(\App\Services\Plataforma\CredenciaisPlataforma::IA_CLAUDE, 'chave-teste', null);
        $this->mock(\App\Services\Documentos\ExtratorTextoPdfService::class, fn ($m) => $m->shouldReceive('extrair')->andReturn($texto));
        $vazio = array_fill_keys(['cep', 'logradouro', 'numero', 'complemento', 'bairro', 'cidade', 'uf'], '');
        $itens = array_map(fn ($i) => ['nome' => $i[0], 'outro_nome' => '', 'documento' => $i[1], 'valor' => $i[2], 'endereco' => $vazio], $itens);
        \Illuminate\Support\Facades\Http::fake(['api.anthropic.com/*' => \Illuminate\Support\Facades\Http::response(['stop_reason' => 'end_turn',
            'content' => [['type' => 'text', 'text' => json_encode(['lista' => $itens !== [], 'itens' => $itens, 'total' => $total])]]])]);

        return UploadedFile::fake()->createWithContent('lista.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Page >>\nendobj\n%%EOF\n".md5($texto));
    }

    private function consultasIa(): int
    {
        return \Illuminate\Support\Facades\Http::recorded(fn ($r) => str_contains($r->url(), 'api.anthropic.com'))->count();
    }

    public function test_pdf_segue_o_mesmo_caminho_da_planilha_com_uma_so_leitura(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $pdf = $this->pdf([['Tomador fictício', '529.982.247-25', 'R$ 1.500,00'], ['Novo cliente', '111.444.777-35', 'R$ 250,00']],
            "Tomador fictício 529.982.247-25 R$ 1.500,00\nNovo cliente 111.444.777-35 R$ 250,00\nTotal R$ 1.750,00", 'R$ 1.750,00');
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('competencia', '2026-11-01')->set('arquivo', $pdf)
            ->assertHasNoErrors()->assertSet('colunas', ['Nome', 'CPF/CNPJ', 'Valor'])->assertSet('avisoMapeamento', '')
            ->assertSet('previa.aptas', 2)->assertSet('previa.total', '1750.00')
            ->call('importar')->assertHasNoErrors();
        $this->assertSame(['1500.00', '250.00'], Nota::daEmpresa($this->empresa)->orderBy('id')->get()->map(fn ($n) => (string) $n->valor)->all());
        $this->assertSame(1, $this->consultasIa(), 'Conferir e gravar usam a mesma leitura.');

        $importacao = \App\Models\Nfse\Importacao::daEmpresa($this->empresa)->sole();
        $guardada = Storage::disk('local')->get($importacao->storage_path.'.leitura');
        $this->assertStringNotContainsString('52998224725', $guardada, 'A leitura guardada fica cifrada.');
        \Illuminate\Support\Facades\Cache::flush();
        $arquivo = $this->service->arquivoHistorico($this->empresa->id, $importacao->id);
        $r = $this->service->ler($this->empresa->id, $arquivo, \App\Models\Nfse\LayoutImportacao::daEmpresa($this->empresa)->sole()->configuracao);
        $this->assertCount(2, $r['linhas']);
        $this->assertSame(1, $this->consultasIa(), 'O histórico não paga nova leitura.');

        $this->service->excluir($this->empresa->id, $importacao->id);
        Storage::disk('local')->assertMissing($importacao->storage_path.'.leitura');
    }

    public function test_pdf_com_valor_que_nao_confere_fica_pendente_e_avisa(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $pdf = $this->pdf([['Tomador fictício', '529.982.247-25', 'R$ 1.500,00'], ['Novo cliente', '111.444.777-35', 'R$ 999,00']],
            "Tomador fictício 529.982.247-25 R$ 1.500,00\nNovo cliente 111.444.777-35 R$ 250,00", 'R$ 1.750,00');
        \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('arquivo', $pdf)->assertSet('previa.aptas', 1)->assertSet('previa.pendentes', 1)
            ->assertSee('Pode faltar alguma linha.')->assertSee('ela está sem valor para você informar');
    }

    public function test_pdf_que_nao_e_lista_ou_sem_ia_informa_o_motivo(): void
    {
        $tela = fn ($pdf) => \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])->set('arquivo', $pdf);
        $tela($this->pdf([], 'Contrato'))->assertSee('Não encontrei neste PDF uma lista')->assertDontSee('Informe em qual linha está o cabeçalho');
        $pdf = $this->pdf([], 'Outro contrato');
        $this->mock(\App\Services\Plataforma\CredenciaisPlataforma::class, fn ($m) => $m->shouldReceive('chaveIa')->andReturn(''));
        $tela($pdf)->assertSee('A leitura de PDF usa a IA, que não está configurada');
    }

    public function test_leitura_de_pdf_nao_e_compartilhada_entre_empresas(): void
    {
        $pdf = $this->pdf([['Tomador fictício', '529.982.247-25', 'R$ 10,00']], 'Tomador fictício 529.982.247-25 R$ 10,00');
        $this->service->detectar($this->empresa->id, $pdf);
        $this->service->detectar($this->empresa->id, $pdf);
        $this->assertSame(1, $this->consultasIa());
        $this->service->detectar($this->outra->id, $pdf);
        $this->assertSame(2, $this->consultasIa());
    }
}
