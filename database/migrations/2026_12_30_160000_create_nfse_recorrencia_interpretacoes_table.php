<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Leitura da IA sobre cada sugestão de contrato do acervo. Vale enquanto a impressão digital das notas enviadas
     * for a mesma; sem texto do cliente: só índices das notas, descrição proposta e justificativa já validadas.
     */
    public function up(): void
    {
        Schema::create('nfse_recorrencia_interpretacoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->restrictOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('chave', 120);
            $table->char('impressao', 64);
            $table->string('status', 20);
            $table->json('resultado')->nullable();
            $table->string('provedor', 20)->nullable();
            $table->string('modelo', 100)->nullable();
            $table->string('versao', 20);
            $table->timestamps();
            $table->unique(['empresa_operadora_id', 'empresa_id', 'chave'], 'nfse_rec_int_chave_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_recorrencia_interpretacoes');
    }
};
