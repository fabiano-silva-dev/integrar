<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Faturamento de recorrências acima do tamanho de um lote: a seleção confirmada pelo usuário, dividida em
     * blocos emitidos um após o outro. Guarda só IDs e versões das notas; os dados fiscais ficam nas notas e lotes.
     */
    public function up(): void
    {
        Schema::create('nfse_faturamentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->restrictOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->date('competencia');
            $table->string('status', 20);
            $table->unsignedInteger('quantidade');
            $table->json('blocos');
            $table->timestamps();
            $table->index(['empresa_operadora_id', 'empresa_id', 'status'], 'nfse_faturamentos_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_faturamentos');
    }
};
