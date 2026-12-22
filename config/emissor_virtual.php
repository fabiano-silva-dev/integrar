<?php

return [
    // Módulo inteiro (telas, webhook e filas). Desligado por padrão.
    'habilitado' => (bool) env('EMISSOR_VIRTUAL_HABILITADO', false),

    // Sem esta trava, a confirmação gera apenas o rascunho na Central; nada é transmitido ao portal.
    'emissao_real' => (bool) env('EMISSOR_VIRTUAL_EMISSAO_REAL', false),

    'webhook_secret' => env('EMISSOR_VIRTUAL_WEBHOOK_SECRET', ''),
    'webhook_url' => env('EMISSOR_VIRTUAL_WEBHOOK_URL', env('APP_URL', 'http://app:8000').'/webhooks/emissor-virtual'),
    'prefixo_instancia' => env('EMISSOR_VIRTUAL_PREFIXO_INSTANCIA', 'emissor-virtual'),

    'fila_mensagens' => env('EMISSOR_VIRTUAL_FILA_MENSAGENS', 'documentos'),
    'fila_emissao' => env('EMISSOR_VIRTUAL_FILA_EMISSAO', 'default'),

    // D-05: solicitação expira sem interação; o resumo vale poucos minutos para confirmar.
    'expiracao_solicitacao_minutos' => 120,
    'validade_resumo_minutos' => 10,

    // D-09: retenção de mídia e de texto.
    'retencao_midia_dias' => 7,
    'retencao_texto_dias' => 90,

    'midia' => [
        'max_bytes' => 10 * 1024 * 1024,
        'mimes_audio' => ['audio/ogg', 'audio/mpeg', 'audio/mp4', 'audio/aac', 'audio/wav', 'audio/webm', 'audio/amr'],
        'mimes_imagem' => ['image/jpeg', 'image/png', 'image/webp'],
        'mimes_pdf' => ['application/pdf'],
        'max_paginas_pdf' => 5,
    ],

    // D-10 e D-20: chaves da plataforma, Claude preferencial; Gemini e Groq como alternativas.
    'ia' => [
        'claude_api_key' => env('EMISSOR_VIRTUAL_CLAUDE_API_KEY', ''),
        'claude_modelo' => env('EMISSOR_VIRTUAL_CLAUDE_MODELO', env('CLAUDE_MODEL', 'claude-sonnet-5-5')),
        'gemini_api_key' => env('EMISSOR_VIRTUAL_GEMINI_API_KEY', ''),
        'gemini_modelo' => env('EMISSOR_VIRTUAL_GEMINI_MODELO', 'gemini-2.5-flash'),
        'groq_api_key' => env('EMISSOR_VIRTUAL_GROQ_API_KEY', ''),
        'groq_modelo' => env('EMISSOR_VIRTUAL_GROQ_MODELO', 'llama-3.3-70b-versatile'),
        'groq_modelo_transcricao' => env('EMISSOR_VIRTUAL_GROQ_TRANSCRICAO', 'whisper-large-v3-turbo'),
        // Limites diários de chamadas; a empresa pode ter limite menor na configuração.
        'limite_diario_empresa' => (int) env('EMISSOR_VIRTUAL_LIMITE_IA_EMPRESA', 100),
        'limite_diario_operadora' => (int) env('EMISSOR_VIRTUAL_LIMITE_IA_OPERADORA', 500),
        'timeout' => 30,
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
