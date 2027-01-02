<?php

return [
    // Liberação por escritório (desligado, somente rascunhos ou emissão real), chaves de IA, segredo e endereço do
    // webhook ficam em Administração › Configurações da plataforma, nunca no .env. Aqui só infraestrutura e padrões.
    'prefixo_instancia' => 'emissor-virtual',

    'fila_mensagens' => 'documentos',
    'fila_emissao' => 'default',

    // D-05: solicitação expira sem interação; o resumo vale poucos minutos para confirmar.
    'expiracao_solicitacao_minutos' => 120,
    'validade_resumo_minutos' => 10,
    // Lista com várias notas: conferir linha a linha leva mais tempo.
    'validade_resumo_lista_minutos' => 30,

    // D-09: retenção de mídia e de texto.
    'retencao_midia_dias' => 7,
    'retencao_texto_dias' => 90,

    'midia' => [
        'max_bytes' => 10 * 1024 * 1024,
        'mimes_audio' => ['audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/wav', 'audio/webm', 'audio/amr'],
        'mimes_imagem' => ['image/jpeg', 'image/png', 'image/webp'],
        'mimes_pdf' => ['application/pdf'],
        'mimes_planilha' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip', 'application/octet-stream',
            'application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office', 'text/plain', 'text/csv', 'application/csv'],
        'max_paginas_pdf' => 5,
    ],

    // D-10 e D-20: Claude preferencial; Gemini e Groq como alternativas. Chaves em Administração › Configurações da plataforma.
    'ia' => [
        'claude_modelo' => 'claude-sonnet-5-5',
        'gemini_modelo' => 'gemini-2.5-flash',
        'groq_modelo' => 'llama-3.3-70b-versatile',
        'groq_modelo_transcricao' => 'whisper-large-v3-turbo',
        // Etapa 6 (D-29): modelo que decide o caminho da mensagem; separado do de extração para ser avaliado à parte.
        'claude_modelo_decisao' => 'claude-sonnet-5-5',
        // Limite diário padrão por empresa (a configuração da empresa pode reduzir); o do escritório fica na liberação (D-32).
        'limite_diario_empresa' => 300,
        'timeout' => 30,
        // D-32: a decisão espera no máximo 8 s; passou disso, ou de 40 chamadas no atendimento, as regras respondem.
        'timeout_decisao' => 8,
        // Leitura de uma lista com várias notas (PDF ou foto).
        'timeout_lista' => 90,
        'decisoes_por_atendimento' => 40,
        'tamanho_mensagem_decisao' => 1500,
        // Nomes de clientes comparados pela IA em cada identificação; acima disso vão os de escrita mais próxima.
        'clientes_identificacao' => 1500,
        // Antes do SIM, a IA compara o resumo da nota avulsa com a conversa; só aponta o que destoar.
        'conferir_resumo' => true,
    ],

    // D-22: modelos de linguagem por segmento, sem parâmetros fiscais.
    'modelos' => [
        'clinica' => [
            'nome' => 'Clínica ou consultório',
            'versao' => 1,
            'contexto' => 'Atendemos consultas e sessões. Quando o pedido não indicar o serviço, use o serviço padrão. Não inclua informações clínicas na descrição da nota. Responda de forma objetiva e pergunte apenas o que faltar.',
            'aliases' => ['consulta', 'sessão', 'retorno', 'avaliação'],
        ],
        'agencia' => [
            'nome' => 'Agência ou consultoria',
            'versao' => 1,
            'contexto' => 'Prestamos serviços de consultoria e projetos, geralmente com cobrança mensal. Quando o pedido citar mensalidade, projeto ou consultoria, use o serviço correspondente. Confirme a competência quando o pedido mencionar outro mês.',
            'aliases' => ['mensalidade', 'consultoria', 'projeto', 'assessoria'],
        ],
        'oficina' => [
            'nome' => 'Oficina ou manutenção',
            'versao' => 1,
            'contexto' => 'Emitimos nota apenas da mão de obra. Peças e produtos não entram na NFS-e. Se o pedido mencionar peças, pergunte qual é o valor do serviço.',
            'aliases' => ['mão de obra', 'revisão', 'manutenção', 'conserto'],
        ],
        'servicos' => [
            'nome' => 'Serviços gerais',
            'versao' => 1,
            'contexto' => 'Os pedidos costumam vir como "emite nota para [cliente], [valor]". Use o serviço padrão quando nenhum outro for citado e pergunte apenas o que faltar.',
            'aliases' => ['serviço', 'atendimento'],
        ],
    ],
];
