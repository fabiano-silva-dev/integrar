<?php

namespace App\Services\EmissorVirtual;

use App\Models\Empresa;
use App\Models\EmissorVirtual\Canal;
use App\Models\EmissorVirtual\Configuracao;
use App\Models\EmissorVirtual\PedidoCancelamento;
use App\Models\EmissorVirtual\Remetente;
use App\Models\Nfse\Servico;
use App\Models\User;
use App\Services\Nfse\AcessoEmissaoNfse;
use App\Services\Nfse\DescricaoNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\ValidacaoPortalNfse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ConfiguracaoEmissorVirtual
{
    public const CAMPOS_RELEVANTES = [
        'servico_padrao_id', 'servicos_permitidos', 'aliases_servicos', 'descricao_padrao', 'complemento_descricao',
        'permite_cadastro_tomador', 'teto_valor', 'responsavel_id',
    ];

    public function __construct(
        private readonly AutorizacaoEmissorVirtual $autorizacao,
        private readonly EventosEmissorVirtual $eventos,
    ) {}

    public function podeAdministrar(): bool
    {
        return AutorizacaoEmissorVirtual::moduloHabilitado() && app(PreparacaoNfse::class)->podeConfigurar();
    }

    public function empresa(int $empresaId): Empresa
    {
        abort_unless($this->podeAdministrar(), 403);

        return app(AcessoEmissaoNfse::class)->empresaIndividual($empresaId, true);
    }

    public function obter(Empresa $empresa): Configuracao
    {
        return Configuracao::daEmpresa($empresa)->first() ?? new Configuracao([
            'complemento_descricao' => 'nao', 'enviar_pdf_whatsapp' => true, 'servicos_permitidos' => [], 'aliases_servicos' => [],
        ]);
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    public function responsaveisDisponiveis(Empresa $empresa)
    {
        return User::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->whereIn('role', AutorizacaoEmissorVirtual::PAPEIS_RESPONSAVEL)->orderBy('name')->get()
            ->filter(fn (User $u) => $this->autorizacao->responsavelValido((int) $u->id, $empresa))->values();
    }

    /** @param  array{tipo: string, empresa_id?: ?int, versao?: ?int}|null  $origem  definida pelo servidor (modelo, cópia ou IA), nunca pelo formulário */
    public function salvar(int $empresaId, array $dados, ?int $versaoEsperada, ?array $origem = null): Configuracao
    {
        $empresa = $this->empresa($empresaId);
        $dados['aliases_servicos'] = collect($dados['aliases_servicos'] ?? [])
            ->map(fn ($a) => ['alias' => trim(mb_strtolower((string) ($a['alias'] ?? ''))), 'servico_id' => (int) ($a['servico_id'] ?? 0)])
            ->filter(fn ($a) => $a['alias'] !== '')->values()->all();
        $dados['servicos_permitidos'] = array_values(array_unique(array_map('intval', (array) ($dados['servicos_permitidos'] ?? []))));
        foreach (['servico_padrao_id', 'teto_valor', 'limite_ia_diario', 'responsavel_id'] as $campo) {
            if (($dados[$campo] ?? null) === '') {
                $dados[$campo] = null;
            }
        }
        $servicosEmpresa = Servico::daEmpresa($empresa)->where('ativo', true)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $validos = Validator::make($dados, [
            'nome_atendimento' => 'nullable|string|max:80',
            'contexto' => ['nullable', 'string', 'max:4000', function ($attr, $valor, $falhar) {
                // O contexto orienta linguagem; não deve guardar documentos de terceiros.
                if (preg_match('/\d{3}\.?\d{3}\.?\d{3}-?\d{2}|\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}/', (string) $valor)) {
                    $falhar('Não inclua CPF ou CNPJ no contexto da empresa.');
                }
            }],
            'modelo_segmento' => ['nullable', Rule::in(array_keys((array) config('emissor_virtual.modelos')))],
            'servicos_permitidos' => 'array|min:1',
            'servicos_permitidos.*' => ['integer', Rule::in($servicosEmpresa)],
            'servico_padrao_id' => ['nullable', 'integer', Rule::in($dados['servicos_permitidos'])],
            'aliases_servicos' => 'array|max:50',
            'aliases_servicos.*.alias' => 'string|min:2|max:40',
            'aliases_servicos.*.servico_id' => ['integer', Rule::in($dados['servicos_permitidos'])],
            'descricao_padrao' => ['nullable', 'string', 'max:2000', DescricaoNfse::validarModelo(...)],
            'complemento_descricao' => 'required|in:nao,opcional,obrigatorio',
            'permite_cadastro_tomador' => 'boolean', 'enviar_pdf_whatsapp' => 'boolean', 'enviar_email_tomador' => 'boolean',
            'aceita_audio' => 'boolean', 'aceita_imagem' => 'boolean', 'aceita_pdf' => 'boolean',
            'teto_valor' => ['nullable', 'regex:/^\d{1,13}(\.\d{1,2})?$/', 'numeric', 'gt:0'],
            'limite_ia_diario' => 'nullable|integer|min:1|max:10000',
            'responsavel_id' => 'required|integer',
        ], [
            'servicos_permitidos.min' => 'Selecione ao menos um serviço permitido.',
            'servicos_permitidos.*.in' => 'Selecione somente serviços ativos da empresa.',
            'servico_padrao_id.in' => 'O serviço padrão deve estar entre os serviços permitidos.',
            'aliases_servicos.*.servico_id.in' => 'Cada apelido deve apontar para um serviço permitido.',
            'aliases_servicos.*.alias.min' => 'Cada apelido deve ter ao menos 2 letras.',
            'responsavel_id.required' => 'Selecione o responsável interno.',
            'teto_valor.gt' => 'O teto deve ser maior que zero.',
            'teto_valor.regex' => 'Informe o teto com até duas casas decimais.',
        ])->validate();
        $apelidos = array_column($validos['aliases_servicos'] ?? [], 'alias');
        if (count($apelidos) !== count(array_unique($apelidos))) {
            throw ValidationException::withMessages(['aliases_servicos' => 'Cada apelido só pode apontar para um serviço.']);
        }
        if (! $this->autorizacao->responsavelValido((int) $validos['responsavel_id'], $empresa)) {
            throw ValidationException::withMessages(['responsavel_id' => 'O responsável precisa estar ativo e ter acesso a esta empresa.']);
        }

        return DB::transaction(function () use ($empresa, $validos, $versaoEsperada, $origem) {
            Empresa::query()->whereKey($empresa->id)->lockForUpdate()->first();
            $config = Configuracao::daEmpresa($empresa)->lockForUpdate()->first();
            if ($config && $versaoEsperada !== null && (int) $config->versao !== $versaoEsperada) {
                throw ValidationException::withMessages(['configuracao' => 'A configuração foi alterada por outra pessoa. Recarregue a página para conferir.']);
            }
            $config ??= new Configuracao;
            $antes = $config->exists ? $config->only(self::CAMPOS_RELEVANTES) : [];
            $modelo = $validos['modelo_segmento'] ?? null;
            $config->fill($validos + ['modelo_versao' => $modelo ? (int) config("emissor_virtual.modelos.$modelo.versao") : null]);
            $config->empresa_id = $empresa->id;
            $config->empresa_operadora_id = $empresa->empresa_operadora_id;
            $config->atualizado_por = auth()->id();
            if ($origem !== null) {
                $config->origem = array_filter([
                    'tipo' => (string) $origem['tipo'], 'empresa_id' => $origem['empresa_id'] ?? null, 'versao' => $origem['versao'] ?? null,
                    'adotado_por' => auth()->id(), 'adotado_em' => now()->toDateTimeString(),
                ], fn ($v) => $v !== null);
            }
            if ($config->exists) {
                $config->versao = (int) $config->versao + 1;
            }
            $config->save();
            $alterados = array_values(array_filter(self::CAMPOS_RELEVANTES, fn ($c) => ($antes[$c] ?? null) != $config->{$c}));
            $this->eventos->registrar((int) $empresa->empresa_operadora_id, (int) $empresa->id, 'configuracao_salva', array_filter([
                'versao' => $config->versao, 'campos_relevantes' => $alterados, 'origem' => $origem['tipo'] ?? null,
                'origem_empresa_id' => $origem['empresa_id'] ?? null,
            ], fn ($v) => $v !== null));

            return $config->refresh();
        });
    }

    /**
     * Checklist de prontidão calculado por evidência (seção 3.3 do plano).
     *
     * @return list<array{chave: string, rotulo: string, ok: bool, detalhe: ?string}>
     */
    public function prontidao(Empresa $empresa): array
    {
        $config = Configuracao::daEmpresa($empresa)->first();
        $canal = Canal::withoutGlobalScopes()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->first();
        $remetentes = Remetente::daEmpresa($empresa)->where('ativo', true)->get();
        $emissaoReal = LiberacaoEmissorVirtual::emissaoReal((int) $empresa->empresa_operadora_id);
        // A emissão segue o canal salvo no acesso da empresa: API nacional ou Emissor Web, como na Central.
        $pendenciasPortal = ! $emissaoReal ? [] : (\App\Services\Nfse\EmissaoApiNfse::canalApi($empresa)
            ? app(\App\Services\Nfse\EmissaoApiNfse::class)->pendencias($empresa)
            : app(ValidacaoPortalNfse::class)->pendenciasPreparacao($empresa->id));
        $servicosAtivos = $config ? Servico::daEmpresa($empresa)->where('ativo', true)->whereIn('id', $config->idsServicosPermitidos())->count() : 0;
        $remetentesValidos = $remetentes->filter(fn (Remetente $r) => $this->autorizacao->responsavelValido((int) $r->responsavel_id, $empresa));

        return [
            ['chave' => 'acesso', 'rotulo' => 'Empresa e acesso para emissão', 'ok' => $pendenciasPortal === [],
                'detalhe' => $pendenciasPortal[0] ?? ($emissaoReal ? null : 'Confirmações geram rascunhos na Central para emissão manual.')],
            ['chave' => 'canal', 'rotulo' => 'Número de atendimento conectado', 'ok' => (bool) $canal?->conectado(),
                'detalhe' => $canal?->conectado() ? NumeroWhatsapp::formatar($canal->numero) : 'Conecte o número do escritório em Configurações › Emissor Virtual (WhatsApp).'],
            ['chave' => 'configuracao', 'rotulo' => 'Responsável e serviços', 'ok' => $config !== null && $servicosAtivos > 0
                && $this->autorizacao->responsavelValido((int) $config->responsavel_id, $empresa),
                'detalhe' => $config ? null : 'Salve a configuração do atendimento.'],
            ['chave' => 'remetentes', 'rotulo' => 'Números autorizados', 'ok' => $remetentesValidos->isNotEmpty(),
                'detalhe' => $remetentesValidos->isNotEmpty() ? $remetentesValidos->count().' número(s) ativo(s)' : 'Cadastre ao menos um número autorizado.'],
            ['chave' => 'simulacao', 'rotulo' => 'Simulação com a configuração atual', 'ok' => $config !== null && (int) $config->simulado_versao === (int) $config->versao,
                'detalhe' => 'Teste uma mensagem na simulação antes de ativar.'],
        ];
    }

    public function ativar(int $empresaId): Configuracao
    {
        $empresa = $this->empresa($empresaId);
        $pendentes = array_filter($this->prontidao($empresa), fn ($item) => ! $item['ok']);
        if ($pendentes) {
            throw ValidationException::withMessages(['ativacao' => 'Conclua antes de ativar: '.implode(', ', array_column($pendentes, 'rotulo')).'.']);
        }

        return DB::transaction(function () use ($empresa) {
            $config = Configuracao::daEmpresa($empresa)->lockForUpdate()->firstOrFail();
            $config->forceFill(['ativo' => true, 'ativado_em' => now(), 'ativado_por' => auth()->id()])->save();
            $this->eventos->registrar((int) $empresa->empresa_operadora_id, (int) $empresa->id, 'emissor_ativado', ['versao' => $config->versao]);

            return $config;
        });
    }

    public function suspender(int $empresaId): Configuracao
    {
        $empresa = $this->empresa($empresaId);

        return DB::transaction(function () use ($empresa) {
            $config = Configuracao::daEmpresa($empresa)->lockForUpdate()->firstOrFail();
            $config->forceFill(['ativo' => false])->save();
            $this->eventos->registrar((int) $empresa->empresa_operadora_id, (int) $empresa->id, 'emissor_suspenso', ['versao' => $config->versao]);

            return $config;
        });
    }

    public function registrarSimulacao(Empresa $empresa, int $versao): void
    {
        Configuracao::daEmpresa($empresa)->where('versao', $versao)->update(['simulado_versao' => $versao]);
    }

    public function adicionarRemetente(int $empresaId, string $numero, string $nome, int $responsavelId): Remetente
    {
        $empresa = $this->empresa($empresaId);
        $normalizado = NumeroWhatsapp::normalizar($numero);
        $validos = Validator::make(['numero' => $normalizado, 'nome' => trim($nome), 'responsavel_id' => $responsavelId], [
            'numero' => 'required', 'nome' => 'required|string|max:120', 'responsavel_id' => 'required|integer',
        ], ['numero.required' => 'Informe o celular com DDD.', 'nome.required' => 'Informe o nome de quem vai solicitar as notas.'])->validate();
        if (! $this->autorizacao->responsavelValido($responsavelId, $empresa)) {
            throw ValidationException::withMessages(['responsavel_id' => 'O responsável precisa estar ativo e ter acesso a esta empresa.']);
        }
        $canal = Canal::withoutGlobalScopes()->where('empresa_operadora_id', $empresa->empresa_operadora_id)->value('numero');
        if ($canal && in_array($canal, NumeroWhatsapp::variantes($normalizado), true)) {
            throw ValidationException::withMessages(['numero' => 'Este é o número de atendimento do escritório.']);
        }

        return DB::transaction(function () use ($empresa, $validos) {
            $existente = Remetente::daEmpresa($empresa)->whereIn('numero', NumeroWhatsapp::variantes($validos['numero']))->lockForUpdate()->first();
            if ($existente?->ativo) {
                throw ValidationException::withMessages(['numero' => 'Este número já está autorizado para a empresa.']);
            }
            $remetente = $existente ?? new Remetente;
            $remetente->fill([...$validos, 'ativo' => true, 'pode_cancelar_nfse' => false, 'revogado_em' => null, 'criado_por' => auth()->id()]);
            $remetente->empresa_id = $empresa->id;
            $remetente->empresa_operadora_id = $empresa->empresa_operadora_id;
            $remetente->save();
            $this->eventos->registrar((int) $empresa->empresa_operadora_id, (int) $empresa->id, 'remetente_autorizado', [
                'remetente_id' => $remetente->id, 'numero' => NumeroWhatsapp::mascarar($remetente->numero), 'responsavel_id' => $remetente->responsavel_id,
            ]);

            return $remetente;
        });
    }

    public function definirCancelamentoRemetente(int $empresaId, int $remetenteId, bool $permitir): void
    {
        $empresa = $this->empresa($empresaId);
        DB::transaction(function () use ($empresa, $remetenteId, $permitir) {
            $remetente = Remetente::daEmpresa($empresa)->where('ativo', true)->lockForUpdate()->findOrFail($remetenteId);
            $responsavel = $remetente->responsavel;
            if ($permitir && (! $this->autorizacao->responsavelValido((int) $remetente->responsavel_id, $empresa)
                || ! in_array($responsavel?->role, ['admin', 'gerente'], true))) {
                throw ValidationException::withMessages(['cancelamentoRemetente' => 'Para liberar o cancelamento, o responsável do número precisa ser administrador ou gerente com acesso à empresa.']);
            }
            $remetente->update(['pode_cancelar_nfse' => $permitir]);
            if (! $permitir) {
                $this->encaminharCancelamentos($empresa, $remetenteId);
            }
            $this->eventos->registrar((int) $empresa->empresa_operadora_id, (int) $empresa->id, 'remetente_cancelamento_alterado',
                ['remetente_id' => $remetenteId, 'permitido' => $permitir], null, auth()->id());
        });
    }

    public function revogarRemetente(int $empresaId, int $remetenteId): void
    {
        $empresa = $this->empresa($empresaId);
        DB::transaction(function () use ($empresa, $remetenteId) {
            $remetente = Remetente::daEmpresa($empresa)->lockForUpdate()->findOrFail($remetenteId);
            $remetente->forceFill(['ativo' => false, 'pode_cancelar_nfse' => false, 'revogado_em' => now()])->save();
            $this->encaminharCancelamentos($empresa, $remetenteId);
            $this->eventos->registrar((int) $empresa->empresa_operadora_id, (int) $empresa->id, 'remetente_revogado', [
                'remetente_id' => $remetente->id, 'numero' => NumeroWhatsapp::mascarar($remetente->numero),
            ]);
        });
    }

    private function encaminharCancelamentos(Empresa $empresa, int $remetenteId): void
    {
        PedidoCancelamento::daEmpresa($empresa)->where('remetente_id', $remetenteId)->where('estado', 'aguardando_confirmacao')
            ->update(['estado' => 'aguardando_escritorio', 'expira_em' => null, 'codigo_confirmacao' => null]);
    }
}
