<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('emissor_virtual_remetentes', function (Blueprint $table) {
            $table->boolean('pode_cancelar_nfse')->default(false);
        });
        Schema::table('emissor_virtual_cancelamentos', function (Blueprint $table) {
            $table->string('codigo_confirmacao', 8)->nullable();
            $table->unsignedBigInteger('confirmacao_mensagem_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('emissor_virtual_cancelamentos', function (Blueprint $table) {
            $table->dropColumn(['codigo_confirmacao', 'confirmacao_mensagem_id']);
        });
        Schema::table('emissor_virtual_remetentes', function (Blueprint $table) {
            $table->dropColumn('pode_cancelar_nfse');
        });
    }
};
