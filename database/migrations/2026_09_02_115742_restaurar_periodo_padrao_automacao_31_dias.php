<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // SEFAZ aceita até 31 dias / mês inteiro; o teto de 30 era só do Portal NFS-e.
        DB::table('automacao_configuracoes')
            ->where('periodo_padrao_dias', 30)
            ->update(['periodo_padrao_dias' => 31]);

        DB::statement('ALTER TABLE automacao_configuracoes MODIFY periodo_padrao_dias INT UNSIGNED NOT NULL DEFAULT 31');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE automacao_configuracoes MODIFY periodo_padrao_dias INT UNSIGNED NOT NULL DEFAULT 30');
    }
};
