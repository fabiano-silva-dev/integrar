<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Textos do atendimento definidos pelo escritório; vazio usa o texto padrão.
        Schema::table('emissor_virtual_escritorios', function (Blueprint $table) {
            $table->text('mensagem_saudacao')->nullable();
            $table->text('mensagem_abertura')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('emissor_virtual_escritorios', function (Blueprint $table) {
            $table->dropColumn(['mensagem_saudacao', 'mensagem_abertura']);
        });
    }
};
