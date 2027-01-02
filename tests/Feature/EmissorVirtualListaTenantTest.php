<?php

namespace Tests\Feature;

use App\Livewire\Nfse\EmissorVirtual as PainelEmissorVirtual;
use App\Models\ConfiguracaoPlataforma;
use App\Models\Empresa;
use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\ConsumoIa;
use App\Models\EmissorVirtual\Solicitacao;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Models\User;
use App\Services\Documentos\ExtratorTextoPdfService;
use App\Services\EmissorVirtual\ConfiguracaoEmissorVirtual;
use App\Services\EmissorVirtual\LiberacaoEmissorVirtual;
use App\Services\EmissorVirtual\ListaEmissorVirtual;
use App\Services\EmissorVirtual\TransporteWhatsapp;
use App\Services\Nfse\DanfseNotaNfse;
use App\Services\Nfse\NotaPortalNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Plataforma\CredenciaisPlataforma;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Lista de recebimentos (PDF ou foto) enviada pelo WhatsApp: uma nota por linha, com um só SIM. */
class EmissorVirtualListaTenantTest extends TestCase
{
    use DatabaseTransactions;

    private const NUMERO = '5555991113333';

    private const CPFS = ['Ana Souza Lima' => '529.982.247-25', 'Bruno Costa Reis' => '111.444.777-35', 'Carla Dias Melo' => '123.456.789-09'];

    private EmpresasOperadora $operadora;
    private Empresa $empresa;
    private User $admin;
    private Servico $servico;
    private Canal $canal;
    private object $whatsapp;
    private int $sequencia = 0;

    protected function setUp(): void
    {
        parent::setUp();
        ConfiguracaoPlataforma::query()->create(['chave' => CredenciaisPlataforma::WEBHOOK, 'valor' => 'segredo-teste']);
        $this->whatsapp = new class implements TransporteWhatsapp {
            public array $enviadas = [];
            public ?array $midia = null;
            public function conectar($canal): ?string { return null; }
            public function configurarWebhook($canal): void {}
            public function estado($canal): array { return ['estado' => 'open', 'numero' => null]; }
            public function desconectar($canal): void {}
            public function enviarTexto($canal, string $numero, string $texto): ?string { $this->enviadas[] = $texto; return 'out-'.count($this->enviadas); }
            public function enviarDocumento($canal, string $numero, string $base64, string $nomeArquivo, string $legenda): ?string { $this->enviadas[] = 'PDF:'.$nomeArquivo; return 'doc-'.count($this->enviadas); }
            public function baixarMidia($canal, array $dados): ?array { return $this->midia; }
        };
        $this->app->instance(TransporteWhatsapp::class, $this->whatsapp);
        app(CredenciaisPlataforma::class)->definir(CredenciaisPlataforma::IA_CLAUDE, 'chave-teste-claude', null);

        $this->operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        LiberacaoEmissorVirtual::definir($this->operadora->id, 'rascunho', null, null);
        $this->admin = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'admin', 'ativo' => true]);
        $this->actingAs($this->admin);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'ativo' => true, 'razao_social' => 'Escritório Exemplo']);
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true]);
        $this->servico = $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'H1', 'nome' => 'Honorários', 'descricao' => 'Honorários advocatícios', 'codigo_tributacao_nacional' => '171401', 'ativo' => true]);
        $config = app(ConfiguracaoEmissorVirtual::class);
        $config->salvar($this->empresa->id, ['servicos_permitidos' => [$this->servico->id], 'servico_padrao_id' => $this->servico->id,
            'complemento_descricao' => 'opcional', 'responsavel_id' => $this->admin->id], null);
        Configuracao::daEmpresa($this->empresa)->update(['ativo' => true, 'aceita_pdf' => true, 'aceita_imagem' => true]);
        $config->adicionarRemetente($this->empresa->id, self::NUMERO, 'Recepção', $this->admin->id);
        $this->canal = Canal::query()->create(['empresa_operadora_id' => $this->operadora->id, 'nome_instancia' => 'ev-lista-'.$this->operadora->id, 'estado' => 'conectado', 'numero' => '5555999990000']);
        foreach (self::CPFS as $nome => $cpf) {
            $this->cliente($nome, $cpf);
        }
    }

    private function cliente(string $nome, string $cpf): Tomador
    {
        return app(PreparacaoNfse::class)->salvarTomador($this->empresa->id, null, ['documento' => preg_replace('/\D/', '', $cpf), 'nome' => $nome, 'ativo' => true,
            'cep' => '97010000', 'logradouro' => 'Rua Exemplo', 'numero' => '123', 'bairro' => 'Centro', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS']);
    }

    private function item(string $nome, string $documento, string $valor, string $outro = '', array $endereco = []): array
    {
        return ['nome' => $nome, 'outro_nome' => $outro, 'documento' => $documento, 'valor' => $valor,
            'endereco' => array_merge(array_fill_keys(['cep', 'logradouro', 'numero', 'complemento', 'bairro', 'cidade', 'uf'], ''), $endereco)];
    }

    /** @return list<array> */
    private function tres(): array
    {
        return [$this->item('ANA SOUZA LIMA', '529.982.247-25', 'R$ 1.500,00'), $this->item('Bruno Costa Reis', '11144477735', 'R$ 250,00'),
            $this->item('CARLA DIAS MELO', '123.456.789-09', 'R$ 805,00')];
    }

    private function mandar(array $mensagem): void
    {
        $this->postJson(route('webhooks.emissor-virtual'), ['event' => 'messages.upsert', 'instance' => $this->canal->nome_instancia, 'data' => [
            'key' => ['remoteJid' => self::NUMERO.'@s.whatsapp.net', 'fromMe' => false, 'id' => 'LST'.(++$this->sequencia)], 'message' => $mensagem,
        ]], ['x-emissor-virtual-token' => app(CredenciaisPlataforma::class)->tokenWebhook($this->canal->nome_instancia)])->assertOk();
    }

    private function enviar(string $texto): void
    {
        $this->mandar(['conversation' => $texto]);
    }

    /** PDF com o texto dado (por padrão, as próprias linhas lidas) e a leitura simulada da IA. */
    private function enviarLista(array $itens, string $total = '', ?string $texto = null, bool $lista = true): void
    {
        $texto ??= implode("\n", array_map(fn ($i) => "30/12/2026  {$i['nome']}  {$i['documento']}  {$i['valor']}", $itens))."\nTotal: {$total}";
        $this->mock(ExtratorTextoPdfService::class, fn ($m) => $m->shouldReceive('extrair')->andReturn($texto));
        $this->ia(['lista' => $lista, 'itens' => $itens, 'total' => $total]);
        $binario = "%PDF-1.4\n1 0 obj\n<< /Type /Page >>\nendobj\n%%EOF\n";
        $this->whatsapp->midia = ['base64' => base64_encode($binario), 'mime' => 'application/pdf'];
        $this->mandar(['documentMessage' => ['mimetype' => 'application/pdf', 'fileLength' => strlen($binario), 'caption' => 'emitir essas notas']]);
    }

    private function ia(array ...$respostas): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(['viacep.com.br/*' => fn (Request $r) => Http::response(str_contains($r->url(), '97010000')
            ? ['cep' => '97010-000', 'logradouro' => '', 'bairro' => '', 'localidade' => 'Santa Maria', 'uf' => 'RS', 'ibge' => '4316907'] : ['erro' => true]),
            'brasilapi.com.br/*' => Http::response([], 404), 'opencep.com/*' => Http::response([], 404), 'api.anthropic.com/*' => function (Request $r) use (&$respostas) {
            return Http::response(['content' => [['type' => 'text', 'text' => json_encode(array_shift($respostas))]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 10, 'output_tokens' => 10]]);
        }]);
    }

    private function ultima(): string
    {
        return (string) end($this->whatsapp->enviadas);
    }

    private function lista(): Solicitacao
    {
        return Solicitacao::query()->where('empresa_operadora_id', $this->operadora->id)->whereNull('dados->lista_id')->latest('id')->firstOrFail();
    }

    private function linhas(): \Illuminate\Support\Collection
    {
        return Solicitacao::query()->where('empresa_operadora_id', $this->operadora->id)->where('dados->lista_id', $this->lista()->id)->orderBy('id')->get();
    }

    /** Portal simulado; $falhas: valores cuja transmissão fica sem resposta. */
    private function emissaoReal(array $falhas = []): void
    {
        LiberacaoEmissorVirtual::definir($this->operadora->id, 'emissao_real', null, null);
        $portal = \Mockery::mock(NotaPortalNfse::class);
        $portal->shouldReceive('executar')->andReturnUsing(function ($empresaId, $notaId, $acao) use ($falhas) {
            $nota = Nota::query()->findOrFail($notaId);
            if ($acao === 'emitir' && in_array((string) $nota->valor, $falhas, true)) {
                $nota->forceFill(['portal' => ['estado' => 'emitindo', 'tentativa_emissao' => true]])->save();
                throw new \RuntimeException('tempo esgotado');
            }
            $nota->portal = $acao === 'salvar' ? ['estado' => 'salva'] : ['estado' => 'emitida', 'chave' => str_repeat('B', 50), 'numero_nfse' => (string) (100 + (int) $nota->valor)];
            $nota->status = $acao === 'emitir' ? 'emitida' : 'rascunho';
            $nota->save();

            return $nota;
        });
        $this->app->instance(NotaPortalNfse::class, $portal);
        $this->mock(DanfseNotaNfse::class, fn ($m) => $m->shouldReceive('gerar')->andReturn('%PDF-1.4 teste'));
    }

    public function test_lista_em_pdf_mostra_um_resumo_e_um_sim_emite_uma_nota_por_linha(): void
    {
        $this->emissaoReal();
        $this->enviarLista($this->tres(), 'R$ 2.555,00');
        $resumo = $this->ultima();
        $this->assertStringContainsString('1 - Ana Souza Lima (•••.982.247-••) - R$ 1.500,00', $resumo);
        $this->assertStringContainsString('3 notas · Total: R$ 2.555,00', $resumo);
        $this->assertStringNotContainsString('Atenção', $resumo);
        $this->assertSame('aguardando_confirmacao', $this->lista()->estado);
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count(), 'Nada é gravado antes do SIM.');

        $this->enviar('sim');
        $this->assertSame('lista_concluida', $this->lista()->estado);
        $this->assertSame(['emitida', 'emitida', 'emitida'], $this->linhas()->pluck('estado')->all());
        $this->assertSame(['1500.00', '250.00', '805.00'], Nota::daEmpresa($this->empresa)->orderBy('id')->get()->map(fn ($n) => (string) $n->valor)->all());
        $textos = collect($this->whatsapp->enviadas);
        $fim = $textos->first(fn ($t) => str_contains($t, 'Lista concluída'));
        $this->assertStringContainsString('3 de 3 notas emitidas, R$ 2.555,00', $fim);
        $this->assertStringContainsString('2 - Bruno Costa Reis - R$ 250,00 - nº 350', $fim);
        $this->assertCount(3, $textos->filter(fn ($t) => str_starts_with($t, 'PDF:')));
        $this->assertCount(0, $textos->filter(fn ($t) => str_contains($t, 'Nota emitida com sucesso')), 'Um só aviso no fim.');

        $this->enviar('sim');
        $this->assertSame(3, Nota::daEmpresa($this->empresa)->count(), 'Outro SIM não repete a lista.');
    }

    public function test_reenviar_a_mesma_lista_nao_duplica_e_incluir_e_decisao_do_solicitante(): void
    {
        $this->emissaoReal();
        $this->enviarLista($this->tres());
        $this->enviar('sim');
        $this->enviarLista($this->tres());
        $this->assertStringContainsString('nenhuma nota está pronta', $this->ultima());
        $this->assertStringContainsString('Já têm nota igual', $this->ultima());
        $this->enviar('sim');
        $this->assertSame(3, Nota::daEmpresa($this->empresa)->count());
        $this->enviar('incluir a 2');
        $this->assertStringContainsString('2 - Bruno Costa Reis (•••.444.777-••) - R$ 250,00 · repete nota já existente', $this->ultima());
        $this->enviar('sim');
        $this->assertSame(4, Nota::daEmpresa($this->empresa)->count());
        $this->assertSame(['emitida'], $this->linhas()->pluck('estado')->all());
    }

    public function test_tirar_linha_cancelar_e_conversa_paralela(): void
    {
        $this->enviarLista($this->tres());
        $this->enviar('tirar 9');
        $this->assertStringContainsString('não tem a linha 9', $this->ultima());
        $this->enviar('tirar 1 e 3');
        $this->assertStringContainsString('1 nota · Total: R$ 250,00', $this->ultima());
        $this->assertStringContainsString('Tiradas por você: 1, 3', $this->ultima());
        $this->enviar('emite uma nota para a Ana de 90 reais');
        $this->assertStringContainsString('continua aguardando', $this->ultima());
        $this->enviar('minhas notas de hoje');
        $this->assertStringContainsString('A lista com 1 nota', $this->ultima());
        $this->enviar('incluir 3');
        $this->assertStringContainsString('2 notas · Total: R$ 1.055,00', $this->ultima());
        $this->enviar('cancelar');
        $this->assertSame('cancelada', $this->lista()->estado);
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count());
    }

    public function test_linha_que_nao_confere_fica_de_fora_com_o_motivo(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['teto_valor' => '1000.00']);
        $itens = [...$this->tres(), $this->item('Bruno Costa Reis', '111.444.777-35', 'R$ 250,00'), $this->item('Davi Rocha', '111.111.111-11', 'R$ 10,00'),
            $this->item('Empresa Nova Ltda', '11.222.333/0001-81', 'R$ 20,00'), $this->item('Paulo Outro Nome', '123.456.789-09', 'R$ 30,00'), $this->item('Carla Dias Melo', '', 'R$ 40,00')];
        $this->enviarLista($itens, 'R$ 9.999,00');
        $r = $this->ultima();
        $this->assertStringContainsString('1 - Ana Souza Lima', str_replace('ANA SOUZA LIMA', 'Ana Souza Lima', $r));
        $this->assertStringContainsString('passa do limite', $r);
        $this->assertStringContainsString('repete a linha 2', $r);
        $this->assertStringContainsString('5 - Davi Rocha - R$ 10,00: o CPF/CNPJ não é válido', $r);
        $this->assertStringContainsString('cliente não cadastrado', $r);
        $this->assertStringContainsString('7 - Carla Dias Melo (•••.456.789-••) - R$ 30,00 · no arquivo: Paulo Outro Nome', $r, 'Como na plataforma, vale o cadastro do CPF.');
        $this->assertStringContainsString('8 - Carla Dias Melo (•••.456.789-••) - R$ 40,00', $r, 'Sem CPF, vale o nome idêntico ao de um único cliente.');
        $this->assertStringContainsString('informa total de R$ 9.999,00', $r);
        $this->assertStringContainsString('4 notas · Total: R$ 1.125,00', $r);
    }

    public function test_valor_trocado_pela_ia_entre_linhas_nao_e_aceito(): void
    {
        $itens = $this->tres();
        $texto = "ANA 529.982.247-25 R$ 1.500,00\nBRUNO 111.444.777-35 R$ 805,00\nCARLA 123.456.789-09 R$ 250,00\nTotal: R$ 2.555,00";
        $this->enviarLista($itens, 'R$ 2.555,00', $texto);
        $this->assertStringContainsString('1 nota · Total: R$ 1.500,00', $this->ultima());
        $this->assertSame(2, substr_count($this->ultima(), 'não consegui conferir'));
    }

    public function test_cliente_novo_da_lista_e_cadastrado_so_depois_do_sim(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $endereco = ['cep' => '97010-000', 'logradouro' => 'Rua Nova', 'numero' => '10', 'bairro' => 'Centro', 'cidade' => 'Santa Maria', 'uf' => 'RS'];
        $this->mock(\App\Services\Nfse\ConsultaCepNfse::class, fn ($m) => $m->shouldReceive('consultar')->andReturn(['logradouro' => 'Rua Nova', 'bairro' => 'Centro', 'ibge' => '4316907', 'uf' => 'RS']));
        $this->enviarLista([$this->item('ANA SOUZA LIMA', '529.982.247-25', 'R$ 100,00'), $this->item('EMPRESA NOVA LTDA', '11.222.333/0001-81', 'R$ 200,00', '', $endereco),
            $this->item('Outra Empresa Ltda', '11.444.777/0001-61', 'R$ 300,00', 'Pagador Diferente')]);
        $this->assertStringContainsString('· cadastro novo', $this->ultima());
        $this->assertStringContainsString('3 - Outra Empresa Ltda - R$ 300,00: falta o endereço completo do cliente', $this->ultima());
        $this->assertSame(3, Tomador::daEmpresa($this->empresa)->count());
        $this->enviar('sim');
        $this->assertSame('Rua Nova', Tomador::daEmpresa($this->empresa)->where('documento', '11222333000181')->value('logradouro'));
        $this->assertSame(['rascunho_criado', 'rascunho_criado'], $this->linhas()->pluck('estado')->all());
        $this->assertStringContainsString('encaminhado ao escritório', $this->ultima());
    }

    public function test_nota_sem_confirmacao_nao_interrompe_as_demais_e_situacao_mostra_a_lista(): void
    {
        $this->emissaoReal(['250.00']);
        $this->enviarLista($this->tres());
        $this->enviar('sim');
        $this->assertSame(['emitida', 'incerta', 'emitida'], $this->linhas()->pluck('estado')->all());
        $this->enviar('as notas já saíram?');
        $this->assertStringContainsString('2 de 3 notas emitidas', $this->ultima());
        $this->assertStringContainsString('não peça de novo', $this->ultima());
    }

    public function test_resumo_vencido_ou_configuracao_alterada_nao_emite(): void
    {
        $this->enviarLista($this->tres());
        $this->travel(31)->minutes();
        $this->enviar('sim');
        $this->assertSame('aguardando_confirmacao', $this->lista()->estado);
        Configuracao::daEmpresa($this->empresa)->increment('versao');
        $this->enviar('sim');
        $this->assertSame('aguardando_confirmacao', $this->lista()->estado);
        $this->enviar('sim');
        $this->assertCount(3, $this->linhas());
    }

    public function test_foto_de_lista_e_caminho_por_ia_ligada(): void
    {
        $binario = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a5WQAAAAASUVORK5CYII=');
        $foto = ['imageMessage' => ['mimetype' => 'image/png', 'fileLength' => strlen($binario), 'caption' => '']];
        $this->whatsapp->midia = ['base64' => base64_encode($binario), 'mime' => 'image/png'];
        $this->ia(['titulares' => 3, 'legivel' => true, 'nome' => null], ['lista' => true, 'itens' => $this->tres(), 'total' => '']);
        $this->mandar($foto);
        $this->assertStringContainsString('3 notas · Total: R$ 2.555,00', $this->ultima());
        $this->enviar('cancelar');

        LiberacaoEmissorVirtual::definir($this->operadora->id, 'rascunho', null, null);
        \App\Models\EmissorVirtual\Liberacao::query()->where('empresa_operadora_id', $this->operadora->id)->update(['ia_caminho' => 'ligada']);
        $vazio = array_fill_keys(['documento', 'nome_cliente', 'valor', 'servico', 'complemento', 'email', 'numero_nota'], null) + ['periodo' => ['inicio' => null, 'fim' => null], 'endereco' => []];
        $this->ia(['caminho' => 'nova_nota', 'voltar_para' => null, 'dados' => $vazio, 'ultima_nota' => false, 'parece_confirmacao' => false, 'confianca' => 'alta',
            'midia' => ['tipo' => 'outro', 'legivel' => true, 'titulares' => 3, 'trechos' => '', 'valor_literal' => null]], ['lista' => true, 'itens' => $this->tres(), 'total' => '']);
        $this->mandar($foto);
        $this->assertStringContainsString('3 notas · Total: R$ 2.555,00', $this->ultima());
        $this->assertSame(2, ConsumoIa::query()->where('modalidade', 'lista')->where('status', 'sucesso')->count());
    }

    public function test_pedido_aberto_nao_e_perdido_e_arquivo_que_nao_e_lista_segue_o_caminho_normal(): void
    {
        $this->enviar('nota para a Ana Souza Lima');
        $this->enviarLista($this->tres());
        $this->assertStringContainsString('já tem um pedido aberto', $this->ultima());
        $this->assertNotEmpty($this->lista()->dados['tomador_id'] ?? $this->lista()->dados['nome_busca'] ?? null);
        $this->enviar('cancelar');
        $this->enviarLista([], '', "Contrato\n529.982.247-25\n111.444.777-35\nR$ 10,00\nR$ 20,00", false);
        $this->assertStringContainsString('Não consegui ler com segurança', $this->ultima());
    }

    public function test_painel_mostra_a_lista_e_outro_escritorio_nao_ve(): void
    {
        $this->enviarLista($this->tres());
        $this->enviar('sim');
        $id = $this->lista()->id;
        Livewire::test(PainelEmissorVirtual::class)->set('filtroEstado', '')->assertSee('Lista com 3 notas')->assertSee('Lista concluída')
            ->call('abrirDetalhe', $id)->assertSee('Notas da lista')->assertSee('2 - Bruno Costa Reis');
        $outra = EmpresasOperadora::factory()->create(['ativo' => true]);
        $this->actingAs(User::factory()->create(['empresa_operadora_id' => $outra->id, 'role' => 'admin', 'ativo' => true]));
        $this->assertSame(0, Solicitacao::query()->where('empresa_operadora_id', $outra->id)->count());
        $this->assertNull(Solicitacao::query()->find($id));
    }

    public function test_ajuste_so_reconhece_pedido_sobre_linhas(): void
    {
        $listas = app(ListaEmissorVirtual::class);
        $this->assertSame(['acao' => 'tirar', 'numeros' => [3, 5]], $listas->ajuste('Tirar a 3 e a 5'));
        $this->assertSame(['acao' => 'incluir', 'numeros' => [2]], $listas->ajuste('INCLUIR 2'));
        $this->assertSame(['acao' => 'tirar', 'numeros' => [1, 2, 4]], $listas->ajuste('retira as linhas 1, 2 e 4'));
        foreach (['tirar nota para João de 300 reais', 'sim', '3', 'incluir 1500'] as $texto) {
            $this->assertNull($listas->ajuste($texto), $texto);
        }
    }

    private function enviarPlanilha(string $conteudo, string $nome = 'recebimentos.csv', string $mime = 'text/comma-separated-values'): void
    {
        $this->ia();
        $this->whatsapp->midia = ['base64' => base64_encode($conteudo), 'mime' => $mime];
        $this->mandar(['documentMessage' => ['mimetype' => $mime, 'fileName' => $nome, 'fileLength' => strlen($conteudo)]]);
    }

    public function test_planilha_pelo_whatsapp_usa_o_leitor_da_plataforma_sem_ia(): void
    {
        $this->emissaoReal();
        $this->enviarPlanilha("Relatório\nCliente (contratante);Pagador;CPF / CNPJ;Valor pago\nAna Souza Lima;Ana Souza Lima;529.982.247-25;1.500,00\nBruno Costa Reis;Outro Pagador;111.444.777-35;250,00\nTotal;;;1.750,00\n");
        $this->assertStringContainsString('1 - Ana Souza Lima (•••.982.247-••) - R$ 1.500,00', $this->ultima());
        $this->assertStringContainsString('2 notas · Total: R$ 1.750,00', $this->ultima());
        Http::assertNothingSent();
        $this->enviar('sim');
        $this->assertSame(['1500.00', '250.00'], Nota::daEmpresa($this->empresa)->orderBy('id')->get()->map(fn ($n) => (string) $n->valor)->all());
    }

    public function test_excel_pelo_whatsapp_com_margem_e_numeros(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ev-');
        $livro = new \PhpOffice\PhpSpreadsheet\Spreadsheet;
        $livro->getActiveSheet()->fromArray([[null, 'Recebimentos'], [null, 'Cliente', 'CPF', 'Valor pago'],
            [null, 'Ana Souza Lima', '529.982.247-25', 1500], [null, 'Carla Dias Melo', '123.456.789-09', 805.5], [null, 'Total', null, '=SUM(D3:D4)']]);
        (new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($livro))->save($path);
        $conteudo = (string) file_get_contents($path);
        unlink($path);
        $this->enviarPlanilha($conteudo, 'Recebimentos.XLSX', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('2 notas · Total: R$ 2.305,50', $this->ultima());
    }

    public function test_planilha_com_endereco_cadastra_o_cliente_novo(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->emissaoReal();
        $this->enviarPlanilha("Nome;CPF;Valor;Endereço completo\nAna Souza Lima;529.982.247-25;10,00;\nDiego Alves Prado;987.654.321-00;20,00;Rua Exemplo, 10, Centro, Santa Maria - RS, 97010-000\n");
        $this->assertStringContainsString('2 notas', $this->ultima());
        $this->enviar('sim');
        $novo = Tomador::daEmpresa($this->empresa)->where('documento', '98765432100')->sole();
        $this->assertSame(['97010000', 'Rua Exemplo', '10', '4316907'], [$novo->cep, $novo->logradouro, $novo->numero, $novo->codigo_municipio_ibge]);
    }

    public function test_planilha_irreconhecivel_ou_nao_liberada_explica_sem_criar_nota(): void
    {
        $this->enviarPlanilha("a;b\n1;2\n");
        $this->assertStringContainsString('Não consegui reconhecer essa planilha', $this->ultima());
        Configuracao::daEmpresa($this->empresa)->update(['aceita_pdf' => false]);
        $this->enviarPlanilha("Nome;CPF;Valor\nAna Souza Lima;529.982.247-25;10,00\n");
        $this->assertStringContainsString('apenas mensagens de texto', $this->ultima());
        $this->assertSame(0, Nota::daEmpresa($this->empresa)->count());
    }

    /** CPF fictício válido a partir de um número. */
    private function cpf(int $n): string
    {
        $d = str_pad((string) (300000000 + $n), 9, '0', STR_PAD_LEFT);
        foreach ([10, 11] as $peso) {
            $soma = 0;
            for ($i = 0; $i < $peso - 1; $i++) {
                $soma += (int) $d[$i] * ($peso - $i);
            }
            $d .= (string) ($soma * 10 % 11 % 10);
        }

        return $d;
    }

    private function planilhaDe(int $linhas): string
    {
        $letras = fn (int $n) => strtr(str_pad((string) $n, 3, '0', STR_PAD_LEFT), '0123456789', 'abcdefghij');
        $csv = "Nome;CPF;Valor;Endereço completo\n";
        for ($i = 1; $i <= $linhas; $i++) {
            $csv .= 'Cliente '.ucfirst($letras($i)).' da Silva Pereira;'.$this->cpf($i).";10,00;Rua Exemplo, 10, Centro, Santa Maria - RS, 97010-000\n";
        }

        return $csv."Total;;".($linhas * 10).",00\n";
    }

    public function test_planilha_com_200_linhas_divide_o_resumo_e_um_sim_confirma_todas(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->enviarPlanilha($this->planilhaDe(200));
        $partes = $this->whatsapp->enviadas;
        $this->assertGreaterThan(1, count($partes));
        foreach ($partes as $p) {
            $this->assertLessThanOrEqual(\App\Services\EmissorVirtual\MensageiroEmissorVirtual::MAXIMO_CARACTERES, mb_strlen($p));
        }
        $this->assertSame(range(1, 200), array_map('intval', preg_match_all('/^(\d+) - Cliente/m', implode("\n", $partes), $m) ? $m[1] : []), 'Nenhuma linha se perde nem se repete.');
        $this->assertStringContainsString('200 notas · Total: R$ 2.000,00', $this->ultima());
        $this->assertStringContainsString('Responda *SIM*', $this->ultima());

        $this->enviar('tirar 120 e 7');
        $this->assertStringContainsString('198 notas', $this->ultima());
        $this->enviar('sim');
        $this->assertCount(198, $this->linhas());
        $this->assertSame([], $this->linhas()->pluck('dados.lista_numero')->intersect([7, 120])->all());
    }

    public function test_sim_nao_vale_quando_uma_parte_do_resumo_nao_foi_entregue(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $original = $this->whatsapp;
        $falha = new class($original) implements TransporteWhatsapp {
            public int $n = 0;
            public function __construct(private object $w) {}
            public function conectar($canal): ?string { return null; }
            public function configurarWebhook($canal): void {}
            public function estado($canal): array { return ['estado' => 'open', 'numero' => null]; }
            public function desconectar($canal): void {}
            public function enviarTexto($canal, string $numero, string $texto): ?string { if (++$this->n === 2) { throw new \RuntimeException('falha'); } return $this->w->enviarTexto($canal, $numero, $texto); }
            public function enviarDocumento($canal, string $numero, string $base64, string $nomeArquivo, string $legenda): ?string { return null; }
            public function baixarMidia($canal, array $dados): ?array { return $this->w->midia; }
        };
        $this->app->instance(TransporteWhatsapp::class, $falha);
        $this->enviarPlanilha($this->planilhaDe(150));
        $this->assertCount(1, $original->enviadas, 'Depois da falha, o restante do resumo não sai.');
        $this->enviar('sim');
        $this->assertCount(0, $this->linhas());
        $this->assertStringContainsString('Responda *SIM*', $this->ultima(), 'O resumo é enviado de novo.');
    }

    public function test_planilha_acima_de_200_linhas_informa_o_limite(): void
    {
        $this->enviarPlanilha($this->planilhaDe(201));
        $this->assertStringContainsString('até 200 linhas', $this->ultima());
        $this->assertCount(0, $this->linhasDaOperadora());
    }

    public function test_linhas_pendentes_sao_corrigidas_pela_conversa_ate_o_sim(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->emissaoReal();
        $this->enviarPlanilha("Nome;CPF;Valor;Situação\nAna Souza Lima;529.982.247-00;10,00;Cliente já consta no emissor\nDiego Alves Prado;987.654.321-00;20,00;Primeira nota\nCarla Dias Melo;123.456.789-09;;Cliente já consta\n");
        $this->assertStringContainsString('nenhuma nota está pronta', $this->ultima());
        $this->assertStringContainsString('Prestador: Escritório Exemplo', $this->ultima());
        $this->assertStringContainsString('2 - Diego Alves Prado - R$ 20,00: falta o endereço completo do cliente', $this->ultima());
        $this->assertStringContainsString('*2 Rua das Flores, 120', $this->ultima());
        $this->assertSame('coletando', $this->lista()->estado, 'A lista continua aberta para correção.');

        $this->enviar('e agora?');
        $this->assertStringContainsString('falta corrigir as linhas 1, 2, 3', $this->ultima());
        $this->enviar('sim');
        $this->assertCount(0, $this->linhas());
        $this->enviar('1 cpf 111.111.111-11');
        $this->assertStringContainsString('não é válido', $this->ultima());
        $this->enviar("1 cpf 529.982.247-25\n3 valor 805,00");
        $this->assertStringContainsString('2 notas · Total: R$ 815,00', $this->ultima());
        // Só a linha 2 falta: o número pode ser omitido.
        $this->enviar('Rua Exemplo, 10, Centro, Santa Maria - RS, 97010-000');
        $this->assertStringContainsString('2 - Diego Alves Prado (•••.654.321-••) - R$ 20,00 · cadastro novo', $this->ultima());
        $this->enviar('o valor da linha 2 é 25 reais');
        $this->assertStringContainsString('3 notas · Total: R$ 840,00', $this->ultima());
        $this->enviar('1 Rua Outra, 9, Centro, Santa Maria - RS, 97010-000');
        $this->assertStringContainsString('já tem endereço completo no cadastro', $this->ultima());
        $this->assertSame('aguardando_confirmacao', $this->lista()->estado, 'Correção recusada não invalida o resumo.');
        $this->enviar('sim');
        $this->assertSame(['emitida', 'emitida', 'emitida'], $this->linhas()->pluck('estado')->all());
        $this->assertSame(['10.00', '25.00', '805.00'], Nota::daEmpresa($this->empresa)->orderBy('id')->get()->map(fn ($n) => (string) $n->valor)->all());
        $this->assertSame(['Rua Exemplo', '10', 'Centro'], array_values(Tomador::daEmpresa($this->empresa)->where('documento', '98765432100')->sole()->only(['logradouro', 'numero', 'bairro'])));
    }

    public function test_endereco_em_partes_e_cadastro_inativo_ou_incompleto(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        Tomador::daEmpresa($this->empresa)->where('documento', '52998224725')->update(['ativo' => false]);
        Tomador::daEmpresa($this->empresa)->where('documento', '11144477735')->update(['numero' => null]);
        $this->enviarPlanilha("Nome;CPF;Valor\nAna Souza Lima;529.982.247-25;10,00\nBruno Costa Reis;111.444.777-35;20,00\n");
        $this->assertStringContainsString('1 - Ana Souza Lima - R$ 10,00: tomador cadastrado está inativo', $this->ultima());
        $this->assertStringContainsString('falta no endereço: número', $this->ultima());
        $this->enviar('2 número 45');
        $this->assertStringContainsString('1 nota · Total: R$ 20,00', $this->ultima());
        $this->enviar('sim');
        $bruno = Tomador::daEmpresa($this->empresa)->where('documento', '11144477735')->sole();
        $this->assertSame(['45', 'Rua Exemplo'], [$bruno->numero, $bruno->logradouro]);
    }

    public function test_correcao_so_reconhece_dado_de_uma_linha(): void
    {
        $listas = app(ListaEmissorVirtual::class);
        $this->assertSame([['numero' => 2, 'campo' => 'valor', 'valor' => '1500.00']], $listas->correcoes('2 valor 1.500'));
        $this->assertSame([['numero' => 2, 'campo' => 'valor', 'valor' => '350.00']], $listas->correcoes('na linha 2 coloca 350 reais'));
        $this->assertSame([['numero' => 12, 'campo' => 'documento', 'valor' => '52998224725']], $listas->correcoes('12 - 529.982.247-25'));
        $this->assertSame([['numero' => 4, 'campo' => 'nome', 'valor' => 'Maria da Silva']], $listas->correcoes('4 nome: Maria da Silva'));
        $this->assertSame([['numero' => 1, 'campo' => 'endereco', 'valor' => ['cep' => '97010000']]], $listas->correcoes('1 97010-000'));
        $this->assertSame([['numero' => 1, 'campo' => 'endereco', 'valor' => ['texto' => 'Rua A, 120, Centro, Santa Maria - RS, 97010-000']]],
            $listas->correcoes("1 Rua A\n120, Centro\nSanta Maria - RS\n97010-000"));
        foreach (['sim', '3', '2 notas?', '1 nota para a Ana de 90 reais', 'minhas notas de hoje', 'emite uma nota para a Ana de 90 reais', '2 500', 'tirar 3', '10 de janeiro'] as $texto) {
            $this->assertNull($listas->correcoes($texto), $texto);
        }
    }

    public function test_lista_de_outra_empresa_mostra_o_prestador_e_avisa(): void
    {
        Tomador::daEmpresa($this->empresa)->delete();
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->enviarLista($this->tres());
        $this->assertStringContainsString('Prestador: Escritório Exemplo', $this->ultima());
        $this->assertStringContainsString('nenhum destes clientes está no cadastro de Escritório Exemplo', $this->ultima());
        $this->assertStringContainsString('autorizar este número nela', $this->ultima());
    }

    private function segundaEmpresa(): Empresa
    {
        $outra = Empresa::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'ativo' => true, 'nome' => 'Segunda Empresa', 'razao_social' => 'Segunda Empresa Ltda']);
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarConfiguracao($outra->id, ['habilitado_preparo' => true]);
        $servico = $preparo->salvarServico($outra->id, null, ['codigo' => 'S1', 'nome' => 'Consultoria', 'descricao' => 'Consultoria mensal', 'codigo_tributacao_nacional' => '171401', 'ativo' => true]);
        $config = app(ConfiguracaoEmissorVirtual::class);
        $config->salvar($outra->id, ['servicos_permitidos' => [$servico->id], 'servico_padrao_id' => $servico->id, 'complemento_descricao' => 'opcional', 'responsavel_id' => $this->admin->id], null);
        Configuracao::daEmpresa($outra)->update(['ativo' => true, 'aceita_pdf' => true, 'permite_cadastro_tomador' => true]);
        $config->adicionarRemetente($outra->id, self::NUMERO, 'Recepção', $this->admin->id);

        return $outra;
    }

    public function test_numero_com_varias_empresas_pergunta_na_lista_e_permite_trocar(): void
    {
        $outra = $this->segundaEmpresa();
        $this->enviarLista($this->tres());
        $this->assertStringContainsString('Encontrei clientes dela no cadastro de *Escritório Exemplo*', $this->ultima());
        $this->assertStringContainsString('Para qual empresa é a nota?', $this->ultima());
        $this->assertNull($this->lista()->empresa_id, 'O cadastro dos clientes não decide a empresa.');
        $this->enviar('Escritório Exemplo');
        $this->assertStringContainsString('Prestador: Escritório Exemplo', $this->ultima());
        $this->assertStringContainsString('3 notas · Total: R$ 2.555,00', $this->ultima());
        $this->assertSame($this->empresa->id, (int) $this->lista()->empresa_id);
        $this->enviar('trocar empresa');
        $this->assertStringContainsString('Segunda Empresa Ltda', $this->ultima());
        $this->enviar('sim');
        $this->assertCount(0, $this->linhas(), 'O resumo da outra empresa não vale mais.');
        $this->enviar('Segunda Empresa Ltda');
        $this->assertStringContainsString('Prestador: Segunda Empresa Ltda', $this->ultima());
        $this->assertStringContainsString('nenhum destes clientes está no cadastro de Segunda Empresa Ltda', $this->ultima());
        $this->assertSame($outra->id, (int) $this->lista()->empresa_id);
    }

    public function test_numero_com_varias_empresas_pergunta_quando_nao_ha_clientes_em_nenhuma(): void
    {
        $this->segundaEmpresa();
        Tomador::daEmpresa($this->empresa)->delete();
        $this->enviarPlanilha("Nome;CPF;Valor\nAna Souza Lima;529.982.247-25;10,00\nBruno Costa Reis;111.444.777-35;20,00\n");
        $this->assertStringContainsString('Para qual empresa é a nota?', $this->ultima());
        $this->enviar('2');
        $this->assertStringContainsString('Li a lista', $this->ultima());
        $this->assertStringContainsString('Prestador:', $this->ultima());
        $this->assertCount(2, $this->lista()->dados['lista']['itens']);
    }

    public function test_segunda_lista_da_conversa_usa_a_empresa_escolhida_e_pergunta_se_os_clientes_sao_de_outra(): void
    {
        $this->segundaEmpresa();
        $this->enviarLista($this->tres());
        $this->enviar('Escritório Exemplo');
        $this->enviar('cancelar');
        $this->enviarLista($this->tres());
        $this->assertStringContainsString('Vou usar *Escritório Exemplo*, a empresa desta conversa', $this->ultima());
        $this->assertStringContainsString('Prestador: Escritório Exemplo', $this->ultima());
        $this->enviar('trocar empresa');
        $this->enviar('Segunda Empresa Ltda');
        $this->enviar('cancelar');
        $this->enviarLista($this->tres());
        $this->assertStringContainsString('Para qual empresa é a nota?', $this->ultima());
    }

    private function linhasDaOperadora(): \Illuminate\Support\Collection
    {
        return Solicitacao::query()->where('empresa_operadora_id', $this->operadora->id)->where('estado', 'aguardando_confirmacao')->get();
    }

    public function test_conversa_nao_altera_a_lista_nem_invalida_o_resumo(): void
    {
        $this->enviarLista($this->tres(), 'R$ 2.555,00');
        $s = $this->lista();
        [$dados, $hash] = [$s->dados['lista'], $s->resumo_hash];
        $this->assertSame('aguardando_confirmacao', $s->estado);
        foreach (['te mando em 10 minutos', 'já passei essa informação', 'por que precisa disso?', 'não é isso'] as $frase) {
            $this->enviar($frase);
            $s->refresh();
            $this->assertEquals([$dados, $hash, 'aguardando_confirmacao'], [$s->dados['lista'], $s->resumo_hash, $s->estado], $frase);
            $this->assertStringContainsString('SIM', $this->ultima());
        }
    }
}
