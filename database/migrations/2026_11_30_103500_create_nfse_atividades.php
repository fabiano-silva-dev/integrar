<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfse_atividades', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->restrictOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->string('acao', 80);
            $table->string('entidade', 80);
            $table->unsignedBigInteger('registro_id');
            $table->json('dados');
            $table->timestamps();
            $table->index(['empresa_operadora_id', 'empresa_id', 'id'], 'nfse_atividade_contexto_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_atividades');
    }
};
