<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Empresa que o solicitante escolheu na conversa, quando o número é autorizado em mais de uma. */
    public function up(): void
    {
        Schema::table('emissor_virtual_atendimentos', function (Blueprint $table) {
            $table->unsignedBigInteger('empresa_escolhida_id')->nullable()->after('empresa_id');
        });
    }

    public function down(): void
    {
        Schema::table('emissor_virtual_atendimentos', function (Blueprint $table) {
            $table->dropColumn('empresa_escolhida_id');
        });
    }
};
