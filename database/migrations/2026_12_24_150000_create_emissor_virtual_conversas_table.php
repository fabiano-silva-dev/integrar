<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Contexto da conversa (D-28): uma linha por escritório e número, só com referências, sem dados pessoais copiados.
        Schema::create('emissor_virtual_conversas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->cascadeOnDelete();
            $table->string('remetente_numero', 30);
            $table->boolean('simulacao')->default(false);
            $table->string('ultima_intencao', 40)->nullable();
            $table->foreignId('ultima_solicitacao_id')->nullable()->constrained('emissor_virtual_solicitacoes')->nullOnDelete();
            $table->foreignId('ultima_nota_id')->nullable()->constrained('nfse_notas')->nullOnDelete();
            $table->timestamp('expira_em')->nullable();
            $table->timestamps();
            $table->unique(['empresa_operadora_id', 'remetente_numero', 'simulacao'], 'ev_conversa_numero_uk');
            $table->index('updated_at', 'ev_conversa_atualizada_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emissor_virtual_conversas');
    }
};
