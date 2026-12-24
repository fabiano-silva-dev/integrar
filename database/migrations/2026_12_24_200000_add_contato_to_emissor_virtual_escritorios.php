<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Telefone de contato e textos para o pedido de atendimento e para a mensagem não entendida; vazio usa o padrão.
        Schema::table('emissor_virtual_escritorios', function (Blueprint $table) {
            $table->string('telefone_contato', 30)->nullable()->after('nome_atendimento');
            $table->text('mensagem_humano')->nullable();
            $table->text('mensagem_nao_entendi')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('emissor_virtual_escritorios', function (Blueprint $table) {
            $table->dropColumn(['telefone_contato', 'mensagem_humano', 'mensagem_nao_entendi']);
        });
    }
};
