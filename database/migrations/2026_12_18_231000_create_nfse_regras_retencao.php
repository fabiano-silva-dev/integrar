<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfse_regras_retencao', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->cascadeOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->unsignedBigInteger('tomador_id')->nullable();
            $table->unsignedBigInteger('servico_id')->nullable();
            $table->unsignedBigInteger('documento_fiscal_id');
            $table->unsignedBigInteger('usuario_id');
            $table->string('municipio', 7);
            $table->date('vigencia');
            $table->string('decisao', 12);
            $table->json('contexto');
            $table->timestamps();
            $table->index(['empresa_operadora_id', 'empresa_id', 'municipio', 'vigencia'], 'nfse_retencao_vigente');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_regras_retencao');
    }
};
