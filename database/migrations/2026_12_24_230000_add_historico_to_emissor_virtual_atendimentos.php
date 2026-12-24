<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Histórico curto do atendimento aberto (etapa 6b): até 8 trocas, CPF/CNPJ mascarados e a resposta do
        // sistema só como rótulo da etapa. Apagado quando o atendimento termina.
        Schema::table('emissor_virtual_atendimentos', function (Blueprint $table) {
            $table->json('historico')->nullable()->after('chamadas_ia');
        });
    }

    public function down(): void
    {
        Schema::table('emissor_virtual_atendimentos', fn (Blueprint $table) => $table->dropColumn('historico'));
    }
};
