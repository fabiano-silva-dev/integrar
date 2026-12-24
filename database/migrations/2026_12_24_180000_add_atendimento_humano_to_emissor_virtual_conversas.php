<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Atendimento humano (D-23): o número pediu uma pessoa e as respostas automáticas ficam pausadas até humano_ate.
        Schema::table('emissor_virtual_conversas', function (Blueprint $table) {
            $table->timestamp('humano_desde')->nullable()->after('ultima_nota_id');
            $table->timestamp('humano_ate')->nullable()->after('humano_desde');
            $table->foreignId('humano_empresa_id')->nullable()->after('humano_ate')->constrained('empresas')->nullOnDelete();
            $table->string('humano_mensagem', 300)->nullable()->after('humano_empresa_id');
            $table->index(['empresa_operadora_id', 'humano_ate'], 'ev_conversa_humano_idx');
        });
    }

    public function down(): void
    {
        Schema::table('emissor_virtual_conversas', function (Blueprint $table) {
            $table->dropIndex('ev_conversa_humano_idx');
            $table->dropConstrainedForeignId('humano_empresa_id');
            $table->dropColumn(['humano_desde', 'humano_ate', 'humano_mensagem']);
        });
    }
};
