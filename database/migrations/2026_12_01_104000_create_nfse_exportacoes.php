<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfse_exportacoes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('empresa_operadora_id');
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedBigInteger('usuario_id');
            $table->string('empresa_nome');
            $table->string('formato', 8);
            $table->string('status', 20)->default('pendente');
            $table->json('notas');
            $table->unsignedInteger('total');
            $table->unsignedInteger('sucesso')->default(0);
            $table->string('batch_id', 36)->nullable();
            $table->timestamp('lida_em')->nullable();
            $table->timestamp('expira_em');
            $table->timestamps();
            $table->index(['empresa_operadora_id', 'usuario_id', 'created_at'], 'nfse_exp_usuario_idx');
            $table->index('expira_em', 'nfse_exp_expira_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_exportacoes');
    }
};
