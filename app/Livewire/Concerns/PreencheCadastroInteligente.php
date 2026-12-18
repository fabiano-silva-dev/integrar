<?php

namespace App\Livewire\Concerns;

use App\Services\CadastroInteligenteService;
use Illuminate\Support\Facades\RateLimiter;

trait PreencheCadastroInteligente
{
    public string $textoCadastroIa = '';
    public string $mensagemCadastroIa = '';

    #[\Livewire\Attributes\Locked]
    public int $revisaoCadastroIa = 0;

    private function interpretarCadastroIa(int $operadoraId): array
    {
        $this->validate(['textoCadastroIa' => 'required|string|max:4000'], [], ['textoCadastroIa' => 'dados do cadastro']);
        $this->mensagemCadastroIa = '';
        $chave = 'cadastro-inteligente:'.$operadoraId.':'.auth()->id();
        if (RateLimiter::tooManyAttempts($chave, 10)) {
            $this->addError('textoCadastroIa', 'Aguarde um minuto antes de tentar novamente.');
            return [];
        }
        RateLimiter::hit($chave, 60);
        try {
            $resultado = app(CadastroInteligenteService::class)->interpretar($operadoraId, $this->textoCadastroIa);
        } catch (\Throwable) {
            $this->addError('textoCadastroIa', 'IA indisponível no momento. Você pode preencher manualmente.');
            return [];
        }
        if (! $resultado['campos']) {
            $this->addError('textoCadastroIa', implode(' ', $resultado['avisos']));
            return [];
        }
        $this->resetValidation('textoCadastroIa');
        $this->revisaoCadastroIa++;
        $this->mensagemCadastroIa = 'Confira os campos sugeridos antes de salvar. '.implode(' ', $resultado['avisos']);
        return $resultado['campos'];
    }

    private function limparCadastroIa(): void
    {
        $this->textoCadastroIa = $this->mensagemCadastroIa = '';
        $this->resetValidation('textoCadastroIa');
    }
}
