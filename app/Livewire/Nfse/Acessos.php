<?php

namespace App\Livewire\Nfse;

use App\Models\Nfse\AcessoEmissao;
use App\Models\Nfse\DiagnosticoAcesso;
use App\Models\Nfse\ValidacaoPortal;
use App\Services\Nfse\AcessoEmissaoNfse;
use App\Services\Nfse\DiagnosticoApiNfse;
use App\Services\Nfse\EmissaoApiNfse;
use App\Services\Nfse\LogTesteAcessoNfse;
use App\Services\Nfse\AcompanhamentoOnboardingNfse;
use App\Services\Nfse\PreparacaoNfse;
use App\Services\Nfse\ValidacaoPortalNfse;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

class Acessos extends Component
{
    use \Livewire\WithFileUploads;

    public $arquivoCertificado = null;

    protected $layout = 'components.layouts.app';
    #[Locked]
    public ?int $empresaId = null;
    public string $modo = 'certificado_proprio';
    public string $canal = 'api';
    public $certificadoId = null;
    public string $procuracaoAte = '';
    public string $ultimoNumeroApi = '';
    /** Resultado da liberação da emissão pela API, mostrado em modal: situacao, serie, ultimo e mensagens. */
    #[Locked]
    public ?array $liberacao = null;
    // Credenciais são recebidas apenas no método de gravação, não em propriedades Livewire.

    public function hydrate(): void
    {
        if ($this->empresaId) {
            app(AcessoEmissaoNfse::class)->empresaIndividual($this->empresaId, true);
        }
    }

    public function mount(): void
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        if ($id = session('empresa_selecionada_id')) {
            $empresa = app(AcessoEmissaoNfse::class)->empresaIndividual((int) $id, true);
            $this->empresaId = $empresa->id;
            $r = AcessoEmissao::daEmpresa($empresa)->first(['modo', 'canal', 'certificado_digital_id', 'procuracao_ate']);
            if ($r) {
                $this->modo = $r->modo;
                $this->canal = $r->canal;
                $this->certificadoId = $r->certificado_digital_id;
                $this->procuracaoAte = $r->procuracao_ate?->toDateString() ?? '';
            } elseif ($certificado = app(AcessoEmissaoNfse::class)->certificadoPadrao($empresa)) {
                $this->modo = 'certificado_representante';
                $this->certificadoId = $certificado->id;
            }
        }
    }

    public function updatedModo(): void
    {
        $this->certificadoId = null;
        if (! str_ends_with($this->modo, '_representante')) {
            $this->procuracaoAte = '';
        }
        if (str_starts_with($this->modo, 'senha_')) {
            $this->canal = 'portal';
        }
    }

    /** Devolve "liberar" quando a emissão pela API ainda precisa ser liberada: a tela segue direto para liberarApi. */
    public function salvar(#[\SensitiveParameter] string $login = '', #[\SensitiveParameter] string $senha = ''): bool|string
    {
        abort_unless($this->empresaId && (int) session('empresa_selecionada_id') === $this->empresaId, 403, 'Seleção da empresa mudou. Reabra a tela.');
        $salvo = app(AcessoEmissaoNfse::class)->salvar($this->empresaId, [
            'modo' => $this->modo, 'canal' => $this->canal, 'certificado_digital_id' => $this->certificadoId ?: null,
            'login' => $login, 'senha' => $senha, 'procuracao_ate' => $this->procuracaoAte ?: null,
        ]);
        $this->certificadoId = $salvo->certificado_digital_id;
        $this->procuracaoAte = $salvo->procuracao_ate?->toDateString() ?? '';
        $empresa = $this->empresaAtual();
        $andamento = app(AcompanhamentoOnboardingNfse::class)->consultar($empresa);
        session()->flash('nfse_acesso_mensagem', 'Configuração salva. '.$andamento['titulo'].'.');
        $this->dispatch('nfse-onboarding-atualizado');

        return $salvo->canal === 'api' && ! app(EmissaoApiNfse::class)->numeracao($empresa) ? 'liberar' : true;
    }

    private function empresaAtual(): \App\Models\Empresa
    {
        abort_unless($this->empresaId && (int) session('empresa_selecionada_id') === $this->empresaId, 403, 'Seleção da empresa mudou. Reabra a tela.');
        return app(AcessoEmissaoNfse::class)->empresaIndividual($this->empresaId, true);
    }

    public function enviarCertificado(#[\SensitiveParameter] string $senha): void
    {
        $empresa = $this->empresaAtual();
        abort_unless($this->modo === 'certificado_proprio' || ($this->modo === 'certificado_representante' && app(PreparacaoNfse::class)->podeConfigurar()), 403);
        $this->validate(['arquivoCertificado' => 'required|file|extensions:pfx,p12|max:5120']);
        $service = app(\App\Services\AutomacaoFiscal\CertificadoDigitalService::class);
        try {
            $metadados = $service->extrairMetadados(file_get_contents($this->arquivoCertificado->getRealPath()), $senha);
            if ($this->modo === 'certificado_proprio' && preg_replace('/\D/', '', (string) $metadados['documento_titular']) !== preg_replace('/\D/', '', (string) $empresa->cnpj)) {
                $this->addError('arquivoCertificado', 'O certificado deve pertencer à empresa selecionada.');
                return;
            }
            $certificado = $service->armazenar($this->arquivoCertificado, $senha, 'A1 '.$empresa->nome, (int) $empresa->empresa_operadora_id, $this->modo === 'certificado_proprio' ? $empresa->id : null);
            $this->certificadoId = $certificado->id;
            app(\App\Services\Nfse\HistoricoNfse::class)->registrar($empresa, 'cadastrar_certificado', 'certificado', $certificado->id, $certificado->only(['nome', 'valido_ate', 'documento_titular']));
            $this->arquivoCertificado = null;
            session()->flash('nfse_acesso_mensagem', 'Certificado cadastrado. Salve a configuração de acesso.');
        } catch (\RuntimeException $e) {
            $this->addError('arquivoCertificado', 'Não foi possível validar o certificado. Confira o arquivo, a senha e a validade.');
        }
    }

    /** Consulta na SEFIN a última DPS usada pelo CNPJ e libera a emissão a partir dela. */
    public function liberarApi(): void
    {
        $empresa = $this->empresaAtual();
        set_time_limit(120);
        $this->resetErrorBag();
        $this->liberacao = app(EmissaoApiNfse::class)->liberar($empresa->id);
        $this->dispatch('nfse-onboarding-atualizado');
    }

    /** Alternativa quando a SEFIN não responde: administrador ou gerente informa o último número usado. */
    public function informarNumeracaoApi(): void
    {
        $empresa = $this->empresaAtual();
        $seq = app(EmissaoApiNfse::class)->inicializarNumeracao($empresa->id, trim($this->ultimoNumeroApi));
        $this->reset('ultimoNumeroApi');
        $this->liberacao = ['situacao' => 'liberada', 'serie' => (string) $seq->serie, 'ultimo' => (int) $seq->ultimo_numero, 'mensagens' => []];
        $this->dispatch('nfse-onboarding-atualizado');
    }

    public function fecharLiberacao(): void
    {
        $this->reset('liberacao', 'ultimoNumeroApi');
        $this->resetErrorBag();
    }

    private function serieDps(\App\Models\Empresa $empresa): string
    {
        return ltrim((string) \App\Models\Nfse\Configuracao::daEmpresa($empresa)->value('serie_dps'), '0');
    }

    public function testarPortal(): void
    {
        abort_unless($this->empresaId && (int) session('empresa_selecionada_id') === $this->empresaId, 403, 'Seleção da empresa mudou. Reabra a tela.');
        app(ValidacaoPortalNfse::class)->solicitar($this->empresaId);
        session()->flash('nfse_acesso_mensagem', 'Teste de acesso solicitado. Aguarde o resultado abaixo.');
    }

    public function diagnosticar(string $ambiente, string $chave): void
    {
        abort_unless($this->empresaId && (int) session('empresa_selecionada_id') === $this->empresaId, 403, 'Seleção da empresa mudou. Reabra a tela.');
        abort_unless(app(PreparacaoNfse::class)->podeConfigurar(), 403);
        $registro = app(DiagnosticoApiNfse::class)->executar($this->empresaId, $ambiente, trim($chave));
        session()->flash('nfse_acesso_mensagem', match ($registro->status) {
            'consulta_confirmada' => 'Consulta confirmada para o prestador. Não comprova autorização de emissão.',
            'identidade_divergente' => 'A resposta não confirmou chave, prestador e ambiente. Nenhum XML foi armazenado.',
            'config_alterada' => 'Configuração mudou durante o teste. Execute novamente.',
            default => 'Consulta não confirmada. Confira certificado, chave, ambiente e permissões.',
        });
    }

    public function baixarLog(string $tipo, int $id): StreamedResponse
    {
        abort_unless($this->empresaId && (int) session('empresa_selecionada_id') === $this->empresaId, 403, 'Seleção da empresa mudou. Reabra a tela.');
        abort_unless((int) session('empresa_selecionada_id') === $this->empresaId, 403);
        $empresa = app(AcessoEmissaoNfse::class)->empresaIndividual($this->empresaId, true);
        $registro = match ($tipo) {
            'portal' => ValidacaoPortal::daEmpresa($empresa)->find($id),
            'api' => DiagnosticoAcesso::daEmpresa($empresa)->find($id),
            default => abort(404),
        };
        abort_if($registro === null, 404);
        $conteudo = json_encode(LogTesteAcessoNfse::relatorio($registro), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        return response()->streamDownload(static function () use ($conteudo) {
            echo $conteudo."\n";
        }, 'nfse-teste-'.$tipo.'-'.$registro->id.'.json', ['Content-Type' => 'application/json; charset=UTF-8', 'Cache-Control' => 'no-store, private']);
    }

    public function render()
    {
        abort_unless(app(PreparacaoNfse::class)->podeConfigurarEmpresa(), 403);
        $empresa = $this->empresaId ? app(AcessoEmissaoNfse::class)->empresaIndividual($this->empresaId, true) : null;
        $certificados = $empresa ? app(AcessoEmissaoNfse::class)->certificados($empresa, $this->modo)->orderBy('nome')->get(['id', 'nome', 'valido_ate']) : collect();
        $status = $empresa ? AcessoEmissao::daEmpresa($empresa)->first() : null;
        $mesmoModo = $status && $status->modo === $this->modo && $status->documento_prestador === preg_replace('/\D/', '', (string) $empresa->cnpj);
        $credenciaisSalvas = false;
        $loginMascarado = null;
        if ($mesmoModo && str_starts_with($this->modo, 'senha_')
            && filled($status->getRawOriginal('usuario_criptografado')) && filled($status->getRawOriginal('senha_criptografada'))) {
            try {
                $login = $status->usuario_criptografado;
                if (is_string($login) && preg_match('/^(?:\d{11}|\d{14})$/D', $login)) {
                    $loginMascarado = str_repeat('•', strlen($login) - 4).substr($login, -4);
                    $credenciaisSalvas = true;
                }
            } catch (\Throwable) {
                // Credencial ilegível deve ser substituída, nunca exposta.
            }
        }
        $certificadoDisponivel = str_starts_with($this->modo, 'certificado_')
            && $certificados->contains('id', $this->certificadoId);
        $alterado = $status && (! $mesmoModo || $status->canal !== $this->canal
            || (int) $status->certificado_digital_id !== (int) $this->certificadoId
            || ($status->procuracao_ate?->toDateString() ?? '') !== $this->procuracaoAte);
        $acessoPronto = $status && ! $alterado && ($credenciaisSalvas || $certificadoDisponivel)
            && (! $status->procuracao_ate || $status->procuracao_ate->toDateString() >= now()->toDateString());
        $diagnosticos = $empresa ? DiagnosticoAcesso::daEmpresa($empresa)->latest('id')->limit(10)->get(['id', 'ambiente', 'status', 'certificado_id', 'created_at', 'diagnostico_tecnico']) : collect();
        $validacoesPortal = $empresa ? ValidacaoPortal::daEmpresa($empresa)->latest('id')->limit(10)->get(['id', 'modo', 'status', 'codigo', 'created_at', 'concluida_em', 'diagnostico_tecnico']) : collect();
        $emissaoApi = null;
        if ($empresa && $status?->canal === 'api') {
            $api = app(EmissaoApiNfse::class);
            // A falta de numeração é resolvida pelo botão de liberar; os demais itens impedem a emissão.
            $emissaoApi = ['numeracao' => $api->numeracao($empresa), 'serie' => $this->serieDps($empresa),
                'impedimentos' => array_values(array_diff($api->pendencias($empresa), [EmissaoApiNfse::PENDENCIA_LIBERACAO]))];
        }
        return view('livewire.nfse.acessos', compact('empresa', 'certificados', 'status', 'diagnosticos', 'validacoesPortal', 'credenciaisSalvas', 'loginMascarado', 'certificadoDisponivel', 'alterado', 'acessoPronto', 'emissaoApi'))->layout($this->layout);
    }
}
