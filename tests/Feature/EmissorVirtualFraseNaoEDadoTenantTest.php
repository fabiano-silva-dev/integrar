<?php

namespace Tests\Feature;

use App\Models\ConfiguracaoPlataforma;
use App\Models\Empresa;
use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\ConsumoIa;
use App\Models\EmissorVirtual\Mensagem;
use App\Models\EmissorVirtual\PedidoCancelamento;
use App\Models\EmissorVirtual\Solicitacao;
use App\Models\EmpresasOperadora;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Models\User;
use App\Services\EmissorVirtual\ConfiguracaoEmissorVirtual;
use App\Services\EmissorVirtual\ConversaEmissorVirtual;
use App\Livewire\Nfse\EmissorVirtual as PainelEmissorVirtual;
use App\Mail\NotaEmitidaEmissorVirtual;
use App\Services\EmissorVirtual\EscritorioEmissorVirtual;
use App\Services\EmissorVirtual\LimpezaEmissorVirtual;
use App\Services\Nfse\DanfseNotaNfse;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use App\Services\EmissorVirtual\EmissaoEmissorVirtual;
use App\Jobs\EmissorVirtual\EmitirSolicitacaoEmissorVirtualJob;
use App\Models\EmissorVirtual\Remetente;
use App\Models\Nfse\Nota;
use App\Services\Nfse\NotaPortalNfse;
use Illuminate\Support\Facades\Queue;
use App\Services\EmissorVirtual\TransporteWhatsapp;
use App\Services\Nfse\CancelamentoApiNfse;
use App\Services\Nfse\ConsultaCepNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use App\Services\Plataforma\CredenciaisPlataforma;
use Tests\TestCase;

class EmissorVirtualFraseNaoEDadoTenantTest extends TestCase
{
    use DatabaseTransactions;

    private const NUMERO = '5555991112222';

    private EmpresasOperadora $operadora;
    private Empresa $empresa;
    private User $admin;
    private Servico $servico;
    private Tomador $maria;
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
            public bool $falharTexto = false;
            public function conectar($canal): ?string { return null; }
            public function configurarWebhook($canal): void {}
            public function estado($canal): array { return ['estado' => 'open', 'numero' => null]; }
            public function desconectar($canal): void {}
            public function enviarTexto($canal, string $numero, string $texto): ?string { if ($this->falharTexto) { throw new \RuntimeException('falha'); } $this->enviadas[] = [$numero, $texto]; return 'out-'.count($this->enviadas); }
            public function enviarDocumento($canal, string $numero, string $base64, string $nomeArquivo, string $legenda): ?string { $this->enviadas[] = [$numero, 'PDF:'.$nomeArquivo]; return 'doc-'.count($this->enviadas); }
            public function baixarMidia($canal, array $dados): ?array { return $this->midia; }
        };
        $this->app->instance(TransporteWhatsapp::class, $this->whatsapp);

        $this->operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'rascunho', null, null);
        $this->admin = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'admin', 'ativo' => true]);
        $this->actingAs($this->admin);
        $this->empresa = $this->empresaEmissora('Clínica Exemplo');
        [$this->servico, $this->maria] = $this->cadastros($this->empresa);
        $this->ativar($this->empresa, $this->servico);
        $this->canal = Canal::query()->create(['empresa_operadora_id' => $this->operadora->id, 'nome_instancia' => 'ev-frase-'.$this->operadora->id, 'estado' => 'conectado', 'numero' => '5555999990000']);
    }

    private function empresaEmissora(string $nome): Empresa
    {
        $empresa = Empresa::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'ativo' => true, 'razao_social' => $nome]);
        app(PreparacaoNfse::class)->salvarConfiguracao($empresa->id, ['habilitado_preparo' => true]);

        return $empresa;
    }

    /** @return array{0: Servico, 1: Tomador} */
    private function cadastros(Empresa $empresa): array
    {
        $preparo = app(PreparacaoNfse::class);
        $servico = $preparo->salvarServico($empresa->id, null, ['codigo' => 'C1', 'nome' => 'Consulta', 'descricao' => 'Consulta médica', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);
        $tomador = $preparo->salvarTomador($empresa->id, null, ['documento' => '52998224725', 'nome' => 'Maria Oliveira', 'ativo' => true,
            'cep' => '97010000', 'logradouro' => 'Rua Exemplo', 'numero' => '123', 'bairro' => 'Centro', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS']);

        return [$servico, $tomador];
    }

    private function ativar(Empresa $empresa, Servico $servico, array $extra = []): void
    {
        $config = app(ConfiguracaoEmissorVirtual::class);
        $config->salvar($empresa->id, array_merge(['servicos_permitidos' => [$servico->id], 'servico_padrao_id' => $servico->id,
            'complemento_descricao' => 'opcional', 'responsavel_id' => $this->admin->id], $extra), null);
        Configuracao::daEmpresa($empresa)->update(['ativo' => true]);
        $config->adicionarRemetente($empresa->id, self::NUMERO, 'Recepção', $this->admin->id);
    }

    private function payload(array $mensagem, string $jid = self::NUMERO.'@s.whatsapp.net', bool $fromMe = false, ?string $id = null): array
    {
        return ['event' => 'messages.upsert', 'instance' => $this->canal->nome_instancia, 'data' => [
            'key' => ['remoteJid' => $jid, 'fromMe' => $fromMe, 'id' => $id ?? 'MSG'.(++$this->sequencia)],
            'message' => $mensagem,
        ]];
    }

    private function enviar(string $texto, string $numero = self::NUMERO, ?string $id = null)
    {
        \Illuminate\Support\Facades\Cache::flush(); // Limite de mensagens por minuto.
        return $this->postJson(route('webhooks.emissor-virtual'), $this->payload(['conversation' => $texto], $numero.'@s.whatsapp.net', false, $id), ['x-emissor-virtual-token' => app(CredenciaisPlataforma::class)->tokenWebhook($this->canal->nome_instancia)]);
    }

    private function ultimaResposta(): string
    {
        return (string) (end($this->whatsapp->enviadas)[1] ?? '');
    }

    private function solicitacao(): Solicitacao
    {
        return Solicitacao::query()->where('empresa_operadora_id', $this->operadora->id)->latest('id')->firstOrFail();
    }

    private function liberarCancelamentoParaRecepcao(): Remetente
    {
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definir($this->operadora->id, 'emissao_real', null, $this->admin->id);
        $remetente = Remetente::daEmpresa($this->empresa)->firstOrFail();
        app(ConfiguracaoEmissorVirtual::class)->definirCancelamentoRemetente($this->empresa->id, $remetente->id, true);

        return $remetente->refresh();
    }

    private function notaEmitida(Empresa $empresa, Tomador $tomador, string $valor, string $numero, array $portal = [], ?string $quando = null): Nota
    {
        $chave = '4316907'.'1'.'2'.'12345678000195'.str_pad($numero, 13, '0', STR_PAD_LEFT).'2612'.'123456789'.'0';
        $nota = new Nota;
        $nota->forceFill([
            'empresa_operadora_id' => $this->operadora->id, 'empresa_id' => $empresa->id, 'tomador_id' => $tomador->id,
            'servico_id' => Servico::withoutGlobalScopes()->where('empresa_id', $empresa->id)->value('id'), 'usuario_id' => $this->admin->id,
            'intencao' => (string) \Illuminate\Support\Str::uuid(), 'competencia' => now()->toDateString(), 'descricao' => 'Consulta médica',
            'valor' => $valor, 'status' => 'emitida', 'snapshot' => ['tomador' => ['nome' => $tomador->nome]],
            'portal' => $portal + ['estado' => 'emitida', 'chave' => $chave],
        ])->save();
        if ($quando) {
            \Illuminate\Support\Facades\DB::table('nfse_notas')->where('id', $nota->id)->update(['updated_at' => $quando]);
        }

        return $nota;
    }


    private const FRASES = [
        'Eu já passei essa informação', 'já te falei isso antes', 'não sei', 'não entendi', 'o mesmo de antes', 'como assim?', 'por que precisa disso?', 'espera um pouco',
        'só um minuto', 'vou ver e te mando', 'tá errado', 'isso está errado', 'não é isso', 'você não entendeu', 'já mandei no áudio', 'olha a mensagem acima',
        'deixa eu verificar com a recepção', 'que demora', 'kkkk', 'pode repetir?', 'está no cadastro', 'igual a da última vez', 'é o mesmo da nota passada',
        'tá na mensagem anterior', 'já são 3 vezes que eu falo isso', 'te mando em 10 minutos', 'faz 2 dias que estou esperando', '?', 'cliente antigo, já tem cadastro',
        'não tenho agora', 'depois te passo', 'um momento', 'aguarde', 'nossa, que difícil', 'o sistema não está entendendo', 'acabei de informar', 'tá de brincadeira',
        'me confundi', 'errei', 'precisa mesmo?', 'não precisa', 'sem complemento', 'nenhum', 'tanto faz', 'pode deixar em branco', 'qualquer um', 'vou perguntar pra ela', 'a secretária vai te passar',
        'quero emitir a nota', 'preciso da nota pra hoje', 'às 15h eu te mando', 'consegue ver aí pra mim', 'tudo certo', 'o de sempre', 'deixa como está', 'conforme combinado', 'vc é um robô?',
        // Segunda leva: frases que não serviram para escrever as regras.
        'oxe, de novo isso?', 'mas eu te mandei tudo no começo', 'aquele que a gente sempre emite', 'pera que o telefone tocou', 'já volto', 'tô no trânsito, já respondo', 'não faço a menor ideia',
        'não lembro de cabeça', 'só amanhã', 'qual informação?', 'isso aí', 'você já tem isso', 'usa os dados da nota anterior', 'tem que ver com o financeiro', 'o paciente não informou', 'ele não quis passar',
        'não achei aqui', 'tá complicado hoje', 'você pode puxar do cadastro?', 'pega da última nota', 'daqui 5 minutos eu passo', 'faz meia hora que estou tentando', 'acho que é o mesmo', 'deu erro aqui',
        'não recebi nada', 'sério isso?', 'vê com a Ana da recepção', 'me liga', 'estou atendendo agora', 'falta mais alguma coisa?', 'não vou passar isso', 'pra que tanta pergunta', 'isso não é necessário',
        // Terceira leva, também inédita.
        'peraí que tem gente aqui', 'aff, outra vez', 'minha colega é quem cuida disso', 'foi o que mandei de manhã', 'não consta aqui pra mim', 'coloca o que você achar melhor', 'inventa qualquer coisa', 'depois a gente arruma',
        'tá demorando demais', 'perdi o papel', 'estava na foto', 'cadê a nota?', 'já era pra ter saído', 'isso de novo não', 'o contador sabe', 'pergunta pro Fabiano', 'vocês já sabem', 'bom, deixa eu ver',
        'sem condições', 'hã?', 'a de sempre mesmo', 'repete por favor', 'não apareceu nada', 'ela saiu para almoçar', 'sei não', 'pode ser a mesma', 'não quero informar', 'volto em 1 hora', 'chego às 14:30 e te passo',
    ];

    /** @return array<string, callable> */
    private function cenarios(): array
    {
        $novo = fn () => Configuracao::daEmpresa($this->empresa)->update(['permite_cadastro_tomador' => true]);
        $cep = fn () => $this->mock(ConsultaCepNfse::class, fn ($m) => $m->shouldReceive('consultar')->andReturnUsing(fn ($c) => preg_replace('/\D/', '', (string) $c) === '97010000'
            ? ['logradouro' => 'Rua do Acampamento', 'bairro' => 'Centro', 'ibge' => '4316907', 'uf' => 'RS'] : ['logradouro' => '', 'bairro' => '', 'ibge' => '4302105', 'uf' => 'RS']));
        $envia = fn (string ...$textos) => array_map(fn ($t) => $this->enviar($t), $textos);
        $segundo = fn () => app(PreparacaoNfse::class)->salvarServico($this->empresa->id, null, ['codigo' => 'C2', 'nome' => 'Exame', 'descricao' => 'Exame clínico', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);

        return [
            'documento' => fn () => $envia('preciso de uma nota de 100 reais'),
            'documento_do_nome' => function () use ($novo, $envia) { $novo(); $envia('emite uma nota para Luiz Augusto Ferro de 100 reais'); },
            'valor' => fn () => $envia('CPF 529.982.247-25'),
            'nome' => function () use ($novo, $envia) { $novo(); $envia('CPF 111.444.777-35, 100'); },
            'cep' => function () use ($novo, $cep, $envia) { $novo(); $cep(); $envia('CNPJ 11.222.333/0001-81, 100', 'Empresa Cliente Ltda'); },
            'numero_endereco' => function () use ($novo, $cep, $envia) { $novo(); $cep(); $envia('CNPJ 11.222.333/0001-81, 100', 'Empresa Cliente Ltda', '97010-000'); },
            'logradouro' => function () use ($novo, $cep, $envia) { $novo(); $cep(); $envia('CNPJ 11.222.333/0001-81, 100', 'Empresa Cliente Ltda', '95700-000'); },
            'bairro' => function () use ($novo, $cep, $envia) { $novo(); $cep(); $envia('CNPJ 11.222.333/0001-81, 100', 'Empresa Cliente Ltda', '95700-000', 'Rua Sete de Setembro'); },
            'servico' => function () use ($segundo, $envia) {
                $s = $segundo();
                Configuracao::daEmpresa($this->empresa)->update(['servicos_permitidos' => [$this->servico->id, $s->id], 'servico_padrao_id' => null]);
                $envia('CPF 529.982.247-25, 100');
            },
            'tomador' => function () use ($envia) {
                app(PreparacaoNfse::class)->salvarTomador($this->empresa->id, null, ['documento' => '11144477735', 'nome' => 'Maria Pereira', 'ativo' => true]);
                $envia('nota para Maria de 100 reais');
            },
            'sugestao' => fn () => $envia('nota para Maria Olivera de 100 reais'),
            'complemento' => function () use ($envia) { Configuracao::daEmpresa($this->empresa)->update(['complemento_descricao' => 'obrigatorio']); $envia('CPF 529.982.247-25, 100'); },
            'referencia' => function () use ($envia) { Configuracao::daEmpresa($this->empresa)->update(['descricao_padrao' => 'Consultas de {mes}/{ano}']); $envia('CPF 529.982.247-25, 100'); },
            'empresa' => function () use ($envia) {
                $outra = $this->empresaEmissora('Consultório Dois');
                $this->ativar($outra, $this->cadastros($outra)[0]);
                $envia('CPF 529.982.247-25, 100');
            },
            'resumo' => fn () => $envia('CPF 529.982.247-25, 100'),
            'resumo_cliente_novo' => function () use ($novo, $cep, $envia) { $novo(); $cep(); $envia('CNPJ 11.222.333/0001-81, 100', 'Empresa Cliente Ltda', '97010-000', '45'); },
        ];
    }

    /** Conversa de tipos diferentes, enviada de verdade em cada pergunta; a lista completa é conferida nas regras, mais abaixo. */
    private const ENVIADAS = ['Eu já passei essa informação', 'não entendi', 'por que precisa disso?', 'te mando em 10 minutos', 'às 15h eu te mando', 'já são 3 vezes que eu falo isso',
        'é o mesmo da nota passada', 'kkkk', 'tanto faz', 'vou perguntar pra ela', 'nossa, que difícil', 'usa os dados da nota anterior', 'acabei de informar'];

    public function test_conversa_nao_altera_o_pedido_em_nenhuma_pergunta(): void
    {
        $this->travelTo('2026-12-17 10:00');
        $limpo = fn (Solicitacao $s) => array_diff_key((array) $s->dados, array_flip(['resumo_mensagem_id', 'alertas', 'origens', 'opcoes', 'valores_encontrados']));
        foreach ($this->cenarios() as $nome => $preparar) {
            \Illuminate\Support\Facades\DB::beginTransaction();
            $preparar();
            $s = $this->solicitacao();
            [$antes, $estado, $hash] = [$limpo($s), $s->estado, $s->resumo_hash];
            foreach (self::ENVIADAS as $frase) {
                $enviadas = count($this->whatsapp->enviadas);
                $this->enviar($frase);
                $s->refresh();
                $this->assertEquals($antes, $limpo($s), "{$nome}: {$frase}");
                $this->assertSame([$estado, $hash], [$s->estado, $s->resumo_hash], "{$nome}: {$frase}");
                $this->assertCount($enviadas + 1, $this->whatsapp->enviadas, "{$nome}: {$frase} ficou sem resposta.");
            }
            \Illuminate\Support\Facades\DB::rollBack();
        }
    }

    public function test_resposta_a_conversa_explica_e_o_pedido_segue(): void
    {
        $this->cenarios()['numero_endereco']();
        $this->enviar('espera um pouco');
        $this->assertStringStartsWith('Sem problema, eu aguardo.', $this->ultimaResposta());
        $this->assertStringContainsString('Qual é o número do endereço', $this->ultimaResposta());
        $this->enviar('por que precisa disso?');
        $this->assertStringContainsString('a nota exige o endereço completo', $this->ultimaResposta());
        $this->enviar('já te falei, é o número 45');
        $s = $this->solicitacao();
        $this->assertSame(['aguardando_confirmacao', '45'], [$s->estado, $s->resumo['novo_tomador']['endereco']['numero']], 'O dado junto da conversa é aproveitado.');
        $this->enviar('tá errado');
        $this->assertStringContainsString('Não mudei nada na nota', $this->ultimaResposta());
        $this->enviar('não é isso, o valor é 380');
        $this->assertSame('380.00', $s->refresh()->resumo['valor']);
        $this->enviar('só um minuto');
        $this->enviar('sim');
        $this->assertSame('rascunho_criado', $s->refresh()->estado, 'O SIM continua valendo depois da conversa.');
    }

    public function test_conversa_sem_pedido_aberto_nao_cria_nota(): void
    {
        foreach (['te mando em 10 minutos', 'às 15h eu te mando', 'já são 3 vezes que eu falo isso', 'acabei de informar', 'conforme combinado'] as $frase) {
            $this->enviar($frase);
            $this->assertSame(0, Solicitacao::query()->where('empresa_operadora_id', $this->operadora->id)->count(), $frase);
        }
    }

    public function test_regras_recusam_conversa_e_aceitam_respostas_de_verdade(): void
    {
        $i = app(\App\Services\EmissorVirtual\InterpretadorMensagem::class);
        foreach (self::FRASES as $frase) {
            if ($i->intencao($frase) !== null) {
                continue; // "Me liga", "cadê a nota?": têm resposta própria antes de chegar aos campos.
            }
            $this->assertNull($i->nomeRespondido($frase), "nome: {$frase}");
            $this->assertNull($i->enderecoDigitado($frase, 'logradouro'), "rua: {$frase}");
            $this->assertNull($i->enderecoDigitado($frase, 'bairro'), "bairro: {$frase}");
            $this->assertNull($i->numeroEndereco($frase), "número: {$frase}");
            $this->assertFalse($i->pareceDescricao($frase), "descrição: {$frase}");
            $this->assertSame([], $i->extrair($frase)['valores'], "valor: {$frase}");
        }
        foreach (['Luiz Augusto Ferro', 'João', 'Maria de Fátima dos Santos', 'Ali Hassan', 'Nair Bom Despacho', 'Padaria Já Vai Ltda', 'Clínica Mais Saúde', 'Nome: Quem Disse Modas', '3M do Brasil',
            'Mercado Bom Dia', 'Dia Comércio', 'Associação dos Amigos do Bairro', 'Posto Avenida', 'Escola Estadual Professora Maria Rocha', 'Silva & Filhos', 'Agropecuária Boa Esperança'] as $nome) {
            $this->assertNotNull($i->nomeRespondido($nome), $nome);
        }
        foreach (['Centro', 'Nossa Senhora de Fátima', 'Nossa Senhora das Dores', 'Bom Fim', 'Boa Vista', 'Passo D\'Areia', 'Cidade Alta', 'Boi Morto', 'Km 3', 'Três Barras', 'Novo Mundo', 'Menino Deus', 'São José',
            'Interior', 'Campo do Meio', 'Vila Nova', 'bairro Espera Feliz', 'Parque Pinheiro Machado', '1º de Maio'] as $bairro) {
            $this->assertNotNull($i->enderecoDigitado($bairro, 'bairro'), $bairro);
        }
        foreach (['Rua 7 de Setembro', 'Sete de Setembro', 'Av. Nossa Senhora Medianeira, 1200', 'Estrada Municipal', 'Rua Que Não Tem Nome', 'Linha São João', 'Coronel Niederauer'] as $rua) {
            $this->assertNotNull($i->enderecoDigitado($rua, 'logradouro'), $rua);
        }
        foreach (['45' => '45', 'é o 45' => '45', 'número 120, apto 302' => '120, apto 302', 'nº 12' => '12', '1520 B' => '1520 B', '100 fundos' => '100 fundos', 'km 12' => 'km 12', 's/n' => 'S/N', 'SN' => 'S/N', 'não tem número' => 'S/N',
            'sem número' => 'S/N', 'não tem' => 'S/N', 'casa 3' => '3', '45 casa 2' => '45 casa 2'] as $texto => $numero) {
            $this->assertSame($numero, $i->numeroEndereco((string) $texto), (string) $texto);
        }
        foreach (['Consulta de retorno', 'Mensalidade de dezembro', 'Honorários contábeis ref. 12/2026', 'Sessão 3 de 10', 'Paciente: João da Silva', 'Serviço prestado conforme contrato 15', 'Manutenção preventiva, material não incluso',
            'Atendimento em 15/12 às 14h', 'Parcela 2/5'] as $descricao) {
            $this->assertTrue($i->pareceDescricao($descricao), $descricao);
        }
        foreach (['valor errado', 'errei o valor', 'Errei', 'cliente não quis pagar', 'ele já tinha pago', 'não precisa mais', 'nota duplicada', 'eu digitei o CPF errado', 'O valor saiu incorreto', 'serviço não prestado'] as $motivo) {
            $this->assertTrue($i->pareceMotivo($motivo), $motivo);
        }
        foreach (['já te falei isso antes', 'não sei', 'espera um pouco', 'por que precisa disso?', 'kkkk', 'volto em 1 hora', 'vou ver e te mando', 'inventa qualquer coisa'] as $frase) {
            $this->assertFalse($i->pareceMotivo($frase), $frase);
        }
        // Tempo e contagem não são dinheiro; o valor ao lado continua valendo.
        foreach (['350' => ['350.00'], 'R$ 50' => ['50.00'], '10 dias de serviço, R$ 500,00' => ['500.00'], 'em 10 minutos mando, é 350' => ['350.00'], '15,50' => ['15.50'], '100 reais por hora' => ['100.00']] as $texto => $valores) {
            $this->assertSame($valores, $i->extrair((string) $texto)['valores'], (string) $texto);
        }
        foreach (['nota para Maria Souza, 200' => 'Maria Souza', 'preciso pra hoje uma nota para Maria Souza' => 'Maria Souza', 'nota pra Agora Serviços Ltda' => 'Agora Serviços Ltda', 'preciso da nota pra hoje' => null] as $texto => $nome) {
            $this->assertSame($nome, $i->nome($texto), $texto);
        }
    }

    public function test_descricao_recusada_por_engano_pode_ser_dita_expressamente(): void
    {
        $this->cenarios()['complemento']();
        $this->enviar('não incluso material');
        $this->assertStringContainsString('escreva *Descrição:* antes do texto', $this->ultimaResposta());
        $this->enviar('Descrição: não incluso material');
        $s = $this->solicitacao();
        $this->assertSame(['aguardando_confirmacao', 'não incluso material'], [$s->estado, $s->dados['complemento']]);
    }

    public function test_motivo_do_cancelamento_nao_aceita_conversa_nem_outro_pedido(): void
    {
        $this->liberarCancelamentoParaRecepcao();
        $this->notaEmitida($this->empresa, $this->maria, '350.00', '15', ['canal' => 'api']);
        $this->enviar('Cancela a nota 15');
        $pedido = PedidoCancelamento::daEmpresa($this->empresa)->sole();
        foreach (['espera um pouco', 'não sei', 'por que precisa disso?', 'já te falei isso antes'] as $frase) {
            $this->enviar($frase);
            $this->assertSame(['aguardando_motivo', null], [$pedido->refresh()->estado, $pedido->motivo], $frase);
            $this->assertStringContainsString('nada foi cancelado', $this->ultimaResposta());
        }
        // Um pedido de nota, e as respostas dele, não viram o motivo.
        $this->travel(5)->seconds();
        $this->enviar('emite uma nota para Maria');
        $this->assertStringContainsString('valor', $this->ultimaResposta());
        $this->travel(5)->seconds();
        $this->enviar('o valor é 1200');
        $this->assertSame('1200.00', $this->solicitacao()->resumo['valor'] ?? null);
        $this->assertSame(['aguardando_motivo', null], [$pedido->refresh()->estado, $pedido->motivo]);
        $this->enviar('Motivo: valor errado');
        $this->assertSame('valor errado', $pedido->refresh()->motivo);
    }

    public function test_ia_confere_o_texto_livre_que_as_regras_nao_pegaram(): void
    {
        $this->cenarios()['bairro']();
        app(CredenciaisPlataforma::class)->definir(CredenciaisPlataforma::IA_CLAUDE, 'chave-teste', null);
        $tipos = ['que lugar mais longe de tudo' => 'conversa', 'cachorro latindo' => 'conversa', 'Passo das Tropas' => 'dado'];
        Http::fake(['api.anthropic.com/*' => function (\Illuminate\Http\Client\Request $r) use ($tipos) {
            preg_match('~<resposta>(.*)</resposta>~', $r['messages'][0]['content'], $m);

            return Http::response(['content' => [['type' => 'text', 'text' => json_encode(['tipo' => $tipos[$m[1]] ?? 'duvida'])]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 9, 'output_tokens' => 3]]);
        }]);
        $this->enviar('cachorro latindo');
        $this->assertArrayNotHasKey('bairro', $this->solicitacao()->dados['endereco']);
        $this->assertStringContainsString('Qual é o bairro', $this->ultimaResposta());
        $this->assertSame(1, ConsumoIa::query()->where('modalidade', 'resposta')->count());
        $this->enviar('Passo das Tropas');
        $this->assertSame('Passo das Tropas', $this->solicitacao()->dados['endereco']['bairro']);
        $this->enviar('45');
        $this->assertSame(2, ConsumoIa::query()->where('modalidade', 'resposta')->count(), 'Número não precisa da IA.');
    }

    public function test_falha_da_ia_mantem_a_leitura_das_regras(): void
    {
        $this->cenarios()['bairro']();
        app(CredenciaisPlataforma::class)->definir(CredenciaisPlataforma::IA_CLAUDE, 'chave-teste', null);
        Http::fake(['api.anthropic.com/*' => Http::response([], 500)]);
        $this->enviar('Camobi');
        $this->assertSame('Camobi', $this->solicitacao()->dados['endereco']['bairro']);
    }

    /** IA que aponta os campos cujo valor no resumo é um dos informados. */
    private function iaConfere(array $suspeitos): void
    {
        app(CredenciaisPlataforma::class)->definir(CredenciaisPlataforma::IA_CLAUDE, 'chave-teste', null);
        Http::fake(['api.anthropic.com/*' => function (\Illuminate\Http\Client\Request $r) use ($suspeitos) {
            $texto = $r['messages'][0]['content'];
            if (! str_contains($texto, '<dados>')) {
                return Http::response([], 500);
            }
            preg_match_all('~^(\w+): (.+)$~m', \Illuminate\Support\Str::after($texto, '<dados>'), $m);
            $problemas = array_keys(array_intersect(array_combine($m[1], $m[2]), $suspeitos));

            return Http::response(['content' => [['type' => 'text', 'text' => json_encode(['problemas' => $problemas])]], 'stop_reason' => 'end_turn', 'usage' => ['input_tokens' => 9, 'output_tokens' => 3]]);
        }]);
    }

    private function conferencias(): int
    {
        return ConsumoIa::query()->where('modalidade', 'conferir')->count();
    }

    public function test_ia_confere_o_resumo_e_pergunta_so_o_ponto_suspeito(): void
    {
        $this->iaConfere(['R$ 10,00']);
        $this->enviar('CPF 529.982.247-25, R$ 10,00');
        $s = $this->solicitacao();
        $this->assertSame(['coletando', 'conferencia', null], [$s->estado, $s->dados['aguardando'], $s->resumo_hash]);
        $this->assertStringContainsString("Registrei o valor como *R$ 10,00*. Está certo?", $this->ultimaResposta());
        Http::assertSent(fn (\Illuminate\Http\Client\Request $r) => str_contains($r['messages'][0]['content'], 'Solicitante: CPF [CPF informado], R$ 10,00') && ! str_contains(json_encode($r->data()), '982.247'));

        // Conversa no lugar da resposta: nada muda, a pergunta volta e a IA não é chamada de novo.
        $this->enviar('espera um pouco');
        $this->assertStringContainsString('Está certo?', $this->ultimaResposta());
        $this->assertSame(1, $this->conferencias());

        // O SIM desta pergunta vale só para o dado: a nota ainda exige o SIM do resumo.
        $this->enviar('sim');
        $s->refresh();
        $this->assertSame(['aguardando_confirmacao', null], [$s->estado, $s->confirmada_em]);
        $this->assertStringContainsString('*Confira a nota:*', $this->ultimaResposta());
        $this->assertSame(1, $this->conferencias());
        $this->enviar('sim');
        $this->assertSame('rascunho_criado', $s->refresh()->estado);
    }

    public function test_conferencia_tambem_vale_com_a_ia_conduzindo_a_conversa(): void
    {
        \App\Services\EmissorVirtual\LiberacaoEmissorVirtual::definirIaCaminho($this->operadora->id, 'ligada', $this->admin->id);
        $this->iaConfere(['R$ 10,00']);
        $this->enviar('CPF 529.982.247-25, R$ 10,00');
        $this->assertStringContainsString('Registrei o valor como *R$ 10,00*', $this->ultimaResposta());
        $this->enviar('sim');
        $s = $this->solicitacao();
        $this->assertSame(['aguardando_confirmacao', null], [$s->estado, $s->confirmada_em]);
    }

    public function test_dado_correto_ou_nao_em_resposta_a_conferencia(): void
    {
        $this->iaConfere(['R$ 10,00', 'Maria Oliveira']);
        $joao = app(PreparacaoNfse::class)->salvarTomador($this->empresa->id, null, ['documento' => '11144477735', 'nome' => 'João Pereira', 'ativo' => true,
            'cep' => '97010000', 'logradouro' => 'Rua Exemplo', 'numero' => '123', 'bairro' => 'Centro', 'codigo_municipio_ibge' => '4316907', 'uf' => 'RS']);
        $this->enviar('CPF 529.982.247-25, R$ 10,00');
        $this->assertStringContainsString('Registrei o cliente como *Maria Oliveira*', $this->ultimaResposta());
        $this->enviar('João Pereira');
        $this->assertStringContainsString('Registrei o valor como', $this->ultimaResposta());
        $this->assertSame($joao->id, $this->solicitacao()->dados['tomador_id']);
        $this->enviar('380');
        $s = $this->solicitacao();
        $this->assertSame(['aguardando_confirmacao', '380.00', 'João Pereira'], [$s->estado, $s->resumo['valor'], $s->resumo['tomador']]);
        $this->enviar('cancelar');

        $this->enviar('CPF 111.444.777-35, R$ 10,00');
        $this->enviar('não');
        $s = $this->solicitacao();
        $this->assertSame(['coletando', 'valor'], [$s->estado, $s->dados['aguardando']], '"Não" recusa o dado, não o pedido.');
        $this->assertArrayNotHasKey('valor', $s->dados);
        $this->enviar('380');
        $this->assertSame('380.00', $this->solicitacao()->resumo['valor'] ?? null);
        $this->enviar('cancelar');

        $this->enviar('CPF 111.444.777-35, R$ 10,00');
        $this->enviar('cancelar');
        $this->assertSame('cancelada', $this->solicitacao()->estado);
    }

    public function test_conferencia_do_endereco_do_servico_e_da_descricao(): void
    {
        $exame = app(PreparacaoNfse::class)->salvarServico($this->empresa->id, null, ['codigo' => 'C2', 'nome' => 'Exame', 'descricao' => 'Exame clínico', 'codigo_tributacao_nacional' => '040101', 'ativo' => true]);
        Configuracao::daEmpresa($this->empresa)->update(['servicos_permitidos' => [$this->servico->id, $exame->id]]);
        $this->iaConfere(['Consulta', 'Cachorro Latindo', '45', 'retorno']);
        $this->cenarios()['bairro']();
        foreach (['cachorro latindo', '45'] as $texto) {
            $this->enviar($texto);
        }
        $this->assertStringContainsString('Registrei o serviço como *Consulta*', $this->ultimaResposta());
        $this->enviar('não');
        $this->assertStringContainsString("1 - Consulta\n2 - Exame", $this->ultimaResposta());
        $this->enviar('2');
        $this->assertStringContainsString('Registrei o número do endereço como *45*', $this->ultimaResposta());
        $this->enviar('é o 54');
        $this->assertStringContainsString('Registrei o bairro do cliente como *Cachorro Latindo*', $this->ultimaResposta());
        $this->enviar('Camobi');
        $s = $this->solicitacao();
        $e = $s->resumo['novo_tomador']['endereco'] ?? [];
        $this->assertSame(['aguardando_confirmacao', 'Exame', '54', 'Camobi', '100.00'], [$s->estado, $s->resumo['servico'] ?? null, $e['numero'] ?? null, $e['bairro'] ?? null, $s->resumo['valor'] ?? null]);
        $this->enviar('cancelar');

        $this->enviar('CPF 529.982.247-25, R$ 100,00, exame referente a retorno');
        $this->assertStringContainsString('Registrei a descrição complementar como *retorno*', $this->ultimaResposta());
        $this->enviar('sessão de fisioterapia');
        $this->assertStringContainsString('sessão de fisioterapia', $this->solicitacao()->resumo['descricao'] ?? '');
    }

    public function test_sem_ia_ou_com_falha_o_resumo_segue_normalmente(): void
    {
        $this->enviar('CPF 529.982.247-25, 100');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado);
        $this->enviar('cancelar');
        app(CredenciaisPlataforma::class)->definir(CredenciaisPlataforma::IA_CLAUDE, 'chave-teste', null);
        Http::fake(['api.anthropic.com/*' => Http::sequence()->push([], 500)->push(['content' => [['type' => 'text', 'text' => '{"problemas": "valor"}']], 'stop_reason' => 'end_turn'])->whenEmpty(Http::response([], 500))]);
        foreach (['falha', 'resposta inválida'] as $caso) {
            $this->enviar('CPF 529.982.247-25, 100');
            $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado, $caso);
            $this->enviar('cancelar');
        }
        config(['emissor_virtual.ia.limite_diario_empresa' => 0]);
        $this->enviar('CPF 529.982.247-25, 100');
        $this->assertSame('aguardando_confirmacao', $this->solicitacao()->estado, 'limite');
    }
}
