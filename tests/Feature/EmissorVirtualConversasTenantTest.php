<?php

namespace Tests\Feature;

use App\Livewire\Nfse\EmissorVirtual;
use App\Livewire\Nfse\EmissorVirtualConversas;
use App\Models\Empresa;
use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Conversa;
use App\Models\EmissorVirtual\Mensagem;
use App\Models\EmissorVirtual\Remetente;
use App\Models\EmissorVirtual\Solicitacao;
use App\Models\EmpresasOperadora;
use App\Models\User;
use App\Services\EmissorVirtual\EventosEmissorVirtual;
use App\Services\EmissorVirtual\LiberacaoEmissorVirtual;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

class EmissorVirtualConversasTenantTest extends TestCase
{
    use DatabaseTransactions;

    private const ANA = '5555991112222';

    private const BRUNO = '5555993334444';

    private EmpresasOperadora $operadora;

    private User $admin;

    private Canal $canal;

    private Empresa $clinica;

    private Empresa $oficina;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->operadora, $this->admin, $this->canal] = $this->escritorio();
        $this->actingAs($this->admin);
        $this->clinica = $this->empresa('Clínica Exemplo', self::ANA, 'Ana Recepção');
        $this->oficina = $this->empresa('Oficina Beta', self::BRUNO, 'Bruno Oficina');
    }

    /** @return array{0: EmpresasOperadora, 1: User, 2: Canal} */
    private function escritorio(): array
    {
        $operadora = EmpresasOperadora::factory()->create(['ativo' => true]);
        LiberacaoEmissorVirtual::definir($operadora->id, 'rascunho', null, null);
        $admin = User::factory()->create(['empresa_operadora_id' => $operadora->id, 'role' => 'admin', 'ativo' => true]);
        $canal = Canal::withoutGlobalScopes()->create(['empresa_operadora_id' => $operadora->id, 'nome_instancia' => 'ev-lista-'.$operadora->id, 'estado' => 'conectado', 'numero' => '5555999990000']);

        return [$operadora, $admin, $canal];
    }

    private function empresa(string $nome, string $numero, string $solicitante): Empresa
    {
        $empresa = Empresa::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'ativo' => true, 'razao_social' => $nome]);
        app(PreparacaoNfse::class)->salvarConfiguracao($empresa->id, ['habilitado_preparo' => true]);
        (new Remetente)->forceFill(['empresa_operadora_id' => $this->operadora->id, 'empresa_id' => $empresa->id, 'numero' => $numero,
            'nome' => $solicitante, 'responsavel_id' => $this->admin->id, 'ativo' => true, 'criado_por' => $this->admin->id])->save();

        return $empresa;
    }

    private function mensagem(string $numero, string $texto, array $extra = []): Mensagem
    {
        $m = new Mensagem;
        $m->forceFill(array_merge(['empresa_operadora_id' => $this->operadora->id, 'canal_id' => $this->canal->id, 'direcao' => 'entrada',
            'provedor_id' => (string) Str::uuid(), 'remetente_numero' => $numero, 'tipo' => 'texto', 'status' => 'processada', 'texto' => $texto], $extra))->save();

        return $m;
    }

    private function pedido(Empresa $empresa, string $numero): Solicitacao
    {
        return Solicitacao::query()->create(['uuid' => (string) Str::uuid(), 'empresa_operadora_id' => $empresa->empresa_operadora_id, 'empresa_id' => $empresa->id,
            'remetente_numero' => $numero, 'estado' => 'cancelada', 'resumo' => ['tomador' => 'Maria Oliveira', 'documento' => '52998224725',
                'valor' => 350, 'servico' => 'Consulta', 'descricao' => 'Consulta médica']]);
    }

    public function test_lista_por_numero_e_abre_a_conversa_completa(): void
    {
        $pedido = $this->pedido($this->clinica, self::ANA);
        $this->mensagem(self::ANA, 'bom dia');
        $this->mensagem(self::ANA, 'CPF 529.982.247-25, 350', ['solicitacao_id' => $pedido->id, 'empresa_id' => $this->clinica->id]);
        $this->mensagem(self::ANA, 'Confira o resumo', ['direcao' => 'saida', 'status' => 'falha', 'solicitacao_id' => $pedido->id, 'empresa_id' => $this->clinica->id]);
        $ultima = $this->mensagem(self::BRUNO, 'oi, tudo bem?');
        $this->mensagem('5555998887777', 'sem vínculo', ['status' => 'ignorada']);

        $this->get(route('nfse.emissor-virtual.conversas'))->assertOk()->assertSee('Ana Recepção')->assertSee('Bruno Oficina')
            ->assertDontSee(self::ANA)->assertDontSee('7777');
        $this->get(route('nfse.emissor-virtual'))->assertOk()->assertSee(route('nfse.emissor-virtual.conversas'));

        $tela = Livewire::test(EmissorVirtualConversas::class)->assertViewHas('conversas', fn ($c) => $c->total() === 2 && $c->first()->remetente_numero === self::BRUNO);
        $ana = Mensagem::query()->where('remetente_numero', self::ANA)->max('id');
        $tela->call('abrirConversa', $ana)
            ->assertSeeHtmlInOrder(['Conversa com Ana Recepção', 'bom dia', 'Pedido de nota', 'Maria Oliveira', '•••.982.247-••', 'não entregue', 'Confira o resumo'])
            ->assertDontSee('529.982.247-25')->assertDontSee(self::ANA)
            ->call('fecharConversa')->assertDontSee('Conversa com')
            ->call('abrirConversa', $ultima->id)->assertSee('Conversa com Bruno Oficina')->assertDontSee('bom dia');

        $this->get(route('nfse.emissor-virtual', ['solicitacao' => $pedido->id]))->assertOk()->assertSee('Solicitação pelo WhatsApp');
    }

    public function test_filtros(): void
    {
        $pedido = $this->pedido($this->clinica, self::ANA);
        $this->mensagem(self::ANA, 'nota para Maria', ['solicitacao_id' => $pedido->id, 'empresa_id' => $this->clinica->id]);
        $this->mensagem(self::ANA, 'resposta', ['direcao' => 'saida', 'status' => 'falha']);
        $duvida = $this->mensagem(self::BRUNO, 'qual a previsão do tempo?');
        app(EventosEmissorVirtual::class)->registrar($this->operadora->id, $this->oficina->id, 'intencao_reconhecida', ['intencao' => 'fora_do_assunto', 'mensagem_id' => $duvida->id]);
        $antiga = $this->mensagem('5555996665555', 'mensagem antiga');
        Mensagem::query()->whereKey($antiga->id)->update(['created_at' => now()->subDays(40)]);

        $numeros = fn (array $esperado) => fn ($c) => $c->pluck('remetente_numero')->all() === $esperado;
        Livewire::test(EmissorVirtualConversas::class)
            ->assertViewHas('conversas', $numeros([self::BRUNO, self::ANA]))
            ->assertSee('1 não entendida')->assertSee('1 com falha')
            ->set('filtroTipo', 'sem_pedido')->assertViewHas('conversas', $numeros([self::BRUNO]))
            ->set('filtroTipo', 'nao_entendidas')->assertViewHas('conversas', $numeros([self::BRUNO]))
            ->set('filtroTipo', 'falha')->assertViewHas('conversas', $numeros([self::ANA]))
            ->set('filtroTipo', '')->set('filtroEmpresa', (string) $this->oficina->id)->assertViewHas('conversas', $numeros([self::BRUNO]))
            ->set('filtroEmpresa', '')->set('filtroSolicitante', 'ana')->assertViewHas('conversas', $numeros([self::ANA]))
            ->set('filtroSolicitante', '4444')->assertViewHas('conversas', $numeros([self::BRUNO]))
            ->set('filtroSolicitante', '%a')->assertViewHas('conversas', $numeros([]))->assertSee('Nenhuma conversa encontrada')
            ->set('filtroSolicitante', '')->set('filtroDias', 90)->assertViewHas('conversas', fn ($c) => $c->total() === 3)
            ->call('abrirConversa', $duvida->id)->assertSee('não entendida');
    }

    public function test_carrega_mensagens_anteriores(): void
    {
        $this->mensagem(self::ANA, 'a primeira de todas');
        for ($i = 0; $i < 100; $i++) {
            $ultima = $this->mensagem(self::ANA, 'mensagem '.$i);
        }
        Livewire::test(EmissorVirtualConversas::class)->call('abrirConversa', $ultima->id)
            ->assertDontSee('a primeira de todas')->assertSee('Carregar mensagens anteriores')
            ->call('carregarAnteriores')->assertSee('a primeira de todas')->assertDontSee('Carregar mensagens anteriores');
    }

    public function test_acesso_restrito_e_outro_escritorio_nao_veem_a_conversa(): void
    {
        [, $outro] = $this->escritorio();
        $daClinica = $this->mensagem(self::ANA, 'texto da clínica', ['empresa_id' => $this->clinica->id]);
        $semEmpresa = $this->mensagem(self::ANA, 'texto sem empresa');
        $this->mensagem(self::BRUNO, 'texto da oficina', ['empresa_id' => $this->oficina->id]);
        Conversa::query()->create(['empresa_operadora_id' => $this->operadora->id, 'remetente_numero' => self::ANA, 'simulacao' => false,
            'humano_desde' => now(), 'humano_ate' => now()->addHour(), 'humano_empresa_id' => $this->clinica->id]);
        Livewire::test(EmissorVirtualConversas::class)->assertSee('Em atendimento pela equipe');

        $restrito = User::factory()->create(['empresa_operadora_id' => $this->operadora->id, 'role' => 'operador', 'ativo' => true, 'modo_acesso_empresas' => 'somente']);
        DB::table('usuario_empresa_acessos')->insert(['user_id' => $restrito->id, 'empresa_id' => $this->clinica->id]);
        $this->actingAs($restrito);
        Livewire::test(EmissorVirtualConversas::class)->assertViewHas('conversas', fn ($c) => $c->total() === 1)
            ->assertSee('texto da clínica')->assertDontSee('texto sem empresa')->assertDontSee('Oficina Beta')
            ->call('abrirConversa', $semEmpresa->id)->assertDontSee('Conversa com')
            ->call('abrirConversa', $daClinica->id)->assertSee('Conversa com')->assertDontSee('texto sem empresa');

        $this->actingAs($outro);
        Livewire::test(EmissorVirtualConversas::class)->assertViewHas('conversas', fn ($c) => $c->total() === 0)
            ->call('abrirConversa', $daClinica->id)->assertDontSee('texto da clínica');
    }
}
