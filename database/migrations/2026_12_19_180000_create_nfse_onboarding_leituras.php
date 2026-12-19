<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfse_onboarding_leituras', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_operadora_id');
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('usuario_id');
            $table->date('periodo_fim');
            $table->dateTime('lida_em');
            $table->unique(['empresa_operadora_id', 'empresa_id', 'usuario_id', 'periodo_fim'], 'nfse_onboarding_leitura_unica');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_onboarding_leituras');
    }
};
