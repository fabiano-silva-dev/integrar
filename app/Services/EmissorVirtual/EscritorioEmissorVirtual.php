<?php

namespace App\Services\EmissorVirtual;

use App\Models\Empresa;
use App\Models\EmissorVirtual\ConsumoIa;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\Escritorio;
use App\Models\EmissorVirtual\Remetente;
use App\Models\EmpresasOperadora;
use App\Services\OperadoraContext;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Visão do escritório (organização cliente da plataforma): ele é dono do número de atendimento e atende,
 * por esse número, as empresas clientes dele. Quem escreve é a empresa emissora (sócio ou funcionário
 * autorizado), pedindo notas para os clientes dela (tomadores).
 */
class EscritorioEmissorVirtual
{
    public function __construct(
        private readonly CanalEmissorVirtual $canais,
        private readonly ConfiguracaoEmissorVirtual $configuracao,
        private readonly AssistenteConfiguracaoEmissorVirtual $assistente,
        private readonly EventosEmissorVirtual $eventos,
    ) {}

    /** Resposta a um cumprimento ("oi", "bom dia") ou a uma mensagem sem dados de nota. */
    public const SAUDACAO_PADRAO = 'Olá! Aqui é o atendimento de notas fiscais de {escritorio}. Para emitir uma nota, envie o CPF/CNPJ ou o nome do seu cliente e o valor. Exemplo: CPF 123.456.789-09, 350,00.'."\n".'Também posso listar as *notas de hoje* ou enviar o *PDF* de uma nota pelo número ou pelo cliente (ex.: PDF 123 ou PDF da Maria).';

    /** Abertura da primeira resposta quando a mensagem já traz dados da nota; vazio = sem abertura. */
    public const ABERTURA_PADRAO = '';

    public const TAMANHO_MENSAGEM = 600;

    /** Texto do atendimento com {escritorio} e {nome} (quem escreveu) preenchidos. */
    public static function mensagem(int $operadoraId, string $tipo, string $nome = ''): string
    {
        $coluna = $tipo === 'abertura' ? 'mensagem_abertura' : 'mensagem_saudacao';
        $modelo = trim((string) Escritorio::query()->where('empresa_operadora_id', $operadoraId)->value($coluna));
        if ($modelo === '') {
            $modelo = $tipo === 'abertura' ? self::ABERTURA_PADRAO : self::SAUDACAO_PADRAO;
        }
        if ($modelo === '') {
            return '';
        }
        $texto = strtr($modelo, ['{escritorio}' => self::nomeAtendimento($operadoraId), '{nome}' => trim($nome)]);

        // Sem nome conhecido, "Olá, {nome}!" vira "Olá!".
        return trim((string) preg_replace(['/[ \t]*,[ \t]*([!.?])/u', '/[ \t]{2,}/u'], ['$1', ' '], $texto));
    }

    /** Nome que assina as mensagens do atendimento; sem preferência, o nome do escritório. */
    public static function nomeAtendimento(int $operadoraId): string
    {
        $nome = trim((string) Escritorio::query()->where('empresa_operadora_id', $operadoraId)->value('nome_atendimento'));
        if ($nome !== '') {
            return $nome;
        }
        $operadora = EmpresasOperadora::query()->find($operadoraId, ['nome_fantasia', 'razao_social']);

        return trim((string) ($operadora?->nome_fantasia ?: $operadora?->razao_social)) ?: 'escritório';
    }

    public function preferencias(): array
    {
        $operadora = OperadoraContext::requireId();

        $preferencia = Escritorio::query()->where('empresa_operadora_id', $operadora)->first();

        // Os textos vêm preenchidos com o que o atendimento usa hoje, para editar a partir dele.
        return [
            'nome_atendimento' => (string) $preferencia?->nome_atendimento,
            'mensagem_saudacao' => (string) ($preferencia?->mensagem_saudacao ?: self::SAUDACAO_PADRAO),
            'mensagem_abertura' => (string) ($preferencia?->mensagem_abertura ?: self::ABERTURA_PADRAO),
        ];
    }

    public function salvarMensagens(?string $saudacao, ?string $abertura): void
    {
        abort_unless($this->canais->podeAdministrar(), 403);
        $operadora = OperadoraContext::requireId();
        $limpar = fn (?string $t) => trim(str_replace("\r\n", "\n", (string) $t));
        $saudacao = $limpar($saudacao);
        $abertura = $limpar($abertura);
        $erros = [];
        foreach (['mensagemSaudacao' => $saudacao, 'mensagemAbertura' => $abertura] as $campo => $texto) {
            if (mb_strlen($texto) > self::TAMANHO_MENSAGEM) {
                $erros[$campo] = 'Use até '.self::TAMANHO_MENSAGEM.' caracteres.';
            }
        }
        if ($erros) {
            throw ValidationException::withMessages($erros);
        }
        Escritorio::query()->updateOrCreate(['empresa_operadora_id' => $operadora], [
            // Igual ao padrão ou vazio: guarda-se nada, e uma melhoria futura do texto padrão chega ao escritório.
            'mensagem_saudacao' => $saudacao === '' || $saudacao === self::SAUDACAO_PADRAO ? null : $saudacao,
            'mensagem_abertura' => $abertura === '' || $abertura === self::ABERTURA_PADRAO ? null : $abertura,
            'atualizado_por' => auth()->id(),
        ]);
        $this->eventos->registrar($operadora, null, 'escritorio_atualizado', ['campo' => 'mensagens']);
    }

    public function salvarNome(?string $nome): void
    {
        abort_unless($this->canais->podeAdministrar(), 403);
        $operadora = OperadoraContext::requireId();
        $nome = trim(preg_replace('/\s+/', ' ', (string) $nome) ?? '');
        if (mb_strlen($nome) > 80) {
            throw ValidationException::withMessages(['nomeAtendimento' => 'Use até 80 caracteres.']);
        }
        if (preg_match('/\d{3}\.?\d{3}\.?\d{3}-?\d{2}|\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}/', $nome)) {
            throw ValidationException::withMessages(['nomeAtendimento' => 'Não coloque CPF ou CNPJ no nome do atendimento.']);
        }
        Escritorio::query()->updateOrCreate(['empresa_operadora_id' => $operadora], ['nome_atendimento' => $nome !== '' ? $nome : null, 'atualizado_por' => auth()->id()]);
        $this->eventos->registrar($operadora, null, 'escritorio_atualizado', ['campo' => 'nome_atendimento']);
    }

    /** Modo liberado pela plataforma e uso de IA de hoje: só leitura para o escritório. */
    public function situacaoPlataforma(): array
    {
        $operadora = OperadoraContext::requireId();
        $modo = LiberacaoEmissorVirtual::modo($operadora);

        return [
            'modo' => $modo, 'rotulo' => LiberacaoEmissorVirtual::MODOS[$modo],
            'limite_ia' => LiberacaoEmissorVirtual::limiteIaDiario($operadora),
            'uso_ia_hoje' => ConsumoIa::withoutGlobalScopes()->where('empresa_operadora_id', $operadora)->where('created_at', '>=', now()->startOfDay())->count(),
        ];
    }

    /**
     * Empresas clientes que usam (ou começaram a configurar) o Emissor Virtual, com o estado do passo a passo.
     *
     * @return Collection<int, array{empresa: Empresa, etapas: array, numeros: int, ativo: bool}>
     */
    public function empresas(): Collection
    {
        // Escopos do escritório e do acesso às empresas se aplicam (RegistroNfse); a tela exige acesso integral.
        $configs = Configuracao::query()->with('empresa')->get()->filter(fn ($c) => $c->empresa !== null);
        $numeros = Remetente::query()->where('ativo', true)->selectRaw('empresa_id, COUNT(*) as total')->groupBy('empresa_id')->pluck('total', 'empresa_id');
        $semConfig = Remetente::query()->where('ativo', true)->whereNotIn('empresa_id', $configs->pluck('empresa_id'))->pluck('empresa_id')->unique();
        $empresas = $configs->map(fn ($c) => $c->empresa)
            ->merge(Empresa::query()->whereIn('id', $semConfig)->where('empresa_operadora_id', OperadoraContext::requireId())->get());

        return $empresas->unique('id')->map(fn (Empresa $empresa) => [
            'empresa' => $empresa, 'etapas' => $this->assistente->etapas($empresa),
            'numeros' => (int) ($numeros[$empresa->id] ?? 0),
            'ativo' => (bool) $configs->firstWhere('empresa_id', $empresa->id)?->ativo,
        ])->sortBy(fn ($e) => mb_strtolower((string) ($e['empresa']->razao_social ?: $e['empresa']->nome)))->values();
    }

    /** Empresas emissoras do escritório que ainda não começaram a configuração. */
    public function empresasDisponiveis(Collection $configuradas): Collection
    {
        return Empresa::query()->emissorasNfse()->where('empresa_operadora_id', OperadoraContext::requireId())
            ->whereNotIn('empresas.id', $configuradas->map(fn ($e) => $e['empresa']->id))
            ->orderBy('razao_social')->get(['empresas.id', 'nome', 'razao_social']);
    }

    /**
     * Números autorizados de todas as empresas, agrupados por celular: mostra quem pede por mais de uma empresa.
     *
     * @return Collection<int, array{numero: string, nomes: list<string>, empresas: list<array{id: int, remetente_id: int, nome: string}>}>
     */
    public function numerosAutorizados(string $busca = ''): Collection
    {
        $consulta = Remetente::query()->where('ativo', true)->with(['empresa:id,nome,razao_social', 'responsavel:id,name'])->orderBy('nome');
        $digitos = preg_replace('/\D+/', '', $busca);
        if ($digitos !== '' && strlen($digitos) >= 4) {
            $consulta->where('numero', 'like', '%'.$digitos.'%');
        } elseif (trim($busca) !== '') {
            $consulta->where('nome', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], trim($busca)).'%');
        }

        return $consulta->limit(500)->get()->groupBy(fn (Remetente $r) => NumeroWhatsapp::chave((string) $r->numero))
            ->map(fn (Collection $grupo) => [
                'numero' => (string) $grupo->first()->numero,
                'nomes' => $grupo->pluck('nome')->unique()->values()->all(),
                'empresas' => $grupo->filter(fn ($r) => $r->empresa)->map(fn (Remetente $r) => [
                    'id' => (int) $r->empresa_id, 'remetente_id' => (int) $r->id,
                    'nome' => (string) ($r->empresa->razao_social ?: $r->empresa->nome), 'responsavel' => (string) $r->responsavel?->name,
                ])->values()->all(),
            ])->values();
    }

    /** Bloqueia o celular em todas as empresas do escritório (por exemplo, quando a pessoa deixa a empresa). */
    public function revogarEmTodas(int $remetenteId): int
    {
        abort_unless($this->canais->podeAdministrar(), 403);
        $base = Remetente::query()->where('ativo', true)->findOrFail($remetenteId);
        $variantes = NumeroWhatsapp::variantes((string) $base->numero);
        $remetentes = Remetente::query()->where('ativo', true)->whereIn('numero', $variantes)->get();
        foreach ($remetentes as $remetente) {
            $this->configuracao->revogarRemetente((int) $remetente->empresa_id, (int) $remetente->id);
        }

        return $remetentes->count();
    }
}
