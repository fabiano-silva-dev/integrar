<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documentos_fiscais', function (Blueprint $table) {
            $table->string('nfse_cadastro', 30)->nullable();
            $table->unsignedBigInteger('nfse_tomador_id')->nullable();
            $table->unsignedBigInteger('nfse_servico_id')->nullable();
            $table->char('nfse_grupo', 64)->nullable();
            $table->longText('nfse_evidencia')->nullable();
            $table->index(['empresa_operadora_id', 'empresa_id', 'nfse_grupo'], 'nfse_grupo_empresa');
        });
    }

    public function down(): void
    {
        Schema::table('documentos_fiscais', function (Blueprint $table) {
            $table->dropIndex('nfse_grupo_empresa');
            $table->dropColumn(['nfse_cadastro', 'nfse_tomador_id', 'nfse_servico_id', 'nfse_grupo', 'nfse_evidencia']);
        });
    }
};
