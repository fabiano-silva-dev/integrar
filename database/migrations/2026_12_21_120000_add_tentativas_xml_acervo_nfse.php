<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documentos_fiscais', function (Blueprint $table) {
            $table->unsignedSmallInteger('nfse_enriquecimento_tentativas')->default(0);
            $table->timestamp('nfse_enriquecimento_repetir_em')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('documentos_fiscais', function (Blueprint $table) {
            $table->dropColumn(['nfse_enriquecimento_tentativas', 'nfse_enriquecimento_repetir_em']);
        });
    }
};
