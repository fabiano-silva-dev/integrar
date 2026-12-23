<?php

namespace App\Services\Plataforma;

use App\Models\ConfiguracaoPlataforma;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Chaves de serviços pagos pela plataforma (D-20), gravadas criptografadas no banco e não no .env:
 * o superadministrador troca ou revoga pela tela, sem reiniciar nada.
 */
class CredenciaisPlataforma
{
    public const IA_CLAUDE = 'emissor_virtual.ia.claude';

    public const IA_GEMINI = 'emissor_virtual.ia.gemini';

    public const IA_GROQ = 'emissor_virtual.ia.groq';

    public const WEBHOOK = 'emissor_virtual.webhook_secret';

    public const WEBHOOK_ANTERIOR = 'emissor_virtual.webhook_secret_anterior';

    public const WEBHOOK_URL = 'emissor_virtual.webhook_url';

    /** Após gerar um novo segredo, o anterior ainda vale por alguns minutos enquanto o WhatsApp é reconfigurado. */
    public const TOLERANCIA_SEGREDO_ANTERIOR_MINUTOS = 15;

    /** @var array<string, string> */
    public const CHAVES_IA = [
        self::IA_CLAUDE => 'Claude',
        self::IA_GEMINI => 'Gemini',
        self::IA_GROQ => 'Groq',
    ];

    public function valor(string $chave): string
    {
        $registro = ConfiguracaoPlataforma::query()->where('chave', $chave)->first();

        return trim((string) ($registro?->valor ?? ''));
    }

    public function chaveIa(string $provedor): string
    {
        return match ($provedor) {
            'claude' => $this->valor(self::IA_CLAUDE),
            'gemini' => $this->valor(self::IA_GEMINI),
            'groq' => $this->valor(self::IA_GROQ),
            default => '',
        };
    }

    public function definir(string $chave, string $valor, ?int $usuarioId): void
    {
        $this->garantirConhecida($chave);
        $valor = trim($valor);
        if ($valor === '') {
            throw new \InvalidArgumentException('Informe a chave.');
        }
        ConfiguracaoPlataforma::query()->updateOrCreate(['chave' => $chave], ['valor' => $valor, 'atualizado_por' => $usuarioId]);
        Log::info('Configuração da plataforma alterada.', ['chave' => $chave, 'usuario_id' => $usuarioId]);
    }

    public function revogar(string $chave, ?int $usuarioId): void
    {
        $this->garantirConhecida($chave);
        ConfiguracaoPlataforma::query()->updateOrCreate(['chave' => $chave], ['valor' => null, 'atualizado_por' => $usuarioId]);
        Log::info('Configuração da plataforma revogada.', ['chave' => $chave, 'usuario_id' => $usuarioId]);
    }

    /** Endereço que a Evolution chama; por padrão, o deste servidor. Muda só se a Evolution precisar de outro caminho (proxy, rede interna). */
    public function urlWebhook(): string
    {
        $definida = $this->valor(self::WEBHOOK_URL);

        return $definida !== '' ? $definida : self::urlWebhookPadrao();
    }

    public static function urlWebhookPadrao(): string
    {
        return route('webhooks.emissor-virtual');
    }

    public function definirUrlWebhook(?string $url, ?int $usuarioId): void
    {
        $url = trim((string) $url);
        if ($url !== '' && (! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $url))) {
            throw new \InvalidArgumentException('Informe um endereço começando com http:// ou https://.');
        }
        ConfiguracaoPlataforma::query()->updateOrCreate(['chave' => self::WEBHOOK_URL], ['valor' => $url !== '' ? $url : null, 'atualizado_por' => $usuarioId]);
        Log::info('Endereço do webhook do Emissor Virtual alterado.', ['usuario_id' => $usuarioId]);
    }

    /** Segredo que o WhatsApp envia no cabeçalho do webhook; criado automaticamente na primeira conexão. */
    public function segredoWebhook(): string
    {
        $atual = $this->valor(self::WEBHOOK);
        if ($atual !== '') {
            return $atual;
        }

        return DB::transaction(function () {
            $registro = ConfiguracaoPlataforma::query()->where('chave', self::WEBHOOK)->lockForUpdate()->first();
            if ($registro && trim((string) $registro->valor) !== '') {
                return trim((string) $registro->valor);
            }
            $novo = Str::random(64);
            ConfiguracaoPlataforma::query()->updateOrCreate(['chave' => self::WEBHOOK], ['valor' => $novo, 'atualizado_por' => auth()->id()]);

            return $novo;
        });
    }

    /**
     * Troca o segredo. Normalmente o anterior continua aceito durante a tolerância para não perder mensagens em trânsito;
     * com $imediato (suspeita de vazamento) o anterior deixa de valer na hora.
     */
    public function gerarNovoSegredoWebhook(?int $usuarioId, bool $imediato = false): string
    {
        $novo = Str::random(64);
        DB::transaction(function () use ($novo, $usuarioId, $imediato) {
            $anterior = $imediato ? '' : $this->valor(self::WEBHOOK);
            ConfiguracaoPlataforma::query()->updateOrCreate(['chave' => self::WEBHOOK_ANTERIOR], ['valor' => $anterior !== '' ? $anterior : null, 'atualizado_por' => $usuarioId]);
            ConfiguracaoPlataforma::query()->updateOrCreate(['chave' => self::WEBHOOK], ['valor' => $novo, 'atualizado_por' => $usuarioId]);
        });
        Log::info('Segredo do webhook do Emissor Virtual trocado.', ['usuario_id' => $usuarioId, 'imediato' => $imediato]);

        return $novo;
    }

    /** Token próprio de cada número de atendimento: o vazamento de um não permite falar pelo canal de outro escritório. */
    public function tokenWebhook(string $instancia): string
    {
        return self::derivar($this->segredoWebhook(), $instancia);
    }

    public function tokenWebhookValido(?string $instancia, ?string $recebido): bool
    {
        if (! is_string($instancia) || $instancia === '' || ! is_string($recebido) || $recebido === '') {
            return false;
        }
        $atual = $this->valor(self::WEBHOOK);
        if ($atual !== '' && hash_equals(self::derivar($atual, $instancia), $recebido)) {
            return true;
        }
        $anterior = ConfiguracaoPlataforma::query()->where('chave', self::WEBHOOK_ANTERIOR)->first();
        $valorAnterior = trim((string) ($anterior?->valor ?? ''));

        return $valorAnterior !== '' && $anterior->updated_at !== null
            && $anterior->updated_at->gt(now()->subMinutes(self::TOLERANCIA_SEGREDO_ANTERIOR_MINUTOS))
            && hash_equals(self::derivar($valorAnterior, $instancia), $recebido);
    }

    private static function derivar(string $segredo, string $instancia): string
    {
        return hash_hmac('sha256', 'emissor-virtual-webhook|'.$instancia, $segredo);
    }

    /**
     * Situação para a tela: nunca devolve a chave, apenas os 4 últimos caracteres.
     *
     * @return array<string, array{nome: string, configurada: bool, final: ?string, alterada_em: ?\Illuminate\Support\Carbon, alterada_por: ?string}>
     */
    public function situacao(): array
    {
        $registros = ConfiguracaoPlataforma::query()->with('autor:id,name')
            ->whereIn('chave', [...array_keys(self::CHAVES_IA), self::WEBHOOK])->get()->keyBy('chave');
        $situacao = [];
        foreach ([...self::CHAVES_IA, self::WEBHOOK => 'Segredo do recebimento de mensagens'] as $chave => $nome) {
            $registro = $registros->get($chave);
            $valor = trim((string) ($registro?->valor ?? ''));
            $situacao[$chave] = [
                'nome' => $nome,
                'configurada' => $valor !== '',
                'final' => $valor !== '' && $chave !== self::WEBHOOK ? mb_substr($valor, -4) : null,
                'alterada_em' => $registro?->updated_at,
                'alterada_por' => $registro?->autor?->name,
            ];
        }

        return $situacao;
    }

    private function garantirConhecida(string $chave): void
    {
        if (! array_key_exists($chave, self::CHAVES_IA)) {
            throw new \InvalidArgumentException('Chave desconhecida.');
        }
    }
}
