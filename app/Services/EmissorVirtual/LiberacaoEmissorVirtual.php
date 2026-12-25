<?php

namespace App\Services\EmissorVirtual;

use App\Models\EmissorVirtual\Liberacao;
use Illuminate\Support\Facades\Log;

/**
 * O que cada escritório pode usar do Emissor Virtual. Definido em Administração › Configurações da plataforma,
 * nunca por variável de servidor: ao vender para outro escritório, basta liberá-lo na tela.
 */
class LiberacaoEmissorVirtual
{
    public const MODOS = [
        'desligado' => 'Desligado',
        'rascunho' => 'Somente rascunhos na Central',
        'emissao_real' => 'Emissão real no portal',
    ];

    public const LIMITE_IA_PADRAO = 500;

    /**
     * IA decide o caminho da mensagem no fluxo fixo (etapa 6, D-30): desligada (só as regras), sombra (a IA decide
     * e registra, mas quem responde são as regras) ou ligada.
     */
    public const IA_CAMINHO = [
        'desligada' => 'Desligada',
        'sombra' => 'Sombra (só registra)',
        'ligada' => 'Ligada',
    ];

    public static function iaCaminho(?int $operadoraId): string
    {
        $valor = $operadoraId ? (string) Liberacao::query()->where('empresa_operadora_id', $operadoraId)->value('ia_caminho') : '';

        return array_key_exists($valor, self::IA_CAMINHO) ? $valor : 'desligada';
    }

    public static function definirIaCaminho(int $operadoraId, string $valor, ?int $usuarioId): void
    {
        if (! array_key_exists($valor, self::IA_CAMINHO)) {
            throw new \InvalidArgumentException('Opção inválida.');
        }
        Liberacao::query()->updateOrCreate(['empresa_operadora_id' => $operadoraId], ['ia_caminho' => $valor, 'atualizado_por' => $usuarioId]);
        Log::info('Emissor Virtual: IA no caminho do atendimento alterada.', ['operadora_id' => $operadoraId, 'ia_caminho' => $valor, 'usuario_id' => $usuarioId]);
    }

    public static function modo(?int $operadoraId): string
    {
        if (! $operadoraId) {
            return 'desligado';
        }
        $modo = (string) Liberacao::query()->where('empresa_operadora_id', $operadoraId)->value('modo');

        return array_key_exists($modo, self::MODOS) ? $modo : 'desligado';
    }

    public static function habilitado(?int $operadoraId): bool
    {
        return self::modo($operadoraId) !== 'desligado';
    }

    /** Sem emissão real, a confirmação gera apenas o rascunho na Central; nada é transmitido ao portal. */
    public static function emissaoReal(?int $operadoraId): bool
    {
        return self::modo($operadoraId) === 'emissao_real';
    }

    public static function limiteIaDiario(int $operadoraId): int
    {
        $limite = (int) Liberacao::query()->where('empresa_operadora_id', $operadoraId)->value('limite_ia_diario');

        return $limite > 0 ? $limite : self::LIMITE_IA_PADRAO;
    }

    public static function definir(int $operadoraId, string $modo, ?int $limiteIa, ?int $usuarioId, ?string $iaCaminho = null): Liberacao
    {
        if (! array_key_exists($modo, self::MODOS)) {
            throw new \InvalidArgumentException('Modo inválido.');
        }
        $atributos = ['modo' => $modo, 'limite_ia_diario' => $limiteIa && $limiteIa > 0 ? $limiteIa : null, 'atualizado_por' => $usuarioId];
        if ($iaCaminho !== null) {
            if (! array_key_exists($iaCaminho, self::IA_CAMINHO)) {
                throw new \InvalidArgumentException('Opção de IA inválida.');
            }
            $atributos['ia_caminho'] = $iaCaminho;
        }
        $liberacao = Liberacao::query()->updateOrCreate(['empresa_operadora_id' => $operadoraId], $atributos);
        Log::info('Emissor Virtual: liberação do escritório alterada.', ['operadora_id' => $operadoraId, 'modo' => $modo, 'ia_caminho' => $liberacao->ia_caminho, 'usuario_id' => $usuarioId]);

        return $liberacao;
    }
}
