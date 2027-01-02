<?php

namespace Tests\Feature;

use App\Models\ConfiguracaoPlataforma;
use App\Models\Empresa;
use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\ConsumoIa;
use App\Models\EmissorVirtual\Evento;
use App\Models\EmissorVirtual\Solicitacao;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Servico;
use App\Models\User;
use App\Services\EmissorVirtual\ClienteIaEmissorVirtual;
use App\Services\EmissorVirtual\ConfiguracaoEmissorVirtual;
use App\Services\EmissorVirtual\InterpretadorMensagem;
use App\Services\EmissorVirtual\LiberacaoEmissorVirtual;
use App\Services\EmissorVirtual\TransporteWhatsapp;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Plataforma\CredenciaisPlataforma;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Etapa 6c: a IA decide o caminho quando os atalhos não resolvem; sempre com IA simulada, nunca a real. */
class EmissorVirtualDecisaoIaTenantTest extends TestCase
{
    use DatabaseTransactions;

    private const NUMERO = '5555991113333';

    private EmpresasOperadora $operadora;
    private Empresa $empresa;
    private User $admin;
    private Canal $canal;
    private object $whatsapp;
    private int $sequencia = 0;

    /** Respostas da IA simulada, na ordem das chamadas. */
    private array $decisoes = [];

    private array $respostasAntesIa = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['emissor_virtual.ia.conferir_resumo' => false]); // Aqui se mede só a decisão; a conferência tem testes próprios.
        ConfiguracaoPlataforma::query()->create(['chave' => CredenciaisPlataforma::WEBHOOK, 'valor' => 'segredo-teste']);
        $this->whatsapp = new class implements TransporteWhatsapp {
            public array $enviadas = [];
            public ?array $midia = null;
            public int $downloads = 0;
            public function conectar($canal): ?string { return null; }
            public function configurarWebhook($canal): void {}
            public function estado($canal): array { return ['estado' => 'open', 'numero' => null]; }
            public function desconectar($canal): void {}
            public function enviarTexto($canal, string $numero, string $texto): ?string { $this->enviadas[] = [$numero, $texto]; return 'out-'.count($this->enviadas); }
            public function enviarDocumento($canal, string $numero, string $base64, string $nomeArquivo, string $legenda): ?string { $this->enviadas[] = [$numero, 'PDF:'.$nomeArquivo]; return 'doc-'.count($this->enviadas); }
            public function baixarMidia($canal, array $dados): ?array { $this->downloads++; return $this->midia; }
        };
        $this->app->instance(TransporteWhatsapp::class, $this->whatsapp);

        $this->operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        LiberacaoEmissorVirtual::definir($this->operadora->id, 'rascunho', null, null);
        LiberacaoEmissorVirtual::definirIaCaminho($this->operadora->id, 'ligada', null);
        $this->admin = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'admin', 'ativo' => true]);
        $this->actingAs($this->admin);
        $this->empresa = Empresa::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'ativo' => true, 'razao_social' => 'Clínica Exemplo']);
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarConfiguracao($this->empresa->id, ['habilitado_preparo' => true]);
        $servico = $preparo->salvarServico($this->empresa->id, null, ['codigo' => 'C1', 'nome' => 'Consulta', 'descricao' => 'Consulta médica', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);
        $preparo->salvarTomador($this->empresa->id, null, ['documento' => '52998224725', 'nome' => 'Maria Oliveira', 'ativo' => true,
            'cep' => '97010000', 'logradouro' => 'Rua Exemplo', 'numero' => '123', 'bairro' => 'Centro', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS']);
        $config = app(ConfiguracaoEmissorVirtual::class);
        $config->salvar($this->empresa->id, ['servicos_permitidos' => [$servico->id], 'servico_padrao_id' => $servico->id,
            'complemento_descricao' => 'opcional', 'responsavel_id' => $this->admin->id], null);
        Configuracao::daEmpresa($this->empresa)->update(['ativo' => true]);
        $config->adicionarRemetente($this->empresa->id, self::NUMERO, 'Recepção', $this->admin->id);
        $this->canal = Canal::query()->create(['empresa_operadora_id' => $this->operadora->id, 'nome_instancia' => 'ev-decisao-'.$this->operadora->id, 'estado' => 'conectado', 'numero' => '5555999990000']);
    }

    private function enviar(string $texto): void
    {
        $this->postJson(route('webhooks.emissor-virtual'), ['event' => 'messages.upsert', 'instance' => $this->canal->nome_instancia, 'data' => [
            'key' => ['remoteJid' => self::NUMERO.'@s.whatsapp.net', 'fromMe' => false, 'id' => 'DEC'.(++$this->sequencia)],
            'message' => ['conversation' => $texto],
        ]], ['x-emissor-virtual-token' => app(CredenciaisPlataforma::class)->tokenWebhook($this->canal->nome_instancia)])->assertOk();
    }

    private function enviarAnexo(string $tipo, string $legenda = '', ?string $binario = null): void
    {
        $binario ??= $tipo === 'pdf' ? "%PDF-1.4\n1 0 obj\n<< /Type /Page >>\nendobj\n%%EOF\n"
            : base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a5WQAAAAASUVORK5CYII=');
        $mime = $tipo === 'pdf' ? 'application/pdf' : 'image/png';
        $this->whatsapp->midia = ['base64' => base64_encode($binario), 'mime' => $mime];
        $this->postJson(route('webhooks.emissor-virtual'), ['event' => 'messages.upsert', 'instance' => $this->canal->nome_instancia, 'data' => [
            'key' => ['remoteJid' => self::NUMERO.'@s.whatsapp.net', 'fromMe' => false, 'id' => 'DEC'.(++$this->sequencia)],
            'message' => [($tipo === 'pdf' ? 'documentMessage' : 'imageMessage') => [
                'mimetype' => $mime, 'fileLength' => strlen($binario), 'caption' => $legenda,
            ]],
        ]], ['x-emissor-virtual-token' => app(CredenciaisPlataforma::class)->tokenWebhook($this->canal->nome_instancia)])->assertOk();
    }

    private function decisaoAnexo(string $caminho, array $dados = [], array $midia = [], bool $confirmacao = false): array
    {
        return $this->decisao($caminho, $dados, 'alta', $confirmacao) + ['midia' => array_merge([
            'tipo' => 'pedido', 'legivel' => true, 'titulares' => 1,
            'trechos' => 'Maria Oliveira CPF 529.982.247-25 Consulta R$ 350,00', 'valor_literal' => '350,00',
        ], $midia)];
    }

    private function ultimaResposta(): string
    {
        return (string) (end($this->whatsapp->enviadas)[1] ?? '');
    }

    private function solicitacao(): Solicitacao
    {
        return Solicitacao::query()->where('empresa_operadora_id', $this->operadora->id)->latest('id')->firstOrFail();
    }

    /** IA simulada: cada chamada devolve a próxima decisão da fila (texto cru para simular resposta fora do esquema). */
    private function ia(array|string ...$decisoes): void
    {
        app(CredenciaisPlataforma::class)->definir(CredenciaisPlataforma::IA_CLAUDE, 'chave-teste-claude', null);
        $this->decisoes = $decisoes;
        Http::fake(['api.anthropic.com/*' => function (Request $r) {
            if (str_contains(json_encode($r->data()), 'Clientes cadastrados')) {
                return Http::response([], 500); // Identificação do cliente: sem a IA, vale a escrita parecida.
            }
            $this->respostasAntesIa[] = count($this->whatsapp->enviadas);
            $d = array_shift($this->decisoes) ?? $this->decisao('fora_do_assunto');

            return Http::response(['content' => [['type' => 'text', 'text' => is_string($d) ? $d : json_encode($d)]],
                'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 900, 'output_tokens' => 60]]);
        }]);
    }

    private function decisao(string $caminho, array $dados = [], string $confianca = 'alta', bool $confirmacao = false, ?string $voltar = null): array
    {
        return [
            'caminho' => $caminho, 'voltar_para' => $voltar,
            'dados' => array_merge(['documento' => null, 'nome_cliente' => null, 'valor' => null, 'servico' => null, 'complemento' => null,
                'email' => null, 'numero_nota' => null, 'periodo' => ['inicio' => null, 'fim' => null], 'endereco' => []], $dados),
            'parece_confirmacao' => $confirmacao, 'confianca' => $confianca,
        ];
    }

    private function segundaEmpresa(): Empresa
    {
        $outra = Empresa::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'ativo' => true, 'razao_social' => 'Segunda Empresa']);
        $preparo = app(PreparacaoNfse::class);
        $preparo->salvarConfiguracao($outra->id, ['habilitado_preparo' => true]);
        $servico = $preparo->salvarServico($outra->id, null, ['codigo' => 'S1', 'nome' => 'Consulta', 'descricao' => 'Consulta médica', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);
        $preparo->salvarTomador($outra->id, null, ['documento' => '52998224725', 'nome' => 'Maria Oliveira', 'ativo' => true,
            'cep' => '97010000', 'logradouro' => 'Rua Exemplo', 'numero' => '123', 'bairro' => 'Centro', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS']);
        $config = app(ConfiguracaoEmissorVirtual::class);
        $config->salvar($outra->id, ['servicos_permitidos' => [$servico->id], 'servico_padrao_id' => $servico->id,
            'complemento_descricao' => 'opcional', 'responsavel_id' => $this->admin->id], null);
        Configuracao::daEmpresa($outra)->update(['ativo' => true, 'aceita_imagem' => true]);
        $config->adicionarRemetente($outra->id, self::NUMERO, 'Recepção', $this->admin->id);

        return $outra;
    }

    public function test_foto_com_duas_empresas_pergunta_e_so_e_lida_depois_da_escolha(): void
    {
        $outra = $this->segundaEmpresa();
        $this->ia($this->decisaoAnexo('nova_nota', ['documento' => '52998224725', 'valor' => '350.00']));
        $this->enviarAnexo('imagem');
        $this->assertStringContainsString('Para qual empresa é a nota?', $this->ultimaResposta());
        $this->assertSame([0, 0], [$this->decisoes(), $this->whatsapp->downloads]);
        $this->enviar('Segunda Empresa');
        $s = $this->solicitacao();
        $this->assertSame([$outra->id, 'aguardando_confirmacao', '350.00'], [(int) $s->empresa_id, $s->estado, $s->resumo['valor'] ?? null]);
        $this->assertSame(1, $this->decisoes());
    }

    public function test_dados_lidos_pela_ia_continuam_depois_da_escolha_da_empresa(): void
    {
        $outra = $this->segundaEmpresa();
        $this->ia($this->decisao('nova_nota', ['nome_cliente' => 'Maria Oliveira', 'valor' => '200.00']));
        $this->enviar('preciso emitir uma nota para a maria oliveira de duzentos reais');
        $this->assertStringContainsString('Para qual empresa é a nota?', $this->ultimaResposta());
        $this->enviar('Segunda Empresa');
        $s = $this->solicitacao();
        $this->assertSame([$outra->id, 'aguardando_confirmacao', '200.00'], [(int) $s->empresa_id, $s->estado, $s->resumo['valor'] ?? null]);
    }

    private function decisoes(): int
    {
        return ConsumoIa::query()->where('empresa_operadora_id', $this->operadora->id)->where('modalidade', 'decisao')->count();
    }

    public function test_print_de_pedido_classifica_e_extrai_em_uma_decisao_sem_emitir(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['aceita_imagem' => true]);
        $this->ia($this->decisaoAnexo('nova_nota', ['nome_cliente' => 'Maria Oliveira', 'documento' => '52998224725', 'valor' => '350.00', 'servico' => 'Consulta']));
        $this->enviarAnexo('imagem');

        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertSame('350.00', $s->resumo['valor']);
        $this->assertSame('documento_enviado', $s->dados['origens']['valor']);
        $this->assertSame(1, $this->decisoes());
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => $r['messages'][0]['content'][0]['type'] === 'image'
            && isset($r['output_config']['format']['schema']['properties']['midia']));
        $this->assertStringNotContainsString('trechos', json_encode($s->dados));
        $this->assertSame(0, Nota::query()->count());
    }

    public function test_pdf_cadastral_prepara_pedido_sem_usar_numeros_do_documento_como_valor(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['aceita_pdf' => true]);
        $this->ia($this->decisaoAnexo('nova_nota', ['documento' => '52998224725', 'nome_cliente' => 'Maria Oliveira'], [
            'tipo' => 'cadastro', 'trechos' => 'Maria Oliveira CPF 529.982.247-25', 'valor_literal' => null,
        ]));
        $this->enviarAnexo('pdf');

        $this->assertSame('valor', $this->solicitacao()->dados['aguardando']);
        Http::assertSent(fn (Request $r) => $r['messages'][0]['content'][0]['type'] === 'document');
        $this->enviar('350');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        Http::assertSentCount(1);
        $this->assertSame(0, Nota::query()->count());
    }

    public function test_anexo_ambiguo_ilegivel_ou_sem_evidencia_nao_abre_pedido(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['aceita_imagem' => true]);
        $dados = ['documento' => '52998224725', 'valor' => '350.00'];
        $this->ia(
            $this->decisaoAnexo('nova_nota', $dados, ['titulares' => 2]),
            $this->decisaoAnexo('nova_nota', $dados, ['legivel' => false]),
            $this->decisaoAnexo('nova_nota', $dados, ['valor_literal' => '500,00']),
            $this->decisaoAnexo('nova_nota', $dados, ['tipo' => 'cadastro']),
            $this->decisaoAnexo('nova_nota', $dados, ['trechos' => 'CPF 529.982.247-25 R$ 350,00 ou R$ 500,00']),
        );
        for ($i = 0; $i < 5; $i++) {
            $this->enviarAnexo('imagem');
            $this->assertStringContainsString('por texto', $this->ultimaResposta());
            $this->assertSame(0, Solicitacao::query()->where('empresa_operadora_id', $this->operadora->id)->count());
        }
        $this->assertSame(5, $this->decisoes());
    }

    public function test_anexo_nao_confirma_cancela_nem_altera_valor_ja_definido(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['aceita_imagem' => true]);
        $this->ia(
            $this->decisaoAnexo('continuar', [], [], true),
            $this->decisaoAnexo('cancelar_nota'),
            $this->decisaoAnexo('corrigir', ['valor' => '500.00'], ['trechos' => 'R$ 500,00', 'valor_literal' => '500,00', 'titulares' => 0]),
            $this->decisaoAnexo('continuar', ['valor' => '350.00']),
        );
        $this->enviar('CPF 529.982.247-25, 350');
        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->enviarAnexo('imagem', 'SIM');
        $this->enviarAnexo('imagem', 'CANCELAR');
        $this->enviarAnexo('imagem');
        $this->assertSame($s->resumo_hash, $s->fresh()->resumo_hash);
        $this->enviarAnexo('imagem', 'SIM');
        $this->assertSame('aguardando_confirmacao', $s->fresh()->estado);
        $this->assertSame('350.00', $s->fresh()->resumo['valor']);
        $this->assertSame(0, Nota::query()->count());
        $this->assertSame(4, $this->decisoes());
    }

    public function test_ia_desligada_conserva_leitura_cadastral_anterior(): void
    {
        LiberacaoEmissorVirtual::definirIaCaminho($this->operadora->id, 'desligada', null);
        Configuracao::daEmpresa($this->empresa)->update(['aceita_imagem' => true]);
        $this->ia(['documento' => '52998224725', 'nome' => 'Maria Oliveira', 'titulares' => 1, 'legivel' => true]);
        $this->enviarAnexo('imagem', '350');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->assertSame(0, $this->decisoes());
        Http::assertSentCount(1);
    }

    public function test_midia_desabilitada_ou_mime_invalido_nao_chama_ia(): void
    {
        $this->ia();
        $this->enviarAnexo('imagem');
        $this->assertSame(0, $this->whatsapp->downloads);
        Configuracao::daEmpresa($this->empresa)->update(['aceita_imagem' => true]);
        $this->enviarAnexo('imagem', '', 'nao e imagem');
        $this->assertSame(1, $this->whatsapp->downloads);
        Http::assertNothingSent();
    }

    public function test_sombra_preserva_resposta_e_registra_divergencia_sem_dados_fiscais(): void
    {
        LiberacaoEmissorVirtual::definirIaCaminho($this->operadora->id, 'sombra', null);
        $this->ia($this->decisao('ajuda', ['documento' => '52998224725']), $this->decisao('consultar_notas'));
        $this->enviar('notas de hoje');
        $this->assertSame(0, $this->decisoes(), 'Atalhos também são dispensados no modo sombra.');
        $mensagem = 'quero ver as notas de hoje por favor se não for incômodo';
        $this->enviar($mensagem);
        $this->assertSame('Nenhuma nota emitida hoje até agora.', $this->ultimaResposta());
        $this->assertSame(count($this->whatsapp->enviadas), $this->respostasAntesIa[0], 'A comparação ocorre depois da resposta normal.');
        $this->enviar($mensagem);
        $this->assertSame('Nenhuma nota emitida hoje até agora.', $this->ultimaResposta());
        $this->assertSame(2, $this->decisoes());

        $eventos = Evento::query()->where('empresa_operadora_id', $this->operadora->id)->where('tipo', 'caminho_divergente')->get();
        $this->assertCount(1, $eventos);
        $dados = $eventos->first()->dados;
        $this->assertSame('sombra', $dados['modo_ia']);
        $this->assertSame('consulta_notas', $dados['caminho_regra']);
        $this->assertSame('ajuda', $dados['caminho_ia']);
        $this->assertSame('alta', $dados['confianca_ia']);
        $this->assertStringNotContainsString('52998224725', json_encode($dados));
        $this->assertStringNotContainsString($mensagem, json_encode($dados));
        $this->assertSame(0, Nota::query()->count());
    }

    public function test_sombra_nao_cancela_nem_altera_pedido_com_dados_da_ia(): void
    {
        LiberacaoEmissorVirtual::definirIaCaminho($this->operadora->id, 'sombra', null);
        $this->ia($this->decisao('desistir', ['valor' => '900']));
        $this->enviar('CPF 529.982.247-25, 350');
        $s = $this->solicitacao();
        $this->enviar('o valor certo é R$ 380, a consulta teve procedimento a mais');

        $this->assertSame(1, $this->decisoes());
        $this->assertSame('aguardando_confirmacao', $s->fresh()->estado);
        $this->assertSame('380.00', $s->fresh()->resumo['valor']);
        $this->assertSame(0, Nota::query()->count());
        Http::assertSent(fn (Request $r) => str_contains((string) $r['messages'][0]['content'], 'valor: R$ 350,00'));
    }

    public function test_simulador_mostra_divergencia_e_falha_em_sombra_sem_acao_real(): void
    {
        LiberacaoEmissorVirtual::definirIaCaminho($this->operadora->id, 'sombra', null);
        $this->ia($this->decisao('ajuda'), 'resposta invalida');
        $conversa = app(\App\Services\EmissorVirtual\ConversaEmissorVirtual::class);
        $mensagem = 'quero ver as notas de hoje por favor se não for incômodo';
        $r = $conversa->simular($this->empresa, $this->admin->id, $mensagem);
        $this->assertSame('sombra', $r['diagnostico']['ia_decisao']);
        $this->assertSame('divergem', $r['diagnostico']['comparacao_ia']);
        $this->assertSame('consulta_notas', $r['diagnostico']['intencao']);
        $r = $conversa->simular($this->empresa, $this->admin->id, $mensagem);
        $this->assertSame('falha_ou_sem_resposta', $r['diagnostico']['ia_decisao']);
        $this->assertArrayNotHasKey('comparacao_ia', $r['diagnostico']);
        $this->assertSame([], $this->whatsapp->enviadas);
        $this->assertSame(0, Evento::query()->where('tipo', 'caminho_divergente')->count());
    }

    public function test_sombra_com_anexo_preserva_extracao_cadastral_e_reutiliza_download(): void
    {
        LiberacaoEmissorVirtual::definirIaCaminho($this->operadora->id, 'sombra', null);
        Configuracao::daEmpresa($this->empresa)->update(['aceita_imagem' => true]);
        $this->ia(
            ['documento' => '52998224725', 'nome' => 'Maria Oliveira', 'titulares' => 1, 'legivel' => true],
            $this->decisaoAnexo('cancelar_nota')
        );
        $this->enviarAnexo('imagem', '350');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->assertSame('350.00', $this->solicitacao()->resumo['valor']);
        $this->assertSame(1, $this->whatsapp->downloads);
        Http::assertSentCount(2);
        $this->assertSame(1, $this->decisoes());
        $this->assertSame(0, Nota::query()->count());
    }

    public function test_sombra_respeita_limite_sem_interromper_leitura_normal_do_anexo(): void
    {
        LiberacaoEmissorVirtual::definirIaCaminho($this->operadora->id, 'sombra', null);
        Configuracao::daEmpresa($this->empresa)->update(['aceita_pdf' => true]);
        config(['emissor_virtual.ia.limite_diario_empresa' => 1]);
        $this->ia(['documento' => '52998224725', 'nome' => 'Maria Oliveira', 'titulares' => 1, 'legivel' => true]);
        $this->enviarAnexo('pdf', '350');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->assertSame(0, $this->decisoes());
        Http::assertSentCount(1);
        $evento = Evento::query()->where('tipo', 'intencao_reconhecida')->latest('id')->firstOrFail();
        $this->assertSame('limite', $evento->dados['ia_decisao']);
    }

    public function test_sombra_compara_arquivo_recusado_sem_abrir_pedido(): void
    {
        LiberacaoEmissorVirtual::definirIaCaminho($this->operadora->id, 'sombra', null);
        Configuracao::daEmpresa($this->empresa)->update(['aceita_imagem' => true]);
        $this->ia(
            ['titulares' => 0, 'legivel' => false],
            $this->decisaoAnexo('nova_nota', ['documento' => '52998224725', 'valor' => '350'])
        );
        $this->enviarAnexo('imagem');
        $this->assertStringContainsString('por texto', $this->ultimaResposta());
        $this->assertSame(0, Solicitacao::query()->where('empresa_operadora_id', $this->operadora->id)->count());
        $this->assertSame(1, $this->decisoes());
        $this->assertSame(1, $this->whatsapp->downloads);
        $evento = Evento::query()->where('tipo', 'caminho_divergente')->firstOrFail();
        $this->assertSame('mensagem_nao_lida', $evento->dados['caminho_regra']);
        $this->assertSame('nova_nota', $evento->dados['caminho_ia']);
    }

    public function test_atalhos_nao_chamam_a_ia(): void
    {
        $this->ia();
        $this->enviar('oi');
        $this->enviar('preciso de uma nota');
        $this->assertSame('documento', $this->solicitacao()->dados['aguardando'] ?? null);
        $this->enviar('529.982.247-25');
        $this->enviar('350');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->enviar('cancelar');
        $this->enviar('notas de hoje');
        $this->enviar('obrigado, seria isso');
        Http::assertNothingSent();
        $this->assertSame(0, ConsumoIa::query()->count());
    }

    public function test_mensagem_mista_chama_a_ia_com_estado_e_historico(): void
    {
        $this->ia($this->decisao('nova_nota', ['nome_cliente' => 'Maria Oliveira', 'valor' => '350', 'servico' => 'Consulta']));
        $this->enviar('oi');
        $this->enviar('bom dia! preciso de uma nota pra Maria Oliveira, foi trezentos e cinquenta da consulta');

        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertSame('350.00', $s->resumo['valor']);
        $this->assertSame('ia', $s->dados['origens']['valor']);
        $this->assertSame(1, $this->decisoes(), 'Uma só chamada: a decisão já traz os dados, sem a leitura antiga por IA.');
        $this->assertSame(1, (int) \App\Models\EmissorVirtual\Atendimento::query()->where('remetente_numero', self::NUMERO)->value('chamadas_ia'));

        Http::assertSent(function (Request $r) {
            $prompt = (string) ($r['messages'][0]['content'] ?? '');

            return $r['model'] === 'claude-sonnet-5-5'
                && $r['output_config']['format']['type'] === 'json_schema'
                && $r['output_config']['format']['schema']['properties']['caminho']['enum'] === ClienteIaEmissorVirtual::CAMINHOS
                && ($r['system'][0]['cache_control']['type'] ?? null) === 'ephemeral'
                && $r->hasHeader('anthropic-beta', 'server-side-fallback-2026-07-01')
                && str_contains($prompt, "Solicitante: oi\nAtendimento: [cumprimentou e pediu os dados da nota]")
                && str_contains($prompt, 'Nenhum pedido de nota em andamento.')
                && str_contains($prompt, 'Serviços permitidos (use somente estes nomes): Consulta')
                && str_contains($prompt, '<mensagem>bom dia! preciso de uma nota pra Maria Oliveira, foi trezentos e cinquenta da consulta</mensagem>');
        });
    }

    public function test_diagnostico_distingue_atalho_decisao_aplicada_e_regras(): void
    {
        $this->ia(
            $this->decisao('nova_nota', ['nome_cliente' => 'Maria Oliveira', 'valor' => '350', 'servico' => 'Consulta']),
            $this->decisao('ajuda', [], 'baixa'),
        );
        $conversa = app(\App\Services\EmissorVirtual\ConversaEmissorVirtual::class);
        $r = $conversa->simular($this->empresa, $this->admin->id, 'oi');
        $this->assertSame('atalho', $r['diagnostico']['ia_decisao']);
        $r = $conversa->simular($this->empresa, $this->admin->id, 'bom dia! preciso de uma nota pra Maria Oliveira, foi trezentos e cinquenta da consulta');
        $this->assertSame('aplicada', $r['diagnostico']['ia_decisao']);
        $this->assertSame('nova_nota', $r['diagnostico']['caminho_ia']);
        $this->assertSame('alta', $r['diagnostico']['confianca_ia']);
        $this->assertSame('aguardando_confirmacao', $r['diagnostico']['estado']);
        $this->assertSame('nao_utilizada', $r['diagnostico']['ia_extracao']);
        $r = $conversa->simular($this->empresa, $this->admin->id, 'na verdade eu gostaria que alterasse o valor para quatrocentos reais');
        $this->assertSame('regras_prevaleceram', $r['diagnostico']['ia_decisao']);
        $this->assertSame('baixa', $r['diagnostico']['confianca_ia']);
        $this->assertSame(2, $this->decisoes());
        $this->assertSame([], $this->whatsapp->enviadas);
    }

    public function test_diagnostico_mostra_resposta_endereco_e_chamadas_de_ia(): void
    {
        $this->ia($this->decisao('nova_nota', ['nome_cliente' => 'Maria Oliveira', 'valor' => '350', 'servico' => 'Consulta']),
            $this->decisao('nova_nota', ['nome_cliente' => 'Maria Oliveira', 'valor' => '350', 'servico' => 'Consulta']));
        $mista = 'bom dia! preciso de uma nota pra Maria Oliveira, foi trezentos e cinquenta da consulta';

        session(['empresa_selecionada_id' => $this->empresa->id]);
        $tela = \Livewire\Livewire::test(\App\Livewire\Nfse\EmissorVirtualConfiguracao::class)->set('mensagemSimulada', $mista)->call('simular');
        $texto = collect($tela->get('simulacao'))->firstWhere('de', 'diagnostico')['texto'];
        $this->assertStringContainsString('Resposta: mostrou o resumo e pediu SIM', $texto);
        $this->assertStringContainsString('Endereço do cliente: indeterminado (pedido por segurança) — ', $texto);
        $this->assertMatchesRegularExpression('/Chamadas de IA nesta mensagem: 1\n  • decisao · claude-sonnet-5-5 · sucesso · 900 entrada \/ 60 saída · \d+ ms/', $texto);
        $this->assertStringContainsString('Uso de IA hoje no escritório: 1 de ', $texto);

        $tela->set('mensagemSimulada', 'notas de hoje')->call('simular');
        $texto = collect($tela->get('simulacao'))->where('de', 'diagnostico')->last()['texto'];
        $this->assertStringContainsString('Resposta: mostrou a consulta de notas', $texto);
        $this->assertStringContainsString('Chamadas de IA nesta mensagem: nenhuma', $texto);

        // Mensagem real: o evento guarda só a contagem de chamadas, sem o detalhe nem o uso do dia.
        $this->enviar($mista);
        $evento = Evento::query()->where('tipo', 'intencao_reconhecida')->latest('id')->firstOrFail();
        $this->assertSame(1, $evento->dados['chamadas_ia']);
        $this->assertSame('mostrou o resumo e pediu SIM', $evento->dados['resposta']);
        $this->assertSame('indeterminado', $evento->dados['endereco']);
        $this->assertArrayNotHasKey('chamadas', $evento->dados);
        $this->assertArrayNotHasKey('consumo_dia', $evento->dados);
    }

    public function test_desligada_nao_decide_com_ia(): void
    {
        LiberacaoEmissorVirtual::definirIaCaminho($this->operadora->id, 'desligada', null);
        $this->ia($this->decisao('ajuda'));
        $this->enviar('preciso de uma nota pra Maria Oliveira de 350 reais da consulta de ontem');
        $this->assertSame(0, $this->decisoes());
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
    }

    public function test_caminho_fora_da_lista_e_resposta_quebrada_ficam_com_as_regras(): void
    {
        $this->ia($this->decisao('emitir_agora'), 'isto não é json');
        $this->enviar('preciso de uma nota pra Maria Oliveira de 350 reais da consulta de ontem');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->enviar('na verdade era de outra data, a consulta foi semana retrasada');
        $this->assertSame(2, $this->decisoes());
        $this->assertStringContainsString('Confira', $this->ultimaResposta());
        $this->assertSame(0, Nota::query()->count());
    }

    public function test_parece_confirmacao_nunca_emite(): void
    {
        $this->ia($this->decisao('continuar', [], 'alta', true));
        $this->enviar('CPF 529.982.247-25, 350');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->enviar('pode mandar ver então que está tudo certinho do jeito que está aí');

        $this->assertSame(1, $this->decisoes());
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->assertStringContainsString('responda *SIM*', $this->ultimaResposta());
        $this->assertSame(0, Nota::query()->count());
    }

    public function test_cpf_que_nao_esta_no_texto_e_descartado(): void
    {
        $this->ia($this->decisao('nova_nota', ['documento' => '529.982.247-25', 'nome_cliente' => 'Joana Lima', 'valor' => '350']));
        $this->enviar('faz uma nota de 350 pra aquela cliente nova da semana passada, a Joana Lima');

        $dados = $this->solicitacao()->dados;
        $this->assertArrayNotHasKey('documento', $dados);
        $this->assertArrayNotHasKey('tomador_id', $dados);
        $this->assertSame('350.00', $dados['valor']);
    }

    public function test_complemento_da_ia_nao_repete_texto_ja_presente_na_descricao(): void
    {
        $this->ia($this->decisao('nova_nota', ['complemento' => 'consulta médica']));
        $this->enviar('Quero uma nota de consulta médica para CPF 529.982.247-25 por R$ 220');
        $this->assertSame('ia', $this->solicitacao()->dados['origens']['complemento']);
        $this->assertSame('Consulta médica', $this->solicitacao()->resumo['descricao']);
    }

    public function test_ia_nao_escolhe_modalidade_de_retencao_omitida_pelo_solicitante(): void
    {
        $primeiro = Servico::daEmpresa($this->empresa)->firstOrFail();
        $primeiro->update(['nome' => 'Com retenção']);
        $segundo = app(PreparacaoNfse::class)->salvarServico($this->empresa->id, null, [
            'codigo' => 'S2', 'nome' => 'Sem retenção', 'descricao' => 'Comissão', 'codigo_tributacao_nacional' => '100201', 'ativo' => true,
        ]);
        Configuracao::daEmpresa($this->empresa)->firstOrFail()->update([
            'servico_padrao_id' => null, 'servicos_permitidos' => [$primeiro->id, $segundo->id],
        ]);
        $this->ia($this->decisao('nova_nota', ['servico' => 'Sem retenção']));
        $this->enviar('Preciso emitir uma comissão para CPF 529.982.247-25 por R$ 500');
        $this->assertSame('servico', $this->solicitacao()->dados['aguardando']);
        $this->assertStringContainsString('falar com alguém', end($this->whatsapp->enviadas)[1]);
        $this->enviar('Com retenção');
        $this->assertSame(1, $this->decisoes(), 'A opção exata dispensa nova decisão da IA.');
        $this->assertSame($primeiro->id, $this->solicitacao()->resumo['servico_id']);
    }

    public function test_ia_nao_escolhe_entre_bruto_e_liquido_sem_confirmacao(): void
    {
        $this->ia($this->decisao('nova_nota', ['valor' => '1000']));
        $this->enviar('Emite para CPF 529.982.247-25. Bruto R$ 1.000 e líquido R$ 979,90');
        $this->assertSame(1, $this->decisoes());
        $this->assertSame('valor', $this->solicitacao()->dados['aguardando']);
        $this->assertNull($this->solicitacao()->resumo_hash);
        $this->enviar('R$ 1.000');
        $this->assertSame('1000.00', $this->solicitacao()->resumo['valor']);
    }

    public function test_esquemas_de_texto_e_midia_respeitam_limite_de_unioes_do_claude(): void
    {
        foreach ([false, true] as $anexo) {
            $esquema = ClienteIaEmissorVirtual::esquemaDecisao($anexo);
            $this->assertLessThanOrEqual(16, substr_count(json_encode($esquema, JSON_THROW_ON_ERROR), '"anyOf"'));
        }
        $d = ClienteIaEmissorVirtual::validarDecisao($this->decisao('nova_nota', ['endereco' => ['cep' => '', 'numero' => '0']]));
        $this->assertNull($d['dados']['endereco']['cep']);
        $this->assertSame('0', $d['dados']['endereco']['numero']);
    }

    public function test_valor_que_nao_esta_no_texto_e_descartado(): void
    {
        $this->ia($this->decisao('nova_nota', ['nome_cliente' => 'Maria Oliveira', 'valor' => '780']));
        $this->enviar('faz outra nota igual àquela pra Maria Oliveira, por favor, bem rapidinho');
        $this->assertArrayNotHasKey('valor', $this->solicitacao()->dados);
    }

    public function test_confianca_media_so_vale_quando_a_regra_nao_tem_caminho(): void
    {
        $this->ia($this->decisao('ajuda', [], 'media'), $this->decisao('ajuda', [], 'alta'));
        $this->enviar('quero ver as notas de hoje por favor se não for incômodo');
        $this->assertSame('Nenhuma nota emitida hoje até agora.', $this->ultimaResposta(), 'Média com caminho da regra: vale a regra.');
        $this->enviar('quero ver as notas de hoje por favor se não for incômodo');
        $this->assertStringNotContainsString('Nenhuma nota', $this->ultimaResposta(), 'Alta: vale a IA.');
        $this->assertSame(2, $this->decisoes());
    }

    public function test_limite_do_atendimento_e_limite_diario_devolvem_as_regras(): void
    {
        config(['emissor_virtual.ia.decisoes_por_atendimento' => 1]);
        $this->ia($this->decisao('fora_do_assunto'), $this->decisao('fora_do_assunto'));
        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('aliás, vocês sabem se vai chover amanhã aí pela cidade?');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado, 'Com pedido aberto, assunto alheio não muda o pedido.');
        $this->assertSame('350.00', $this->solicitacao()->resumo['valor']);
        $this->enviar('o valor certo é R$ 380, a consulta teve procedimento a mais');
        $this->assertSame(1, $this->decisoes(), 'Passou do limite do atendimento: só as regras.');
        $this->assertSame('380.00', $this->solicitacao()->resumo['valor']);

        config(['emissor_virtual.ia.decisoes_por_atendimento' => 40, 'emissor_virtual.ia.limite_diario_empresa' => 1]);
        $this->enviar('o valor certo é R$ 390, a consulta teve procedimentos a mais');
        $this->assertSame(1, $this->decisoes(), 'Limite diário atingido: só as regras.');
        $this->assertSame('390.00', $this->solicitacao()->resumo['valor']);
    }

    public function test_demora_ou_falha_da_ia_devolvem_as_regras(): void
    {
        app(CredenciaisPlataforma::class)->definir(CredenciaisPlataforma::IA_CLAUDE, 'chave-teste-claude', null);
        Http::fake(['api.anthropic.com/*' => fn () => throw new ConnectionException('Operation timed out after 8000 milliseconds')]);
        $this->enviar('preciso de uma nota pra Maria Oliveira de 350 reais da consulta de ontem');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->assertSame('falha', ConsumoIa::query()->where('modalidade', 'decisao')->value('status'));
    }

    public function test_voltar_limpa_o_dado_e_pergunta_de_novo(): void
    {
        $this->ia($this->decisao('voltar', [], 'alta', false, 'valor'));
        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('quero mudar o valor dessa nota antes de você emitir ela');
        $s = $this->solicitacao();
        $this->assertSame('coletando', $s->estado);
        $this->assertArrayNotHasKey('valor', $s->dados);
        $this->assertSame('valor', $s->dados['aguardando']);
        $this->assertSame('52998224725', $s->dados['documento']);
    }

    public function test_correcao_pelo_nome_do_mesmo_cliente_nao_troca_o_cliente(): void
    {
        $this->ia($this->decisao('corrigir', ['nome_cliente' => 'Maria', 'valor' => '400'], 'alta', false, 'valor'));
        $this->enviar('CPF 529.982.247-25, 350');
        $this->enviar('corrige o valor da nota da Maria para quatrocentos reais, por favor');
        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertSame('400.00', $s->resumo['valor']);
        $this->assertSame('52998224725', $s->dados['documento']);
    }

    public function test_consulta_com_periodo_lido_pela_ia(): void
    {
        $this->travelTo('2026-12-24 15:00');
        $this->ia($this->decisao('consultar_notas', ['periodo' => ['inicio' => '2025-12-24', 'fim' => '2026-01-01']]));
        $this->enviar('me diz o que foi que eu emiti entre o natal e o ano novo do ano passado');
        $this->assertSame('Nenhuma nota emitida de 24/12/2025 a 01/01/2026.', $this->ultimaResposta());
    }

    public function test_periodo_da_ia_respeita_os_12_meses(): void
    {
        $i = app(InterpretadorMensagem::class);
        $agora = \Illuminate\Support\Carbon::parse('2026-12-24 10:00');
        $this->assertNull($i->consultaPorPeriodo('2026-03-10', '2026-03-01', 'notas', $agora), 'Início depois do fim: vale a regra.');
        $this->assertNull($i->consultaPorPeriodo('2026-02-30', null, 'notas', $agora), 'Data inexistente.');
        $this->assertTrue($i->consultaPorPeriodo('2025-10-01', '2025-10-31', 'notas', $agora)['fora_limite']);
        $marco = $i->consultaPorPeriodo('2026-03-01', '2026-03-31', 'quanto faturei', $agora);
        $this->assertSame('em março/2026', $marco['rotulo']);
        $this->assertTrue($marco['total']);
        $this->assertSame('em 10/12/2026', $i->consultaPorPeriodo('2026-12-10', null, 'notas', $agora)['rotulo']);
    }

    public function test_esquema_e_validacao_da_decisao(): void
    {
        $esquema = ClienteIaEmissorVirtual::esquemaDecisao();
        $this->assertFalse($esquema['additionalProperties']);
        $this->assertFalse($esquema['properties']['dados']['properties']['periodo']['additionalProperties']);
        $this->assertNull(ClienteIaEmissorVirtual::validarDecisao(['caminho' => 'emitir']));
        $d = ClienteIaEmissorVirtual::validarDecisao(['caminho' => 'pdf', 'voltar_para' => 'tudo', 'dados' => ['numero_nota' => 15], 'confianca' => 'altissima']);
        $this->assertNull($d['voltar_para']);
        $this->assertSame('15', $d['dados']['numero_nota']);
        $this->assertSame('baixa', $d['confianca']);
        $this->assertFalse($d['parece_confirmacao']);
    }

    public function test_nome_solto_apos_o_convite_abre_pedido_mesmo_lido_como_continuar(): void
    {
        Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $this->ia($this->decisao('continuar', ['nome_cliente' => 'osmar']),
            $this->decisao('continuar', ['nome_cliente' => 'Osmar da Silveira', 'documento' => '11222333000181']));
        $this->enviar('oi');
        $this->enviar('osmar');
        Http::assertSent(fn (Request $r) => str_contains(json_encode($r->data(), JSON_UNESCAPED_UNICODE), 'Última pergunta do atendimento: os dados da nota'));
        $this->assertStringContainsString('Não encontrei "osmar" no cadastro. Envie o nome completo', $this->ultimaResposta());
        $this->enviar('Osmar da Silveira, CNPJ 11.222.333/0001-81');
        $s = $this->solicitacao();
        $this->assertSame('Osmar da Silveira', $s->dados['nome']);
        $this->assertSame('11222333000181', $s->dados['documento']);
        $this->assertNotSame('nome', $s->dados['aguardando'], 'O nome completo não é pedido de novo.');
        $this->assertSame(1, Solicitacao::query()->where('empresa_operadora_id', $this->operadora->id)->count());
    }

    public function test_continuar_sem_dados_e_sem_pedido_nao_abre_solicitacao(): void
    {
        $this->ia($this->decisao('continuar'));
        $this->enviar('então, aquilo que falamos antes');
        $this->assertStringContainsString('Não entendi', $this->ultimaResposta());
        $this->assertSame(0, Solicitacao::query()->where('empresa_operadora_id', $this->operadora->id)->count());
    }

    public function test_ia_aceita_nome_sugerido_so_com_confianca_alta_e_nunca_emite(): void
    {
        $this->ia($this->decisao('nova_nota', ['nome_cliente' => 'Maria Olivera', 'valor' => '350']),
            $this->decisao('continuar', [], 'media', true), $this->decisao('continuar', [], 'alta', true));
        $this->enviar('Maria Olivera 350');
        $this->assertStringContainsString('Seria este cliente?', $this->ultimaResposta());
        $this->enviar('acho que é essa aí');
        $this->assertArrayNotHasKey('tomador_id', $this->solicitacao()->dados);
        $this->assertStringContainsString('Seria este cliente?', $this->ultimaResposta());
        $this->enviar('é essa mesma, a do centro');
        $s = $this->solicitacao();
        $this->assertSame('aguardando_confirmacao', $s->estado);
        $this->assertSame('Maria Oliveira', $s->resumo['tomador']);
        $this->assertNull($s->confirmada_em);
        $this->assertSame(0, Nota::query()->count());
    }
}
