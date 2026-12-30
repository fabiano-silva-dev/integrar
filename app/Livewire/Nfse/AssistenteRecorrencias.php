<?php

namespace App\Livewire\Nfse;

use App\Models\Nfse\Servico;
use App\Services\Nfse\AssistenteRecorrenciasNfse;
use App\Services\Nfse\ConsultaIaNfse;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Assistente que transforma o histórico de notas do acervo em contratos de recorrência, sem emitir nada. */
class AssistenteRecorrencias extends Component
{
    #[Locked]
    public int $empresaId;
    public string $filtro = 'prontas';
    public string $busca = '';
    /** Sugestões marcadas: chave => hash que o usuário viu. */
    public array $selecionadas = [];
    /** Alterações feitas pelo usuário antes de criar: chave => campos do contrato. */
    public array $edicoes = [];
    #[Locked]
    public string $painel = 'lista';
    #[Locked]
    public ?string $foco = null;
    public array $edicao = [];
    #[Locked]
    public array $resultado = [];
    /** Leitura da IA: off (sem IA no escritório), pendente, andamento, concluida, falhou ou limite (parou nesta abertura). */
    #[Locked]
    public string $iaEstado = 'off';
    #[Locked]
    public int $iaProcessadas = 0;

    /** Sugestões que a IA lê a cada abertura do assistente; o restante fica para a próxima. */
    private const LIMITE_IA = 80;

    private ?array $analise = null;

    public function hydrate(): void
    {
        app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
    }

    public function mount(int $empresaId): void
    {
        $this->empresaId = app(PreparacaoNfse::class)->empresaEmissora($empresaId)->id;
        // Só as sugestões de alta confiança vêm marcadas; as demais o usuário escolhe.
        $this->selecionadas = collect($this->analise()['candidatos'])->where('estado', 'apta')->where('confianca', 'alta')->pluck('hash', 'chave')->all();
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        if (app(ConsultaIaNfse::class)->disponivel($empresa->empresa_operadora_id)) {
            $this->iaEstado = $this->analise()['ia_pendentes'] > 0 ? 'pendente' : 'concluida';
        }
    }

    /** Um lote por chamada; a tela chama de novo até acabar, para mostrar o andamento sem prender a requisição. */
    public function interpretar(): void
    {
        if (! in_array($this->iaEstado, ['pendente', 'andamento', 'falhou'], true)) {
            return;
        }
        $antes = collect($this->analise()['candidatos'])->mapWithKeys(fn ($c) => [$c['chave'] => $c['estado']])->all();
        $r = app(AssistenteRecorrenciasNfse::class)->interpretar($this->empresaId);
        $this->iaProcessadas += $r['processadas'];
        $this->iaEstado = match ($r['estado']) {
            'indisponivel' => 'off',
            'falhou' => 'falhou',
            'concluida' => 'concluida',
            default => $this->iaProcessadas >= self::LIMITE_IA ? 'limite' : 'andamento',
        };
        if ($this->iaEstado === 'andamento') {
            $this->js($r['estado'] === 'ocupado' ? 'setTimeout(() => $wire.interpretar(), 3000)' : '$wire.interpretar()');
        }
        if ($r['processadas'] > 0) {
            $this->atualizarSelecao($antes);
        }
    }

    /**
     * A leitura da IA muda descrição, valor ou separa serviços: a seleção acompanha a sugestão atual. O que deixou de
     * estar pronto sai da seleção; sugestões novas seguem a regra de pré-seleção da abertura.
     */
    private function atualizarSelecao(array $antes): void
    {
        $this->analise = null;
        $agora = collect($this->analise()['candidatos'])->keyBy('chave');
        foreach ($this->selecionadas as $chave => $hash) {
            $c = $agora->get($chave);
            if (! $c || ! $this->selecionavel($c) || (($antes[$chave] ?? null) === 'apta' && $c['estado'] !== 'apta')) {
                unset($this->selecionadas[$chave]);

                continue;
            }
            $this->selecionadas[$chave] = $c['hash'];
        }
        foreach ($agora as $chave => $c) {
            if (! isset($antes[$chave]) && $c['estado'] === 'apta' && $c['confianca'] === 'alta') {
                $this->selecionadas[$chave] = $c['hash'];
            }
        }
    }

    private function analise(): array
    {
        return $this->analise ??= app(AssistenteRecorrenciasNfse::class)->analisar($this->empresaId);
    }

    private function candidato(string $chave): array
    {
        $c = collect($this->analise()['candidatos'])->firstWhere('chave', $chave);
        abort_unless($c !== null, 404);

        return $c;
    }

    private function selecionavel(array $c): bool
    {
        return in_array($c['estado'], ['apta', 'baixa'], true)
            || ($c['estado'] === 'pendente' && $c['pendencia'] === 'servico' && filled($this->edicoes[$c['chave']]['servico_id'] ?? null));
    }

    private function filtrados(): array
    {
        $estados = match ($this->filtro) {
            'prontas' => ['apta', 'pendente'],
            'baixa' => ['baixa'],
            'existentes' => ['existente'],
            'ignoradas' => ['ignorada'],
            default => ['apta', 'pendente', 'baixa', 'existente', 'ignorada'],
        };
        $termo = mb_strtolower(trim($this->busca));
        $digitos = preg_replace('/\D/', '', $termo);

        return array_values(array_filter($this->analise()['candidatos'], fn ($c) => in_array($c['estado'], $estados, true) && ($termo === ''
            || str_contains(mb_strtolower($c['tomador'].' '.$c['servico']), $termo) || ($digitos !== '' && str_contains((string) $c['documento'], $digitos)))));
    }

    public function updatedFiltro(): void
    {
        abort_unless(in_array($this->filtro, ['prontas', 'baixa', 'existentes', 'ignoradas', 'todas'], true), 422);
    }

    public function alternar(string $chave, string $hash): void
    {
        if (($this->selecionadas[$chave] ?? null) === $hash) {
            unset($this->selecionadas[$chave]);

            return;
        }
        $c = $this->candidato($chave);
        if ($this->selecionavel($c) && hash_equals($c['hash'], $hash)) {
            $this->selecionadas[$chave] = $hash;
        }
    }

    public function marcarTodas(): void
    {
        foreach ($this->filtrados() as $c) {
            if ($c['estado'] === 'apta' || ($c['estado'] === 'pendente' && $this->selecionavel($c))) {
                $this->selecionadas[$c['chave']] = $c['hash'];
            }
        }
    }

    public function desmarcarTodas(): void
    {
        $this->selecionadas = [];
    }

    public function editar(string $chave): void
    {
        $c = $this->candidato($chave);
        abort_unless($c['estado'] !== 'existente', 422);
        $this->resetValidation();
        $this->foco = $chave;
        $this->painel = 'editar';
        $this->edicao = ($this->edicoes[$chave] ?? []) + ['valor' => $c['valor'], 'descricao' => $c['descricao'], 'dia' => $c['dia'],
            'inicio' => $c['inicio'], 'fim' => '', 'servico_id' => $c['servico_id'], 'referencia' => ''];
    }

    /** Ao escolher o serviço, a descrição vazia recebe o modelo do cadastro do serviço. */
    public function updatedEdicaoServicoId($id): void
    {
        if ($this->painel !== 'editar' || ! $id || filled($this->edicao['descricao'] ?? null)) {
            return;
        }
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $this->edicao['descricao'] = (string) Servico::daEmpresa($empresa)->where('ativo', true)->whereKey((int) $id)->value('descricao');
    }

    public function salvarEdicao(): void
    {
        abort_unless($this->painel === 'editar' && $this->foco, 422);
        $c = $this->candidato($this->foco);
        $validos = Validator::make($this->edicao, [
            'valor' => ['required', 'regex:/^\d{1,13}(\.\d{1,2})?$/D', 'numeric', 'gt:0'], 'descricao' => 'required|string|max:2000',
            'dia' => 'required|integer|min:1|max:31', 'inicio' => 'required|date_format:Y-m', 'fim' => 'nullable|date_format:Y-m|after_or_equal:inicio',
            'servico_id' => 'nullable|integer', 'referencia' => 'nullable|string|max:100',
        ], ['valor.*' => 'Informe um valor maior que zero.', 'fim.after_or_equal' => 'O último mês não pode ser antes do primeiro.'])->validate();
        if (filled($validos['servico_id'] ?? null)) {
            $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
            Servico::daEmpresa($empresa)->where('ativo', true)->findOrFail($validos['servico_id']);
        }
        $this->edicoes[$c['chave']] = $validos;
        if ($this->selecionavel($c)) {
            $this->selecionadas[$c['chave']] = $c['hash'];
        }
        $this->voltar();
    }

    public function historico(string $chave): void
    {
        $this->candidato($chave);
        $this->foco = $chave;
        $this->painel = 'historico';
    }

    public function voltar(): void
    {
        $this->painel = 'lista';
        $this->foco = null;
        $this->edicao = [];
        $this->resetValidation();
    }

    public function ignorar(string $chave, string $hash): void
    {
        try {
            app(AssistenteRecorrenciasNfse::class)->ignorar($this->empresaId, $chave, $hash);
        } catch (ValidationException $e) {
            $this->addError('assistente', (string) collect($e->errors())->flatten()->first());

            return;
        }
        unset($this->selecionadas[$chave], $this->edicoes[$chave]);
        $this->analise = null;
    }

    public function restaurar(string $chave): void
    {
        app(AssistenteRecorrenciasNfse::class)->restaurar($this->empresaId, $chave);
        $this->analise = null;
    }

    public function prepararTomador(string $chave): void
    {
        try {
            app(AssistenteRecorrenciasNfse::class)->prepararTomador($this->empresaId, $chave);
        } catch (ValidationException $e) {
            $this->addError('assistente', 'Não foi possível cadastrar o tomador: '.collect($e->errors())->flatten()->first().' Cadastre-o em Tomadores e abra o assistente de novo.');

            return;
        }
        $this->analise = null;
        $c = collect($this->analise()['candidatos'])->firstWhere('chave', $chave)
            ?? collect($this->analise()['candidatos'])->first(fn ($x) => $x['documento'] === $this->candidatoAnterior($chave));
        if ($c && $this->selecionavel($c)) {
            $this->selecionadas[$c['chave']] = $c['hash'];
        }
    }

    /** Com o tomador cadastrado, a chave da sugestão deixa de usar o documento e passa a usar o cadastro. */
    private function candidatoAnterior(string $chave): ?string
    {
        return str_starts_with($chave, 'd:') ? explode('|', substr($chave, 2))[0] : null;
    }

    public function criar(): void
    {
        if (in_array($this->iaEstado, ['pendente', 'andamento'], true)) {
            $this->addError('assistente', 'Aguarde a IA terminar de revisar as sugestões.');

            return;
        }
        $itens = [];
        foreach ($this->selecionadas as $chave => $hash) {
            $itens[$chave] = ['hash' => $hash] + ($this->edicoes[$chave] ?? []);
        }
        try {
            $this->resultado = app(AssistenteRecorrenciasNfse::class)->criar($this->empresaId, $itens);
        } catch (ValidationException $e) {
            $this->addError('assistente', (string) collect($e->errors())->flatten()->first());

            return;
        }
        $this->selecionadas = [];
        $this->edicoes = array_diff_key($this->edicoes, array_flip(array_column($this->resultado['criadas'], 'chave')));
        $this->painel = 'resultado';
        $this->analise = null;
    }

    public function fechar(): void
    {
        $this->dispatch('assistente-recorrencias-fechado', criados: count($this->resultado['criadas'] ?? []));
    }

    public function render()
    {
        $analise = $this->analise();
        $candidatos = collect($analise['candidatos']);
        $porChave = $candidatos->keyBy('chave');
        $marcadas = collect($this->selecionadas)->filter(fn ($hash, $chave) => ($porChave[$chave]['hash'] ?? null) === $hash)->keys();
        $valorDe = fn ($chave) => $this->edicoes[$chave]['valor'] ?? $porChave[$chave]['valor'];
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);

        return view('livewire.nfse.assistente-recorrencias', [
            'analise' => $analise, 'lista' => $this->filtrados(), 'contagem' => $candidatos->countBy('estado')->all(),
            'quantidadeMarcada' => $marcadas->count(),
            'totalMarcado' => \App\Services\Nfse\ConferenciaNfse::total($marcadas->map(fn ($c) => (object) ['valor' => $valorDe($c)])->all()),
            'focado' => $this->foco ? $porChave->get($this->foco) : null,
            'servicosAtivos' => $this->painel === 'editar' ? Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get(['id', 'nome']) : collect(),
            'selecionavel' => fn ($c) => $this->selecionavel($c),
            'iaOcupada' => in_array($this->iaEstado, ['pendente', 'andamento'], true),
        ]);
    }
}
