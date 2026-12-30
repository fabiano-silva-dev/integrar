<?php

use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

// Redirecionar '/' para home
Route::get('/', function () {
    return redirect()->route('home');
});

// Rotas protegidas por autenticação
Route::middleware(['auth'])->group(function () {
    Route::view('/nfse/inicio', 'nfse.inicio')->name('nfse.inicio');
    Route::post('/nfse/inicio/servicos/revisar-depois', function (\Illuminate\Http\Request $request) {
        $dados = $request->validate(['mes' => 'required|date_format:Y-m', 'assinatura' => 'required|string|size:64']);
        $empresa = (int) session('empresa_selecionada_id');
        abort_unless($empresa > 0, 403);
        app(\App\Services\Nfse\ChecklistPreparacaoNfse::class)->dispensarServicos($empresa, $dados['mes'].'-01', $dados['assinatura']);

        return redirect()->route('nfse.inicio', ['mes' => $dados['mes']])
            ->with('nfse_inicio_mensagem', 'Pendências dos serviços deixadas para depois. Elas continuam em Preparação e voltam aqui se surgir algo novo.');
    })->name('nfse.inicio.servicos.revisar-depois');
    Route::get('/nfse/selecionar-empresa/{empresa}', function (int $empresa) {
        $emissora = app(\App\Services\Nfse\PreparacaoNfse::class)->empresaEmissora($empresa);
        session(['empresa_selecionada_id' => $emissora->id]);

        return new \Illuminate\Http\RedirectResponse(route('nfse.inicio'));
    })->whereNumber('empresa')->name('nfse.selecionar-empresa');
    Route::get('/nfse/empresas', App\Livewire\GerenciadorEmpresas::class)->name('nfse.empresas');
    Route::get('/nfse', App\Livewire\Nfse\CentralEmissao::class)->name('nfse.central');
    Route::get('/nfse/acervo/{empresa}/{documento}/xml', App\Http\Controllers\Nfse\XmlAcervoController::class)
        ->whereNumber(['empresa', 'documento'])->middleware('throttle:10,1')->name('nfse.acervo.xml');
    Route::get('/nfse/exportacoes/{exportacao}/download', App\Http\Controllers\Nfse\DownloadExportacaoController::class)
        ->whereNumber('exportacao')->name('nfse.exportacoes.download');
    Route::get('/nfse/notas/{empresa}/{nota}/danfse', App\Http\Controllers\Nfse\DanfseVisualizacaoController::class)
        ->whereNumber(['empresa', 'nota'])->middleware('throttle:10,1')->name('nfse.notas.danfse');
    Route::get('/nfse/notas/{empresa}/{nota}/xml', App\Http\Controllers\Nfse\XmlNotaController::class)
        ->whereNumber(['empresa', 'nota'])->middleware('throttle:10,1')->name('nfse.notas.xml');
    Route::get('/nfse/andamento/{empresa}/{token}', function (int $empresa, string $token) {
        return response()->json(\App\Services\Nfse\AndamentoNfse::consultar($empresa, $token))->header('Cache-Control', 'no-store');
    })->whereNumber('empresa')->where('token', '[A-Za-z0-9_-]{8,80}')->name('nfse.andamento');
    Route::get('/nfse/diagnostico/{empresa}/{nota}/{atividade}', function (int $empresa, int $nota, int $atividade) {
        return \App\Services\Nfse\DiagnosticoEmissaoNfse::abrirCaptura($empresa,$nota,$atividade);
    })->whereNumber(['empresa','nota','atividade'])->name('nfse.diagnostico.captura');
    Route::get('/nfse/visao-geral', App\Livewire\Nfse\Painel::class)->name('nfse.painel');
    Route::get('/nfse/acessos', App\Livewire\Nfse\Acessos::class)->name('nfse.acessos');
    Route::get('/nfse/simulacoes', App\Livewire\Nfse\Simulacoes::class)->name('nfse.simulacoes');
    Route::get('/nfse/homologacao', App\Livewire\Nfse\Homologacao::class)->name('nfse.homologacao');
    Route::get('/nfse/fila-homologacao', App\Livewire\Nfse\FilaHomologacao::class)->name('nfse.fila-homologacao');
    Route::get('/nfse/usuarios', function () {
        abort_unless(auth()->user()?->podeAdministrarUsuarios(), 403);

        return new \Illuminate\Http\RedirectResponse(route('usuarios'));
    })->name('nfse.usuarios');
    Route::get('/nfse/historico', App\Livewire\Nfse\Historico::class)->name('nfse.historico');
    Route::get('/nfse/fila-processamento', App\Livewire\Nfse\FilaProcessamento::class)->name('nfse.fila-processamento');
    Route::get('/nfse/gerenciamento-perfis', App\Livewire\Nfse\GestaoPerfis::class)->name('nfse.gestao-perfis');
    Route::get('/nfse/perfis-tributarios', App\Livewire\Nfse\PerfisTributarios::class)->name('nfse.perfis-tributarios');
    Route::get('/nfse/preparacao', App\Livewire\Nfse\OnboardingFiscal::class)->name('nfse.preparacao');
    Route::get('/nfse/emissor-virtual', App\Livewire\Nfse\EmissorVirtual::class)->name('nfse.emissor-virtual');
    Route::get('/nfse/emissor-virtual/conversas', App\Livewire\Nfse\EmissorVirtualConversas::class)->name('nfse.emissor-virtual.conversas');
    Route::get('/nfse/emissor-virtual/configuracao', App\Livewire\Nfse\EmissorVirtualConfiguracao::class)->name('nfse.emissor-virtual.configuracao');
    Route::get('/configuracoes/emissor-virtual', App\Livewire\Nfse\EmissorVirtualEscritorio::class)->middleware(\App\Http\Middleware\ExigirAcessoIntegralEmpresas::class)->name('configuracoes.emissor-virtual');
    Route::get('/configuracoes/nfse', App\Livewire\Nfse\OpcoesHomologacao::class)->middleware(\App\Http\Middleware\ExigirAcessoIntegralEmpresas::class)->name('configuracoes.nfse');
    Route::get('/nfse/homologacao/{empresa}/dps/{dps}', [App\Http\Controllers\Nfse\ArtefatoHomologacaoController::class, 'dps'])
        ->whereNumber(['empresa', 'dps'])->name('nfse.homologacao.dps');
    Route::get('/nfse/homologacao/{empresa}/retorno/{transmissao}/{formato}', [App\Http\Controllers\Nfse\ArtefatoHomologacaoController::class, 'nfse'])
        ->whereNumber(['empresa', 'transmissao'])->whereIn('formato', ['xml', 'pdf'])->name('nfse.homologacao.retorno');
    Route::get('/usuarios', App\Livewire\GerenciadorUsuarios::class)->name('usuarios');
    Route::get('/importador', function () {
        return redirect()->route('importador-avancado');
    });
    Route::get('/importador-avancado', App\Livewire\ImportadorAvancado::class)->name('importador-avancado');
    Route::get('/importador-personalizado', App\Livewire\ImportadorPersonalizado::class)->name('importador-personalizado');
    Route::get('/conversao/pdf-ofx', App\Livewire\ConversorPdfOfx::class)->name('conversao-pdf-ofx');
    Route::get('/conversao/historico', App\Livewire\ListaConversoesExtrato::class)->name('conversoes-extrato');
    Route::redirect('/conversao/pdf-ofx-sicoob', '/conversao/pdf-ofx');
    Route::get('/tabela', App\Livewire\TabelaLancamentos::class)->name('tabela');
    Route::get('/lancamentos/ajustes-massa', App\Livewire\AjustesLancamentosMassa::class)->name('lancamentos.ajustes-massa');
    Route::get('/empresas', App\Livewire\GerenciadorEmpresas::class)->name('empresas');
    Route::get('/empresas/importar', App\Livewire\AutomacaoFiscal\ImportadorEmpresas::class)->middleware(\App\Http\Middleware\ExigirAcessoIntegralEmpresas::class)->name('empresas.importar');
    Route::get('/configuracoes/automacao-fiscal/{aba?}', App\Livewire\AutomacaoFiscal\ConfiguracoesAutomacaoFiscal::class)
        ->middleware(\App\Http\Middleware\ExigirAcessoIntegralEmpresas::class)->name('configuracoes.automacao-fiscal');
    Route::get('/automacao-fiscal', App\Livewire\AutomacaoFiscal\PainelAutomacaoFiscal::class)
        ->name('automacao-fiscal.painel');
    Route::get('/automacao-fiscal/executar', App\Livewire\AutomacaoFiscal\ExecutarConsultaFiscal::class)
        ->name('automacao-fiscal.executar');
    Route::get('/automacao-fiscal/avulsas', App\Livewire\AutomacaoFiscal\ExecutarConsultaAvulsa::class)
        ->name('automacao-fiscal.avulsas');
    Route::get('/automacao-fiscal/avulsas/{tipo}', App\Livewire\AutomacaoFiscal\ExecutarConsultaAvulsa::class)
        ->where('tipo', '[a-z0-9_]+')
        ->name('automacao-fiscal.avulsa');
    Route::get('/automacao-fiscal/execucoes/{execucao}', App\Livewire\AutomacaoFiscal\ExecutarConsultaFiscal::class)
        ->name('automacao-fiscal.execucao');
    Route::get('/automacao-fiscal/artefatos/{artefato}', App\Http\Controllers\AutomacaoFiscal\AutomacaoArtefatoController::class)
        ->name('automacao-fiscal.artefato');
    Route::get('/automacao-fiscal/documentos/{documento}/xml', App\Http\Controllers\AutomacaoFiscal\DocumentoFiscalXmlController::class)
        ->whereNumber('documento')
        ->name('automacao-fiscal.documento.xml');
    Route::get('/automacao-fiscal/xml-download/{token}', App\Http\Controllers\AutomacaoFiscal\DocumentoFiscalXmlArquivoController::class)
        ->where('token', '[0-9a-fA-F-]{36}')
        ->name('automacao-fiscal.documento.xml.arquivo');
    Route::get('/automacao-fiscal/xml-download/{token}/danfe', App\Http\Controllers\AutomacaoFiscal\DocumentoFiscalXmlDanfeController::class)
        ->where('token', '[0-9a-fA-F-]{36}')
        ->name('automacao-fiscal.documento.xml.danfe');
    Route::get('/automacao-fiscal/xml-download/{token}/danfse', App\Http\Controllers\AutomacaoFiscal\DocumentoFiscalXmlDanfseController::class)
        ->where('token', '[0-9a-fA-F-]{36}')
        ->name('automacao-fiscal.documento.xml.danfse');
    Route::get('/automacao-fiscal/nfse/{documento}/xml', App\Http\Controllers\AutomacaoFiscal\DocumentoFiscalNfseXmlController::class)
        ->whereNumber('documento')
        ->name('automacao-fiscal.nfse.xml');
    Route::get('/automacao-fiscal/nfse/{documento}/danfse', App\Http\Controllers\AutomacaoFiscal\DocumentoFiscalNfseDanfseController::class)
        ->whereNumber('documento')
        ->name('automacao-fiscal.nfse.danfse');
    Route::get('/automacao-fiscal/analises/{empresa}/{portal}/{competencia}/xmls.zip', App\Http\Controllers\AutomacaoFiscal\DocumentoFiscalNfsePeriodoZipController::class)
        ->where(['empresa' => '[0-9]+', 'portal' => '[0-9]+', 'competencia' => '[0-9]{4}-[0-9]{2}'])
        ->name('automacao-fiscal.nfse.periodo.zip');
    Route::get('/automacao-fiscal/analises', App\Livewire\AutomacaoFiscal\ResumoFiscalDocumentos::class)
        ->name('automacao-fiscal.analises');
    Route::get('/automacao-fiscal/analises/{empresa}/{portal}/{competencia}', App\Livewire\AutomacaoFiscal\ResumoFiscalDocumentos::class)
        ->where(['empresa' => '[0-9]+', 'portal' => '[0-9]+', 'competencia' => '[0-9]{4}-[0-9]{2}'])
        ->name('automacao-fiscal.analise');
    Route::get('/automacao-fiscal/analises/coleta/{coleta}', function (int $coleta) {
        $resolvido = app(\App\Services\AutomacaoFiscal\AnaliseFiscalService::class)->resolverDeColeta($coleta);
        if (! $resolvido) {
            return redirect()->route('automacao-fiscal.analises')
                ->with('message', 'Não foi possível localizar a análise desta coleta.');
        }

        return redirect()->route('automacao-fiscal.analise', array_filter([
            'empresa' => $resolvido['empresa_id'],
            'portal' => $resolvido['portal_id'],
            'competencia' => $resolvido['competencia'],
            'listagem' => $resolvido['tipo_listagem'] ?? null,
        ]));
    })->whereNumber('coleta')->name('automacao-fiscal.analises.coleta');
    Route::get('/automacao-fiscal/resumo-nfe/{coleta?}', function (?int $coleta = null) {
        if ($coleta) {
            return redirect()->route('automacao-fiscal.analises.coleta', $coleta);
        }

        return redirect()->route('automacao-fiscal.analises');
    });

    Route::get('/plano-contas', App\Livewire\GerenciadorPlanoContas::class)->name('plano-contas');
    Route::get('/plano-contas/importar', App\Livewire\ImportadorPlanoContas::class)->name('plano-contas.importar');
    Route::get('/terceiros', App\Livewire\GerenciadorTerceiros::class)->name('terceiros');
    Route::get('/amarracoes', fn () => redirect()->route('regras-amarracao'))->name('amarracoes');
    Route::get('/regras-amarracao', App\Livewire\GerenciadorRegrasAmarracao::class)->name('regras-amarracao');
    Route::get('/regras-amarracao/importar', App\Livewire\ImportadorRegrasAmarracao::class)->name('regras-amarracao.importar');
    Route::get('/importacoes', App\Livewire\ListaImportacoes::class)->name('importacoes');
    Route::get('/exportador', App\Livewire\ExportadorContabil::class)->name('exportador');
    Route::get('/extrator-bancario', App\Livewire\ExtratorBancario::class)->name('extrator-bancario');
    Route::get('/home', App\Livewire\Home::class)->name('home');

    // Rota de exemplo para navegação Vue


    // CRUD Empresas Operadoras (apenas super admin)
    Route::get('/empresas-operadoras', App\Livewire\EmpresasOperadorasForm::class)
        ->middleware('role:super_admin')
        ->name('empresas-operadoras');

    // Informações gerais da plataforma: chaves pagas pela plataforma (apenas super admin)
    Route::get('/plataforma/configuracoes', App\Livewire\Plataforma\ConfiguracoesPlataforma::class)
        ->middleware('role:super_admin')
        ->name('plataforma.configuracoes');

    // Históricos padrão por layout (apenas admin)
    Route::get('/historicos-padrao-layout', App\Livewire\GerenciadorHistoricosPadraoLayout::class)->middleware(\App\Http\Middleware\ExigirAcessoIntegralEmpresas::class)->name('historicos-padrao-layout');

    Route::get('/documentos', App\Livewire\Documentos\ExploradorDocumentos::class)->name('documentos');
    Route::get('/documentos/{documento}/download', [App\Http\Controllers\Documentos\DocumentoDriveArquivoController::class, 'download'])
        ->whereNumber('documento')
        ->name('documentos.download');
    Route::get('/documentos/{documento}/visualizar', [App\Http\Controllers\Documentos\DocumentoDriveArquivoController::class, 'visualizar'])
        ->whereNumber('documento')
        ->name('documentos.visualizar');

    Route::middleware(['role:admin,gerente', \App\Http\Middleware\ExigirAcessoIntegralEmpresas::class])->group(function () {
        Route::redirect('/documentos/whatsapp', '/configuracoes/documentos/whatsapp');
        Route::redirect('/documentos/grupos', '/configuracoes/documentos/grupos');
        Route::redirect('/documentos/drive', '/configuracoes/documentos/drive');
        Route::redirect('/documentos/ia', '/configuracoes/documentos/ia');
        Route::redirect('/documentos/recebidos', '/configuracoes/documentos/recebidos');
        Route::redirect('/documentos/log', '/configuracoes/documentos/log');
        Route::get('/configuracoes/documentos/whatsapp', App\Livewire\Documentos\ConexaoWhatsapp::class)->name('documentos.whatsapp');
        Route::get('/configuracoes/documentos/grupos', App\Livewire\Documentos\GruposWhatsapp::class)->name('documentos.grupos');
        Route::get('/configuracoes/documentos/drive', App\Livewire\Documentos\ContaGoogleDrive::class)->name('documentos.drive');
        Route::get('/configuracoes/documentos/ia', App\Livewire\Documentos\ConfiguracaoIaDocumentos::class)->name('documentos.ia');
        Route::get('/configuracoes/documentos/recebidos', App\Livewire\Documentos\DocumentosRecebidos::class)->name('documentos.recebidos');
        Route::get('/configuracoes/documentos/log', App\Livewire\Documentos\DocumentosProcessoLog::class)->name('documentos.log');
        Route::get('/oauth/google/redirect', [App\Http\Controllers\OAuth\GoogleOAuthController::class, 'redirect'])->name('oauth.google.redirect');
        Route::get('/oauth/google/callback', [App\Http\Controllers\OAuth\GoogleOAuthController::class, 'callback'])->name('oauth.google.callback');
    });

    // Trocar empresa no seletor global (recarrega a página para vigorar nos campos)
    Route::get('/trocar-empresa/{id}', function (string $id) {
        $empresa = \App\Models\Empresa::find($id);
        if (!$empresa) {
            abort(404, 'Empresa não encontrada.');
        }
        session(['empresa_selecionada_id' => (int) $id]);
        session()->save();
        return redirect()->to(request()->query('redirect', url()->previous()));
    })->name('trocar-empresa');

    // Trocar escritório (super admin)
    Route::get('/trocar-operadora/{id?}', function (?string $id = null) {
        if (!$id || $id === '0') {
            \App\Services\OperadoraContext::clear();
        } else {
            $operadora = \App\Models\EmpresasOperadora::find($id);
            if (!$operadora) {
                abort(404, 'Escritório não encontrado.');
            }
            \App\Services\OperadoraContext::set((int) $id);
        }
        session()->save();
        return redirect()->to(request()->query('redirect', url()->previous()));
    })->middleware('role:super_admin')->name('trocar-operadora');
});

// Rotas de download protegidas por autenticação
Route::middleware(['auth'])->group(function () {
    Route::get('/download/{arquivo}', function ($arquivo) {
        $arquivo = basename($arquivo);
        \App\Services\AcessoEmpresas::autorizarArquivoExportado($arquivo);
        $path = \App\Services\OperadoraStorage::resolveAbsolutePath('exports', $arquivo);

        if (!$path) {
            abort(404, 'Arquivo não encontrado');
        }

        return response()->download($path);
    })->name('download.arquivo');

    Route::get('/download-arquivo/{arquivo}', function ($arquivo) {
        $arquivo = basename($arquivo);
        \App\Services\AcessoEmpresas::autorizarArquivoExportado($arquivo);
        $path = \App\Services\OperadoraStorage::resolveAbsolutePath('exports', $arquivo);

        if (!$path) {
            abort(404, 'Arquivo não encontrado');
        }

        return response()->download($path);
    })->name('download.arquivo.api');
});



Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';

Route::post('/webhooks/evolution', App\Http\Controllers\Webhooks\WebhookEvolutionController::class)
    ->name('webhooks.evolution');
Route::post('/webhooks/emissor-virtual', App\Http\Controllers\Webhooks\WebhookEmissorVirtualController::class)
    ->middleware('throttle:emissor-virtual-webhook')->name('webhooks.emissor-virtual');

// Fallback: redirecionar rotas inexistentes para home (apenas em produção)
if (app()->environment('production')) {
    Route::fallback(function () {
        return redirect()->route('home');
    });
}
