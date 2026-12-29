<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Tomador;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Rejeição E0240 da SEFIN (CEP do tomador inexistente ou de outro município): confere nos Correios o CEP enviado
 * e sugere um CEP do mesmo município. A sugestão só é aplicada ao cadastro do tomador quando o operador confirma.
 */
class CepRejeitadoNfse
{
    public const CODIGO = 'E0240';

    /** @return array{enviado: string, ibge: string, situacao: string, ibge_cep: ?string, sugestao: ?string, local_sugestao: ?string}|null */
    public function diagnosticar(Nota $nota, string $mensagem): ?array
    {
        if (! preg_match('/\b'.self::CODIGO.'\b/', $mensagem)) {
            return null;
        }
        $tomador = (array) ($nota->snapshot['tomador'] ?? []);
        $cep = preg_replace('/\D/', '', (string) ($tomador['cep'] ?? '')) ?? '';
        $ibge = (string) ($tomador['codigo_municipio_ibge'] ?? '');
        if (! preg_match('/^\d{8}$/D', $cep) || ! preg_match('/^[1-9]\d{6}$/D', $ibge)) {
            return null;
        }
        $consulta = app(ConsultaCepNfse::class)->conferir($cep);
        $ibgeCep = $consulta['endereco']['ibge'] ?? null;
        $situacao = match ($consulta['situacao']) {
            'encontrado' => $ibgeCep === $ibge ? 'confere' : 'outro_municipio',
            default => $consulta['situacao'],
        };
        $sugestao = in_array($situacao, ['inexistente', 'outro_municipio'], true) ? $this->sugerir($nota, $tomador, $cep, $ibge) : null;

        return ['enviado' => $cep, 'ibge' => $ibge, 'situacao' => $situacao, 'ibge_cep' => $ibgeCep ?: null,
            'sugestao' => $sugestao['cep'] ?? null, 'local_sugestao' => $sugestao['local'] ?? null];
    }

    /** Primeiro o CEP do próprio logradouro e bairro; depois o CEP geral da localidade (final 000), sempre no município do tomador. */
    private function sugerir(Nota $nota, array $tomador, string $cep, string $ibge): ?array
    {
        $enderecos = app(EnderecoImportacaoNfse::class);
        $municipio = (string) app(MunicipiosIbge::class)->rotulo($ibge);
        try {
            $achado = $enderecos->localizarCeps((int) $nota->empresa_operadora_id, [1 => [
                'logradouro' => (string) ($tomador['logradouro'] ?? ''), 'bairro' => (string) ($tomador['bairro'] ?? ''),
                'codigo_municipio_ibge' => $ibge, 'uf' => (string) ($tomador['uf'] ?? ''),
            ]])[1]['seguro'] ?? null;
        } catch (Throwable) {
            $achado = null;
        }
        if (is_array($achado) && ($achado['cep'] ?? '') !== $cep && ($achado['codigo_municipio_ibge'] ?? '') === $ibge) {
            return ['cep' => $achado['cep'], 'local' => implode(' · ', array_filter([$achado['logradouro'] ?? '', $achado['bairro'] ?? '', $municipio]))];
        }
        $geral = substr($cep, 0, 5).'000';
        if ($geral === $cep) {
            return null;
        }
        $consulta = app(ConsultaCepNfse::class)->conferir($geral);
        $endereco = $consulta['endereco'] ?? [];
        // Um CEP com final 000 também pode ser de outra rua: só serve se for o CEP geral da localidade ou da mesma rua.
        if ($consulta['situacao'] !== 'encontrado' || ($endereco['ibge'] ?? '') !== $ibge
            || (filled($endereco['logradouro'] ?? null) && $enderecos->normalizarLogradouro($endereco['logradouro'])
                !== $enderecos->normalizarLogradouro((string) ($tomador['logradouro'] ?? '')))) {
            return null;
        }

        return ['cep' => $geral, 'local' => implode(' · ', array_filter([$endereco['bairro'] ?? '', $municipio]))];
    }

    public static function texto(array $diagnostico): string
    {
        $municipios = app(MunicipiosIbge::class);
        $cep = self::formatar((string) ($diagnostico['enviado'] ?? ''));
        $local = $municipios->rotulo((string) ($diagnostico['ibge'] ?? '')) ?? 'município do cadastro';
        $texto = match ($diagnostico['situacao'] ?? '') {
            'inexistente' => "O CEP {$cep} não existe nos Correios.",
            'outro_municipio' => "O CEP {$cep} é de ".($municipios->rotulo((string) ($diagnostico['ibge_cep'] ?? '')) ?? 'outro município').", mas o tomador está em {$local}.",
            'confere' => "O CEP {$cep} consta nos Correios como {$local}. Confirme o CEP com o cliente e corrija o cadastro do tomador.",
            default => "Não foi possível conferir o CEP {$cep} nos Correios agora. Confira o cadastro do tomador.",
        };
        if (filled($diagnostico['sugestao'] ?? null)) {
            return $texto.' CEP sugerido: '.self::formatar($diagnostico['sugestao']).(filled($diagnostico['local_sugestao'] ?? null) ? " ({$diagnostico['local_sugestao']})." : '.');
        }

        return in_array($diagnostico['situacao'] ?? '', ['inexistente', 'outro_municipio'], true)
            ? $texto." Nenhum CEP de {$local} foi encontrado com segurança para este endereço. Corrija o cadastro do tomador."
            : $texto;
    }

    public static function formatar(string $cep): string
    {
        return preg_match('/^(\d{5})(\d{3})$/D', $cep, $m) ? $m[1].'-'.$m[2] : $cep;
    }

    /** Aplica o CEP sugerido no cadastro do tomador e reenvia somente esta nota, tudo na mesma transação. */
    public function corrigirEReenviar(int $empresaId, int $loteId, int $notaId, int $versao): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir() && (int) session('empresa_selecionada_id') === $empresaId, 403);
        $empresa = app(AcessoEmissaoNfse::class)->empresaIndividual($empresaId);
        DB::transaction(function () use ($empresa, $loteId, $notaId, $versao) {
            // Mesma ordem de bloqueio da emissão do lote: empresa, lote, nota e tomador.
            $empresa = Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
            $lote = Lote::daEmpresa($empresa)->lockForUpdate()->findOrFail($loteId);
            $nota = Nota::daEmpresa($empresa)->where('lote_id', $lote->id)->lockForUpdate()->findOrFail($notaId);
            $item = $lote->emissao['itens'][$notaId] ?? [];
            $diagnostico = $item['cep'] ?? [];
            if (($item['status'] ?? '') !== 'erro' || blank($diagnostico['sugestao'] ?? null)
                || (int) $nota->versao !== $versao || ! EmissaoLoteNfse::podeEmitirNota($lote, $nota)) {
                throw ValidationException::withMessages(['lote' => 'Nota indisponível ou alterada. Confira antes de reenviar.']);
            }
            $tomador = Tomador::daEmpresa($empresa)->where('ativo', true)->lockForUpdate()->findOrFail($nota->tomador_id);
            if ((preg_replace('/\D/', '', (string) $tomador->cep) ?? '') !== $diagnostico['enviado']
                || (string) $tomador->codigo_municipio_ibge !== $diagnostico['ibge']) {
                throw ValidationException::withMessages(['lote' => 'O endereço do tomador mudou depois da rejeição. Use “Reprocessar pendências seguras” para enviar com o cadastro atual.']);
            }
            $antes = $tomador->toArray();
            $tomador->update(['cep' => $diagnostico['sugestao']]);
            app(HistoricoNfse::class)->registrar($empresa, 'salvar_cadastro', $tomador->getTable(), $tomador->id,
                ['antes' => $antes, 'depois' => $tomador->toArray(), 'motivo' => 'CEP rejeitado pela SEFIN ('.self::CODIGO.') na nota #'.$nota->id]);
            app(EmissaoLoteNfse::class)->iniciar($empresa->id, $lote->id, $nota->id, $versao);
        });
    }
}
