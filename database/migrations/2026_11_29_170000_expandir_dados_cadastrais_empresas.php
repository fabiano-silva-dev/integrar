<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->string('cep', 9)->nullable();
            $table->string('logradouro', 255)->nullable();
            $table->string('numero', 30)->nullable();
            $table->string('complemento', 255)->nullable();
            $table->string('bairro', 255)->nullable();
            $table->string('email', 255)->nullable();
            $table->string('telefone', 40)->nullable();
            $table->string('situacao_cadastral', 80)->nullable();
            $table->string('cnae_principal', 12)->nullable();
            $table->string('descricao_cnae', 255)->nullable();
            $table->string('enquadramento_cadastral', 40)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn(['cep', 'logradouro', 'numero', 'complemento', 'bairro', 'email', 'telefone', 'situacao_cadastral', 'cnae_principal', 'descricao_cnae', 'enquadramento_cadastral']);
        });
    }
};
