<?php

namespace App\Livewire\Nfse;

use App\Jobs\Nfse\CompletarEnderecoTomadorJob;
use App\Models\Nfse\Importacao;
use App\Models\Nfse\LayoutImportacao;
use App\Models\Nfse\Lote;
use App\Models\Nfse\Nota;
use App\Models\Nfse\Servico;
use App\Services\Nfse\ExigenciaEnderecoTomadorNfse;
use App\Models\Nfse\Tomador;
use App\Rules\CnpjOuCpfValido;
use App\Services\AutomacaoFiscal\FilaAutomacoesStatus;
use App\Services\Nfse\CompletarEnderecoTomadorNfse;
use App\Services\Nfse\DescricaoNfse;
use App\Services\Nfse\EmissaoImportacaoNfse;
use App\Services\Nfse\EnderecoImportacaoNfse;
use App\Services\Nfse\AndamentoNfse;
use App\Services\Nfse\ImportacaoPlanilha;
use App\Services\Nfse\LeitorPlanilha;
use App\Services\Nfse\MapeamentoIaPlanilhaNfse;
use App\Services\Nfse\MunicipiosIbge;
use App\Services\Nfse\PreparacaoNfse;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

class ImportarPlanilha extends Component
{
    use \App\Livewire\Concerns\PreencheCadastroInteligente;
    use WithFileUploads;

    #[Locked]
    public int $empresaId;

    public $arquivo;
    public string $competencia = '';
    public ?int $layoutId = null;
    public string $nomeLayout = '';
    public array $config = [
        'cabecalho' => 1, 'aba' => 0, 'delimitador' => 'ponto_virgula', 'identificacao' => 'documento',
        'formato_valor' => 'auto', 'coluna_tomador' => null, 'coluna_valor' => null,
        'coluna_servico' => null, 'coluna_descricao' => null, 'servico_fixo' => null,
        'cadastrar_tomadores' => true, 'coluna_nome' => null, 'coluna_endereco' => null,
        'coluna_cep' => null, 'coluna_logradouro' => null, 'coluna_numero' => null, 'coluna_bairro' => null,
        'coluna_complemento' => null, 'coluna_municipio' => null, 'coluna_cidade' => null, 'coluna_uf' => null, 'coluna_email' => null, 'coluna_telefone' => null,
    ];

    #[Locked]
    public array $colunas = [];

    #[Locked]
    public array $amostra = [];

    #[Locked]
    public array $celulasNumericas = [];

    #[Locked]
    public string $leitura = '';

    #[Locked]
    public string $origemMapeamento = '';

    #[Locked]
    public string $avisoMapeamento = '';

    #[Locked]
    public array $camposMapeadosIa = [];

    /** Mostra a escolha de colunas aberta, em vez do resumo, quando o usuário pede para alterá-las. */
    public bool $mapeamentoAberto = false;

    #[Locked]
    public array $ignoradas = [];

    #[Locked]
    public array $abas = [];

    #[Locked]
    public string $tipoArquivo = '';

    #[Locked]
    public array $ajustes = [];

    #[Locked]
    public ?int $linhaEdicao = null;

    public array $edicao = [];

    public array $edicaoEndereco = [];

    /** Descrição da nota no editor da linha; começa com a descrição atual (ajustada, da planilha ou padrão do serviço). */
    public string $edicaoDescricao = '';

    /** Descrição padrão do serviço para a linha em edição: salvar com ela, ou em branco, não grava ajuste. */
    #[Locked]
    public string $descricaoPadraoEdicao = '';


    #[Locked]
    public array $opcoesCepEdicao = [];

    #[Locked]
    public array $enderecos = [];

    #[Locked]
    public array $enderecosProcessados = [];

    #[Locked]
    public int $uploadVersao = 0;

    #[Locked]
    public array $previa = [];
    /** Motivo pelo qual a conferência automática não pôde ser feita; limpo quando a planilha muda. */
    #[Locked]
    public string $erroConferencia = '';
    /** Filtro da grade: todas as linhas ou somente as que impedem a geração da nota. */
    public string $filtroGrade = 'todas';

    #[Locked]
    public ?int $historicoId = null;

    #[Locked]
    public ?int $reprocessamentoId = null;

    #[Locked]
    public array $linhasProtegidas = [];

    #[Locked]
    public bool $revisaoCadastral = false;

    #[Locked]
    public array $enderecosOriginais = [];

    public string $filtroRevisao = 'todos';

    #[Locked]
    public array $buscaEnderecosNfse = [];

    #[Locked]
    public array $progressoEnderecos = [];

    #[Locked]
    public bool $modalEnderecosAberto = false;

    /** A busca de endereços em notas emitidas já foi disparada sozinha para a leitura atual da planilha. */
    #[Locked]
    public bool $buscaNfseAutomatica = false;
    /** Resumo da emissão de uma importação, exibido antes da confirmação. */
    #[Locked]
    public array $emissao = [];
    /** Notas transmitidas a partir do modal de emissão, acompanhadas até o resultado. */
    #[Locked]
    public array $acompanhamento = [];

    public function hydrate(): void
    {
        if ($this->empresaId) {
            app(\App\Services\Nfse\PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        }
    }

    public function mount(int $empresaId, ?string $mesInicial = null): void
    {
        $this->empresaId = app(PreparacaoNfse::class)->empresaEmissora($empresaId)->id;
        $this->competencia = $mesInicial && preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $mesInicial) && $mesInicial !== now()->format('Y-m')
            ? $mesInicial.'-01' : now()->toDateString();
    }

    private function informarAndamento(string $etapa, ?int $concluidos = null, ?int $total = null): void
    {
        AndamentoNfse::informar($this->empresaId, $this->getId(), $etapa, $concluidos, $total);
    }

    public function dehydrate(): void
    {
        AndamentoNfse::limpar($this->empresaId, $this->getId());
    }

    public function updating(string $nome): void
    {
        if ($this->buscaNfseAtiva() && (in_array($nome, ['arquivo', 'layoutId', 'competencia', 'config'], true) || str_starts_with($nome, 'config.'))) {
            abort(422, 'Aguarde a busca de endereços antes de alterar a planilha.');
        }
        if ($this->reprocessamentoId !== null && (in_array($nome, ['arquivo', 'layoutId', 'competencia', 'config'], true) || str_starts_with($nome, 'config.'))) {
            abort(422, 'Cancele o reprocessamento antes de trocar o arquivo, a competência ou o layout.');
        }
    }

    private function arquivoEmUso(): \Illuminate\Http\UploadedFile
    {
        if ($this->reprocessamentoId !== null) {
            return app(ImportacaoPlanilha::class)->arquivoHistorico($this->empresaId, $this->reprocessamentoId);
        }
        $this->validate(['arquivo' => 'required|file|max:2048|extensions:csv,xls,xlsx']);
        return $this->arquivo;
    }

    public function reprocessarPendencias(int $id): void
    {
        abort_unless(! $this->revisaoCadastral && ! $this->buscaNfseAtiva(), 422, 'Encerre a revisão cadastral ou a busca de endereços.');
        abort_unless((int) session('empresa_selecionada_id', $this->empresaId) === $this->empresaId, 403);
        $this->informarAndamento('Recuperando a planilha original e separando as pendências');
        $svc = app(ImportacaoPlanilha::class);
        $dados = $svc->dadosReprocessamento($this->empresaId, $id);
        $arquivo = $svc->arquivoHistorico($this->empresaId, $id);
        $config = $dados['layout']->configuracao;
        $r = $svc->ler($this->empresaId, $arquivo, $config);
        abort_unless($dados['layout']->assinatura === $r['assinatura'], 422, 'Estrutura original não confere.');
        $svc->aplicarAjustes($r, $dados['ajustes']);
        $this->cancelar();
        $this->reprocessamentoId = $id;
        $this->historicoId = null;
        $this->linhasProtegidas = $dados['protegidas'];
        $this->competencia = $dados['competencia'];
        $this->layoutId = $dados['layout']->id;
        $this->config = array_replace($this->config, $config);
        $this->tipoArquivo = $arquivo->getClientOriginalExtension();
        $this->abas = $svc->abas($this->empresaId, $arquivo);
        $this->ajustes = $dados['ajustes'];
        $this->colunas = $r['colunas'];
        $this->ignoradas = $r['ignoradas'];
        $this->origemMapeamento = 'layout';
        $this->leitura = $r['nome_aba'].' — reprocessamento das pendências';
        $this->atualizarGrade($r);
        $this->reconhecerEnderecos($r, $dados['manuais']);
    }

    public function revisarPlanilha(int $id): void
    {
        $preparo = app(PreparacaoNfse::class);
        abort_unless($preparo->podeConfigurarEmpresa() && (int) session('empresa_selecionada_id', $this->empresaId) === $this->empresaId, 403);
        abort_unless(! $this->buscaNfseAtiva(), 422, 'Aguarde a busca de endereços.');
        $this->informarAndamento('Recuperando todos os registros da planilha');
        $svc = app(ImportacaoPlanilha::class);
        $dados = $svc->dadosReprocessamento($this->empresaId, $id, true);
        $arquivo = $svc->arquivoHistorico($this->empresaId, $id);
        $config = $dados['layout']->configuracao;
        $r = $svc->ler($this->empresaId, $arquivo, $config);
        abort_unless($dados['layout']->assinatura === $r['assinatura'], 422, 'Estrutura original não confere.');
        $this->cancelar();
        $this->revisaoCadastral = true;
        $this->reprocessamentoId = $id;
        $this->historicoId = null;
        $this->linhasProtegidas = $dados['protegidas'];
        $this->competencia = $dados['competencia'];
        $this->layoutId = $dados['layout']->id;
        $this->config = array_replace($this->config, $config);
        $this->tipoArquivo = $arquivo->getClientOriginalExtension();
        $this->abas = $svc->abas($this->empresaId, $arquivo);
        $this->colunas = $r['colunas'];
        $this->ignoradas = $r['ignoradas'];
        $this->origemMapeamento = 'layout';
        $this->leitura = $r['nome_aba'].' — revisão cadastral';
        // Recuperar somente mapeamentos de endereço ausentes, sem alterar o layout histórico.
        $this->recuperarMapeamentoEnderecoRevisao($r['colunas']);
        foreach ($r['linhas'] as $numero => $linha) {
            $entrada = $this->entradaEndereco($linha);
            $this->enderecosOriginais[$numero] = \Illuminate\Support\Str::limit($entrada['texto_original'] ?: implode(' · ', array_filter($entrada['campos'], fn ($v, $c) => in_array($c, EnderecoImportacaoNfse::CAMPOS, true) && filled($v), ARRAY_FILTER_USE_BOTH)), 2000);
        }
        $this->ajustes = $dados['ajustes'];
        $svc->aplicarAjustes($r, $this->ajustes);
        $this->atualizarGrade($r);
        $this->reconhecerEnderecos($r, $dados['manuais']);
    }

    public function updated(string $nome): void
    {
        if (in_array($nome, ['filtroRevisao', 'filtroGrade'], true)) return;
        if (str_starts_with($nome, 'edicaoEndereco.')) {
            $this->opcoesCepEdicao = [];
        }
        if ($nome === 'edicaoEndereco.codigo_municipio_ibge') {
            $this->aplicarMunicipioEdicao();
        } elseif (in_array($nome, ['edicaoEndereco.municipio', 'edicaoEndereco.uf'], true)) {
            $this->edicaoEndereco['codigo_municipio_ibge'] = '';
            $this->edicaoEndereco = app(EnderecoImportacaoNfse::class)->resolverMunicipioLocal($this->edicaoEndereco);
        }
        if (in_array($nome, ['nomeLayout', 'edicao', 'edicaoEndereco', 'edicaoDescricao'], true) || str_starts_with($nome, 'edicao.') || str_starts_with($nome, 'edicaoEndereco.')) {
            return;
        }
        $this->invalidarConferencia();
        if (str_starts_with($nome, 'config.coluna_')) {
            $this->camposMapeadosIa = array_values(array_diff($this->camposMapeadosIa, [substr($nome, 7)]));
        }
        if (in_array($nome, ['arquivo', 'layoutId'], true)) {
            $this->limparLeitura();
            if ($this->arquivo) {
                $this->carregarArquivo();
            }
            return;
        }
        if (in_array($nome, ['config.cabecalho', 'config.aba', 'config.delimitador'], true)) {
            $this->limparLeitura(false);
            if ($nome === 'config.aba' && $this->arquivo && ! $this->layoutId) {
                $this->detectarColunas((int) $this->config['aba']);
            }
        }
        if ($nome === 'config.coluna_servico' && filled($this->config['coluna_servico'])) {
            $this->config['servico_fixo'] = null;
        }
        if ($nome === 'config.servico_fixo' && filled($this->config['servico_fixo'])) {
            $this->config['coluna_servico'] = null;
        }
        // O endereço fiscal localizado só pertence ao documento que foi pesquisado.
        if (in_array($nome, ['config.coluna_tomador', 'config.identificacao'], true) && $this->colunas && ! $this->layoutId
            && array_filter($this->enderecos, fn ($e) => ($e['origem'] ?? '') === 'NFS-e')) {
            $r = $this->planilhaOriginal();
            app(ImportacaoPlanilha::class)->aplicarAjustes($r, $this->ajustes);
            $this->reconhecerEnderecos($r, array_filter($this->enderecos, fn ($e) => ($e['origem'] ?? '') === 'ajuste manual'));
        }
        $camposEndereco = ['coluna_endereco', 'coluna_cep', 'coluna_logradouro', 'coluna_numero', 'coluna_bairro', 'coluna_complemento', 'coluna_municipio', 'coluna_cidade', 'coluna_uf'];
        if (! $this->layoutId && $this->colunas && in_array($nome, array_map(fn ($c) => 'config.'.$c, $camposEndereco), true)) {
            $r = $this->planilhaOriginal();
            app(ImportacaoPlanilha::class)->aplicarAjustes($r, $this->ajustes);
            $this->reconhecerEnderecos($r);
        }
    }

    private function limparLeitura(bool $metadados = true): void
    {
        $this->colunas = $this->amostra = $this->ignoradas = $this->ajustes = $this->previa = [];
        $this->erroConferencia = '';
        $this->filtroGrade = 'todas';
        $this->leitura = $this->origemMapeamento = $this->avisoMapeamento = '';
        $this->camposMapeadosIa = [];
        $this->mapeamentoAberto = false;
        $this->celulasNumericas = [];
        $this->enderecos = $this->enderecosProcessados = [];
        $this->buscaEnderecosNfse = $this->progressoEnderecos = [];
        $this->modalEnderecosAberto = $this->buscaNfseAutomatica = false;
        $this->fecharEdicao();
        if ($metadados) {
            $this->abas = [];
            $this->tipoArquivo = '';
        }
    }

    private function carregarArquivo(): void
    {
        $this->informarAndamento('Lendo o arquivo selecionado');
        $this->validate(['arquivo' => 'required|file|max:2048|extensions:csv,xls,xlsx']);
        $this->resetValidation();
        $this->tipoArquivo = strtolower($this->arquivo->getClientOriginalExtension());
        $svc = app(ImportacaoPlanilha::class);
        $this->abas = $svc->abas($this->empresaId, $this->arquivo);
        if (! $this->layoutId) {
            $this->detectarColunas();
            return;
        }
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        if (! $this->carregarLayout(LayoutImportacao::daEmpresa($empresa)->findOrFail($this->layoutId))) {
            $this->addError('arquivo', 'O arquivo não tem as mesmas colunas da importação escolhida. Escolha "Reconhecer automaticamente" em Opções avançadas.');
        }
    }

    /** Lê o arquivo com as colunas de uma importação anterior; falso quando o cabeçalho ou o tipo não conferem. */
    private function carregarLayout(LayoutImportacao $layout): bool
    {
        $this->reset('config');
        $this->config = array_replace($this->config, $layout->configuracao);
        $this->config['cadastrar_tomadores'] = $this->config['identificacao'] === 'documento';
        try {
            $r = app(ImportacaoPlanilha::class)->ler($this->empresaId, $this->arquivo, $this->configNormalizada());
        } catch (ValidationException) {
            return false;
        }
        if ($layout->assinatura !== $r['assinatura'] || ($this->config['tipo'] ?? '') !== $this->tipoArquivo) {
            return false;
        }
        $this->exibirLeitura($r, false);

        return true;
    }

    /**
     * Planilha com o mesmo cabeçalho de uma importação anterior reaproveita a escolha de colunas, sem perguntar.
     * Vale a versão mais recente com a mesma assinatura e o mesmo tipo de arquivo.
     */
    private function reaproveitarLayout(array $r): bool
    {
        if ($this->reprocessamentoId !== null || blank($r['assinatura'] ?? null)) {
            return false;
        }
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $layout = LayoutImportacao::daEmpresa($empresa)->where('assinatura', $r['assinatura'])->orderByDesc('id')->get()
            ->first(fn ($l) => ($l->configuracao['tipo'] ?? '') === $this->tipoArquivo);
        if (! $layout) {
            return false;
        }
        $this->layoutId = $layout->id;
        if ($this->carregarLayout($layout)) {
            return true;
        }
        $this->layoutId = null;
        $this->limparLeitura(false);

        return false;
    }

    /** "Alterar colunas": numa planilha reconhecida por importação anterior, a alteração gera uma nova versão. */
    public function abrirMapeamento(): void
    {
        abort_unless(! $this->revisaoCadastral && ! $this->buscaNfseAtiva() && $this->reprocessamentoId === null, 422);
        if ($this->layoutId) {
            $this->ajustarLayout();
        }
        $this->mapeamentoAberto = true;
    }

    public function cancelar(): void
    {
        abort_unless(! $this->buscaNfseAtiva(), 422, 'Aguarde a busca de endereços.');
        $this->reset('arquivo', 'layoutId', 'nomeLayout', 'config', 'reprocessamentoId', 'linhasProtegidas', 'revisaoCadastral', 'enderecosOriginais', 'filtroRevisao');
        $this->limparLeitura();
        $this->uploadVersao++;
        $this->resetValidation();
    }

    public function ajustarLayout(): void
    {
        abort_unless(! $this->revisaoCadastral && ! $this->buscaNfseAtiva(), 422, 'Operação indisponível durante a revisão cadastral ou busca de endereços.');
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        abort_unless($this->layoutId && $this->colunas && $this->reprocessamentoId === null, 422);
        $layout = LayoutImportacao::daEmpresa($empresa)->findOrFail($this->layoutId);
        $this->layoutId = null;
        $this->nomeLayout = $layout->nome;
        $this->invalidarConferencia();
        $this->resetValidation();
    }

    private function configNormalizada(): array
    {
        return array_map(fn ($v) => $v === '' ? null : $v, $this->config);
    }

    public function detectarColunas(?int $aba = null): void
    {
        abort_unless(! $this->revisaoCadastral && ! $this->buscaNfseAtiva(), 422, 'Operação indisponível durante a revisão cadastral ou busca de endereços.');
        $this->informarAndamento('Identificando as colunas da planilha');
        $this->validate(['arquivo' => 'required|file|max:2048|extensions:csv,xls,xlsx']);
        $this->resetValidation();
        abort_if($this->layoutId, 422);
        $this->limparLeitura(false);
        $this->tipoArquivo = strtolower($this->arquivo->getClientOriginalExtension());
        try {
            $svc = app(ImportacaoPlanilha::class);
            $this->abas = $svc->abas($this->empresaId, $this->arquivo);
            $r = $svc->detectar($this->empresaId, $this->arquivo, $aba);
            if ($aba === null && $this->reaproveitarLayout($r)) {
                return;
            }
            $this->config['cabecalho'] = $r['cabecalho'];
            $this->config['aba'] = $r['aba'];
            $this->config['delimitador'] = match ($r['delimitador']) { ',' => 'virgula', "\t" => 'tab', default => 'ponto_virgula' };
            $this->exibirLeitura($r);
        } catch (ValidationException $e) {
            // A detecção automática é uma sugestão; a leitura manual continua disponível.
            $this->addError('arquivo', collect($e->errors())->flatten()->first() ?? 'Não foi possível detectar as colunas.');
        }
    }

    private function exibirLeitura(array $r, bool $sugerir = true): void
    {
        $this->colunas = $r['colunas'];
        $this->atualizarGrade($r);
        $this->ignoradas = $r['ignoradas'];
        $this->leitura = $r['nome_aba'].' — '.count($r['linhas']).' linhas de dados';
        if (! $sugerir) {
            $this->origemMapeamento = 'layout';
            $this->reconhecerEnderecos($r);
            return;
        }
        $this->aplicarMapeamento($r);
        $this->reconhecerEnderecos($r);
    }

    public function refazerMapeamentoIa(): void
    {
        abort_unless(! $this->revisaoCadastral && ! $this->buscaNfseAtiva(), 422, 'Operação indisponível durante a revisão cadastral ou busca de endereços.');
        abort_unless(! $this->layoutId && $this->colunas && $this->linhaEdicao === null, 422);
        abort_unless((int) session('empresa_selecionada_id', $this->empresaId) === $this->empresaId, 403);
        if ($this->ajustes || collect($this->enderecos)->contains(fn ($e) => ($e['origem'] ?? '') === 'ajuste manual')) {
            $this->addError('arquivo', 'Desfaça os ajustes das linhas antes de refazer o mapeamento.');
            return;
        }
        $r = $this->planilhaOriginal();
        if ($this->aplicarMapeamento($r, true)) {
            $this->invalidarConferencia();
            $this->reconhecerEnderecos($r);
        }
    }

    private function aplicarMapeamento(array $r, bool $refazer = false): bool
    {
        $this->informarAndamento('Identificando clientes, valores e serviços');
        abort_unless((int) session('empresa_selecionada_id', $this->empresaId) === $this->empresaId, 403);
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $resultado = app(MapeamentoIaPlanilhaNfse::class)->sugerir((int) $empresa->empresa_operadora_id, $r, $refazer);
        $this->avisoMapeamento = $resultado['aviso'] ?? '';
        if ($refazer && ($resultado['origem'] !== 'ia' || ! $resultado['campos_ia'])) {
            $this->avisoMapeamento = $resultado['aviso'] ?? 'A IA não encontrou outra sugestão. As colunas escolhidas foram mantidas.';
            return false;
        }
        $this->origemMapeamento = $resultado['origem'];
        $this->camposMapeadosIa = $resultado['campos_ia'];
        foreach (['coluna_tomador', 'coluna_valor', 'coluna_servico', 'coluna_descricao', ...array_keys(ImportacaoPlanilha::CAMPOS_OPCIONAIS)] as $campo) {
            $this->config[$campo] = $resultado['mapa'][$campo] ?? null;
        }
        $this->config['servico_fixo'] = $refazer && ! isset($this->config['coluna_servico']) ? ($this->config['servico_fixo'] ?? null) : null;
        if (isset($this->config['coluna_tomador'])) {
            $this->config['identificacao'] = 'documento';
        }
        $this->config['cadastrar_tomadores'] = true;
        if (! isset($this->config['coluna_servico']) && ! filled($this->config['servico_fixo'] ?? null)) {
            $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
            $servicos = Servico::daEmpresa($empresa)->where('ativo', true)->limit(2)->pluck('codigo');
            if ($servicos->count() === 1) {
                $this->config['servico_fixo'] = $servicos->first();
            }
        }
        if ($this->nomeLayout === '') {
            $this->nomeLayout = 'Planilha de serviços';
        }
        return true;
    }

    private function recuperarMapeamentoEnderecoRevisao(array $colunas): void
    {
        $sugestoes = app(LeitorPlanilha::class)->sugerir($colunas);
        $campos = ['coluna_endereco', 'coluna_cep', 'coluna_logradouro', 'coluna_numero', 'coluna_bairro',
            'coluna_complemento', 'coluna_municipio', 'coluna_cidade', 'coluna_uf'];
        $ocupadas = array_map('intval', array_filter(array_filter($this->config, fn ($c) => str_starts_with($c, 'coluna_'), ARRAY_FILTER_USE_KEY), fn ($v) => filled($v)));
        foreach ($campos as $campo) {
            if (! filled($this->config[$campo] ?? null) && isset($sugestoes[$campo]) && ! in_array($sugestoes[$campo], $ocupadas, true)) {
                $this->config[$campo] = $sugestoes[$campo];
                $ocupadas[] = $sugestoes[$campo];
            }
        }
    }

    private function entradaEndereco(array $linha): array
    {
        $mapeado = [];
        foreach (ImportacaoPlanilha::CAMPOS_OPCIONAIS as $coluna => $campo) {
            if (in_array($campo, EnderecoImportacaoNfse::CAMPOS, true) && filled($this->config[$coluna] ?? null)) {
                $mapeado[$campo] = $linha[(int) $this->config[$coluna]] ?? '';
            }
        }
        $coluna = $this->config['coluna_endereco'] ?? null;
        $textoOriginal = filled($coluna) ? (string) ($linha[(int) $coluna] ?? '') : '';
        $texto = $textoOriginal;
        if (filled($coluna) && app(LeitorPlanilha::class)->colunaEnderecoMisto((string) ($this->colunas[(int) $coluna] ?? ''))) {
            // Coluna mista: observações não são endereços e não devem seguir para IA/CEP.
            // O conteúdo original permanece visível mesmo quando não pode ser interpretado.
            $texto = preg_replace('/^\s*endere[cç]o\s*:\s*/iu', '', $texto);
            $temVia = preg_match('/^(?:rua|r\.?|avenida|av\.?|travessa|tv\.?|alameda|estrada|rodovia|praça|largo|servidão)\s+/iu', trim($texto));
            // Um CEP isolado em uma observação não comprova que o restante é endereço.
            // Preservar textos ambíguos para conferência manual, sem enviá-los à IA.
            if (! $temVia) $texto = '';
        }
        $campos = app(EnderecoImportacaoNfse::class)->local($texto, $mapeado);
        $documento = ($this->config['identificacao'] ?? 'documento') === 'documento' && filled($this->config['coluna_tomador'] ?? null)
            ? (string) ($linha[(int) $this->config['coluna_tomador']] ?? '') : '';
        return ['texto' => $texto, 'texto_original' => $textoOriginal, 'campos' => $campos, 'documento' => $documento];
    }

    private function reconhecerEnderecos(array $r, array $manuais = []): void
    {
        $this->informarAndamento('Separando os endereços da planilha');
        $this->enderecos = $this->enderecosProcessados = [];
        foreach ($r['linhas'] as $numero => $linha) {
            if (! $this->revisaoCadastral && in_array((int) $numero, $this->linhasProtegidas, true)) {
                continue;
            }
            if (isset($manuais[$numero])) {
                $e = app(EnderecoImportacaoNfse::class)->resolverMunicipioLocal($manuais[$numero]);
                $this->enderecos[$numero] = $e;
                if (filled($e['codigo_municipio_ibge'] ?? null)) {
                    $this->enderecosProcessados[$numero] = true;
                }
                continue;
            }
            $entrada = $this->entradaEndereco($linha);
            if (filled($entrada['texto']) || array_filter(array_intersect_key($entrada['campos'], array_flip(EnderecoImportacaoNfse::CAMPOS)), fn ($v) => filled($v))) {
                $this->enderecos[$numero] = $entrada['campos'];
            }
        }
        if ($this->enderecos) {
            $this->completarLoteEnderecos($r);
        }
    }

    public function completarEnderecos(): void
    {
        if ($this->buscaNfseAtiva() || $this->linhaEdicao !== null || ! $this->colunas || (! $this->arquivo && $this->reprocessamentoId === null)) {
            return;
        }
        $r = $this->planilhaOriginal();
        app(ImportacaoPlanilha::class)->aplicarAjustes($r, $this->ajustes);
        $this->completarLoteEnderecos($r);
    }

    public function tentarNovamenteEnderecos(): void
    {
        abort_unless(! $this->buscaNfseAtiva(), 422, 'Aguarde a busca de endereços.');
        abort_unless($this->linhaEdicao === null, 422);
        $r = $this->planilhaOriginal();
        app(ImportacaoPlanilha::class)->aplicarAjustes($r, $this->ajustes);
        foreach ($this->enderecos as $linha => $e) {
            if ($e['origem'] === 'ajuste manual' && isset($r['linhas'][$linha]) && blank($e['codigo_municipio_ibge'] ?? null)) {
                // Preservar os campos já corrigidos, sem reler o endereço original.
                $this->enderecos[$linha] = app(EnderecoImportacaoNfse::class)->resolverMunicipioLocal($e);
                unset($this->enderecosProcessados[$linha]);
                continue;
            }
            if (! in_array($e['origem'], ['ajuste manual', 'NFS-e'], true) && isset($r['linhas'][$linha])
                && (filled($e['aviso']) || array_filter(EnderecoImportacaoNfse::OBRIGATORIOS, fn ($c) => blank($e[$c])))) {
                // Refazer a separação a partir da fonte, em vez de perpetuar campos interpretados incorretamente.
                $this->enderecos[$linha] = $this->entradaEndereco($r['linhas'][$linha])['campos'];
                unset($this->enderecosProcessados[$linha]);
            }
        }
        $this->completarLoteEnderecos($r);
    }

    private function completarLoteEnderecos(array $r): void
    {
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $lote = [];
        foreach ($this->enderecos as $numero => $e) {
            if (isset($this->enderecosProcessados[$numero]) || ! isset($r['linhas'][$numero])) {
                continue;
            }
            $entrada = $this->entradaEndereco($r['linhas'][$numero]);
            $entrada['campos'] = $e;
            $lote[$numero] = $entrada;
            if (count($lote) >= EnderecoImportacaoNfse::LOTE) {
                break;
            }
        }
        if (! $lote) {
            return;
        }
        $this->informarAndamento('Consultando endereços, cidades e CEPs', count($this->enderecosProcessados), count($this->enderecos));
        $resultados = app(EnderecoImportacaoNfse::class)->completar((int) $empresa->empresa_operadora_id, $lote);
        foreach ($resultados as $numero => $e) {
            if (($lote[$numero]['campos']['origem'] ?? '') === 'ajuste manual') {
                $e['origem'] = 'ajuste manual';
            }
            $this->enderecos[$numero] = $e;
            $this->enderecosProcessados[$numero] = true;
        }
        $this->invalidarConferencia();
    }

    private function atualizarGrade(array $planilha): void
    {
        $this->celulasNumericas = $planilha['numericas'] ?? [];
        // Todas as linhas ficam acessíveis. Textos longos têm versão integral no editor.
        $linhas = $this->revisaoCadastral ? $planilha['linhas'] : array_diff_key($planilha['linhas'], array_flip($this->linhasProtegidas));
        $this->amostra = array_map(fn ($linha) => array_map(fn ($v) => \Illuminate\Support\Str::limit($v, 250), $linha), $linhas);
    }

    private function planilhaOriginal(): array
    {
        $arquivo = $this->arquivoEmUso();
        abort_unless($this->colunas, 422);
        $svc = app(ImportacaoPlanilha::class);
        $config = $this->layoutId ? $svc->configuracao($this->empresaId, $this->layoutId, []) : $this->configNormalizada();
        $r = $svc->ler($this->empresaId, $arquivo, $config);
        abort_unless($r['colunas'] === $this->colunas, 422, 'A estrutura da planilha mudou. Leia novamente.');
        return $r;
    }

    private function aplicarMunicipioEdicao(): void
    {
        $rotulo = app(MunicipiosIbge::class)->rotulo((string) ($this->edicaoEndereco['codigo_municipio_ibge'] ?? ''));
        if (! $rotulo || ! str_contains($rotulo, '/')) {
            return;
        }
        [$cidade, $uf] = explode('/', $rotulo, 2);
        if (($this->edicaoEndereco['municipio'] ?? '') !== $cidade) {
            $this->edicaoEndereco['municipio'] = $cidade;
        }
        if (($this->edicaoEndereco['uf'] ?? '') !== $uf) {
            $this->edicaoEndereco['uf'] = $uf;
        }
    }

    private function tomadorDaLinha($empresa, array $linha): ?Tomador
    {
        $campo = ($this->config['identificacao'] ?? 'documento') === 'codigo_externo' ? 'codigo_externo' : 'documento';
        $coluna = $this->config['coluna_tomador'] ?? null;
        $id = $coluna !== null ? trim((string) ($linha[(int) $coluna] ?? '')) : '';
        if ($campo === 'documento') {
            $id = preg_replace('/[.\/\-\s]/', '', $id);
        }
        return $id !== '' ? Tomador::daEmpresa($empresa)->where($campo, $id)->first() : null;
    }

    public function editarLinha(int $linha): void
    {
        abort_unless(! $this->buscaNfseAtiva(), 422, 'Aguarde a busca de endereços.');
        $r = $this->planilhaOriginal();
        app(ImportacaoPlanilha::class)->aplicarAjustes($r, $this->ajustes);
        abort_unless(isset($r['linhas'][$linha]) && ($this->revisaoCadastral || ! in_array($linha, $this->linhasProtegidas, true)), 404);
        if ($this->revisaoCadastral) {
            $empresa = $this->empresaRevisao();
            abort_unless(count($this->enderecosProcessados) >= count($this->enderecos), 422, 'Conclua o reconhecimento dos endereços.');
            abort_unless($this->tomadorRevisao($empresa, $linha, $r['linhas'][$linha]), 422, 'Tomador não cadastrado ou identidade divergente.');
        }
        $this->resetValidation();
        $this->limparCadastroIa();
        $this->linhaEdicao = $linha;
        $this->opcoesCepEdicao = [];
        $this->edicao = $r['linhas'][$linha];
        $this->descricaoPadraoEdicao = $this->descricaoPadrao($this->edicao);
        $celulaDescricao = filled($this->config['coluna_descricao'] ?? null) ? trim((string) ($this->edicao[(int) $this->config['coluna_descricao']] ?? '')) : '';
        $this->edicaoDescricao = $this->ajustes[$linha][ImportacaoPlanilha::AJUSTE_DESCRICAO]
            ?? ($celulaDescricao !== '' ? $celulaDescricao : $this->descricaoPadraoEdicao);
        $this->edicaoEndereco = array_intersect_key($this->enderecos[$linha] ?? $this->entradaEndereco($r['linhas'][$linha])['campos'], array_flip(EnderecoImportacaoNfse::CAMPOS));
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $tomador = $this->tomadorDaLinha($empresa, $this->edicao);
        if ($tomador) {
            if ($this->revisaoCadastral) {
                $atual = $this->enderecoAtualRevisao($tomador);
                $proposta = $this->edicaoEndereco;
                $mesclado = app(CompletarEnderecoTomadorNfse::class)->mesclarEnderecoPlanilha($atual, $proposta);
                // Em caso de divergência, mantenha a proposta para conferência manual.
                // O serviço de gravação continua impedindo sobrescrever o cadastro.
                $this->edicaoEndereco = $mesclado ?? array_replace(array_fill_keys(EnderecoImportacaoNfse::CAMPOS, ''), $proposta);
                if ($mesclado === null) {
                    $this->addError('endereco.cep', 'O endereço sugerido diverge do cadastro. Confira os dados antes de salvar.');
                }
                return;
            }
            foreach (array_diff(EnderecoImportacaoNfse::CAMPOS, ['municipio']) as $campo) {
                if (blank($this->edicaoEndereco[$campo] ?? null) && filled($tomador->{$campo})) {
                    $this->edicaoEndereco[$campo] = (string) $tomador->{$campo};
                }
            }
            if (blank($this->edicaoEndereco['municipio'] ?? null) && filled($this->edicaoEndereco['codigo_municipio_ibge'] ?? null)) {
                $this->aplicarMunicipioEdicao();
            }
        }
    }

    public function preencherCadastroIa(): void
    {
        abort_unless($this->linhaEdicao !== null && ! $this->buscaNfseAtiva(), 422);
        $empresa = $this->revisaoCadastral ? $this->empresaRevisao() : app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        $dados = $this->interpretarCadastroIa((int) $empresa->empresa_operadora_id);
        if (! $dados) {
            return;
        }
        if ($this->revisaoCadastral) {
            // Revisão de nota existente permite completar somente o endereço do mesmo tomador.
            $r = $this->planilhaOriginal();
            app(ImportacaoPlanilha::class)->aplicarAjustes($r, $this->ajustes);
            abort_unless(isset($r['linhas'][$this->linhaEdicao]), 404);
            $tomador = $this->tomadorRevisao($empresa, $this->linhaEdicao, $r['linhas'][$this->linhaEdicao]);
            abort_unless($tomador, 422, 'A identidade do tomador não confere.');
            if (isset($dados['documento']) && preg_replace('/\D/', '', $tomador->documento) !== $dados['documento']) {
                $this->addError('textoCadastroIa', 'O documento copiado não corresponde ao tomador em revisão.');
                $this->mensagemCadastroIa = '';
                return;
            }
        } else {
            $dados['nome'] = $dados['razao_social'] ?? $dados['nome'] ?? $dados['nome_fantasia'] ?? null;
            $mapeamento = ['coluna_nome' => 'nome', 'coluna_email' => 'email', 'coluna_telefone' => 'telefone'];
            $mapeamento['coluna_tomador'] = ($this->config['identificacao'] ?? 'documento') === 'documento' ? 'documento' : 'codigo_externo';
            foreach ($mapeamento as $coluna => $campo) {
                $indice = $this->config[$coluna] ?? null;
                if (isset($dados[$campo]) && $indice !== null && array_key_exists((int) $indice, $this->edicao)) {
                    $this->edicao[(int) $indice] = $dados[$campo];
                }
            }
        }
        foreach (EnderecoImportacaoNfse::CAMPOS as $campo) {
            if (isset($dados[$campo])) {
                $this->edicaoEndereco[$campo] = $dados[$campo];
            }
        }
        if (! isset($dados['codigo_municipio_ibge']) && (isset($dados['municipio']) || isset($dados['uf']))) {
            $this->edicaoEndereco['codigo_municipio_ibge'] = app(MunicipiosIbge::class)->porNome(
                (string) ($this->edicaoEndereco['municipio'] ?? ''), (string) ($this->edicaoEndereco['uf'] ?? '')
            ) ?? '';
        }
        $this->opcoesCepEdicao = [];
    }

    public function localizarCepEdicao(): void
    {
        abort_unless($this->linhaEdicao !== null, 422);
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $this->resetValidation('endereco.cep');
        $this->opcoesCepEdicao = [];
        $svc = app(EnderecoImportacaoNfse::class);
        $busca = $svc->localizarCeps((int) $empresa->empresa_operadora_id, [$this->linhaEdicao => $this->edicaoEndereco], [$this->linhaEdicao => $this->entradaEndereco($this->edicao)['documento']])[$this->linhaEdicao];
        if ($busca['seguro']) {
            $this->aplicarOpcaoCep($busca['seguro']);
        } else {
            $this->opcoesCepEdicao = $busca['opcoes'];
            if (! $this->opcoesCepEdicao) {
                $this->addError('endereco.cep', $busca['aviso']);
            }
        }
    }

    public function escolherCepEdicao(string $cep): void
    {
        abort_unless($this->linhaEdicao !== null, 422);
        app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $opcao = collect($this->opcoesCepEdicao)->firstWhere('cep', $cep);
        abort_unless($opcao, 422, 'Consulte novamente as opções de CEP.');
        $this->aplicarOpcaoCep($opcao);
    }

    private function aplicarOpcaoCep(array $opcao): void
    {
        $e = app(EnderecoImportacaoNfse::class)->aplicarCepEncontrado($this->edicaoEndereco, $opcao);
        $this->edicaoEndereco = array_intersect_key($e, array_flip(EnderecoImportacaoNfse::CAMPOS));
        $this->opcoesCepEdicao = [];
        $this->resetValidation('endereco.cep');
    }

    public function consultarCepEdicao(): void
    {
        abort_unless($this->linhaEdicao !== null, 422);
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $cep = preg_replace('/[-\s]/', '', (string) ($this->edicaoEndereco['cep'] ?? ''));
        if (! preg_match('/^\d{8}$/D', $cep)) {
            $this->addError('endereco.cep', 'Informe um CEP com oito dígitos.');
            return;
        }
        $svc = app(EnderecoImportacaoNfse::class);
        $entrada = $svc->local('', ['cep' => $cep]);
        $r = $svc->completar((int) $empresa->empresa_operadora_id, [$this->linhaEdicao => ['texto' => '', 'campos' => $entrada]])[$this->linhaEdicao];
        if (blank($r['codigo_municipio_ibge'])) {
            $this->addError('endereco.cep', 'CEP não confirmado. Confira o número ou informe os dados manualmente.');
            return;
        }
        foreach (['cep', 'municipio', 'codigo_municipio_ibge', 'uf', 'logradouro', 'bairro'] as $campo) {
            if (filled($r[$campo])) {
                $this->edicaoEndereco[$campo] = $r[$campo];
            }
        }
        $this->resetValidation('endereco.cep');
    }

    /**
     * Salvar é a confirmação: grava os ajustes da linha, aceita o endereço exibido no editor e completa os
     * campos vazios do endereço do cliente já cadastrado, sem sobrescrever o que existe.
     */
    public function salvarEdicao(): void
    {
        if ($this->revisaoCadastral) {
            $this->salvarEnderecoRevisao();
            return;
        }
        $r = $this->planilhaOriginal();
        $linha = $this->linhaEdicao;
        abort_unless($linha !== null && isset($r['linhas'][$linha]) && ! in_array($linha, $this->linhasProtegidas, true), 404);
        if (array_keys($this->edicao) !== array_keys($r['linhas'][$linha])) {
            $this->addError('edicao', 'As colunas da edição não correspondem à planilha.');
            return;
        }
        $antes = $r;
        app(ImportacaoPlanilha::class)->aplicarAjustes($antes, $this->ajustes);
        $anterior = $this->enderecos[$linha] ?? $this->entradaEndereco($antes['linhas'][$linha])['campos'];
        $campos = EnderecoImportacaoNfse::CAMPOS;
        $this->edicaoEndereco = app(EnderecoImportacaoNfse::class)->resolverMunicipioLocal($this->edicaoEndereco);
        $validos = validator(['endereco' => $this->edicaoEndereco], [
            'endereco' => 'required|array:'.implode(',', $campos),
            'endereco.*' => 'nullable|string|max:255',
            'endereco.cep' => ['nullable', 'regex:/^\d{5}-?\d{3}$/D'],
            'endereco.codigo_municipio_ibge' => 'nullable|regex:/^[1-9]\d{6}$/D',
            'endereco.uf' => 'nullable|in:AC,AL,AP,AM,BA,CE,DF,ES,GO,MA,MT,MS,MG,PA,PB,PR,PE,PI,RJ,RN,RS,RO,RR,SC,SP,SE,TO',
            'endereco.numero' => 'nullable|string|max:30',
            'endereco.complemento' => 'nullable|string|max:156',
            'endereco.bairro' => 'nullable|string|max:60',
        ])->validate()['endereco'];
        $manual = [];
        foreach ($validos as $campo => $valor) {
            $valor = trim((string) $valor);
            if ($campo === 'cep') {
                $valor = str_replace('-', '', $valor);
            }
            if ($valor !== ($anterior[$campo] ?? '')) {
                $manual[$campo] = $valor;
            }
        }
        $descricao = trim($this->edicaoDescricao);
        if (mb_strlen($descricao) > 2000) {
            $this->addError('edicaoDescricao', 'A descrição pode ter no máximo 2.000 caracteres.');
            return;
        }
        // Igual à descrição padrão do serviço, ou em branco, não é ajuste: a nota usa o padrão.
        $descricao = $descricao === $this->descricaoPadraoEdicao ? '' : $descricao;
        $colunaDescricao = filled($this->config['coluna_descricao'] ?? null) ? (int) $this->config['coluna_descricao'] : null;
        if ($colunaDescricao !== null && array_key_exists($colunaDescricao, $this->edicao)) {
            $this->edicao[$colunaDescricao] = $descricao;
        }
        $ajustes = $this->ajustes;
        $ajustes[$linha] = array_map(fn ($v) => $v === null ? '' : $v, $this->edicao);
        if ($colunaDescricao === null && $descricao !== '') {
            $ajustes[$linha][ImportacaoPlanilha::AJUSTE_DESCRICAO] = $descricao;
        }
        $historico = app(ImportacaoPlanilha::class)->aplicarAjustes($r, $ajustes);
        $this->ajustes = array_map(fn ($celulas) => array_map(fn ($c) => $c['ajustado'], $celulas), $historico);
        $this->atualizarGrade($r);
        $entradaAntiga = $this->entradaEndereco($antes['linhas'][$linha]);
        $entradaNova = $this->entradaEndereco($r['linhas'][$linha]);
        // Endereço corrigido no editor ou já reconhecido e exibido: salvar confirma. Se só o texto original do
        // endereço mudou, o sistema o reconhece de novo em vez de aceitar o texto sem separação.
        $confirmar = $manual !== [] || ($entradaAntiga === $entradaNova && isset($this->enderecosProcessados[$linha]));
        if ($entradaAntiga !== $entradaNova || $confirmar) {
            $e = $entradaAntiga !== $entradaNova ? $entradaNova['campos'] : $anterior;
            $e = array_replace($e, $manual);
            $e = app(EnderecoImportacaoNfse::class)->resolverMunicipioLocal($e);
            if ($confirmar) {
                $e['origem'] = 'ajuste manual';
                $e['aviso'] = '';
                $this->enderecosProcessados[$linha] = true;
            } else {
                unset($this->enderecosProcessados[$linha]);
            }
            if (filled($entradaNova['texto']) || array_filter(array_intersect_key($e, array_flip($campos)), fn ($v) => filled($v))) {
                $this->enderecos[$linha] = $e;
            } else {
                unset($this->enderecos[$linha], $this->enderecosProcessados[$linha]);
            }
        }
        $this->invalidarConferencia();
        if (($falha = $this->completarCadastroDaLinha($linha, $r['linhas'][$linha])) !== null) {
            // A linha já foi salva; o editor continua aberto para o usuário corrigir o endereço do cadastro.
            $this->resetValidation();
            $this->addError('endereco.cep', $falha);
            return;
        }
        $this->fecharEdicao();
        $this->resetValidation();
    }

    /**
     * Completa os campos vazios do endereço do cliente já cadastrado com o endereço confirmado na linha.
     * Devolve o motivo quando o cadastro não pôde ser atualizado.
     */
    private function completarCadastroDaLinha(int $numero, array $linha): ?string
    {
        $preparo = app(PreparacaoNfse::class);
        $e = $this->enderecos[$numero] ?? null;
        if (! $preparo->podeConfigurarEmpresa() || ! $e || ($e['origem'] ?? '') !== 'ajuste manual'
            || array_filter(['cep', 'logradouro', 'bairro', 'codigo_municipio_ibge', 'uf'], fn ($c) => blank($e[$c] ?? null))) {
            return null;
        }
        $empresa = $preparo->empresaEmissora($this->empresaId);
        $tomador = $this->tomadorDaLinha($empresa, $linha);
        if (! $tomador || ! $tomador->ativo || ! $tomador->enderecoIncompleto()) {
            return null;
        }
        try {
            $preparo->completarLocalizacaoTomador($empresa->id, $tomador->id, array_intersect_key($e, array_flip(EnderecoImportacaoNfse::CAMPOS)));
        } catch (ValidationException $ex) {
            return 'Os ajustes da linha foram salvos, mas o endereço não foi gravado no cadastro de '.$tomador->nome.': '
                .collect($ex->errors())->flatten()->first();
        }
        session()->flash('nfse_importacao_mensagem', 'Linha salva. O endereço de '.$tomador->nome.' foi completado no cadastro, sem apagar os dados que já existiam.');

        return null;
    }

    public function desfazerLinha(int $linha): void
    {
        abort_unless(! $this->revisaoCadastral && ! $this->buscaNfseAtiva(), 422, 'Operação indisponível durante a revisão cadastral ou busca de endereços.');
        $r = $this->planilhaOriginal();
        abort_unless(isset($r['linhas'][$linha]) && ! in_array($linha, $this->linhasProtegidas, true), 404);
        unset($this->ajustes[$linha], $this->enderecos[$linha], $this->enderecosProcessados[$linha]);
        app(ImportacaoPlanilha::class)->aplicarAjustes($r, $this->ajustes);
        $entrada = $this->entradaEndereco($r['linhas'][$linha]);
        if (filled($entrada['texto']) || array_filter(array_intersect_key($entrada['campos'], array_flip(EnderecoImportacaoNfse::CAMPOS)), fn ($v) => filled($v))) {
            $this->enderecos[$linha] = $entrada['campos'];
        }
        $this->atualizarGrade($r);
        $this->invalidarConferencia();
        $this->fecharEdicao();
        $this->resetValidation();
    }

    public function fecharEdicao(): void
    {
        $this->limparCadastroIa();
        $this->linhaEdicao = null;
        $this->opcoesCepEdicao = [];
        $this->edicao = $this->edicaoEndereco = [];
        $this->edicaoDescricao = $this->descricaoPadraoEdicao = '';
        $this->resetValidation();
    }

    /** Descrição que a nota da linha recebe sem ajuste: o modelo do serviço da linha, preenchido para a competência. */
    private function descricaoPadrao(array $celulas): string
    {
        $coluna = $this->config['coluna_servico'] ?? null;
        $codigo = filled($coluna) ? trim((string) ($celulas[(int) $coluna] ?? '')) : (string) ($this->config['servico_fixo'] ?? '');
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $servico = $codigo !== '' ? Servico::daEmpresa($empresa)->where('ativo', true)->where('codigo', $codigo)->first() : null;

        return DescricaoNfse::renderizar($servico?->descricao ?? '', $this->competencia);
    }

    public function lerCabecalho(): void
    {
        abort_unless(! $this->revisaoCadastral && ! $this->buscaNfseAtiva(), 422, 'Operação indisponível durante a revisão cadastral ou busca de endereços.');
        $this->informarAndamento('Lendo as informações da planilha');
        $this->validate(['arquivo' => 'required|file|max:2048|extensions:csv,xls,xlsx']);
        abort_if($this->layoutId, 422);
        $this->limparLeitura(false);
        $this->resetValidation();
        $this->exibirLeitura(app(ImportacaoPlanilha::class)->ler($this->empresaId, $this->arquivo, $this->configNormalizada()));
    }

    private function invalidarConferencia(): void
    {
        $this->previa = [];
        $this->erroConferencia = '';
    }

    /**
     * Confere a planilha sozinha assim que ela está pronta: endereços reconhecidos, nenhuma linha em edição e
     * nenhuma busca em andamento. Substitui o antigo botão "Conferir dados".
     */
    private function conferirSePronto(): void
    {
        if ($this->previa !== [] || $this->erroConferencia !== '' || ! $this->colunas || $this->revisaoCadastral || $this->linhaEdicao !== null
            || (! $this->arquivo && $this->reprocessamentoId === null) || count($this->enderecosProcessados) < count($this->enderecos)
            || $this->getErrorBag()->has('arquivo') || $this->buscaNfseAtiva()) {
            return;
        }
        if (! $this->layoutId && (! filled($this->config['coluna_tomador'] ?? null) || ! filled($this->config['coluna_valor'] ?? null))) {
            $this->erroConferencia = 'Escolha as colunas do CPF/CNPJ e do valor do serviço para conferir a planilha.';
            return;
        }
        try {
            $this->conferir();
        } catch (ValidationException $e) {
            $this->previa = [];
            $this->erroConferencia = (string) collect($e->errors())->flatten()->first();
        }
    }

    public function conferir(): void
    {
        abort_unless(! $this->revisaoCadastral && ! $this->buscaNfseAtiva(), 422, 'Operação indisponível durante a revisão cadastral ou busca de endereços.');
        $this->informarAndamento('Conferindo clientes, serviços e valores');
        $arquivo = $this->arquivoEmUso();
        abort_unless($this->colunas && $this->linhaEdicao === null, 422, 'Conclua a edição e leia a planilha.');
        if (count($this->enderecosProcessados) < count($this->enderecos)) {
            $this->addError('arquivo', 'Aguarde a conclusão do reconhecimento dos endereços.');
            return;
        }
        $this->previa = [];
        $this->erroConferencia = '';
        $resultado = app(ImportacaoPlanilha::class)->previa($this->empresaId, $arquivo, $this->competencia, $this->layoutId, $this->configNormalizada(), $this->ajustes, $this->enderecos, $this->reprocessamentoId);
        $this->previa = array_intersect_key($resultado, array_flip(['conferencia', 'aptas', 'pendentes', 'total', 'ignoradas', 'novos_tomadores', 'tomadores_existentes', 'tomadores_pendentes', 'total_tomadores', 'ja_geradas']));
        $this->previa['linhas'] = array_map(function ($linha) {
            $visivel = array_intersect_key($linha, array_flip(['linha', 'tomador', 'servico', 'valor', 'valor_formatado', 'descricao', 'erro', 'formulas', 'erro_tomador', 'situacao_tomador']));
            foreach (['tomador', 'servico', 'valor', 'descricao'] as $campo) {
                $visivel[$campo] = \Illuminate\Support\Str::limit($visivel[$campo], $campo === 'descricao' ? 4000 : 300);
            }
            $visivel['ajustada'] = ! empty($linha['ajustes']) || ($linha['endereco_revisao']['origem'] ?? '') === 'ajuste manual';
            $visivel['cadastro_efetivo'] = $linha['cadastro_efetivo'];
            $visivel['novo_tomador'] = $linha['novo_tomador'] !== null && ! $linha['erro_tomador'];
            $visivel['endereco_integral'] = \Illuminate\Support\Str::limit($linha['cadastro']['endereco_integral'] ?? '', 500);
            return $visivel;
        }, $resultado['linhas']);
    }

    public function importar(): void
    {
        abort_unless(! $this->revisaoCadastral && ! $this->buscaNfseAtiva(), 422, 'Operação indisponível durante a revisão cadastral ou busca de endereços.');
        $this->informarAndamento('Salvando a planilha e gerando as notas pendentes');
        abort_unless((int) session('empresa_selecionada_id', $this->empresaId) === $this->empresaId, 403);
        $arquivo = $this->arquivoEmUso();
        if ($this->linhaEdicao !== null || ! isset($this->previa['conferencia'])) {
            $this->addError('arquivo', 'Faça a pré-conferência primeiro.');
            return;
        }
        $novos = $this->previa['novos_tomadores'];
        $svc = app(ImportacaoPlanilha::class);
        $reprocessando = $this->reprocessamentoId !== null;
        $aptas = $this->previa['aptas'];
        $registro = $reprocessando
            ? $svc->reprocessar($this->empresaId, $this->reprocessamentoId, $this->competencia, $this->previa['conferencia'], $this->ajustes, $this->enderecos)
            : $svc->importar($this->empresaId, $arquivo, $this->competencia, $this->layoutId, $this->configNormalizada(), trim($this->nomeLayout) ?: 'Planilha de serviços', $this->previa['conferencia'], $this->ajustes, $this->enderecos);
        $this->reset('arquivo', 'nomeLayout', 'reprocessamentoId', 'linhasProtegidas');
        $this->limparLeitura();
        $this->uploadVersao++;
        $this->layoutId = $registro->layout_id;
        $this->historicoId = null;
        // Depois de gerar as notas, o próximo passo é emiti-las: o modal de emissão já abre com o resumo.
        if ($aptas > 0 && app(PreparacaoNfse::class)->podeEmitir()) {
            $this->abrirEmissao($registro->id);
        }
        session()->flash('nfse_importacao_mensagem', $reprocessando ? "Reprocessamento concluído: {$aptas} novos rascunhos, {$registro->quantidade_pendente} pendências restantes. Notas anteriores preservadas. Nenhuma nota transmitida." : "{$novos} novos tomadores cadastrados. {$registro->quantidade_gerada} rascunhos gerados. Nenhuma nota transmitida.");
    }

    public function excluirImportacao(int $id): void
    {
        $svc = app(ImportacaoPlanilha::class);
        abort_unless($svc->podeExcluirImportacao(), 403);
        abort_unless((int) session('empresa_selecionada_id', $this->empresaId) === $this->empresaId, 403);
        abort_unless(! $this->buscaNfseAtiva() && $this->reprocessamentoId === null && ! $this->arquivo, 422, 'Encerre a importação ou revisão em andamento antes de excluir.');

        $this->resetValidation('arquivo');
        $quantidade = $svc->excluir($this->empresaId, $id);
        if ($this->historicoId === $id) {
            $this->historicoId = null;
        }
        session()->flash('nfse_importacao_mensagem', "Importação excluída com {$quantidade} nota(s). Os cadastros de tomadores foram preservados.");
    }

    public function abrirHistorico(int $id): void
    {
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $this->historicoId = Importacao::daEmpresa($empresa)->findOrFail($id)->id;
    }

    public function abrirEmissao(int $id): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeEmitir() && $this->acompanhamento === [], 403);
        abort_unless((int) session('empresa_selecionada_id', $this->empresaId) === $this->empresaId, 403);
        $this->resetValidation('emissao');
        $this->historicoId = null;
        $this->emissao = app(EmissaoImportacaoNfse::class)->preparar($this->empresaId, $id);
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        if ($this->emissao['itens'] !== [] && Lote::daEmpresa($empresa)->where('status', 'emitindo')->exists()) {
            $this->addError('emissao', 'Já existe uma emissão em andamento nesta empresa. Aguarde a conclusão para emitir estas notas.');
        }
    }

    public function confirmarEmissao(): void
    {
        abort_unless(($this->emissao['itens'] ?? []) !== [] && $this->acompanhamento === [], 422);
        abort_unless((int) session('empresa_selecionada_id', $this->empresaId) === $this->empresaId, 403);
        $this->resetValidation('emissao');
        try {
            app(EmissaoImportacaoNfse::class)->emitir($this->empresaId, $this->emissao['importacao_id'], $this->emissao['itens']);
        } catch (ValidationException $e) {
            $this->addError('emissao', (string) collect($e->errors())->flatten()->first());
            return;
        }
        $this->acompanhamento = array_column($this->emissao['itens'], 'nota_id');
    }

    public function fecharEmissao(): void
    {
        $this->emissao = $this->acompanhamento = [];
        $this->resetValidation('emissao');
    }

    public function fecharHistorico(): void
    {
        $this->historicoId = null;
    }

    private function enderecoAtualRevisao(Tomador $tomador): array
    {
        $atual = array_map(fn ($v) => (string) $v, $tomador->only([...Tomador::CAMPOS_ENDERECO, 'complemento']));
        $rotulo = app(MunicipiosIbge::class)->rotulo((string) $tomador->codigo_municipio_ibge);
        return $atual + ['municipio' => $rotulo ? explode('/', $rotulo, 2)[0] : ''];
    }

    private function tomadorRevisao($empresa, int $numero, array $linha): ?Tomador
    {
        $tomador = $this->tomadorDaLinha($empresa, $linha);
        if (! $tomador || ! $tomador->ativo) return null;
        $ids = Nota::daEmpresa($empresa)->where('importacao_id', $this->reprocessamentoId)->where('linha_importacao', $numero)->pluck('tomador_id')->unique();
        if ($ids->isNotEmpty() && ($ids->count() !== 1 || (int) $ids->first() !== (int) $tomador->id)) return null;
        if ($ids->isEmpty() && in_array($numero, $this->linhasProtegidas, true) && ($this->config['identificacao'] ?? 'documento') !== 'documento') return null;
        return $tomador;
    }

    private function empresaRevisao()
    {
        $preparo = app(PreparacaoNfse::class);
        abort_unless($preparo->podeConfigurarEmpresa() && (int) session('empresa_selecionada_id', $this->empresaId) === $this->empresaId, 403);
        abort_unless($this->revisaoCadastral && $this->reprocessamentoId !== null && ! $this->buscaNfseAtiva(), 422, 'Abra a revisão cadastral e aguarde a busca.');
        return $preparo->empresaEmissora($this->empresaId);
    }

    public function salvarEnderecoRevisao(): void
    {
        $empresa = $this->empresaRevisao();
        $r = $this->planilhaOriginal();
        app(ImportacaoPlanilha::class)->aplicarAjustes($r, $this->ajustes);
        $numero = $this->linhaEdicao;
        abort_unless($numero !== null && isset($r['linhas'][$numero]), 404);
        $tomador = $this->tomadorRevisao($empresa, $numero, $r['linhas'][$numero]);
        abort_unless($tomador, 422, 'A identidade do tomador não confere com a planilha e a nota.');
        $this->resetValidation();
        $this->edicaoEndereco = app(EnderecoImportacaoNfse::class)->resolverMunicipioLocal($this->edicaoEndereco);
        try {
            app(PreparacaoNfse::class)->completarLocalizacaoTomador($empresa->id, $tomador->id, $this->edicaoEndereco, true);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->validator->errors());
            return;
        }
        $this->fecharEdicao();
        $this->resetValidation();
        session()->flash('nfse_importacao_mensagem', 'Endereço do tomador salvo. Nenhuma nota foi gerada ou alterada.');
    }

    public function salvarEnderecosRevisao(): void
    {
        $empresa = $this->empresaRevisao();
        abort_unless($this->linhaEdicao === null && count($this->enderecosProcessados) >= count($this->enderecos), 422, 'Conclua a edição e o reconhecimento dos endereços.');
        $r = $this->planilhaOriginal();
        app(ImportacaoPlanilha::class)->aplicarAjustes($r, $this->ajustes);
        $grade = $this->gradeFiscal($empresa, Servico::daEmpresa($empresa)->where('ativo', true)->get());
        $propostas = $conflitos = [];
        foreach ($grade as $numero => $linha) {
            $id = $linha['tomador_id'];
            if (! $id) continue;
            if ($linha['situacao_endereco'] === 'divergente' || $linha['identidade_divergente']) {
                $conflitos[$id] = true;
                continue;
            }
            if (! $linha['apto_salvar_endereco']) continue;
            $tomador = $this->tomadorRevisao($empresa, (int) $numero, $r['linhas'][$numero]);
            if (! $tomador || (int) $tomador->id !== (int) $id) {
                $conflitos[$id] = true;
                continue;
            }
            $proposta = $linha['proposta_endereco'];
            if (isset($propostas[$id]) && $propostas[$id] !== $proposta) $conflitos[$id] = true;
            $propostas[$id] = $proposta;
        }
        $salvos = 0;
        $pendentes = count(array_diff_key($conflitos, $propostas));
        foreach ($propostas as $id => $endereco) {
            if (isset($conflitos[$id])) { $pendentes++; continue; }
            try {
                app(PreparacaoNfse::class)->completarLocalizacaoTomador($empresa->id, (int) $id, $endereco, true);
                $salvos++;
            } catch (ValidationException) {
                $pendentes++;
            }
        }
        $this->resetValidation();
        session()->flash('nfse_importacao_mensagem', "{$salvos} endereço(s) salvo(s); {$pendentes} proposta(s) exigem revisão individual. Nenhuma nota foi gerada ou alterada.");
    }

    private function gradeFiscal($empresa, $servicos): array
    {
        $grade = [];
        $identificacao = $this->config['identificacao'] ?? 'documento';
        $identificacao = $identificacao === 'codigo_externo' ? 'codigo_externo' : 'documento';
        $valor = fn ($linha, $campo) => filled($this->config[$campo] ?? null) ? ($linha[(int) $this->config[$campo]] ?? '') : '';
        $ids = [];
        foreach ($this->amostra as $numero => $linha) {
            $id = $valor($linha, 'coluna_tomador');
            $ids[$numero] = $identificacao === 'documento' ? preg_replace('/[.\/\-\s]/', '', $id) : $id;
        }
        $tomadores = Tomador::daEmpresa($empresa)->whereIn($identificacao, array_filter($ids))->get()->keyBy($identificacao);
        $vinculos = $this->revisaoCadastral
            ? Nota::daEmpresa($empresa)->where('importacao_id', $this->reprocessamentoId)->whereNotNull('linha_importacao')->get(['linha_importacao', 'tomador_id'])->groupBy('linha_importacao')
            : collect();
        $servicos = $servicos->keyBy('codigo');
        // Endereço exigido ou não pela tributação do serviço na competência (uma avaliação por serviço).
        $regraEndereco = app(ExigenciaEnderecoTomadorNfse::class);
        $mes = substr($this->competencia, 0, 7);
        $dataCompetencia = preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $mes) ? $mes.'-01' : now()->toDateString();
        $exigencias = [];
        foreach ($this->amostra as $numero => $linha) {
            $tomador = $tomadores->get($ids[$numero]);
            $codigo = $valor($linha, 'coluna_servico') ?: ($this->config['servico_fixo'] ?? '');
            $servico = $servicos->get($codigo);
            $endereco = $this->enderecos[$numero] ?? [];
            $cadastro = [];
            foreach (ImportacaoPlanilha::CAMPOS_OPCIONAIS as $campo => $atributo) {
                $cadastro[$atributo] = $valor($linha, $campo);
            }
            $cadastro = array_replace($cadastro, $endereco);
            if ($tomador) {
                $efetivo = $tomador->only(['nome', 'email', 'telefone', ...array_diff(EnderecoImportacaoNfse::CAMPOS, ['municipio'])]);
                // Município por extenso só pode aproveitar a consulta se o IBGE coincidir.
                $rotulo = app(MunicipiosIbge::class)->rotulo((string) $tomador->codigo_municipio_ibge);
                $efetivo['municipio'] = $rotulo ? explode('/', $rotulo, 2)[0] : '';
                $cadastro = array_replace($cadastro, $efetivo);
            }
            $valorOriginal = $valor($linha, 'coluna_valor');
            $colunaValor = $this->config['coluna_valor'] ?? null;
            $formato = isset($this->celulasNumericas[$numero][$colunaValor]) ? 'decimal' : ($this->config['formato_valor'] ?? 'br');
            $decimal = ImportacaoPlanilha::normalizarValor($valorOriginal, $formato);
            $descricao = $this->ajustes[$numero][ImportacaoPlanilha::AJUSTE_DESCRICAO] ?? $valor($linha, 'coluna_descricao');
            $exigencia = $servico
                ? ($exigencias[$servico->id] ??= $regraEndereco->doServico($empresa, (int) $servico->id, $dataCompetencia))
                : ['exigencia' => ExigenciaEnderecoTomadorNfse::INDETERMINADO, 'motivos' => ['servico_nao_identificado']];
            $enderecoIncompleto = ExigenciaEnderecoTomadorNfse::faltantes($cadastro) !== [];
            $grade[$numero] = $cadastro + [
                'endereco_exigido' => ExigenciaEnderecoTomadorNfse::exige($exigencia),
                'aviso_endereco' => $enderecoIncompleto ? ExigenciaEnderecoTomadorNfse::avisoNota($exigencia) : '',
                'documento' => $tomador?->documento ?? $valor($linha, 'coluna_tomador'),
                'existente' => $tomador !== null, 'ativo' => $tomador?->ativo, 'tomador_id' => $tomador?->id,
                'servico' => $servico?->nome ?? $codigo,
                'descricao' => $descricao === '' ? DescricaoNfse::renderizar($servico?->descricao ?? '', $this->competencia) : $descricao,
                'valor' => $valorOriginal,
                'valor_formatado' => $decimal === null ? null : ImportacaoPlanilha::formatarValorBr($decimal),
            ];
            if ($this->revisaoCadastral) {
                $vinculo = $vinculos->get($numero);
                $protegida = in_array((int) $numero, $this->linhasProtegidas, true);
                $divergente = ($vinculo && ($vinculo->pluck('tomador_id')->unique()->count() !== 1 || (int) $vinculo->first()->tomador_id !== (int) $tomador?->id))
                    || (! $vinculo && $protegida && $identificacao !== 'documento');
                $atual = $tomador ? $this->enderecoAtualRevisao($tomador) : [];
                $fonte = array_map(fn ($v) => (string) $v, array_intersect_key($endereco, array_flip(EnderecoImportacaoNfse::CAMPOS)));
                $proposta = $tomador ? app(CompletarEnderecoTomadorNfse::class)->mesclarEnderecoPlanilha($atual, $fonte) : null;
                $incompleto = ! $tomador || $tomador->enderecoIncompleto();
                $acrescimo = $proposta !== null && array_filter($proposta, fn ($v, $c) => $c !== 'municipio' && filled($v) && blank($atual[$c] ?? null), ARRAY_FILTER_USE_BOTH);
                $grade[$numero] += ['nota_gerada' => $protegida, 'identidade_divergente' => (bool) $divergente,
                    'situacao_endereco' => ! $tomador ? 'sem_cadastro' : (($divergente || $proposta === null) ? 'divergente' : ($incompleto ? 'incompleto' : 'completo')),
                    'endereco_atual' => $atual, 'endereco_original' => $this->enderecosOriginais[$numero] ?? '',
                    'proposta_endereco' => $proposta ?? [], 'apto_salvar_endereco' => $tomador && $tomador->ativo && ! $divergente && $acrescimo
                        && blank($endereco['aviso'] ?? null) && ! array_filter(Tomador::CAMPOS_ENDERECO, fn ($c) => blank($proposta[$c] ?? null))];
            }
        }
        return $grade;
    }

    private function buscaNfseAtiva(): bool
    {
        return $this->buscaEnderecosNfse !== [] && ! ($this->progressoEnderecos['finalizado'] ?? false);
    }

    private function assinaturaBuscaNfse(): string
    {
        return hash('sha256', serialize([$this->uploadVersao, $this->reprocessamentoId, $this->competencia, $this->config, $this->amostra]));
    }

    private function candidatosEnderecosNfse(array $grade): array
    {
        $candidatos = [];
        foreach ($grade as $numero => $linha) {
            if ($this->revisaoCadastral && (! $linha['existente'] || $linha['identidade_divergente'])) continue;
            if (! array_filter(Tomador::CAMPOS_ENDERECO, fn ($c) => blank($linha[$c] ?? null))) continue;
            if ($linha['existente'] && ! $linha['ativo']) continue;
            if (! $linha['existente'] && ($this->config['identificacao'] ?? 'documento') !== 'documento') continue;
            $documento = preg_replace('/[.\/\-\s]/', '', (string) $linha['documento']);
            if (validator(['doc' => $documento], ['doc' => ['required', new CnpjOuCpfValido]])->fails()) continue;
            $chave = $linha['tomador_id'] ? 'id:'.$linha['tomador_id'] : 'doc:'.$documento;
            if (! isset($candidatos[$chave])) {
                $candidatos[$chave] = ['id' => $linha['tomador_id'] ? (int) $linha['tomador_id'] : - (int) $numero,
                    'existente' => $linha['existente'], 'documento' => $documento, 'nome' => (string) ($linha['nome'] ?? ''),
                    'campos' => array_map(fn ($v) => (string) $v, array_intersect_key($linha, array_flip(EnderecoImportacaoNfse::CAMPOS))),
                    'linhas' => []];
            }
            $candidatos[$chave]['linhas'][] = (int) $numero;
        }
        return array_values($candidatos);
    }

    public function buscarEnderecosNfse(): void
    {
        $preparo = app(PreparacaoNfse::class);
        abort_unless($preparo->podeConfigurarEmpresa() && (int) session('empresa_selecionada_id', $this->empresaId) === $this->empresaId, 403);
        abort_unless($this->colunas && $this->linhaEdicao === null && ! $this->buscaNfseAtiva()
            && count($this->enderecosProcessados) >= count($this->enderecos), 422, 'Conclua a leitura e a edição da planilha.');
        $this->iniciarBuscaEnderecosNfse(true);
    }

    /**
     * Fila de processamento capaz de executar a busca: há fila assíncrona e, no desenvolvimento, um worker ouvindo
     * as automações. Sem ela, a busca ficaria parada na fila e a conferência da planilha esperaria sem terminar.
     */
    private function filaProcessamentoDisponivel(): bool
    {
        $fila = app(FilaAutomacoesStatus::class);

        return (string) config('queue.default') !== 'sync'
            && (! $fila->ambienteDesenvolvimento() || $fila->workerCobreFila('automacoes'));
    }

    /**
     * Assim que os endereços da planilha foram lidos, procura sozinha, uma vez por leitura, o endereço dos clientes
     * incompletos em notas emitidas para eles. O andamento aparece no modal da busca.
     */
    private function buscarEnderecosSePronto(): void
    {
        if ($this->buscaNfseAutomatica || $this->buscaEnderecosNfse !== [] || $this->revisaoCadastral || ! $this->colunas
            || $this->linhaEdicao !== null || (! $this->arquivo && $this->reprocessamentoId === null)
            || count($this->enderecosProcessados) < count($this->enderecos) || $this->getErrorBag()->has('arquivo')) {
            return;
        }
        $preparo = app(PreparacaoNfse::class);
        if (! $preparo->podeConfigurarEmpresa() || (int) session('empresa_selecionada_id', $this->empresaId) !== $this->empresaId
            || ! $this->filaProcessamentoDisponivel()) {
            return;
        }
        $this->buscaNfseAutomatica = true;
        try {
            $this->iniciarBuscaEnderecosNfse(false);
        } catch (ValidationException) {
            // A planilha não pôde ser relida: a conferência mostra o motivo e o botão manual continua disponível.
        }
    }

    private function iniciarBuscaEnderecosNfse(bool $avisarSemCandidatos): void
    {
        $preparo = app(PreparacaoNfse::class);
        $this->planilhaOriginal();
        $empresa = $preparo->empresaEmissora($this->empresaId);
        $candidatos = $this->candidatosEnderecosNfse($this->gradeFiscal($empresa, Servico::daEmpresa($empresa)->where('ativo', true)->get()));
        if ($candidatos === []) {
            if ($avisarSemCandidatos) {
                session()->flash('nfse_importacao_mensagem', 'Nenhum cliente válido com endereço incompleto na planilha.');
            }
            return;
        }
        $chave = 'nfse:planilha:enderecos:'.$empresa->empresa_operadora_id.':'.$empresa->id.':'.auth()->id().':'.$this->getId();
        Cache::lock($chave.':lock', 30)->block(3, function () use ($empresa, $chave, $candidatos) {
            $anterior = Cache::get($chave);
            $batch = $anterior ? Bus::findBatch($anterior) : null;
            if ($batch && ! $batch->finished() && ! $batch->cancelled() && $batch->pendingJobs > $batch->failedJobs) {
                $this->addError('arquivo', 'Já existe uma busca de endereços em andamento nesta planilha.');
                return;
            }
            $jobs = array_map(fn ($c) => $c['existente']
                ? new CompletarEnderecoTomadorJob((int) $empresa->empresa_operadora_id, (int) $empresa->id, (int) auth()->id(), $c['id'])
                : new CompletarEnderecoTomadorJob((int) $empresa->empresa_operadora_id, (int) $empresa->id, (int) auth()->id(), $c['id'], $c['documento'], $c['nome'], $c['campos']), $candidatos);
            $batch = Bus::batch($jobs)->name('Completar endereços NFS-e da planilha')->allowFailures()->onConnection('database')->onQueue('automacoes')->dispatch();
            Cache::put($chave, $batch->id, now()->addDays(2));
            $this->buscaEnderecosNfse = ['batch' => $batch->id, 'candidatos' => $candidatos,
                'assinatura' => $this->assinaturaBuscaNfse(), 'reconferir' => isset($this->previa['conferencia'])];
            $this->invalidarConferencia();
            $this->progressoEnderecos = [];
            $this->modalEnderecosAberto = true;
            $this->atualizarProgressoEnderecos();
        });
    }

    public function fecharModalEnderecos(): void
    {
        $this->modalEnderecosAberto = false;
    }

    public function abrirModalEnderecos(): void
    {
        $this->atualizarProgressoEnderecos();
        $this->modalEnderecosAberto = $this->progressoEnderecos !== [];
    }

    public function atualizarProgressoEnderecos(): void
    {
        if ($this->buscaEnderecosNfse === [] || ($this->progressoEnderecos['finalizado'] ?? false)) return;
        $preparo = app(PreparacaoNfse::class);
        abort_unless($preparo->podeConfigurarEmpresa() && (int) session('empresa_selecionada_id', $this->empresaId) === $this->empresaId, 403);
        $empresa = $preparo->empresaEmissora($this->empresaId);
        $dados = $this->buscaEnderecosNfse;
        $batch = Bus::findBatch($dados['batch']);
        $finalizado = ! $batch || $batch->finished() || $batch->cancelled() || $batch->pendingJobs <= $batch->failedJobs;
        $mesmaPlanilha = hash_equals($dados['assinatura'], $this->assinaturaBuscaNfse());
        $grade = $finalizado && $mesmaPlanilha ? $this->gradeFiscal($empresa, Servico::daEmpresa($empresa)->where('ativo', true)->get()) : [];
        $service = app(CompletarEnderecoTomadorNfse::class);
        $contagem = $etapas = [];
        $chaves = array_map(fn ($c) => CompletarEnderecoTomadorJob::chave($dados['batch'], $c['id']), $dados['candidatos']);
        $resultados = Cache::many($chaves);
        $eventos = $finalizado ? [] : Cache::many(array_map(fn ($chave) => $chave.':etapa', $chaves));
        foreach ($dados['candidatos'] as $c) {
            $chave = CompletarEnderecoTomadorJob::chave($dados['batch'], $c['id']);
            $resultado = $resultados[$chave] ?? null;
            $status = is_array($resultado) ? ($resultado['status'] ?? null) : $resultado;
            if ($finalizado && ! $c['existente'] && is_array($resultado) && isset($resultado['endereco'])) {
                $status = $mesmaPlanilha ? $status : 'divergencia';
                foreach ($mesmaPlanilha ? $c['linhas'] : [] as $numero) {
                    $linha = $grade[$numero] ?? null;
                    if (! $linha || $linha['existente'] || preg_replace('/[.\/\-\s]/', '', (string) $linha['documento']) !== $c['documento']) {
                        $status = 'divergencia';
                        continue;
                    }
                    $atual = array_map(fn ($v) => (string) $v, array_intersect_key($linha, array_flip(EnderecoImportacaoNfse::CAMPOS)));
                    $mesclado = $service->mesclarEnderecoPlanilha($atual, $resultado['endereco']);
                    if ($mesclado === null) {
                        $status = 'divergencia';
                        continue;
                    }
                    $incompleto = (bool) array_filter(Tomador::CAMPOS_ENDERECO, fn ($campo) => blank($mesclado[$campo] ?? null));
                    if ($status !== 'divergencia' && $incompleto) $status = 'parcial';
                    $this->enderecos[$numero] = $mesclado + ['origem' => 'NFS-e', 'aviso' => $incompleto ? ($this->enderecos[$numero]['aviso'] ?? '') : ''];
                    $this->enderecosProcessados[$numero] = true;
                }
            }
            if (is_string($status)) {
                $contagem[$status] = ($contagem[$status] ?? 0) + 1;
            } elseif (is_array($evento = $eventos[$chave.':etapa'] ?? null)) {
                $etapas[] = $evento + ['nome' => $c['nome'] ?: 'Tomador'];
            }
        }
        usort($etapas, fn ($a, $b) => $b['at'] <=> $a['at']);
        $total = count($dados['candidatos']);
        $this->progressoEnderecos = ['total' => $total, 'processados' => $batch ? min($total, $batch->processedJobs() + $batch->failedJobs) : array_sum($contagem),
            'finalizado' => $finalizado, 'contagem' => $contagem, 'falhas' => $batch?->failedJobs ?? 0,
            'ativos' => count($etapas), 'etapas' => array_slice($etapas, 0, 10), 'cancelado' => ! $batch || $batch->cancelled()];
        if ($finalizado && $mesmaPlanilha) {
            $this->invalidarConferencia();
        }
    }

    public function render()
    {
        $this->buscarEnderecosSePronto();
        $this->conferirSePronto();
        $empresa = app(PreparacaoNfse::class)->empresaEmissora($this->empresaId);
        $layouts = LayoutImportacao::daEmpresa($empresa)->orderBy('nome')->orderByDesc('versao')->get();
        $servicos = Servico::daEmpresa($empresa)->where('ativo', true)->orderBy('nome')->get();
        $historico = Importacao::daEmpresa($empresa)->latest('id')->limit(20)->get();
        $detalhe = $this->historicoId ? Importacao::daEmpresa($empresa)->findOrFail($this->historicoId) : null;
        $emissaoImportacao = app(EmissaoImportacaoNfse::class);
        $resumos = $emissaoImportacao->resumos($empresa, $historico);
        $linhasDetalhe = $detalhe ? $emissaoImportacao->linhas($empresa->id, $detalhe->id) : [];
        $andamento = $this->acompanhamento !== [] ? $emissaoImportacao->situacaoNotas($empresa->id, (int) $this->emissao['importacao_id'], $this->acompanhamento) : [];
        $podeEmitir = app(PreparacaoNfse::class)->podeEmitir();
        $gradeFiscal = $this->gradeFiscal($empresa, $servicos);
        $ia = ['claude' => false, 'gemini' => false, 'groq' => false];
        if ($this->enderecos) {
            try {
                $ia = app(\App\Services\Documentos\CredenciaisIaDocumentoService::class)->status((int) $empresa->empresa_operadora_id);
            } catch (\Throwable) {
                // A consulta local não depende de credenciais de IA.
            }
        }
        $quantidadeBuscaNfse = count($this->candidatosEnderecosNfse($gradeFiscal));
        $buscaNfseAtiva = $this->buscaNfseAtiva();
        // A busca roda sozinha; o botão manual fica para a revisão cadastral ou quando a fila de processamento está parada.
        $buscaNfseManual = $quantidadeBuscaNfse > 0 && ! $this->buscaNfseAutomatica
            && ($this->revisaoCadastral || ! $this->filaProcessamentoDisponivel());
        $gradeVisivel = $gradeFiscal;
        $quantidadeEnderecosAptos = 0;
        if ($this->revisaoCadastral) {
            $quantidadeEnderecosAptos = count(array_unique(array_column(array_filter($gradeFiscal, fn ($l) => $l['apto_salvar_endereco']), 'tomador_id')));
            $gradeVisivel = array_filter($gradeFiscal, fn ($l) => match ($this->filtroRevisao) {
                'incompletos' => $l['situacao_endereco'] !== 'completo',
                'divergentes' => $l['situacao_endereco'] === 'divergente',
                'pendencias' => ! $l['nota_gerada'],
                default => true,
            });
        }
        return view('livewire.nfse.importar-planilha', compact('empresa', 'layouts', 'servicos', 'historico', 'detalhe', 'gradeFiscal', 'gradeVisivel', 'ia', 'quantidadeBuscaNfse', 'buscaNfseAtiva', 'buscaNfseManual', 'quantidadeEnderecosAptos', 'resumos', 'linhasDetalhe', 'andamento', 'podeEmitir'));
    }
}
