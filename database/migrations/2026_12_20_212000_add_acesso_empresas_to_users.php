<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('modo_acesso_empresas', 16)->default('todas');
            $table->boolean('gerencia_acesso_empresas')->default(false);
            $table->unsignedInteger('versao_acesso_empresas')->default(0);
        });

        Schema::create('usuario_empresa_acessos', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->primary(['user_id', 'empresa_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usuario_empresa_acessos');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['modo_acesso_empresas', 'gerencia_acesso_empresas', 'versao_acesso_empresas']);
        });
    }
};
