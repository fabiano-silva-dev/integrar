<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('conversoes_extrato', function (Blueprint $table) {
            $table->string('nome_arquivo_pdf')->nullable()->after('nome_arquivo_ofx');
        });
    }

    public function down(): void
    {
        Schema::table('conversoes_extrato', function (Blueprint $table) {
            $table->dropColumn('nome_arquivo_pdf');
        });
    }
};
