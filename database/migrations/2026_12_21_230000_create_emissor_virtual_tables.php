<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Número de atendimento dedicado do escritório (D-02), separado da conexão do Drive contábil.
        Schema::create('emissor_virtual_canais', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->restrictOnDelete();
            $table->string('escopo', 20)->default('operadora');
            $table->string('nome_instancia', 120)->unique('ev_canais_instancia_uq');
            $table->string('numero', 20)->nullable();
            $table->string('estado', 20)->default('desconectado');
            $table->timestamp('conectado_em')->nullable();
            $table->timestamps();
            $table->unique('empresa_operadora_id', 'ev_canais_operadora_uq');
        });

        Schema::create('emissor_virtual_configuracoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->restrictOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->boolean('ativo')->default(false);
            $table->foreignId('responsavel_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('nome_atendimento', 80)->nullable();
            $table->text('contexto')->nullable();
            $table->string('modelo_segmento', 40)->nullable();
            $table->unsignedInteger('modelo_versao')->nullable();
            $table->unsignedBigInteger('servico_padrao_id')->nullable();
            $table->json('servicos_permitidos')->nullable();
            $table->json('aliases_servicos')->nullable();
            $table->text('descricao_padrao')->nullable();
            $table->string('complemento_descricao', 12)->default('nao');
            $table->boolean('permite_cadastro_tomador')->default(false);
            $table->boolean('enviar_pdf_whatsapp')->default(true);
            $table->boolean('enviar_email_tomador')->default(false);
            $table->boolean('aceita_audio')->default(false);
            $table->boolean('aceita_imagem')->default(false);
            $table->boolean('aceita_pdf')->default(false);
            $table->decimal('teto_valor', 15, 2)->nullable();
            $table->unsignedInteger('limite_ia_diario')->nullable();
            $table->unsignedInteger('versao')->default(1);
            $table->unsignedInteger('simulado_versao')->nullable();
            $table->foreignId('atualizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('ativado_em')->nullable();
            $table->foreignId('ativado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['empresa_operadora_id', 'empresa_id'], 'ev_config_empresa_uq');
        });

        Schema::create('emissor_virtual_remetentes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->restrictOnDelete();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('numero', 20);
            $table->string('nome', 120);
            $table->foreignId('responsavel_id')->constrained('users')->restrictOnDelete();
            $table->boolean('ativo')->default(true);
            $table->timestamp('revogado_em')->nullable();
            $table->foreignId('criado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['empresa_operadora_id', 'empresa_id', 'numero'], 'ev_remetente_empresa_numero_uq');
            $table->index(['empresa_operadora_id', 'numero', 'ativo'], 'ev_remetente_numero_idx');
        });

        // Trilha de auditoria sem conteúdo de mensagens (D-09).
        Schema::create('emissor_virtual_eventos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->restrictOnDelete();
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->restrictOnDelete();
            $table->unsignedBigInteger('solicitacao_id')->nullable();
            $table->string('tipo', 60);
            $table->json('dados')->nullable();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->index(['empresa_operadora_id', 'empresa_id', 'created_at'], 'ev_eventos_empresa_idx');
            $table->index('solicitacao_id', 'ev_eventos_solicitacao_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('emissor_virtual_eventos');
        Schema::dropIfExists('emissor_virtual_remetentes');
        Schema::dropIfExists('emissor_virtual_configuracoes');
        Schema::dropIfExists('emissor_virtual_canais');
    }
};
