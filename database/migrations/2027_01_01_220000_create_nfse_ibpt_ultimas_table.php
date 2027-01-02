<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Última resposta da API do IBPT por UF e código: referência pública, sem dados dos escritórios.
        // Fica no banco porque o cache é limpo a cada publicação e a API pode demorar a trazer a tabela nova.
        Schema::create('nfse_ibpt_ultimas', function (Blueprint $table) {
            $table->id();
            $table->char('uf', 2);
            $table->string('codigo', 9);
            $table->string('versao', 40)->nullable();
            $table->date('vigencia_fim');
            $table->decimal('federal', 5, 2);
            $table->decimal('estadual', 5, 2);
            $table->decimal('municipal', 5, 2);
            $table->timestamps();
            $table->unique(['uf', 'codigo'], 'nfse_ibpt_ultima_uq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_ibpt_ultimas');
    }
};
