<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Etapa 6 (D-30): a IA decide o caminho só quando a plataforma liga, por escritório. Começa desligada.
        Schema::table('emissor_virtual_liberacoes', function (Blueprint $table) {
            $table->string('ia_caminho', 10)->default('desligada')->after('limite_ia_diario');
        });
    }

    public function down(): void
    {
        Schema::table('emissor_virtual_liberacoes', fn (Blueprint $table) => $table->dropColumn('ia_caminho'));
    }
};
