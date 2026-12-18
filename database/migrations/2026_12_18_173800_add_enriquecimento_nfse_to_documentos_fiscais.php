<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documentos_fiscais', function (Blueprint $table) {
            $table->string('nfse_enriquecimento_status', 32)->nullable();
            $table->timestamp('nfse_enriquecimento_em')->nullable();
            $table->string('nfse_enriquecimento_erro', 64)->nullable();
            $table->string('nfse_xml_validacao', 32)->nullable();
            $table->json('nfse_detalhes_portal')->nullable();
            $table->index(['empresa_operadora_id', 'nfse_enriquecimento_status'], 'doc_fiscal_nfse_enriquecimento_idx');
        });
    }

    public function down(): void
    {
        Schema::table('documentos_fiscais', function (Blueprint $table) {
            $table->dropIndex('doc_fiscal_nfse_enriquecimento_idx');
            $table->dropColumn(['nfse_enriquecimento_status', 'nfse_enriquecimento_em', 'nfse_enriquecimento_erro', 'nfse_xml_validacao', 'nfse_detalhes_portal']);
        });
    }
};
