<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Atendimento como unidade (etapa 6a): começa na primeira mensagem, termina na despedida, por inatividade
        // ou na devolução do atendimento humano. Só referências e contadores, sem texto copiado.
        Schema::create('emissor_virtual_atendimentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_operadora_id')->constrained('empresas_operadoras')->cascadeOnDelete();
            $table->string('remetente_numero', 30);
            $table->boolean('simulacao')->default(false);
            $table->foreignId('empresa_id')->nullable()->constrained('empresas')->nullOnDelete();
            $table->dateTime('inicio');
            $table->dateTime('ultima_mensagem_em');
            $table->dateTime('fim')->nullable();
            $table->string('motivo_fim', 20)->nullable();
            $table->unsignedInteger('mensagens')->default(0);
            $table->unsignedInteger('chamadas_ia')->default(0);
            $table->timestamps();
            $table->index(['empresa_operadora_id', 'remetente_numero', 'simulacao', 'fim'], 'ev_atendimento_numero_idx');
            $table->index('updated_at', 'ev_atendimento_atualizado_idx');
        });
        Schema::table('emissor_virtual_mensagens', function (Blueprint $table) {
            $table->foreignId('atendimento_id')->nullable()->after('solicitacao_id')->constrained('emissor_virtual_atendimentos')->nullOnDelete();
        });
        Schema::table('emissor_virtual_escritorios', function (Blueprint $table) {
            $table->text('mensagem_encerramento')->nullable()->after('mensagem_nao_entendi');
        });
    }

    public function down(): void
    {
        Schema::table('emissor_virtual_escritorios', fn (Blueprint $table) => $table->dropColumn('mensagem_encerramento'));
        Schema::table('emissor_virtual_mensagens', function (Blueprint $table) {
            $table->dropConstrainedForeignId('atendimento_id');
        });
        Schema::dropIfExists('emissor_virtual_atendimentos');
    }
};
