<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Decisão do usuário sobre notas do acervo (emitidas fora do IntegraExpert) que se parecem com a nota do contrato no mês. */
    public function up(): void
    {
        Schema::create('nfse_recorrencia_conciliacoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->restrictOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('usuario_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('recorrencia_id')->constrained('nfse_recorrencias')->restrictOnDelete();
            $table->date('competencia');
            $table->string('decisao', 20);
            $table->foreignId('documento_fiscal_id')->nullable()->constrained('documentos_fiscais')->restrictOnDelete();
            $table->json('documentos_revisados');
            $table->timestamps();
            $table->unique(['recorrencia_id', 'competencia'], 'nfse_rec_conc_mes_uq');
            $table->unique(['documento_fiscal_id'], 'nfse_rec_conc_doc_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_recorrencia_conciliacoes');
    }
};
