<?php

namespace Tests\Feature;

use App\Livewire\Nfse\CentralEmissao;
use App\Models\Empresa;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\Tomador;
use App\Models\User;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class NfsePreparacaoTenantTest extends TestCase
{
    use DatabaseTransactions;

    private Empresa $empresa;

    private Empresa $outraEmpresa;

    private Empresa $empresaOutroEscritorio;

    private User $admin;

    private User $operador;

    private PreparacaoNfse $service;

    protected function setUp(): void
    {
        parent::setUp();
        $a = EmpresasOperadora::factory()->create(['ativo' => true]);
        $b = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $a->id, 'ativo' => true]);
        $this->outraEmpresa = Empresa::factory()->create(['empresa_operadora_id' => $a->id, 'ativo' => true]);
        $this->empresaOutroEscritorio = Empresa::factory()->create(['empresa_operadora_id' => $b->id, 'ativo' => true]);
        $this->admin = User::factory()->create(['empresa_operadora_id' => $a->id, 'role' => 'admin', 'ativo' => true]);
        $this->operador = User::factory()->create(['empresa_operadora_id' => $a->id, 'role' => 'operador', 'ativo' => true]);
        $this->actingAs($this->admin);
        $this->service = app(PreparacaoNfse::class);
    }

    private function tomador(int $empresaId): Tomador
    {
        return $this->service->salvarTomador($empresaId, null, ['documento' => '529.982.247-25', 'nome' => 'Tomador fictício', 'ativo' => true]);
    }

    private function habilitar(): void
    {
        $this->service->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true]);
    }

    private function dadosNota(): array
    {
        $tomador = $this->tomador($this->empresa->id);
        $servico = $this->service->salvarServico($this->empresa->id, null, ['codigo' => 'S1', 'nome' => 'Serviço teste', 'descricao' => 'Serviço teste', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);

        return ['tomador_id' => $tomador->id, 'servico_id' => $servico->id, 'competencia' => '2026-11-01', 'descricao' => 'Serviço teste', 'valor' => '123.45'];
    }

    public function test_documento_normalizado_pode_existir_em_prestadores_distintos(): void
    {
        $a = $this->tomador($this->empresa->id);
        $b = $this->tomador($this->outraEmpresa->id);
        $this->assertSame('52998224725', $a->documento);
        $this->assertNotEquals($a->id, $b->id);
        $this->expectException(ValidationException::class);
        $this->tomador($this->empresa->id);
    }

    public function test_nao_permite_cadastro_em_outro_escritorio(): void
    {
        $this->expectException(ValidationException::class);
        $this->tomador($this->empresaOutroEscritorio->id);
    }

    public function test_nao_permite_editar_tomador_de_outro_prestador(): void
    {
        $tomador = $this->tomador($this->outraEmpresa->id);
        $this->expectException(ModelNotFoundException::class);
        $this->service->salvarTomador($this->empresa->id, $tomador->id, ['documento' => $tomador->documento, 'nome' => 'Alterado', 'ativo' => true]);
    }

    public function test_operador_nao_habilita_preparo(): void
    {
        $this->actingAs($this->operador);
        $this->assertTrue($this->service->podeEmitir());
        try {
            $this->habilitar();
            $this->fail('Operador não deveria habilitar a emissão.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->assertFalse((bool) Configuracao::daEmpresa($this->empresa)->value('habilitado_preparo'));
    }

    public function test_rascunho_exige_habilitacao(): void
    {
        $dados = $this->dadosNota();
        $this->expectException(ValidationException::class);
        $this->service->salvarRascunho($this->empresa->id, (string) Str::uuid(), $dados);
    }

    public function test_repetir_intencao_nao_duplica_e_nunca_autoriza_nota(): void
    {
        $this->habilitar();
        $dados = $this->dadosNota();
        $id = (string) Str::uuid();
        $this->actingAs($this->operador);
        $a = $this->service->salvarRascunho($this->empresa->id, $id, $dados);
        $b = $this->service->salvarRascunho($this->empresa->id, $id, $dados);
        $this->assertSame($a->id, $b->id);
        $this->assertSame('rascunho', $a->status);
        $this->assertSame('123.45', $a->valor);
        $this->assertSame('52998224725', $a->snapshot['tomador']['documento']);
        $this->assertSame(1, Nota::daEmpresa($this->empresa)->where('intencao', $id)->count());
    }

    public function test_nao_permite_tomador_de_outro_prestador_na_nota(): void
    {
        $this->habilitar();
        $dados = $this->dadosNota();
        $dados['tomador_id'] = $this->tomador($this->outraEmpresa->id)->id;
        $this->expectException(ModelNotFoundException::class);
        $this->service->salvarRascunho($this->empresa->id, (string) Str::uuid(), $dados);
    }

    public function test_painel_lista_apenas_tomadores_do_prestador_selecionado(): void
    {
        $this->tomador($this->empresa->id);
        $this->service->salvarTomador($this->outraEmpresa->id, null, ['documento' => '52998224725', 'nome' => 'Tomador oculto', 'ativo' => true]);
        $this->habilitar();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        Livewire::test(CentralEmissao::class)->call('mudarAba', 'tomadores')
            ->assertSee('Tomador fictício')->assertDontSee('Tomador oculto');
    }

    public function test_novo_servico_sugere_o_proximo_codigo_da_empresa(): void
    {
        $this->habilitar();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $this->service->salvarServico($this->outraEmpresa->id, null, ['codigo' => '9', 'nome' => 'Outro prestador', 'descricao' => 'Outro prestador', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $tela = Livewire::test(CentralEmissao::class)->call('mudarAba', 'servicos')->call('novoCadastro')->assertSet('form.codigo', '1');
        $this->service->salvarServico($this->empresa->id, null, ['codigo' => '2', 'nome' => 'Serviço dois', 'descricao' => 'Serviço dois', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $this->service->salvarServico($this->empresa->id, null, ['codigo' => 'S9', 'nome' => 'Serviço legado', 'descricao' => 'Serviço legado', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $servico = $this->service->salvarServico($this->empresa->id, null, ['codigo' => '4', 'nome' => 'Serviço quatro', 'descricao' => 'Serviço quatro', 'codigo_tributacao_nacional' => '170101', 'ativo' => true]);
        $tela->call('novoCadastro')->assertSet('form.codigo', '5')
            ->call('editar', $servico->id)->assertSet('form.codigo', '4');
    }

    public function test_cadastro_servico_pesquisa_e_seleciona_codigos_do_anexo_b(): void
    {
        $this->habilitar();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $this->empresa->update(['municipio' => 'FAXINAL DO SOTURNO', 'uf' => 'RS', 'codigo_municipio_ibge' => null]);
        Livewire::test(CentralEmissao::class)->call('mudarAba', 'servicos')
            ->call('novoCadastro')
            ->assertSee('Serviço prestado')
            ->assertSee('País')
            ->assertSee('Município')
            ->assertSee('Código de Tributação Nacional')
            ->assertSee('Código de Tributação Municipal')
            ->assertSee('Item da NBS correspondente ao serviço prestado')
            ->assertSee('Brasil')
            ->assertSee('Faxinal do Soturno/RS')
            ->set('buscaNacional', 'advocacia')->assertSee('17.14.01 -')
            ->call('escolherCodigoNacional', '171401')
            ->assertSet('form.codigo_tributacao_nacional', '171401')
            ->assertSee('17.14.01 -')
            ->assertSee('Advocacia')
            ->assertDontSee('101011100')
            ->set('buscaNbs', 'criminal')->assertSee('113011000')
            ->call('escolherNbs', '113011000')
            ->assertSet('form.nbs', '113011000')
            ->call('limparNbs')->assertSet('form.nbs', '');
    }

    public function test_correlacao_orientativa_nao_proibe_nbs_valida_e_recusa_codigo_inexistente(): void
    {
        $this->habilitar();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        Livewire::test(CentralEmissao::class)->call('mudarAba', 'servicos')->call('novoCadastro')
            ->call('escolherCodigoNacional', '171401')->set('buscaNbs', '101011100')
            ->assertSee('101011100')->call('escolherNbs', '101011100')
            ->assertHasNoErrors()->assertSet('form.nbs', '101011100');
        $servico = $this->service->salvarServico($this->empresa->id, null, [
            'codigo' => 'S1', 'nome' => 'Serviço declarado', 'descricao' => 'Serviço declarado',
            'codigo_tributacao_nacional' => '171401', 'nbs' => '101011100', 'ativo' => true,
        ]);
        $this->assertSame('101011100', $servico->nbs);
        $this->expectException(ValidationException::class);
        $this->service->salvarServico($this->empresa->id, $servico->id, [
            'codigo' => 'S1', 'nome' => 'Serviço declarado', 'descricao' => 'Serviço declarado',
            'codigo_tributacao_nacional' => '171401', 'nbs' => '999999999', 'ativo' => true,
        ]);
    }

    public function test_tabelas_oficiais_de_faxinal_e_santa_maria_disponibilizam_o_complemento(): void
    {
        $svc = app(\App\Services\Nfse\CatalogoMunicipalNfse::class);
        $this->empresa->update(['codigo_municipio_ibge' => '4308003']);
        $faxinal = $svc->consultar($this->empresa->id, '171901');
        $this->assertSame([['municipal' => '001', 'descricao' => 'Atividades de contabilidade']], $faxinal);
        $this->empresa->update(['codigo_municipio_ibge' => '4316907']);
        $santaMaria = $svc->consultar($this->empresa->id, '171901');
        $this->assertSame([['municipal' => '001', 'descricao' => 'Contabilidade, inclusive serviços técnicos e auxiliares.']], $santaMaria);
        $this->assertCount(448, $this->linhasMunicipais('4308003'));
        $this->assertCount(337, $this->linhasMunicipais('4316907'));
    }

    private function linhasMunicipais(string $ibge): array
    {
        return array_values(array_filter(file(resource_path('nfse/municipios/'.$ibge.'.csv'), FILE_IGNORE_NEW_LINES)));
    }

    public function test_catalogo_municipal_isola_escritorio_e_municipio(): void
    {
        $this->empresa->update(['codigo_municipio_ibge' => '4316907']);
        $this->outraEmpresa->update(['codigo_municipio_ibge' => '4304606']);
        $this->empresaOutroEscritorio->update(['codigo_municipio_ibge' => '4316907']);
        $svc = app(\App\Services\Nfse\CatalogoMunicipalNfse::class);
        $this->assertSame(1, $svc->importar($this->empresa->id, "17.14.01.000|Advocacia\n17.14.01.123|Complemento fictício de teste\n"));
        $this->assertSame([['municipal' => '123', 'descricao' => 'Complemento fictício de teste']], array_map(fn ($r) => ['municipal' => $r['municipal'], 'descricao' => $r['descricao']], $svc->consultar($this->empresa->id, '171401')));
        $this->assertSame([], $svc->consultar($this->empresa->id, '010101'));
        $this->assertSame([], $svc->consultar($this->outraEmpresa->id, '171401'));
        $this->actingAs(User::factory()->admin()->create(['empresa_operadora_id' => $this->empresaOutroEscritorio->empresa_operadora_id, 'ativo' => true]));
        $this->assertSame([['municipal' => '001', 'descricao' => 'Advocacia']], $svc->consultar($this->empresaOutroEscritorio->id, '171401'));
    }

    public function test_operador_nao_substitui_catalogo_municipal(): void
    {
        $this->empresa->update(['codigo_municipio_ibge' => '4316907']);
        $this->actingAs($this->operador);
        $this->expectException(HttpException::class);
        app(\App\Services\Nfse\CatalogoMunicipalNfse::class)->importar($this->empresa->id, '17.14.01.123|Complemento fictício');
    }

    public function test_cadastros_iniciam_na_listagem_e_voltam_apos_salvar_ou_cancelar(): void
    {
        $tomador = $this->tomador($this->empresa->id);
        $this->habilitar();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        Livewire::test(CentralEmissao::class)->call('mudarAba', 'tomadores')
            ->assertSet('formularioAberto', false)->assertSee('Tomadores cadastrados')
            ->assertDontSee('wire:submit="salvarCadastro"', false)
            ->call('editar', $tomador->id)->assertSet('formularioAberto', true)
            ->set('form.nome', 'Nome alterado')->call('voltarListagem')
            ->assertSet('formularioAberto', false)->assertSet('form', [])
            ->assertSee('Tomador fictício')->assertSee('CPF/CNPJ')->assertSee('529.982.247-25')->assertDontSee('Nome alterado')
            ->call('novoCadastro')->assertSet('formularioAberto', true)
            ->set('form.documento', '11144477735')->set('form.nome', 'Novo tomador')
            ->call('salvarCadastro')->assertHasNoErrors()->assertSet('formularioAberto', false)
            ->assertSee('Novo tomador')->call('mudarAba', 'servicos')
            ->assertSee('Serviços cadastrados')->assertSet('formularioAberto', false)
            ->call('novoCadastro')->assertSet('formularioAberto', true)
            ->set('form.codigo', 'S1')->set('form.nome', 'Advocacia')
            ->set('form.descricao', 'Serviço jurídico')->set('form.codigo_tributacao_nacional', '171401')
            ->call('salvarCadastro')->assertHasNoErrors()->assertSet('formularioAberto', false)->assertSee('Advocacia');
    }

    public function test_tomador_formata_cep_preenche_uf_e_so_pede_inscricao_com_retencao(): void
    {
        \Illuminate\Support\Facades\Cache::forget('nfse:cep:form:v1:97010000');
        \Illuminate\Support\Facades\Http::fake([
            'viacep.com.br/*' => \Illuminate\Support\Facades\Http::response([
                'logradouro' => 'Rua do Acampamento',
                'bairro' => 'Centro',
                'localidade' => 'Santa Maria',
                'uf' => 'RS',
                'ibge' => '4316907',
            ]),
        ]);
        $this->habilitar();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = Livewire::test(CentralEmissao::class)->call('mudarAba', 'tomadores')->call('novoCadastro')
            ->assertSeeHtmlInOrder(['CPF/CNPJ', 'Telefone', 'Consultando CEP', 'Município', 'Retenção de ISSQN', 'Código externo'])
            ->assertSee('x-mask:dynamic', false)
            ->assertDontSee('wire:model.live.debounce.200ms="form.documento"', false)
            ->assertDontSee('Inscrição municipal')
            ->assertSee('O que é o código externo')
            ->set('retemIssqn', true)->assertSee('Inscrição municipal')
            ->set('form.documento', '52998224725')->assertSet('form.documento', '529.982.247-25')
            ->set('form.telefone', '55999998888')->assertSet('form.telefone', '(55) 99999-8888')
            ->set('form.cep', '97010000')
            ->assertSet('form.cep', '97010-000')
            ->assertSet('form.logradouro', 'Rua do Acampamento')
            ->assertSet('form.bairro', 'Centro')
            ->assertSet('form.codigo_municipio_ibge', '4316907')
            ->assertSet('form.uf', 'RS')
            ->assertSee('Santa Maria\\/RS', false, false)
            ->assertDontSee('Limpar seleção')
            ->set('form.codigo_municipio_ibge', '')->assertSet('form.uf', '')
            ->set('form.codigo_municipio_ibge', '4316907')->assertSet('form.uf', 'RS')
            ->set('form.email', 'fdasfdas12@f12fda3.dfa===fda--')
            ->call('salvarCadastro')->assertHasErrors(['email']);

        $tela->set('form.email', 'tomador@example.com')->set('form.nome', 'Tomador com endereço')
            ->set('retemIssqn', false)->set('form.inscricao_municipal', '12345')
            ->call('salvarCadastro')->assertHasNoErrors();

        $tomador = Tomador::query()->where('nome', 'Tomador com endereço')->first();
        $this->assertSame('52998224725', $tomador->documento);
        $this->assertSame('55999998888', $tomador->telefone);
        $this->assertSame('97010000', $tomador->cep);
        $this->assertSame('4316907', $tomador->codigo_municipio_ibge);
        $this->assertSame('RS', $tomador->uf);
        $this->assertNull($tomador->inscricao_municipal);
    }

    public function test_nota_avulsa_busca_documento_com_mascara(): void
    {
        $this->habilitar();
        $tomador = $this->tomador($this->empresa->id);
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = Livewire::test(CentralEmissao::class)->call('mudarAba', 'notas')->call('novaNota');
        foreach (['529.982.247-25', '529.982', '52998224725', 'fictício'] as $busca) {
            $tela->set('buscaTomador', $busca)
                ->assertViewHas('opcoesTomador', fn ($opcoes) => array_column($opcoes, 'valor') === [(string) $tomador->id]);
        }
        foreach (['956.398.100-68', '-', 'Loja 529'] as $busca) {
            $tela->set('buscaTomador', $busca)->assertViewHas('opcoesTomador', []);
        }
    }

    public function test_nota_avulsa_cadastra_tomador_nao_encontrado_e_volta_com_ele_selecionado(): void
    {
        $this->habilitar();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = Livewire::test(CentralEmissao::class)->call('mudarAba', 'notas')->call('novaNota')
            ->set('nota.descricao', 'Texto já digitado')->set('nota.valor', '150.00')
            ->set('buscaTomador', '529.982.247-25')
            ->assertSee('Nenhum tomador encontrado.')->assertSee('Cadastrar novo')
            ->call('novoTomadorDaNota')
            ->assertSet('cadastroNota', 'tomadores')->assertSet('form.documento', '529.982.247-25')
            ->assertSee('Cadastrar tomador')
            ->call('salvarCadastroDaNota')->assertHasErrors(['nome'])->assertSet('cadastroNota', 'tomadores')
            ->set('form.nome', 'Tomador novo')
            ->call('salvarCadastroDaNota')->assertHasNoErrors()->assertSet('cadastroNota', '');

        $tomador = Tomador::daEmpresa($this->empresa)->sole();
        $this->assertSame('52998224725', $tomador->documento);
        $tela->assertSet('nota.tomador_id', $tomador->id)->assertSet('buscaTomador', '')
            ->assertSet('formularioAberto', true)
            ->assertSet('nota.descricao', 'Texto já digitado')->assertSet('nota.valor', '150.00');

        $tela->call('limparTomadorNota')->set('buscaTomador', 'Maria Souza')->call('novoTomadorDaNota')
            ->assertSet('form.nome', 'Maria Souza')->assertSet('form.documento', '')
            ->call('fecharCadastroDaNota')->assertSet('cadastroNota', '')
            ->assertSet('buscaTomador', 'Maria Souza')->assertSet('nota.descricao', 'Texto já digitado');
        $this->assertSame(1, Tomador::daEmpresa($this->empresa)->count());
    }

    public function test_edicao_do_tomador_pela_nota_abre_com_os_dados_ja_formatados(): void
    {
        $this->habilitar();
        $tomador = $this->service->salvarTomador($this->empresa->id, null, ['documento' => '52998224725', 'nome' => 'Tomador fictício',
            'telefone' => '55999998888', 'cep' => '97010000', 'ativo' => true]);
        session(['empresa_selecionada_id' => $this->empresa->id]);
        Livewire::test(CentralEmissao::class)->call('mudarAba', 'notas')->call('novaNota')
            ->call('escolherTomadorNota', (string) $tomador->id)->call('editarCadastroDaNota', 'tomadores')
            ->assertSet('form.documento', '529.982.247-25')->assertSet('form.telefone', '(55) 99999-8888')
            ->assertSet('form.cep', '97010-000')
            ->call('salvarCadastroDaNota')->assertHasNoErrors();
        $this->assertSame(['52998224725', '55999998888', '97010000'], array_values($tomador->fresh()->only(['documento', 'telefone', 'cep'])));
    }

    public function test_busca_do_cnpj_preenche_o_tomador(): void
    {
        \Illuminate\Support\Facades\Cache::forget('nfse:doc:v1:23531703000141');
        \Illuminate\Support\Facades\Http::fake([
            'brasilapi.com.br/*' => \Illuminate\Support\Facades\Http::response([
                'razao_social' => 'Tomador Consultado Ltda',
                'email' => 'tomador@example.com',
                'ddd_telefone_1' => '55999998888',
                'cep' => '97010000',
                'logradouro' => 'Rua do Acampamento',
                'numero' => '50',
                'bairro' => 'Centro',
                'municipio' => 'Santa Maria',
                'uf' => 'RS',
                'codigo_municipio_ibge' => '4316907',
            ]),
        ]);
        $this->habilitar();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        Livewire::test(CentralEmissao::class)->call('mudarAba', 'tomadores')->call('novoCadastro')
            ->assertSee('Buscar dados do CPF ou CNPJ')
            ->set('form.documento', '23531703000141')
            ->call('consultarDocumento')
            ->assertSet('form.nome', 'Tomador Consultado Ltda')
            ->assertSet('form.email', 'tomador@example.com')
            ->assertSet('form.telefone', '(55) 99999-8888')
            ->assertSet('form.cep', '97010-000')
            ->assertSet('form.logradouro', 'Rua do Acampamento')
            ->assertSet('form.numero', '50')
            ->assertSet('form.codigo_municipio_ibge', '4316907')
            ->assertSet('form.uf', 'RS')
            ->assertSee('Santa Maria\\/RS', false, false)
            ->assertHasNoErrors();
    }

    public function test_nota_avulsa_permanece_aberta_com_resumo_e_edita_a_mesma_nota(): void
    {
        $this->habilitar();
        $dados = $this->dadosNota();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $this->partialMock(\App\Services\Nfse\NotaPortalNfse::class, function ($mock) {
            $mock->shouldReceive('executar')->twice()->andReturnUsing(function ($empresaId, $notaId, $acao, $versao) {
                $nota = Nota::query()->findOrFail($notaId);
                $nota->portal = ['estado' => 'salva', 'versao' => $versao, 'idr' => 'rascunho-teste-1234', 'hash' => str_repeat('a', 64), 'resumo' => 'Resumo conferido no portal'];
                $nota->save();

                return $nota;
            });
        });
        $tela = Livewire::test(CentralEmissao::class)->assertSee('Notas de serviço')
            ->assertSet('formularioAberto', false)->assertDontSee('wire:submit="salvarNota"', false)
            ->set('competencia', '2026-11')->call('novaNota')
            ->assertSet('formularioAberto', true)
            ->assertSee('inputmode="decimal"', false)
            ->set('nota.tomador_id', $dados['tomador_id'])
            ->set('nota.servico_id', $dados['servico_id'])->set('nota.valor', '123.45')
            ->set('nota.competencia', '2026-11-01')
            ->set('nota.tributacao', ['municipio_prestacao' => '4308003', 'ibscbs' => '0', 'iss_retido' => '0', 'regime_especial' => '0', 'percentual_federal' => '1.00', 'percentual_estadual' => '0.00', 'percentual_municipal' => '2.00'])
            ->call('salvarNota')->assertHasNoErrors()
            ->assertSet('formularioAberto', true)->assertSet('resumoNota', true)
            ->assertSee('Dados conferidos no portal.')->assertSee('Emitir nota')->assertSee('Resumo conferido no portal');
        $id = $tela->get('notaId');
        $tela->call('editarSecaoNota', 'valores')->assertSet('resumoNota', false)
            ->set('nota.valor', '150.00')->call('salvarNota')->assertHasNoErrors()
            ->assertSet('notaId', $id)->assertSet('formularioAberto', true)->assertSet('resumoNota', true);
        $this->assertSame('150.00', Nota::findOrFail($id)->valor);
        $this->assertSame(1, Nota::where('empresa_id', $this->empresa->id)->count());
        $tela->call('voltarListagem')->call('abrirNota', $id)->assertSet('nota.valor', '150.00')->assertSet('resumoNota', true);
    }
    public function test_descricao_padrao_com_referencia_usa_competencia_e_preserva_edicoes_manuais(): void
    {
        $this->habilitar();
        $dados = $this->dadosNota();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = Livewire::test(CentralEmissao::class)
            ->call('mudarAba', 'servicos')->call('editar', $dados['servico_id'])
            ->assertSee('Inserir referência mês/ano')
            ->call('inserirReferenciaDescricaoServico')->assertSet('form.descricao', 'Serviço teste {mes}/{ano}')
            ->call('inserirReferenciaDescricaoServico')->assertSet('form.descricao', 'Serviço teste {mes}/{ano}')
            ->call('salvarCadastro')->assertHasNoErrors()
            ->call('mudarAba', 'notas')->call('novaNota')
            ->set('nota.competencia', '2026-12-01')
            ->call('escolherServicoNota', (string) $dados['servico_id'])
            ->assertSet('nota.descricao', 'Serviço teste 12/2026')
            ->set('nota.competencia', '2027-01-01')->assertSet('nota.descricao', 'Serviço teste 01/2027')
            ->set('nota.tomador_id', $dados['tomador_id'])->set('nota.valor', '123.45')
            ->call('salvarRascunhoNota')->assertHasNoErrors()
            ->assertSet('formularioAberto', false)->assertSet('notaId', null);

        $id = Nota::daEmpresa($this->empresa)->latest('id')->value('id');
        $this->assertSame('Serviço teste 01/2027', Nota::daEmpresa($this->empresa)->findOrFail($id)->descricao);
        $tela->call('voltarListagem')->call('abrirNota', $id)
            ->call('editarSecaoNota', 'todas')
            ->set('nota.competencia', '2027-02-01')->assertSet('nota.descricao', 'Serviço teste 02/2027')
            ->set('nota.descricao', 'Descrição personalizada')
            ->set('nota.competencia', '2027-03-01')->assertSet('nota.descricao', 'Descrição personalizada')
            ->call('salvarRascunhoNota')->assertHasNoErrors();
        $this->assertSame('Descrição personalizada', Nota::daEmpresa($this->empresa)->findOrFail($id)->descricao);
        $this->assertSame('Serviço teste {mes}/{ano}', \App\Models\Nfse\Servico::daEmpresa($this->empresa)->findOrFail($dados['servico_id'])->descricao);
        $tela->call('voltarListagem')->call('abrirNota', $id)
            ->call('editarSecaoNota', 'todas')
            ->set('nota.competencia', '2027-04-01')->assertSet('nota.descricao', 'Descrição personalizada');
    }

    public function test_trocar_empresa_em_outra_aba_impede_gravar_no_contexto_anterior(): void
    {
        $this->habilitar();
        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = Livewire::test(CentralEmissao::class)->call('novaNota');
        session(['empresa_selecionada_id' => $this->outraEmpresa->id]);
        $tela->call('salvarRascunhoNota')->assertStatus(403);
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count());
    }

}
