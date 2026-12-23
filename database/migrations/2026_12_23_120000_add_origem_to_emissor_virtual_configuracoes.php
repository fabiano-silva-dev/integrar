<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // De onde veio a configuração adotada (modelo, cópia de outra empresa ou sugestão por IA), quem adotou e quando.
        Schema::table('emissor_virtual_configuracoes', function (Blueprint $table) {
            $table->json('origem')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('emissor_virtual_configuracoes', function (Blueprint $table) {
            $table->dropColumn('origem');
        });
    }
};
