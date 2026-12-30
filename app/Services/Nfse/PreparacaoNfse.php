<?php

namespace App\Services\Nfse;

use App\Models\Empresa;
use App\Models\Nfse\ConferenciaEvento;
use App\Models\Nfse\Configuracao;
use App\Models\Nfse\DpsLocal;
use App\Models\Nfse\Nota;
use App\Models\Nfse\PerfilTributario;
use App\Models\Nfse\Recorrencia;
use App\Models\Nfse\RegraRetencao;
use App\Models\Nfse\Servico;
use App\Models\Nfse\Tomador;
use App\Rules\CnpjOuCpfValido;
use App\Rules\EmpresaDoEscritorio;
use App\Services\OperadoraContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PreparacaoNfse
{
    public function empresa(int $id): Empresa
    {
        abort_unless(auth()->user()?->podeAcessarSistema(), 403);
        $operadora = OperadoraContext::requireId();
        Validator::make(['empresa_id' => $id], ['empresa_id' => ['required', new EmpresaDoEscritorio]])->validate();

        return Empresa::query()->where('empresa_operadora_id', $operadora)->where('ativo', true)->findOrFail($id);
    }

    public function empresaEmissora(int $id): Empresa
    {
        $empresa = $this->empresa($id);

        abort_unless(Empresa::query()->emissorasNfse()->whereKey($empresa->id)->exists(), 404, 'Empresa não habilitada para emissão de NFS-e.');

        return $empresa;
    }

    public function podeConfigurar(): bool
    {
        $user = auth()->user();

        return $user !== null && $user->podeAcessarSistema() && ($user->isSuperAdmin() || $user->isEscritorioAdmin() || $user->isGerente());
    }

    public function podeConfigurarEmpresa(): bool
    {
        $user = auth()->user();

        return $user !== null && $user->podeAcessarSistema()
            && in_array($user->role, ['operador', 'gerente', 'admin', 'super_admin'], true);
    }

    public function podeEmitir(): bool
    {
        return $this->podeConfigurarEmpresa();
    }

    public function podeGerenciarPerfis(): bool
    {
        $user = auth()->user();

        return $user !== null && $user->podeAcessarSistema()
            && ($user->isEscritorioAdmin() || $user->isSuperAdmin());
    }

    public function salvarConfiguracao(int $empresaId, array $dados): Configuracao
    {
        abort_unless($this->podeConfigurar(), 403);

        return $this->gravarConfiguracao($empresaId, $dados);
    }

    /**
     * Atualizar a habilitação de emissão ou o regime da empresa. O operador também pode;
     * a série da DPS continua definida só pelo gestor.
     */
    public function salvarEmissao(int $empresaId, array $dados): Configuracao
    {
        abort_unless($this->podeConfigurarEmpresa(), 403);
        if (array_key_exists('serie_dps', $dados) && ! $this->podeConfigurar()) {
            $serie = Configuracao::daEmpresa($this->empresa($empresaId))->value('serie_dps');
            $dados['serie_dps'] = filled($serie) ? (string) $serie : Configuracao::SERIE_DPS_PADRAO;
        }

        return $this->gravarConfiguracao($empresaId, $dados);
    }

    private function gravarConfiguracao(int $empresaId, array $dados): Configuracao
    {
        $empresa = $this->empresa($empresaId);
        $validos = Validator::make($dados, [
            'habilitado_preparo' => 'required|boolean',
            'regime_tributario' => 'nullable|in:mei,simples_nacional,normal',
            'serie_dps' => 'nullable|regex:/^[0-9]{1,5}$/',
        ])->validate();

        return DB::transaction(function () use ($empresa, $validos) {
            $this->bloquearEmpresa($empresa);
            $registro = Configuracao::daEmpresa($empresa)->first() ?? new Configuracao;

            return $this->persistir($registro, $empresa, $validos);
        });
    }

    public function salvarTomador(int $empresaId, ?int $id, array $dados): Tomador
    {
        return $this->gravarTomador($this->empresa($empresaId), $id, $dados);
    }

    public function importarTomador(Empresa $empresa, ?int $id, array $dados, int $origem): Tomador
    {
        $acesso = \App\Models\Nfse\AcessoEmissao::daEmpresa($empresa)->lockForUpdate()->first();
        $autor = $acesso ? \App\Models\User::where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->lockForUpdate()->find($acesso->usuario_id) : null;
        if (! $autor?->podeAcessarSistema() || ! in_array($autor->role, ['operador', 'gerente', 'admin', 'super_admin'], true)) {
            throw ValidationException::withMessages(['acesso' => 'Revisar autorização do responsável pelo acesso.']);
        }

        return $this->gravarTomador($empresa, $id, $dados, $origem, $autor->id);
    }

    private function gravarTomador(Empresa $empresa, ?int $id, array $dados, ?int $origem = null, ?int $autor = null): Tomador
    {
        $dados['documento'] = preg_replace('/[.\/\-\s]/', '', (string) ($dados['documento'] ?? ''));
        $codigoExterno = trim((string) ($dados['codigo_externo'] ?? ''));
        $dados['codigo_externo'] = $codigoExterno === '' ? null : $codigoExterno;
        $dados['telefone'] = preg_replace('/\D/', '', (string) ($dados['telefone'] ?? '')) ?: null;
        $dados['cep'] = preg_replace('/\D/', '', (string) ($dados['cep'] ?? '')) ?: null;
        $dados['uf'] = strtoupper(trim((string) ($dados['uf'] ?? ''))) ?: null;

        return DB::transaction(function () use ($empresa, $id, $dados, $origem, $autor) {
            $this->bloquearEmpresa($empresa);
            $registro = $id ? Tomador::daEmpresa($empresa)->findOrFail($id) : new Tomador;
            $validos = Validator::make($dados, [
                'documento' => ['required', 'regex:/^(\d{11}|\d{14})$/', new CnpjOuCpfValido, $this->unico('nfse_tomadores', 'documento', $empresa, $id)],
                'nome' => 'required|string|max:255', 'email' => 'nullable|email|max:255', 'telefone' => ['nullable', 'regex:/^\d{10,11}$/'],
                'codigo_externo' => ['nullable', 'string', 'max:100', $this->unico('nfse_tomadores', 'codigo_externo', $empresa, $id)],
                'cep' => 'nullable|digits:8', 'logradouro' => 'nullable|string|max:255', 'numero' => 'nullable|string|max:30',
                'complemento' => 'nullable|string|max:255', 'bairro' => 'nullable|string|max:255',
                'codigo_municipio_ibge' => 'nullable|digits:7', 'uf' => 'nullable|in:AC,AL,AP,AM,BA,CE,DF,ES,GO,MA,MT,MS,MG,PA,PB,PR,PE,PI,RJ,RN,RS,RO,RR,SC,SP,SE,TO',
                'inscricao_municipal' => 'nullable|string|max:50', 'ativo' => 'required|boolean',
            ], [
                'documento.required' => 'Informe o CPF ou CNPJ.',
                'documento.regex' => 'Informe um CPF ou CNPJ válido.',
                'nome.required' => 'Informe o nome ou a razão social.',
                'email.email' => 'Informe um e-mail válido.',
                'telefone.regex' => 'Informe o telefone com DDD.',
                'cep.digits' => 'Informe o CEP com 8 dígitos.',
            ])->validate();

            return $this->persistir($registro, $empresa, $validos, $origem, $autor);
        });
    }

    public function completarLocalizacaoTomador(int $empresaId, int $tomadorId, array $endereco, bool $incluirComplemento = false): Tomador
    {
        abort_unless($this->podeConfigurarEmpresa(), 403);
        $empresa = $this->empresa($empresaId);
        $dados = Validator::make($endereco, [
            'cep' => ['required', 'regex:/^\d{5}-?\d{3}$/D'],
            'logradouro' => 'required|string|max:156', 'bairro' => 'required|string|max:60',
            'numero' => 'nullable|string|max:30',
            'codigo_municipio_ibge' => ['required', new \App\Rules\MunicipioIbge()],
            'uf' => 'required|string|size:2',
            ...($incluirComplemento ? ['complemento' => 'nullable|string|max:156'] : []),
        ])->validate();
        $dados['cep'] = str_replace('-', '', $dados['cep']);
        $postal = app(ConsultaCepNfse::class)->consultar($dados['cep']);
        $normalizar = fn ($valor) => trim(preg_replace('/[^a-z0-9]+/', ' ', strtolower(\Illuminate\Support\Str::ascii((string) $valor))));
        $rua = app(EnderecoImportacaoNfse::class);
        if (! $postal || blank($postal['logradouro'] ?? null) || blank($postal['bairro'] ?? null)
            || $postal['ibge'] !== $dados['codigo_municipio_ibge'] || $postal['uf'] !== $dados['uf']
            || $rua->normalizarLogradouro($postal['logradouro']) !== $rua->normalizarLogradouro($dados['logradouro'])
            || $normalizar($postal['bairro']) !== $normalizar($dados['bairro'])) {
            throw ValidationException::withMessages(['endereco.cep' => 'O CEP não confirmou logradouro, bairro e município. Consulte novamente antes de atualizar o cadastro.']);
        }
        return DB::transaction(function () use ($empresa, $tomadorId, $dados, $normalizar, $rua) {
            $this->bloquearEmpresa($empresa);
            $tomador = Tomador::daEmpresa($empresa)->where('ativo', true)->lockForUpdate()->findOrFail($tomadorId);
            $novos = [];
            foreach ($dados as $campo => $valor) {
                if (blank($valor)) {
                    continue;
                }
                $anterior = $tomador->{$campo};
                if (blank($anterior)) {
                    $novos[$campo] = $valor;
                    continue;
                }
                $igual = $campo === 'logradouro'
                    ? $rua->normalizarLogradouro((string) $anterior) === $rua->normalizarLogradouro((string) $valor)
                    : $normalizar($anterior) === $normalizar($valor);
                if (! $igual) {
                    throw ValidationException::withMessages(['endereco.cep' => 'O endereço diverge do cadastro do tomador. Revise o cadastro diretamente; nenhum dado foi sobrescrito.']);
                }
            }
            return $novos ? $this->persistir($tomador, $empresa, $novos) : $tomador;
        });
    }

    public function salvarServico(int $empresaId, ?int $id, array $dados): Servico
    {
        $empresa = $this->empresa($empresaId);
        $dados['codigo'] = trim((string) ($dados['codigo'] ?? ''));

        return DB::transaction(function () use ($empresa, $id, $dados) {
            $this->bloquearEmpresa($empresa);
            $registro = $id ? Servico::daEmpresa($empresa)->findOrFail($id) : new Servico;
            $validos = Validator::make($dados, [
                'codigo' => ['required', 'string', 'max:50', $this->unico('nfse_servicos', 'codigo', $empresa, $id)],
                'nome' => 'required|string|max:255', 'descricao' => ['required', 'string', 'max:2000', DescricaoNfse::validarModelo(...)],
                'codigo_tributacao_nacional' => 'required|digits:6', 'codigo_tributacao_municipal' => 'nullable|string|max:30',
                'nbs' => 'nullable|digits:9', 'valor_padrao' => ['nullable', 'regex:/^\d{1,13}(\.\d{1,2})?$/'], 'ativo' => 'required|boolean',
            ])->validate();
            $catalogo = app(CatalogoServicosNfse::class);
            if ($catalogo->descricao('nacional', $validos['codigo_tributacao_nacional']) === null) {
                throw ValidationException::withMessages(['codigo_tributacao_nacional' => 'Selecione um código nacional existente no catálogo oficial.']);
            }
            if (filled($validos['nbs'] ?? null) && $catalogo->descricao('nbs', $validos['nbs']) === null) {
                throw ValidationException::withMessages(['nbs' => 'Selecione uma NBS existente no catálogo oficial.']);
            }
            if (filled($validos['codigo_tributacao_municipal'] ?? null)) {
                $lista = app(CatalogoMunicipalNfse::class)->consultar($empresa->id, $validos['codigo_tributacao_nacional']);
                if (! collect($lista)->contains('municipal', $validos['codigo_tributacao_municipal'])) {
                    throw ValidationException::withMessages(['codigo_tributacao_municipal' => 'O código municipal não corresponde ao código nacional neste município.']);
                }
            }

            return $this->persistir($registro, $empresa, $validos);
        });
    }

    public function excluirServico(int $empresaId, int $id): void
    {
        abort_unless($this->podeConfigurarEmpresa(), 403);
        $empresa = $this->empresa($empresaId);

        DB::transaction(function () use ($empresa, $id) {
            $this->bloquearEmpresa($empresa);
            $servico = Servico::daEmpresa($empresa)->lockForUpdate()->findOrFail($id);
            $notas = Nota::withTrashed()->daEmpresa($empresa)->where('servico_id', $servico->id)
                ->selectRaw('count(*) as total, sum(deleted_at is not null) as excluidas')->first();
            $excluidas = (int) $notas->excluidas;
            $notas = (int) $notas->total;
            $recorrencias = Recorrencia::daEmpresa($empresa)->where('servico_id', $servico->id)->count();
            $perfis = PerfilTributario::daEmpresa($empresa)->where('servico_id', $servico->id)->pluck('id');
            $perfilEmUso = $perfis->isNotEmpty() && DpsLocal::daEmpresa($empresa)->whereIn('perfil_tributario_id', $perfis)->exists();
            $usos = array_filter([
                $notas ? $notas.' '.($notas === 1 ? 'nota' : 'notas')
                    .($excluidas ? ' (incluindo rascunhos excluídos, que ficam no histórico)' : '') : null,
                $recorrencias ? $recorrencias.' '.($recorrencias === 1 ? 'recorrência' : 'recorrências') : null,
            ]);
            if ($usos !== [] || $perfilEmUso) {
                throw ValidationException::withMessages(['servico' => 'Este serviço não pode ser excluído porque já foi usado'
                    .($usos !== [] ? ' em '.implode(' e ', $usos) : ' na emissão de notas')
                    .'. Desmarque "Ativo" para que ele não apareça em novas notas.']);
            }

            $acervo = app(AcervoHistoricoNfse::class)->notas($empresa)->where('nfse_servico_id', $servico->id)
                ->update(['nfse_servico_id' => null]);
            RegraRetencao::daEmpresa($empresa)->where('servico_id', $servico->id)->delete();
            PerfilTributario::daEmpresa($empresa)->whereKey($perfis)->delete();
            app(HistoricoNfse::class)->registrar($empresa, 'excluir_servico', 'nfse_servicos', $servico->id, [
                'codigo' => $servico->codigo, 'nome' => $servico->nome,
                'codigo_tributacao_nacional' => $servico->codigo_tributacao_nacional,
                'perfis' => $perfis->count(), 'notas_acervo_liberadas' => $acervo,
            ]);
            $servico->delete();
        });
    }

    public function salvarNbsServico(int $empresaId, int $servicoId, ?string $nbs, ?string $nbsAnterior): Servico
    {
        abort_unless($this->podeConfigurarEmpresa(), 403);
        $empresa = $this->empresa($empresaId);
        Validator::make(['nbs' => $nbs], ['nbs' => 'nullable|digits:9'])->validate();
        if (filled($nbs) && app(CatalogoServicosNfse::class)->descricao('nbs', $nbs) === null) {
            throw ValidationException::withMessages(['nbs' => 'Selecione uma NBS existente no catálogo oficial.']);
        }

        return DB::transaction(function () use ($empresa, $servicoId, $nbs, $nbsAnterior) {
            $this->bloquearEmpresa($empresa);
            $registro = Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($servicoId);
            if (($registro->nbs ?: null) !== $nbsAnterior) {
                throw ValidationException::withMessages(['nbs' => 'A NBS foi alterada em outra tela. Reabra o cadastro.']);
            }

            return $this->persistir($registro, $empresa, ['nbs' => $nbs]);
        });
    }

    public function salvarRascunho(int $empresaId, string $intencao, array $dados, ?int $notaId = null, ?int $versao = null): Nota
    {
        $empresa = $this->empresa($empresaId);
        $validos = Validator::make(array_merge($dados, ['intencao' => $intencao]), [
            'intencao' => 'required|uuid', 'tomador_id' => 'required|integer', 'servico_id' => 'required|integer',
            'competencia' => 'required|date_format:Y-m-d', 'descricao' => 'required|string|max:2000',
            'valor' => ['required', 'regex:/^\d{1,13}(\.\d{1,2})?$/', 'numeric', 'gt:0'],
            'tributacao' => 'sometimes|array',
        ])->validate();
        if (isset($validos['tributacao'])) {
            $validos['tributacao'] = app(NotaPortalNfse::class)->validarTributacao($validos['tributacao']);
        }

        return DB::transaction(function () use ($empresa, $intencao, $validos, $notaId, $versao) {
            $this->bloquearEmpresa($empresa);
            $empresa->refresh();
            if (! Configuracao::daEmpresa($empresa)->where('habilitado_preparo', true)->exists()) {
                throw ValidationException::withMessages(['nota.valor' => 'Habilite a preparação de NFS-e nas configurações da empresa.']);
            }
            $existente = Nota::daEmpresa($empresa)->withTrashed()->where('intencao', $intencao)->lockForUpdate()->first();
            if ($existente?->trashed()) {
                throw ValidationException::withMessages(['nota' => 'Este rascunho foi excluído. Abra uma nova nota para continuar.']);
            }
            if ($existente && $notaId === null) {
                return $existente; // Uma intenção não pode criar duas notas.
            }
            $registro = $notaId ? Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($notaId) : new Nota;
            if ($notaId && ($registro->intencao !== $intencao || $registro->status !== 'rascunho' || $registro->lote_id !== null
                || (int) $registro->versao !== $versao || in_array($registro->portal['estado'] ?? '', ['salvando', 'emitindo', 'emitida', 'incerta'], true))) {
                throw ValidationException::withMessages(['nota' => 'A nota foi alterada ou está em processamento. Abra novamente para conferir.']);
            }
            $tomador = Tomador::daEmpresa($empresa)->where('ativo', true)->findOrFail($validos['tomador_id']);
            $servico = Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($validos['servico_id']);
            $antes = $registro->exists ? $registro->toArray() : null;
            $contextoAlterado = $registro->exists && ((int) $registro->servico_id !== (int) $servico->id
                || (int) $registro->tomador_id !== (int) $tomador->id
                || $registro->competencia->toDateString() !== $validos['competencia']);
            $tributacao = $validos['tributacao'] ?? ($contextoAlterado ? null : ($registro->snapshot['tributacao'] ?? null));
            $retencaoManual = filled($tributacao['iss_retido'] ?? null);
            if ($tributacao === null) {
                $tributacao = app(PerfisTributariosNfse::class)->dadosParaNota($empresa, $servico->id, $validos['competencia']);
                $tributacao = $tributacao ? app(NotaPortalNfse::class)->validarTributacao($tributacao) : null;
            }
            $tributacao = app(PerfisTributariosNfse::class)->completarTributacaoNota($empresa, $servico->id, $validos['competencia'], $tributacao ?? []);
            $tributacao = $tributacao ? app(NotaPortalNfse::class)->validarTributacao($tributacao) : null;
            if (! $retencaoManual) {
                $decisao = app(RetencaoAcervoNfse::class)->resolver($empresa, $tomador->id, $servico->id,
                    $validos['competencia'], (string) ($tributacao['municipio_prestacao'] ?? ''));
                if ($decisao === 'revisar') {
                    throw ValidationException::withMessages(['nota.tributacao.iss_retido'=>'Revise a retenção do ISS para esta operação.']);
                }
                if ($decisao !== null) {
                    $tributacao['iss_retido'] = $decisao;
                }
            }
            unset($validos['tributacao']);
            $snapshot = $this->snapshot($empresa, $tomador, $servico);
            if ($tributacao !== null) {
                $snapshot['tributacao'] = $tributacao;
            }
            $snapshot['perfis_tributarios'] = app(PerfisTributariosNfse::class)->referenciasParaNota($empresa, $servico->id, $validos['competencia']);
            if ($registro->exists) {
                $registro->versao = (int) $registro->versao + 1;
                if ($registro->portal) {
                    $registro->portal = array_diff_key([...$registro->portal, 'estado' => 'alterada'], array_flip(['resumo', 'hash', 'versao']));
                }
            }
            $registro = $this->persistir($registro, $empresa, array_merge($validos, [
                'intencao' => $intencao, 'usuario_id' => auth()->id(), 'status' => 'rascunho',
                'snapshot' => $snapshot,
            ]));
            if ($antes !== null) {
                $this->persistir(new ConferenciaEvento, $empresa, ['nota_id' => $registro->id, 'usuario_id' => auth()->id(),
                    'acao' => 'editar_avulsa', 'antes' => $antes, 'depois' => $registro->toArray()]);
            }

            return $registro->refresh();
        });
    }

    public function excluirRascunho(int $empresaId, int $notaId, int $versao): void
    {
        abort_unless($this->podeEmitir(), 403);
        $empresa = $this->empresa($empresaId);

        DB::transaction(function () use ($empresa, $notaId, $versao) {
            $this->bloquearEmpresa($empresa);
            $nota = Nota::daEmpresa($empresa)->lockForUpdate()->findOrFail($notaId);
            if ((int) $nota->versao !== $versao || ! $nota->podeExcluirRascunho()) {
                throw ValidationException::withMessages(['nota' => 'Este rascunho mudou ou não pode ser excluído. Abra novamente para conferir.']);
            }

            app(HistoricoNfse::class)->registrar($empresa, 'excluir_rascunho', 'nfse_notas', $nota->id, [
                'versao' => $nota->versao, 'rascunho_no_portal' => filled($nota->portal['idr'] ?? null),
            ]);
            $nota->delete();
        });
    }

    public function snapshot(Empresa $empresa, Tomador $tomador, Servico $servico): array
    {
        return [
            'prestador' => $empresa->only(['id', 'cnpj', 'razao_social', 'nome', 'inscricao_municipal', 'codigo_municipio_ibge', 'municipio', 'uf', 'cep', 'logradouro', 'numero', 'complemento', 'bairro']),
            'tomador' => $tomador->only($tomador->getFillable()),
            'servico' => $servico->only($servico->getFillable()),
        ];
    }

    private function bloquearEmpresa(Empresa $empresa): void
    {
        Empresa::query()->where('empresa_operadora_id', $empresa->empresa_operadora_id)
            ->where('ativo', true)->lockForUpdate()->findOrFail($empresa->id);
    }

    private function unico(string $tabela, string $campo, Empresa $empresa, ?int $id): mixed
    {
        $rule = Rule::unique($tabela, $campo)->where('empresa_operadora_id', $empresa->empresa_operadora_id)->where('empresa_id', $empresa->id);

        return $id ? $rule->ignore($id) : $rule;
    }

    private function persistir(Model $registro, Empresa $empresa, array $dados, ?int $origem = null, ?int $autor = null): Model
    {
        $antes = $registro->exists ? $registro->toArray() : [];
        $registro->fill($dados);
        $registro->empresa_id = $empresa->id;
        $registro->empresa_operadora_id = $empresa->empresa_operadora_id;
        $registro->save();
        if ($registro instanceof Configuracao || $registro instanceof Tomador || $registro instanceof Servico) {
            app(HistoricoNfse::class)->registrar($empresa, $origem ? 'importar_tomador' : 'salvar_cadastro',
                $registro->getTable(), $registro->id, ['antes' => $antes, 'depois' => $registro->toArray()]
                + ($origem ? ['documento_fiscal_id' => $origem] : []), $autor);
        }

        return $registro;
    }
}
