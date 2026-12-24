<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Preferências do escritório (dono do número de atendimento), válidas para todas as empresas clientes dele.
        Schema::create('emissor_virtual_escritorios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->unique('ev_escritorios_operadora_uq')->constrained('empresas_operadoras')->cascadeOnDelete();
            $table->string('nome_atendimento', 80)->nullable();
            $table->foreignId('atualizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emissor_virtual_escritorios');
    }
};
