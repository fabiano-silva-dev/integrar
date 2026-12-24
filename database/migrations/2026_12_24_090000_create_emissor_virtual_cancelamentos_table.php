<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pedido de cancelamento feito pelo WhatsApp: só o escritório decide e cancela.
        Schema::create('emissor_virtual_cancelamentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->cascadeOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('nota_id')->constrained('nfse_notas')->cascadeOnDelete();
            $table->foreignId('canal_id')->nullable()->constrained('emissor_virtual_canais')->nullOnDelete();
            $table->foreignId('remetente_id')->nullable()->constrained('emissor_virtual_remetentes')->nullOnDelete();
            $table->string('remetente_numero', 30);
            $table->string('estado', 30);
            $table->string('motivo', 255)->nullable();
            $table->string('resposta', 1500)->nullable();
            $table->foreignId('decidido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decidido_em')->nullable();
            $table->timestamp('expira_em')->nullable();
            $table->timestamps();
            $table->index(['empresa_operadora_id', 'remetente_numero', 'estado'], 'ev_cancel_numero_idx');
            $table->index(['empresa_operadora_id', 'estado'], 'ev_cancel_estado_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emissor_virtual_cancelamentos');
    }
};
