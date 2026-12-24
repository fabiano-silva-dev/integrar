<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\PerfilTributario;
use App\Models\Nfse\Tomador;
use App\Models\User;
use App\Services\Nfse\CatalogoIndicadoresNfse;
use App\Services\Nfse\ConferenciaNfse;
use App\Services\Nfse\EmissaoApiNfse;
use App\Services\Nfse\EmissaoLoteNfse;
use App\Services\Nfse\ExigenciaEnderecoTomadorNfse;
use App\Services\Nfse\PortalWebNfseRunner;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\ValidacaoPortalNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Regra central do endereço do tomador (docs/INVESTIGACAO_ENDERECO_TOMADOR_NFSE.md). */
class NfseExigenciaEnderecoTomadorTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;

    private ExigenciaEnderecoTomadorNfse $regra;

    protected function setUp(): void
    {
        parent::setUp();
        $op = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $op->id, 'ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $op->id, 'role' => 'admin', 'ativo' => true]));
        app(PreparacaoNfse::class)->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true]);
        $this->regra = app(ExigenciaEnderecoTomadorNfse::class);
        $this->travelTo(\Illuminate\Support\Carbon::parse('2026-12-24 10:00'));
    }

    private function catalogo(string $versao, string $liberadoEm, string $linhas): object
    {
        $csv = implode(';', CatalogoIndicadoresNfse::CABECALHO)."\n".$linhas;

        return app(CatalogoIndicadoresNfse::class)->importar($csv, $versao, '2026-01-01', $liberadoEm, hash('sha256', $csv));
    }

    private function perfil(Empresa $empresa, ?int $servicoId, array $dados, ?int $catalogoId = null): void
    {
        $perfil = new PerfilTributario(['escopo' => $servicoId === null ? 'empresa' : 'servico:'.$servicoId, 'servico_id' => $servicoId,
            'vigencia' => '2026-01-01', 'dados' => $dados, 'usuario_id' => auth()->id()]);
        $perfil->empresa_id = $empresa->id;
        $perfil->empresa_operadora_id = $empresa->empresa_operadora_id;
        $perfil->indop_catalogo_id = $catalogoId;
        $perfil->save();
    }

    public function test_tabela_de_decisao_do_endereco(): void
    {
        $csv = (string) file_get_contents(resource_path('nfse/catalogos/indop-anexo-c-v1.01-20260122.csv'));
        app(CatalogoIndicadoresNfse::class)->importar($csv, 'Anexo C v1.01', '2026-01-22', '2026-01-22', hash('sha256', $csv));
        $avaliar = fn (array $t, string $codigo = '171901') => $this->regra->avaliar($t, $codigo, '2026-12-24');
        $semIbs = ['iss_retido' => '0', 'ibscbs' => '0'];

        $this->assertSame(['exigencia' => 'dispensavel', 'motivos' => []], $avaliar($semIbs));
        $this->assertSame(['exigencia' => 'dispensavel', 'motivos' => []], $avaliar($semIbs, '040101'), 'Saúde: ISS no estabelecimento do prestador.');
        $this->assertSame(['iss_retido'], $avaliar(['iss_retido' => '2', 'ibscbs' => '0'])['motivos'], 'E0237/E0241.');
        $this->assertSame(['iss_retido'], $avaliar(['iss_retido' => '3', 'ibscbs' => '0'])['motivos']);
        $this->assertSame(['incidencia_tomador'], $avaliar($semIbs, '17.05.01')['motivos'], 'E1321.');
        $this->assertSame(['obrigatorio', ['ibscbs_local_adquirente']], array_values($avaliar(['iss_retido' => '0', 'ibscbs' => '1', 'ind_op' => '100301'])), 'E0239.');
        $this->assertSame(['ibscbs_local_destinatario'], $avaliar(['iss_retido' => '0', 'ibscbs' => '1', 'ind_op' => '100302'])['motivos'], 'E0243 com indDest=0.');
        $this->assertSame('dispensavel', $avaliar(['iss_retido' => '0', 'ibscbs' => '1', 'ind_op' => '030101'])['exigencia'], 'Estabelecimento do fornecedor.');
        $this->assertSame('dispensavel', $avaliar(['iss_retido' => '0', 'ibscbs' => '1', 'ind_op' => '030104'])['exigencia'], 'Endereço diverso do adquirente.');
        $this->assertSame('obrigatorio', $avaliar(['iss_retido' => '0', 'ibscbs' => '1', 'ind_op' => '030102'])['exigencia'], 'No Anexo C v1.01, 030102 é o endereço do adquirente.');

        // Sem base segura não presume a dispensa (E-2); uma causa obrigatória prevalece.
        $this->assertSame(['indeterminado', ['sem_perfil']], array_values($avaliar([])));
        $this->assertSame(['indeterminado', ['sem_perfil']], array_values($avaliar(['iss_retido' => '', 'ibscbs' => ''])), 'Campo vazio do formulário não é retenção.');
        $this->assertSame(['sem_codigo_tributacao'], $avaliar($semIbs, '')['motivos']);
        $this->assertSame(['cindop_desconhecido'], $avaliar(['iss_retido' => '0', 'ibscbs' => '1', 'ind_op' => '999999'])['motivos']);
        $this->assertSame(['cindop_desconhecido'], $avaliar(['iss_retido' => '0', 'ibscbs' => '1'])['motivos']);
        $this->assertSame(['obrigatorio', ['iss_retido']], array_values($avaliar(['iss_retido' => '2'])));
        $this->assertSame(['CEP', 'município'], ExigenciaEnderecoTomadorNfse::faltantes(['logradouro' => 'Rua A', 'numero' => '1', 'bairro' => 'Centro', 'uf' => 'RS', 'cep' => '9701']));
    }

    public function test_vale_a_versao_do_catalogo_vinculada_ao_perfil(): void
    {
        $antiga = $this->catalogo('Versão A', '2026-01-01', "010001;Operação | Característica | Endereço do adquirente | Instrução;Art. 11;;\n");
        $this->catalogo('Versão B', '2026-06-01', "010001;Operação | Característica | Estabelecimento do fornecedor | Instrução;Art. 11;;\n");
        $linhaAntiga = (int) \Illuminate\Support\Facades\DB::table('nfse_indop_codigos')->where('versao_id', $antiga->id)->value('id');
        $tributacao = ['iss_retido' => '0', 'ibscbs' => '1', 'ind_op' => '010001'];

        $this->assertSame('dispensavel', $this->regra->avaliar($tributacao, '171901', '2026-12-24')['exigencia'], 'Sem vínculo: versão liberada.');
        $this->assertSame('obrigatorio', $this->regra->avaliar($tributacao + ['indop_catalogo_id' => $linhaAntiga], '171901', '2026-12-24')['exigencia']);
        $this->assertSame('indeterminado', $this->regra->avaliar(['ind_op' => '010002'] + $tributacao, '171901', '2026-12-24')['exigencia']);
    }

    public function test_perfil_do_servico_decide_sem_misturar_empresas(): void
    {
        $preparo = app(PreparacaoNfse::class);
        $servico = $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'S1', 'nome' => 'Assessoria', 'descricao' => 'Assessoria', 'codigo_tributacao_nacional' => '171901', 'ativo' => true]);
        $this->assertSame(['sem_perfil'], $this->regra->doServico($this->empresa, $servico->id, '2026-12-24')['motivos']);

        $this->perfil($this->empresa, null, ['regime' => 'normal', 'regime_especial' => 'nao']);
        $this->perfil($this->empresa, $servico->id, ['regime' => 'normal', 'regime_especial' => 'nao', 'iss_retido' => 'nao', 'ibscbs' => 'dispensado']);
        $this->assertSame('dispensavel', $this->regra->doServico($this->empresa, $servico->id, '2026-12-24')['exigencia']);
        $this->assertSame('indeterminado', $this->regra->doServico($this->empresa, $servico->id, '2025-12-24')['exigencia'], 'Antes da vigência do perfil.');

        // Mesmo id de serviço visto por outra empresa, até de outro escritório: nada do perfil alheio é usado.
        $outra = Empresa::factory()->create(['empresa_operadora_id' => EmpresasOperadora::factory()->create(['ativo' => true])->id, 'ativo' => true]);
        $this->assertSame(['sem_perfil', 'sem_codigo_tributacao'], $this->regra->doServico($outra, $servico->id, '2026-12-24')['motivos']);
    }

    public function test_lote_so_bloqueia_endereco_incompleto_quando_exigido(): void
    {
        Queue::fake();
        $this->mock(ValidacaoPortalNfse::class)->shouldReceive('entradaParaNota')->andReturn(['fixture' => true]);
        $this->mock(PortalWebNfseRunner::class)->shouldNotReceive('executarNota');
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $preparo = app(PreparacaoNfse::class);
        $tomador = $preparo->salvarTomador($this->empresa->id, null, ['documento' => '52998224725', 'nome' => 'Cliente sem endereço', 'ativo' => true]);
        $servico = $preparo->salvarServico($this->empresa->id, null, ['codigo' => '1', 'nome' => 'Assessoria', 'descricao' => 'Assessoria', 'codigo_tributacao_nacional' => '171901', 'ativo' => true]);
        $nota = fn (string $retido) => $preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), [
            'tomador_id' => $tomador->id, 'servico_id' => $servico->id, 'competencia' => '2026-12-20', 'descricao' => 'Assessoria', 'valor' => '10.00',
            'tributacao' => ['municipio_prestacao' => '4308003', 'ibscbs' => '0', 'iss_retido' => $retido, 'regime_especial' => '0',
                'percentual_federal' => '1.00', 'percentual_estadual' => '0.00', 'percentual_municipal' => '2.00']]);
        $dispensavel = $nota('0');
        $retida = $nota('2');
        $lote = app(ConferenciaNfse::class)->prepararLote($this->empresa->id, '2026-12', [$dispensavel->id => $dispensavel->versao, $retida->id => $retida->versao], 'Duas notas de teste para o mesmo cliente.');
        app(EmissaoLoteNfse::class)->iniciar($this->empresa->id, $lote->id);

        $itens = $lote->fresh()->emissao['itens'];
        $this->assertNotSame('ENDERECO_INCOMPLETO', $itens[$dispensavel->id]['codigo'] ?? null, 'Endereço dispensável não bloqueia.');
        $this->assertSame('ENDERECO_INCOMPLETO', $itens[$retida->id]['codigo']);
        $this->assertStringContainsString('ISS retido pelo tomador', $itens[$retida->id]['mensagem']);
    }

    public function test_dps_nunca_leva_endereco_parcial(): void
    {
        $preparo = app(PreparacaoNfse::class);
        $tomador = $preparo->salvarTomador($this->empresa->id, null, ['documento' => '52998224725', 'nome' => 'Cliente', 'ativo' => true, 'cep' => '97010000', 'uf' => 'RS']);
        $servico = $preparo->salvarServico($this->empresa->id, null, ['codigo' => '1', 'nome' => 'Assessoria', 'descricao' => 'Assessoria', 'codigo_tributacao_nacional' => '171901', 'ativo' => true]);
        $nota = $preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), ['tomador_id' => $tomador->id, 'servico_id' => $servico->id,
            'competencia' => '2026-12-20', 'descricao' => 'Assessoria', 'valor' => '10.00',
            'tributacao' => ['municipio_prestacao' => '4308003', 'ibscbs' => '0', 'iss_retido' => '0', 'regime_especial' => '0',
                'percentual_federal' => '1.00', 'percentual_estadual' => '0.00', 'percentual_municipal' => '2.00']]);
        $fiscal = new \ReflectionMethod(EmissaoApiNfse::class, 'fiscal');

        $this->assertSame([], $fiscal->invoke(app(EmissaoApiNfse::class), $this->empresa, $nota)['endereco_tomador'], 'CEP e UF sozinhos não formam endereço.');

        Tomador::daEmpresa($this->empresa)->whereKey($tomador->id)->update(['logradouro' => 'Rua A', 'numero' => '1', 'bairro' => 'Centro', 'codigo_municipio_ibge' => '4316907']);
        $nota->update(['snapshot' => array_replace_recursive($nota->snapshot, ['tomador' => ['logradouro' => 'Rua A', 'numero' => '1', 'bairro' => 'Centro', 'codigo_municipio_ibge' => '4316907']])]);
        $this->assertSame(['municipio' => '4316907', 'cep' => '97010000', 'logradouro' => 'Rua A', 'numero' => '1', 'bairro' => 'Centro'],
            $fiscal->invoke(app(EmissaoApiNfse::class), $this->empresa, $nota->fresh())['endereco_tomador']);
    }

    public function test_central_diz_se_o_endereco_incompleto_impede_a_emissao(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarTomador($this->empresa->id, null, ['documento' => '52998224725', 'nome' => 'Cliente sem endereço', 'ativo' => true]);
        $consulta = $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'C1', 'nome' => 'Consulta', 'descricao' => 'Consulta', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);
        $this->perfil($this->empresa, null, ['regime' => 'normal', 'regime_especial' => 'nao']);
        $this->perfil($this->empresa, $consulta->id, ['regime' => 'normal', 'regime_especial' => 'nao', 'iss_retido' => 'nao', 'ibscbs' => 'dispensado']);
        $tela = fn () => \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)->call('mudarAba', 'tomadores');

        $tela()->assertSee('Endereço incompleto · não impede a emissão');

        // Serviço sem perfil tributário: não presume a dispensa (E-2).
        $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'A1', 'nome' => 'Assessoria', 'descricao' => 'Assessoria', 'codigo_tributacao_nacional' => '171901', 'ativo' => true]);
        $tela()->assertSee('Endereço incompleto · impede notas de Assessoria')
            ->assertSee('Assessoria: perfil tributário do serviço incompleto para a competência')
            ->assertDontSee('impede notas de Assessoria, Consulta');
        $this->assertSame('Endereço incompleto · impede notas de A, B, C e mais 1',
            ExigenciaEnderecoTomadorNfse::avisoCadastro([['nome' => 'A'], ['nome' => 'B'], ['nome' => 'C'], ['nome' => 'D']]));
    }

    public function test_importacao_diz_se_o_endereco_incompleto_impede_a_emissao(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarTomador($this->empresa->id, null, ['documento' => '52998224725', 'nome' => 'Cliente sem endereço', 'ativo' => true]);
        $consulta = $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'C1', 'nome' => 'Consulta', 'descricao' => 'Consulta', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);
        $retido = $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'R1', 'nome' => 'Assessoria retida', 'descricao' => 'Assessoria', 'codigo_tributacao_nacional' => '171901', 'ativo' => true]);
        $this->perfil($this->empresa, null, ['regime' => 'normal', 'regime_especial' => 'nao']);
        $this->perfil($this->empresa, $consulta->id, ['regime' => 'normal', 'regime_especial' => 'nao', 'iss_retido' => 'nao', 'ibscbs' => 'dispensado']);
        $this->perfil($this->empresa, $retido->id, ['regime' => 'normal', 'regime_especial' => 'nao', 'iss_retido' => 'tomador', 'ibscbs' => 'dispensado']);
        $csv = "CPF;Valor;Serviço\n52998224725;100,00;C1\n52998224725;200,00;R1\n";

        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\ImportarPlanilha::class, ['empresaId' => $this->empresa->id])
            ->set('competencia', '2026-12')->set('arquivo', \Illuminate\Http\UploadedFile::fake()->createWithContent('clientes.csv', $csv))
            ->set('config.coluna_tomador', 0)->set('config.coluna_valor', 1)->set('config.coluna_servico', 2);
        $grade = (new \ReflectionMethod($tela->instance(), 'gradeFiscal'))->invoke($tela->instance(), $this->empresa, \App\Models\Nfse\Servico::daEmpresa($this->empresa)->get());

        $this->assertSame([false, 'Endereço não exigido para este serviço; a nota sai sem ele'], [$grade[2]['endereco_exigido'], $grade[2]['aviso_endereco']]);
        $this->assertSame([true, 'Endereço exigido: ISS retido pelo tomador'], [$grade[3]['endereco_exigido'], $grade[3]['aviso_endereco']]);
        $tela->assertSee('Endereço não exigido para este serviço; a nota sai sem ele')->assertSee('Endereço exigido: ISS retido pelo tomador');
    }

    public function test_nota_da_central_avisa_se_o_endereco_impede_a_emissao(): void
    {
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $preparo = app(PreparacaoNfse::class);
        $semEndereco = $preparo->salvarTomador($this->empresa->id, null, ['documento' => '52998224725', 'nome' => 'Cliente sem endereço', 'ativo' => true]);
        $comEndereco = $preparo->salvarTomador($this->empresa->id, null, ['documento' => '11144477735', 'nome' => 'Cliente com endereço', 'ativo' => true,
            'cep' => '97010000', 'logradouro' => 'Rua A', 'numero' => '1', 'bairro' => 'Centro', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS']);
        $servico = $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'A1', 'nome' => 'Assessoria', 'descricao' => 'Assessoria', 'codigo_tributacao_nacional' => '171901', 'ativo' => true]);
        $nota = fn (int $tomadorId, string $retido) => $preparo->salvarRascunho($this->empresa->id, (string) Str::uuid(), [
            'tomador_id' => $tomadorId, 'servico_id' => $servico->id, 'competencia' => '2026-12-20', 'descricao' => 'Assessoria', 'valor' => '10.00',
            'tributacao' => ['municipio_prestacao' => '4308003', 'ibscbs' => '0', 'iss_retido' => $retido, 'regime_especial' => '0',
                'percentual_federal' => '1.00', 'percentual_estadual' => '0.00', 'percentual_municipal' => '2.00']]);
        $resumo = fn (int $id) => \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)->call('mudarAba', 'notas')->call('abrirNota', $id);

        // Resumo: vale o snapshot da nota, o mesmo que o lote confere.
        $resumo($nota($semEndereco->id, '2')->id)->assertSee('Endereço exigido: ISS retido pelo tomador. Complete o endereço do tomador antes de emitir.');
        $resumo($nota($semEndereco->id, '0')->id)->assertSee('Endereço não exigido para este serviço; a nota sai sem ele.')->assertDontSee('Endereço exigido');
        $resumo($nota($comEndereco->id, '2')->id)->assertDontSee('Endereço exigido')->assertDontSee('Endereço não exigido');

        // Formulário: reavalia com o serviço e a tributação em edição.
        $this->perfil($this->empresa, null, ['regime' => 'normal', 'regime_especial' => 'nao']);
        $this->perfil($this->empresa, $servico->id, ['regime' => 'normal', 'regime_especial' => 'nao', 'iss' => 'tributado', 'iss_retido' => 'nao',
            'ibscbs' => 'dispensado', 'municipio_prestacao' => '4308003']);
        \Livewire\Livewire::test(\App\Livewire\Nfse\CentralEmissao::class)->call('mudarAba', 'notas')->call('novaNota')
            ->call('escolherTomadorNota', (string) $semEndereco->id)->assertSee('Escolha o serviço para saber se ele impede a emissão.')
            ->call('escolherServicoNota', (string) $servico->id)->assertSee('Endereço não exigido para este serviço; a nota sai sem ele.')
            ->set('nota.tributacao.iss_retido', '2')->assertSee('Endereço exigido: ISS retido pelo tomador.')
            ->call('escolherTomadorNota', (string) $comEndereco->id)->assertDontSee('Endereço exigido')->assertDontSee('Endereço não exigido');
    }
}
