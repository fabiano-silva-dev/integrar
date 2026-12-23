<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Liberação comercial do Emissor Virtual por escritório, definida pelo superadministrador (não pelo .env).
        Schema::create('emissor_virtual_liberacoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->unique('ev_liberacao_operadora_uq')->constrained('empresas_operadoras')->cascadeOnDelete();
            $table->string('modo', 20)->default('desligado');
            $table->unsignedInteger('limite_ia_diario')->nullable();
            $table->foreignId('atualizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emissor_virtual_liberacoes');
    }
};
