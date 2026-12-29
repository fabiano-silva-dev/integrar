<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pendências do checklist de preparação que o escritório decidiu revisar depois (etapa Serviços).
        Schema::table('nfse_configuracoes', function (Blueprint $table) {
            $table->json('checklist_dispensas')->nullable()->after('serie_dps');
        });
    }

    public function down(): void
    {
        Schema::table('nfse_configuracoes', fn (Blueprint $table) => $table->dropColumn('checklist_dispensas'));
    }
};
