<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Decisões sobre sugestões de contrato tiradas do acervo: criada (com o contrato gerado) ou ignorada. */
    public function up(): void
    {
        Schema::create('nfse_recorrencia_sugestoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->restrictOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->string('chave', 120);
            $table->string('status', 20);
            $table->foreignId('recorrencia_id')->nullable()->constrained('nfse_recorrencias')->restrictOnDelete();
            $table->decimal('valor', 15, 2)->nullable();
            $table->string('ultima_competencia', 7);
            $table->json('evidencias');
            $table->string('versao_analise', 20);
            $table->timestamps();
            $table->unique(['empresa_operadora_id', 'empresa_id', 'chave'], 'nfse_rec_sug_chave_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_recorrencia_sugestoes');
    }
};
