<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emissor_virtual_solicitacoes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique('ev_solicitacao_uuid_uq');
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->restrictOnDelete();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('canal_id')->nullable();
            $table->string('remetente_numero', 20);
            $table->unsignedBigInteger('remetente_id')->nullable();
            $table->unsignedBigInteger('responsavel_id')->nullable();
            $table->string('estado', 30);
            $table->unsignedInteger('versao')->default(1);
            $table->json('dados')->nullable();
            $table->json('resumo')->nullable();
            $table->char('resumo_hash', 64)->nullable();
            $table->unsignedInteger('resumo_versao')->nullable();
            $table->timestamp('resumo_expira_em')->nullable();
            $table->timestamp('expira_em')->nullable();
            $table->timestamp('confirmada_em')->nullable();
            $table->char('confirmada_hash', 64)->nullable();
            $table->unsignedInteger('versao_acesso')->nullable();
            $table->unsignedInteger('versao_config')->nullable();
            $table->uuid('intencao')->nullable()->unique('ev_solicitacao_intencao_uq');
            $table->unsignedBigInteger('nota_id')->nullable()->unique('ev_solicitacao_nota_uq');
            $table->json('entrega')->nullable();
            $table->string('erro', 1000)->nullable();
            $table->boolean('simulacao')->default(false);
            $table->unsignedSmallInteger('perguntas')->default(0);
            $table->timestamps();
            $table->index(['empresa_operadora_id', 'remetente_numero', 'estado'], 'ev_solicitacao_remetente_idx');
            $table->index(['empresa_operadora_id', 'empresa_id', 'created_at'], 'ev_solicitacao_empresa_idx');
        });

        Schema::create('emissor_virtual_mensagens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->restrictOnDelete();
            $table->unsignedBigInteger('canal_id');
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitacao_id')->nullable();
            $table->string('direcao', 10);
            $table->string('provedor_id', 120);
            $table->string('remetente_numero', 20);
            $table->string('tipo', 10);
            $table->string('status', 20);
            // D-09: texto retido por 90 dias; mídia por 7 dias após o fim da solicitação.
            $table->text('texto')->nullable();
            $table->json('midia')->nullable();
            $table->string('erro', 500)->nullable();
            $table->timestamp('processada_em')->nullable();
            $table->timestamps();
            $table->unique(['canal_id', 'direcao', 'provedor_id'], 'ev_mensagem_provedor_uq');
            $table->index(['empresa_operadora_id', 'remetente_numero', 'created_at'], 'ev_mensagem_remetente_idx');
            $table->index('solicitacao_id', 'ev_mensagem_solicitacao_idx');
        });

        Schema::create('emissor_virtual_consumos_ia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->restrictOnDelete();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitacao_id')->nullable();
            $table->unsignedBigInteger('mensagem_id')->nullable();
            $table->string('modalidade', 10);
            $table->string('provedor', 20)->nullable();
            $table->string('modelo', 80)->nullable();
            $table->string('status', 20);
            $table->unsignedInteger('unidades_entrada')->nullable();
            $table->unsignedInteger('unidades_saida')->nullable();
            $table->unsignedInteger('latencia_ms')->nullable();
            $table->timestamps();
            $table->index(['empresa_operadora_id', 'created_at'], 'ev_consumo_operadora_idx');
            $table->index(['empresa_id', 'created_at'], 'ev_consumo_empresa_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emissor_virtual_consumos_ia');
        Schema::dropIfExists('emissor_virtual_mensagens');
        Schema::dropIfExists('emissor_virtual_solicitacoes');
    }
};
