<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Referência pública (IBPT / De Olho no Imposto), sem dados dos escritórios.
        Schema::create('nfse_ibpt_versoes', function (Blueprint $table) {
            $table->id();
            $table->string('versao', 40);
            $table->string('fonte', 120)->nullable();
            $table->date('vigencia_inicio');
            $table->date('vigencia_fim');
            $table->char('sha256', 64)->unique();
            $table->unsignedInteger('quantidade');
            $table->timestamps();
            $table->unique(['versao', 'vigencia_inicio'], 'nfse_ibpt_versao_uq');
        });
        Schema::create('nfse_ibpt_aliquotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('versao_id')->constrained('nfse_ibpt_versoes')->restrictOnDelete();
            // tipo 1 = NBS (9 dígitos); tipo 2 = item da LC 116 (4 dígitos).
            $table->unsignedTinyInteger('tipo');
            $table->string('codigo', 9);
            $table->string('descricao', 500);
            $table->decimal('federal', 5, 2);
            $table->decimal('estadual', 5, 2);
            $table->decimal('municipal', 5, 2);
            $table->unique(['versao_id', 'tipo', 'codigo'], 'nfse_ibpt_codigo_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_ibpt_aliquotas');
        Schema::dropIfExists('nfse_ibpt_versoes');
    }
};
