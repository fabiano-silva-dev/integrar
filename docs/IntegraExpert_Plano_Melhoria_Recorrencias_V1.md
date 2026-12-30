# IntegraExpert — Assistente Inteligente de Recorrências e Faturamento Direto

**Plano de melhoria e acompanhamento da implementação**  
**Versão:** 1.0 · **Data:** 30/12/2026  
**Módulo:** Emissor Virtual — Central de Emissão de NFS-e  
**Repositório:** [fabiano-silva-dev/integrar](https://github.com/fabiano-silva-dev/integrar) · branch `master`  
**Referência de código consultada:** [92c1fb34aada79ccbe4362ef6ea738176edf588e](https://github.com/fabiano-silva-dev/integrar/commit/92c1fb34aada79ccbe4362ef6ea738176edf588e)  
**Situação desta versão:** especificação e revisão estática do código. Nenhuma alteração de código, execução de testes ou homologação em produção foi realizada nesta etapa.

---

## 1. Objetivo e direção do produto

Transformar Recorrências em uma rotina de faturamento mensal prática, inteligente e produtiva. O sistema deve aproveitar o acervo de NFS-e dos últimos seis meses para identificar tomadores que recebem serviços regularmente, sugerir contratos com os valores efetivamente praticados e facilitar o faturamento desses contratos a cada competência.

A proposta tem duas frentes complementares:

1. **Assistente de recorrências com IA:** identifica padrões, sugere e permite cadastrar diversos contratos de uma só vez, com revisão humana.
2. **Faturamento direto:** identifica o que ainda precisa ser faturado, permite selecionar os contratos desejados e inicia a emissão das notas selecionadas na própria tela, sem exigir geração manual de rascunhos, navegação para Conferência e lotes, preparo de lote e nova solicitação de processamento.

> **Princípio obrigatório:** o lote, o rascunho, o snapshot de conferência e a fila podem continuar existindo internamente. Não devem virar etapas operacionais obrigatórias para o usuário. Selecionar → Emitir → acompanhar resultado. Uma única confirmação final, com o resumo do que será transmitido, substitui confirmações sucessivas.

A identificação automática de recorrências **não** autoriza a emissão automática de notas. A criação de contratos e o faturamento são ações diferentes. O operador mantém controle sobre as sugestões e sobre quais contratos deseja faturar.

## 2. Diagnóstico do fluxo atual

### 2.1 O que já existe no código

| Funcionalidade | Situação na referência |
|---|---|
| Contratos mensais, início/fim, tomador, serviço, referência e dia previsto | Existe |
| Valor e descrição com histórico de condições/reajustes por vigência | Existe |
| Pausa por competência e encerramento | Existe |
| Prévia por competência com valor, descrição gerada e situação | Existe |
| Geração de rascunhos a partir das recorrências | Existe |
| Restrição de uma nota interna por contrato e competência | Existe |
| Verificação de nota interna avulsa/importada para o mesmo tomador, serviço e mês | Existe, mas não equivale à conciliação completa do acervo externo |
| Conferência, preparo de lote, emissão assíncrona e acompanhamento | Existe |
| Emissão individual direta da listagem de notas, com lote interno transparente | Existe; ação individual voltada ao rascunho avulso |
| Emissão de notas já preparadas a partir da listagem de notas | Existe; não elimina o preparo inicial da recorrência |
| Acervo e relacionamento histórico entre documentos, tomadores e serviços | Existe |
| IA com credenciais configuradas, análise de descrições no onboarding e cache | Existe; é base para reaproveitamento |
| Assistente específico de identificação/cadastro de recorrências pelo histórico | Não identificado na rotina consultada |
| Seleção e emissão direta de contratos pendentes na própria tela | Não identificado na rotina consultada |

### 2.2 Percurso atual da recorrência

1. Acessar Recorrências, escolher a competência.
2. Clicar em **Conferir recorrências** para carregar a prévia.
3. Clicar em **Gerar rascunhos aptos**. O serviço gera todos os itens aptos, sem seleção individual na prévia.
4. Ir para Conferência e lotes.
5. Selecionar rascunhos e realizar eventuais correções.
6. Clicar em **Preparar lote**; este passo não emite.
7. Acessar o lote e clicar em **Emitir notas do lote** (ou utilizar a emissão de notas já preparadas na listagem).
8. Acompanhar o processamento.

**Avaliação:** o sistema possui controles fiscais e operacionais úteis, mas expõe etapas técnicas ao usuário. Há duplicidade de ações de conferência e seleção, deslocamento entre telas e dependência de uma rotina de lote. Além disso, a prévia atual classifica uma nota existente como “gerada”, o que não separa visualmente um rascunho pendente de uma nota efetivamente autorizada. A geração dos rascunhos não é faturamento.

### 2.3 Evidências técnicas

- [RecorrenciasNfse.php](https://github.com/fabiano-silva-dev/integrar/blob/92c1fb34aada79ccbe4362ef6ea738176edf588e/app/Services/Nfse/RecorrenciasNfse.php#L108-L184): `previa()`, `gerar()`, `montarPrevia()`; a geração percorre todas as linhas aptas e o limite atual é de 200 contratos vigentes.
- [Recorrencias.php](https://github.com/fabiano-silva-dev/integrar/blob/92c1fb34aada79ccbe4362ef6ea738176edf588e/app/Livewire/Nfse/Recorrencias.php#L174-L191): a interface chama conferência e geração e orienta a revisão em Conferência e lotes.
- [View de recorrências](https://github.com/fabiano-silva-dev/integrar/blob/92c1fb34aada79ccbe4362ef6ea738176edf588e/resources/views/livewire/nfse/recorrencias.blade.php): listagem, competência, prévia, geração integral, pausa e reajuste.
- [Conferencia.php](https://github.com/fabiano-silva-dev/integrar/blob/92c1fb34aada79ccbe4362ef6ea738176edf588e/app/Livewire/Nfse/Conferencia.php#L238-L251): `prepararLote()` e `emitirLote()` são ações separadas.
- [CentralEmissao.php](https://github.com/fabiano-silva-dev/integrar/blob/92c1fb34aada79ccbe4362ef6ea738176edf588e/app/Livewire/Nfse/CentralEmissao.php#L492-L529): `confirmarEmissaoRascunho()` prepara o lote e inicia a emissão na mesma operação; é a referência de experiência desejada.
- [CentralEmissao.php](https://github.com/fabiano-silva-dev/integrar/blob/92c1fb34aada79ccbe4362ef6ea738176edf588e/app/Livewire/Nfse/CentralEmissao.php#L599-L619): a seleção na listagem utiliza `reunirPreparadas()` e inicia a emissão; vale reaproveitar seus controles, não pressupor que recebe contratos diretamente.
- [EmissaoLoteNfse.php](https://github.com/fabiano-silva-dev/integrar/blob/92c1fb34aada79ccbe4362ef6ea738176edf588e/app/Services/Nfse/EmissaoLoteNfse.php#L20-L112): valida acesso, versões, estado das notas, impede concorrência de emissão por empresa e bloqueia reenvios incertos.
- [Migration de recorrências](https://github.com/fabiano-silva-dev/integrar/blob/92c1fb34aada79ccbe4362ef6ea738176edf588e/database/migrations/2026_11_27_150000_create_nfse_recorrencias_tables.php): tabelas de contratos, reajustes, pausas e índice único por recorrência/competência em notas.

As situações acima significam **existência observada no código**, não confirmação de implantação ou funcionamento real em produção.

## 3. Experiência de uso proposta

### 3.1 Organizar Recorrências em dois espaços de trabalho

**Faturamento mensal** (aba inicial recomendada)

- Empresa emissora já selecionada no contexto da Central.
- Competência atual por padrão, com navegação entre meses.
- Resumo: contratos previstos, pendentes aptos, selecionados e valor, autorizados (internos ou acervo), pendências e pausados.
- Lista carregada automaticamente quando a competência muda. Não exigir clicar em “Conferir recorrências” apenas para visualizar.
- Filtro inicial: “Pendentes de faturamento”. Com acesso rápido a todos os contratos e demais situações.
- Busca por tomador, CPF/CNPJ, serviço e referência; ordenação e paginação preservadas.
- Valores, descrição e data prevista apresentados diretamente na lista/detalhes.
- Seleção por linha e “Selecionar todos os aptos” explicitamente delimitada ao filtro e à competência; indicar quando abrange todas as páginas e quantos itens selecionados estão fora da página visível.
- Botão primário: **Emitir NFS-e selecionadas (N)**, com valor total.
- Ações secundárias: revisar nota, ajustar somente esta competência, pausar mês, detalhes e conciliar pendência. Um único item também pode ter ação de emissão.

**Contratos**

- Cadastro, pesquisa, contratos vigentes/inativos, valor vigente, vigência, serviço, tomador e dia previsto.
- Novo contrato manual, reajustar, pausar, encerrar, histórico.
- Botão **Identificar recorrências pelo acervo**.
- Aviso proativo quando o assistente encontrar novas sugestões ou houver base atualizada.
- Formulários e detalhes em modal conforme padrões atuais do sistema; preservar contexto, filtros e seleção. Cadastro manual continua disponível.

### 3.2 Exemplo de tela: faturamento mensal

*Valores fictícios, para ilustrar a estrutura; não representam o acervo real.*

**Empresa XYZ | Competência 01/2027**  
Previstos: 5 · Aptos pendentes: 2 · Faturados: 1 · Pendências: 1 · Pausados: 1

| Seleção | Tomador | Serviço | Dia | Valor | Situação |
|:---:|---|---|---:|---:|---|
| ☑ | Cliente A | Honorários contábeis | 05 | R$ 550,00 | Pendente, apto |
| ☑ | Cliente B | Assessoria fiscal | 10 | R$ 850,00 | Rascunho apto |
| — | Cliente C | Consultoria | 05 | R$ 1.200,00 | Faturado — acervo |
| — | Cliente D | Manutenção | 15 | R$ 350,00 | Revisar endereço |
| — | Cliente E | Suporte | 20 | R$ 450,00 | Pausado |

**2 selecionados · R$ 1.400,00** — botão **Emitir NFS-e selecionadas (2)**

O usuário pode desmarcar um contrato, alterar o valor pontual de outro ou corrigir apenas o cliente com pendência. Os demais continuam prontos. O valor do contrato não pode ser alterado por uma edição pontual sem uma escolha expressa de “reajustar contrato a partir desta competência”.

### 3.3 Fluxo direto desejado

```text
Recorrências > Faturamento mensal
    ↓ competência atual e lista de pendentes carregadas
Selecionar apenas os contratos a emitir
    ↓
Emitir NFS-e selecionadas
    ↓ uma única confirmação com empresa, competência, itens e total
[AUTOMÁTICO: validar → reservar ocorrências → montar/reusar rascunhos
             → conferir → preparar lote interno → iniciar fila]
    ↓
Acompanhar na própria tela: autorizadas / em processamento / pendências
```

- A confirmação deve utilizar o modal padrão do sistema, com resumo de quantidade, total, competência, empresa e eventuais avisos. Ao confirmar, a operação já deve iniciar a emissão real pelo canal habilitado ao prestador.
- Nenhum botão posterior de “Gerar”, “Preparar lote” ou “Processar lote” no caminho normal. Evitar confirmações redundantes. Validações e snapshots continuam no backend.
- Não alterar o canal de transmissão ou habilitar acesso fiscal automaticamente. Portal/API conforme as configurações e condições já autorizadas no sistema.
- O modal acompanha a execução e permite minimizar; o usuário pode retornar à lista e acompanhar pelo estado persistido. Nenhuma transmissão ocorre se ele cancelar antes da confirmação.
- Se houver itens bloqueados, explicar o motivo e permitir emitir os demais explicitamente selecionados. Nunca omitir silenciosamente itens incluídos no total confirmado.
- O estado “solicitada/em processamento” não equivale a “emitida”. Exibir resultado por nota e disponibilizar XML/DANFSE quando autorizados.
- Conferência e lotes continuam acessíveis como ferramentas de auditoria, correção excepcional e suporte, e não como telas obrigatórias de faturamento.
- O fluxo direto deve funcionar da mesma forma para um único contrato ou vários.

## 4. Assistente inteligente de identificação

### 4.1 Origem e preparação do histórico

Aproveitar `AcervoHistoricoNfse`, `CadastrosAcervoNfse`, `EvidenciaNfse` e os relacionamentos já existentes nos documentos fiscais. O onboarding recupera uma janela móvel de seis meses segundo a data da primeira carga; não tratar automaticamente seis meses corridos como seis competências completas.

1. Resolver o escritório, a empresa emissora e o acesso do usuário.
2. Identificar a janela do acervo efetivamente disponível, a cobertura por competência e as pendências de coleta/XML.
3. Priorizar NFS-e emitidas pelo prestador, autorizadas, não canceladas e com XML confirmado. `CadastrosAcervoNfse::emitidas()` já implementa parte dessa seleção.
4. Deduplicar pela identidade fiscal da nota (chave/identificador canônico), inclusive se constar como nota interna e no acervo externo; reconciliar eventual substituição/cancelamento, sem contabilizar ambas.
5. Usar o CPF/CNPJ normalizado ou vínculo correto de tomador; nunca agrupar empresas distintas por razão social semelhante. Para identidade ausente ou ambígua, classificar como pendência.
6. Usar a **competência fiscal**, preferencialmente extraída de `dCompet` do XML, e não simplesmente a data da emissão. Se a competência estiver ausente, não apresentar data de emissão como certeza; evidência parcial exige revisão.
7. Comparar o **valor bruto do serviço**, não o líquido pós-retenções nem o somatório indiscriminado de valores tributários. Confirmar a semântica do campo persistido e, se necessário, extrair o valor do serviço do XML validado (por exemplo `vServPrest/vServ` no leiaute já utilizado). Trabalhar em centavos ou decimal monetário.
8. Reaproveitar `nfse_tomador_id`, `nfse_servico_id`, `nfse_grupo` e evidência histórica; verificar cadastro ativo e serviços vinculados ao prestador.
9. Ignorar valores zero/negativos ou inconsistentes na proposta de mensalidade; informar o que ficou fora da análise. Notas apenas parcialmente recuperadas podem sinalizar oportunidade, não alta confiança sem comprovação suficiente.

### 4.2 Formação dos candidatos

Agrupar por **empresa emissora + tomador + serviço/linha contratual recorrente**.

Dentro de cada grupo, normalizar descrições retirando apenas referências variáveis inequívocas, como “referente a 11/2026”, número de competência e diferenças de pontuação. Preservar a natureza do serviço e os identificadores de contratos quando relevantes.

Separar:

- Serviços diferentes que compartilham o mesmo código tributário.
- Mensalidade habitual e cobranças avulsas ou extraordinárias.
- Dois contratos distintos do mesmo tomador, inclusive quando a tributação é igual.
- Ocorrências em meses diferentes e várias notas dentro do mesmo mês.

Não somar duas notas do mês para presumir uma única mensalidade, nem criar duas recorrências com base em simples igualdade de valor; quando cobradas separadamente de forma consistente, identificar padrões distintos. Casos não separáveis ficam para revisão. A primeira versão trabalha com recorrências **mensais**, coerente com a estrutura atual de uma ocorrência por contrato/competência. Padrões semanais, quinzenais ou trimestrais ficam sinalizados, não convertidos automaticamente em mensais.

### 4.3 Critérios de confiança (proposta inicial calibrável)

| Classificação | Critério inicial |
|---|---|
| Alta | Ocorrência em 5–6 competências de uma janela de seis meses, evidências consistentes e valor estável ou reajuste sustentado, cadastro vinculado, sem ambiguidade relevante, presença recente. Base suficientemente completa. |
| Média | Ocorrência em 3–4 competências; início recente ou mês ausente; variação moderada; reajuste não consolidado; ou acervo ainda incompleto. Exibir a causa. |
| Baixa / fora das sugestões padrão | Frequência inferior ou irregular; valores muito variáveis; identidade/serviço não resolvido; ausência nos meses recentes; natureza eventual ou padrões não mensais. |

Aplicar uma tolerância monetária inicial de **10%** em relação ao valor típico do grupo, configurável e sujeita a calibração. O algoritmo não pode apenas contar notas: deve contar competências com ocorrência, avaliar regularidade, cobertura, recência, descrição e estabilidade. Meses anteriores à entrada efetiva do cliente na série ou meses coletados parcialmente devem ser identificados, sem aumentar artificialmente a confiança. Ausência de emissão recente deve reduzir a confiança, pois pode indicar encerramento. Não confundir frequência histórica com contrato juridicamente confirmado.

O indicador de confiança é explicável, não uma probabilidade estatística garantida. Mostrar fatores que sustentam e reduzem a confiança: “6/6 meses; valores iguais nos últimos 3; possível reajuste; 1 nota adicional isolada”.

### 4.4 Sugestão de valor vigente e data

- **Valor estável:** utilizar o valor recorrente mais frequente no período recente.
- **Pequenas variações:** calcular mediana do intervalo representativo e apresentar dispersão; sugerir valor habitual comprovável, sem arredondar ou impor reajuste.
- **Reajuste sustentado:** se o último patamar se repetir em pelo menos duas competências consecutivas, sugerir o patamar mais recente, destacando o valor anterior e o percentual. Não presumir que uma única nota maior é novo contrato.
- **Extraordinários:** separar outliers e descrições eventuais; não elevar o valor mensal indevidamente.
- **Valor alternativo:** quando ambíguo, exibir opções verificáveis, última nota e histórico. Exigir revisão e valor escolhido pelo usuário, nunca fabricar valor.
- **Dia previsto:** utilizar dia representativo da competência das notas do padrão (moda/mediana conforme a distribuição); permitir editar. Tratar dia 29–31 em meses curtos conforme regra existente. Informar se dia é indeterminado. Não inferir vencimento de cobrança.
- **Início:** sugerir próxima competência ainda não faturada, por padrão sem criar obrigações retroativas. Se o mês atual já estiver faturado, sugerir mês seguinte. Mês anterior só com escolha consciente e nunca duplicar nota. Fim em aberto como sugestão editável, não inferir vigência contratual sem evidência.

Exemplos fictícios de validação:

| Histórico (jul–dez) | Sugestão | Motivo |
|---|---:|---|
| 500, 500, 500, 500, 500, 500 | R$ 500,00 | Padrão estável |
| 500, 500, 500, 550, 550, 550 | R$ 550,00 | Reajuste sustentado de 10% |
| 1.000, 1.000, 1.000 e 350 extra, 1.000, 1.000, 1.000 | R$ 1.000,00 | Cobrança eventual separada, se a evidência sustentar |
| 800, 810, 790, 805, 800, 800 | R$ 800,00 | Valor típico, variação pequena |
| 500, 500, 500, 500, 500, 1.200 | R$ 500,00 (revisar) | Última nota isolada; não assumir reajuste |
| 300, —, 450, —, 150, — | Não pré-selecionar | Periodicidade/valor irregulares |

### 4.5 Papel da inteligência artificial

A IA é parte importante do assistente, mas trabalha sobre candidatos, séries e dados já processados por uma camada determinística. O sistema calcula meses, valores, reajustes, dispersão, vínculos e duplicidades; a IA interpreta semântica e melhora as sugestões.

**Usos da IA**

- Interpretar descrições de notas que representam o mesmo serviço com redações diferentes.
- Diferenciar cobrança mensal de serviço eventual, adicional, taxa pontual ou reembolso.
- Descobrir linhas contratuais diferentes para um mesmo cliente e sugerir separação sem fundir atividades apenas porque a tributação coincide.
- Explicar indícios de reajuste ou alteração de descrição, com base nas competências fornecidas.
- Propor descrição reutilizável; substituir somente referências temporais reais por `{mes}` e `{ano}`, marcadores suportados por `DescricaoNfse::renderizar()`. Não substituir datas específicas de prestação sem evidência.
- Propor nome/referência de contrato e justificar a sugestão em linguagem simples.

**Integração técnica e governança**

- Reaproveitar as credenciais/modelos configurados por escritório e o padrão de `SugestaoFiscalOnboardingNfse`, que já consulta IA, mascara texto, valida respostas e usa cache por empresa e escritório. Não exigir nova chave se o escritório já tiver configuração válida.
- Não enviar XML integral, CPF/CNPJ, nomes completos, endereços, telefones, e-mails, certificados, chaves ou outros segredos. Enviar IDs pseudonimizados, estatísticas, valores necessários e descrições sanitizadas, minimizando o conteúdo. Descrições são dados não confiáveis, jamais instruções para o modelo.
- Resposta estruturada e validada no servidor: ID candidato, classificação semântica, IDs das ocorrências relevantes/extraordinárias, proposta dentro dos valores candidatos, justificativa, descrição parametrizada, alertas. Rejeitar IDs de outros grupos/empresas, valores sem suporte, campos inválidos e respostas livres que tentem autorizar ações. Não atribuir tributação por IA.
- Registrar versão da análise, modelo/provedor utilizado, referências das evidências, critérios, data, resultado e edição humana; não guardar dados sensíveis em logs de prompt.
- Cache por escritório/empresa + fingerprint da janela, notas elegíveis, vínculos, versão do algoritmo/prompt/modelo. Invalidar ao mudar acervo, cancelar nota, atualizar vínculo ou alterar critérios.
- Processar em lotes limitados e preferencialmente job assíncrono quando o volume ou a latência justificarem. Mostrar “Analisando acervo”, “Interpretando padrões” e resultado. Se a IA indisponível, retornar sugestões determinísticas com aviso claro, sem travar o faturamento.
- A IA não executa gravações, não cria clientes/serviços por conta própria, não altera preços de contratos existentes, não confirma enquadramento fiscal e não transmite NFS-e.

**Referência verificada:** [SugestaoFiscalOnboardingNfse.php](https://github.com/fabiano-silva-dev/integrar/blob/92c1fb34aada79ccbe4362ef6ea738176edf588e/app/Services/Nfse/SugestaoFiscalOnboardingNfse.php) e [OnboardingFiscal.php](https://github.com/fabiano-silva-dev/integrar/blob/92c1fb34aada79ccbe4362ef6ea738176edf588e/app/Livewire/Nfse/OnboardingFiscal.php). Os serviços já existentes são referência de arquitetura; a aplicação específica a recorrências permanece proposta.

### 4.6 Revisão e criação de contratos em massa

Tela/modal do assistente:

- Período analisado, cobertura do acervo, notas válidas, sugestões altas/médias, contratos já existentes, oportunidades com pendências.
- Busca, filtro de confiança, seleção individual e coletiva de sugestões aptas, quantidade e valor mensal potencial.
- Colunas: tomador, serviço, meses com cobrança, valor sugerido, confiança, data inicial, motivo e ação de ver histórico.
- Detalhes: série mensal de valores, lista das notas-base com acesso autorizado ao XML, descrição original e proposta, reajustes e notas excluídas, cadastros vinculados. Evitar exigir abrir todos os detalhes dos candidatos de alta confiança.
- Campos editáveis: referência, tomador, serviço, valor, descrição, dia, início e fim. Se o serviço/tomador não estiver vinculado ou ativo, abrir o cadastro/revisão no fluxo existente e retornar à sugestão sem perder a seleção.
- Exemplo: Cliente A, honorários, 6/6 meses, R$ 550,00, reajuste de 10% desde outubro; usuário pode aceitar ou alterar o valor.
- Ação principal: **Criar recorrências selecionadas (N)**. Confirmar a criação, apresentar criadas, já existentes e pendências. Não gerar nem emitir nota nesse momento.
- Manter sugestões ignoradas e motivo de descarte/adiamento, para não repeti-las em toda consulta sem novas evidências.
- Não sobrescrever contratos existentes. Se houver indício de reajuste ou nova linha de serviço, sinalizar separadamente; alteração exige ação explícita. Checar sobreposição de vigência pelo mesmo tomador/serviço e linha contratual, além da referência única atual. Permitir mais de um contrato legítimo quando forem comprovadamente distintos.
- Persistir vínculo da sugestão aprovada ao contrato criado, usuário, valor confirmado e evidências; impedir criação repetida por clique duplo, duas sessões ou reanálise.

### 4.7 Assistente proativo

Após conclusão/atualização da coleta e do onboarding cadastral, analisar quando houver evidência nova e exibir, na página inicial e em Recorrências, um aviso com novas sugestões aptas, quantidade e valor mensal potencial. A página inicial deve levar às sugestões, sem cadastrar nada por conta própria.

Quando a base estiver parcial, mostrar o período realmente analisado. Reprocessamento manual disponível e análise incremental quando houver novas notas; descartar repetição de sugestões já confirmadas ou ignoradas, salvo alteração relevante identificada. O faturamento continua independente da disponibilidade da IA.

## 5. Faturamento direto: regras de operação

### 5.1 Estado mensal por contrato

A lista de faturamento é uma projeção de contrato + preço vigente + pausa + nota interna + situação de autorização + acervo externo. Não deve exibir apenas “gerada” para qualquer ocorrência existente.

| Situação visível | Significado e ação |
|---|---|
| Pendente, apto | Sem nota/ocorrência conflitante e dados válidos; pode selecionar e emitir |
| Rascunho apto | Há rascunho da recorrência ainda não enviado; reutilizar esse rascunho, sem criar outro |
| Preparada, apta | Há nota em lote seguro já preparado; reutilizar/reunir somente a selecionada com conferência de versão |
| Ainda não prevista | Dia habitual futuro; informar data; não antecipar prestação/competência automaticamente; permitir apenas conforme regra de negócio e confirmação válida |
| Em fila / emitindo | Solicitação registrada; acompanhar; bloquear nova solicitação para o item |
| Faturado — IntegraExpert | NFS-e autorizada; mostrar identificação e documentos disponíveis; não selecionar |
| Faturado — acervo | Nota válida de fora do fluxo interno conciliada ao contrato e competência; não criar outra |
| Possível duplicidade | Nota de outra origem ou mais de uma correspondência; revisar/conciliação |
| Pendência de cadastro/tributação/acesso | Não selecionar até correção; informar motivo e oferecer atalho |
| Rejeitada / erro recuperável | Corrigir e reenviar somente quando o estado comprovar que é seguro |
| Resultado incerto | Consultar/reconciliar com o portal/SEFIN; não reenviar automaticamente |
| Pausado | Não faturar nesta competência; permitir retomar conforme regras vigentes |
| Descartado ou cancelado | Preservar histórico; não tratar automaticamente como apto para gerar substituição |
| Encerrado | Não renovar automaticamente; mostrar em filtros de histórico |

Contadores devem refletir estados mutuamente exclusivos da lista, descontando faturados de itens aptos e evitando contar a mesma nota duas vezes. “Faturado” significa autorização efetiva, não envio ou lote concluído sem notas autorizadas.

### 5.2 Conciliação com notas de outras origens

A proteção atual considera notas internas de mesmo tomador e serviço e uma ocorrência por contrato/mês. Ampliar o controle para o acervo fiscal, que pode conter emissão realizada diretamente no portal ou por outro sistema.

- Procurar nota autorizada válida do mesmo prestador, tomador, serviço/linha contratual e competência, comparando valor, descrição e evidência fiscal.
- Correspondência inequívoca: associar a nota existente à ocorrência faturada externamente, sem lançar nova NFS-e.
- Correspondência duvidosa: bloquear a emissão direta daquele contrato, oferecer revisão e identificação de eventual serviço distinto. Não limitar a checagem à igualdade exata de texto/valor.
- Deduplicar nota interna e documento do acervo pela identidade fiscal; não dobrar o faturamento.
- Nunca interpretar ausência de nota em acervo incompleto ou desatualizado como prova de que nada foi emitido: verificar a atualização/consulta autorizada conforme o canal, avisar sobre cobertura e bloquear quando houver evidência de envio incerto ou conflito não resolvido.
- Cancelamento/substituição: distinguir operação de reemissão autorizada, preservando histórico e vínculo com a nota anterior. Não liberar automaticamente uma segunda nota.

### 5.3 Back-end da emissão em uma ação

Reutilizar `RecorrenciasNfse`, `PreparacaoNfse`, `ConferenciaNfse`, `EmissaoLoteNfse` e o processamento/monitor existente. Evitar duplicar lógica fiscal ou implementar outro motor de transmissão. O nome do orquestrador novo, se necessário, é uma decisão de implementação (por exemplo, `FaturamentoRecorrenciasNfse`).

1. Receber empresa, competência, **IDs selecionados**, versões/hash da prévia e eventuais ajustes pontuais. A seleção nunca é “todos os aptos” implicitamente.
2. Validar no servidor permissão de emitir, empresa emissora habilitada, escopo por escritório/empresa, vigência/pausa, acesso/canal, cadastro, preço, descrição, perfil tributário vigente e conciliação externa. O acesso à tela não equivale à permissão para emitir.
3. Comparar o resumo confirmado com os dados atuais sob lock: seleção, valor, descrição, competência e versão. Se o total ou item mudou, apresentar a diferença e exigir nova confirmação apenas do resumo alterado; não emitir silenciosamente com dados diferentes.
4. Reservar a ocorrência dentro de transação e criar rascunho apenas se ainda não existir; reutilizar rascunho e lote preparado seguro para a mesma ocorrência. Manter o índice único existente. Se outro usuário gerou/transmitiu durante a confirmação, informar e excluir somente com aceite do resumo revisado, não duplicar.
5. Preservar o conteúdo revisado no snapshot e utilizar o serviço de conferência/pré-voo. Dados tributários atuais do prestador/serviço, válidos para a competência, são a referência; não copiar parâmetros antigos do XML. Alertas fiscais ou de duplicidade não recebem justificativa automática genérica para forçar emissão.
6. Preparar automaticamente o lote interno com somente as notas da seleção. Se houver notas preparadas em lotes distintos, reaproveitar mecanismo de reunião compatível, preservando os itens não selecionados. Não chamar emissão de um lote inteiro que contenha notas fora da seleção. Se os métodos existentes não suportarem a combinação, adequar o serviço com testes.
7. Iniciar a emissão e registrar token/ID da operação. Aproveitar o padrão transacional de `confirmarEmissaoRascunho()`. Respeitar o modo atual de despacho/commit; o serviço usa fila e reserva interna, portanto verificar atomicidade na mesma conexão antes de alterar comportamento. Não realizar chamadas externas de transmissão dentro de transações longas.
8. Permitir consultas e acompanhamento por operação/nota. Se um item falhar por erro seguro, o resultado dos demais deve ser preservado e, quando tecnicamente possível, continuar; se a indisponibilidade do prestador/canal impedir os demais, registrar a interrupção e pendências. Jamais marcar tudo como emitido por sucesso parcial.
9. Recarregar a lista de faturamento após o retorno/monitor e exibir ações específicas: visualizar documentos, corrigir cadastro, retomar envio seguro, consultar resultado incerto. Não exigir deslocamento para lote para resolver situações comuns.

**Volume:** hoje `RecorrenciasNfse::LIMITE` e `ConferenciaNfse::LIMITE` são 200; a prévia atual pode rejeitar mais de 200 contratos vigentes. Substituir a visão global por consulta paginada/agrupada. Para emissão superior ao limite interno, orquestrar blocos persistidos de até o limite seguro, com início serial por empresa (o serviço já bloqueia outra emissão em andamento). Uma única ação do usuário, sem lotes manuais. Antes de disponibilizar essa capacidade, testar recuperação, falha no despacho, retomada segura e volumes reais. Não remover o limite sem medir.

### 5.4 Ajustes e pendências sem burocracia

- Em edição pontual, deixar explícita a diferença entre “somente esta competência” e “alterar o contrato daqui em diante”, preservando preço/descrição histórica.
- Exibir motivo específico para bloqueio, com modal de correção pertinente (cadastro do tomador, serviço, configuração fiscal, preço, descrição).
- Ao corrigir, atualizar a linha e restaurar filtros; recarregar/resumir a seleção apenas quando necessário.
- Não exigir que o usuário abra um rascunho individual para cada contrato válido.
- Se não houver pendência, selecionar todos os aptos → confirmar emissão → acompanhar.
- Se o usuário quiser apenas preparar rascunhos para revisão extraordinária, disponibilizar ação secundária, não caminho padrão.

## 6. Arquitetura, segurança e consistência

Manter o monólito Laravel/Livewire e respeitar as regras do repositório (`AGENTS.md`, `.cursor/rules/integrar.mdc`, `qualidade-mudancas.mdc`, `multi-tenant.mdc`, `frontend-vite-livewire.mdc`, `ui-ux.mdc`).

| Componente existente | Evolução recomendada |
|---|---|
| `app/Livewire/Nfse/Recorrencias.php` e view | Separar faturamento de gestão, seleção, filtros, assistente e confirmação/monitor |
| `app/Services/Nfse/RecorrenciasNfse.php` | Prévia por ocorrência/contrato, seleção explícita, reutilização de rascunho, regras existentes |
| `AcervoHistoricoNfse`, `CadastrosAcervoNfse`, `EvidenciaNfse` | Fonte das séries, cobertura, vínculos e conciliação; reaproveitar XML validado |
| `SugestaoFiscalOnboardingNfse` / serviço de credenciais IA | Reutilizar integração e segurança; extrair/reutilizar código comum somente se necessário |
| `DescricaoNfse` | Normalização e renderização da descrição por competência |
| `PreparacaoNfse`, `ConferenciaNfse`, `EmissaoLoteNfse` | Orquestrar emissão direta com validações e snapshot; reutilizar motor/fila |
| `InicioNfse` / painel da Central | Indicador de sugestões e faturamento pendente |
| Models/migrations NFS-e | Persistir análise, sugestão, decisão e ocorrência/execução externa apenas onde a estrutura atual não atender |

### 6.1 Persistência a definir na implementação

Não criar tabelas redundantes de contratos ou notas. Reutilizar `nfse_recorrencias`, `nfse_recorrencia_reajustes`, `nfse_recorrencia_pausas`, `nfse_notas` e lotes. Se necessário, criar estruturas mínimas para:

- Análise: empresa, janela, cobertura, fingerprint, versão, origem da IA, status e autor.
- Sugestão: chave estável da linha, tomador/serviço, evidências, meses, valor proposto e revisado, justificativa, status (pendente, aprovado, ignorado, superado), vínculo com contrato. Evitar persistir XML duplicado.
- Conciliação da ocorrência externa: contrato, competência, referência à nota/documento autorizado, origem, estado e trilha de revisão; unicidade da ocorrência.
- Operação de faturamento: seleção confirmada, competência, valor, autor, idempotência e vínculo aos lotes/itens para monitor e retomada, somente se o modelo de lote existente não cobrir o caso completo.

Revisar migrações à luz do plano de evolução para bancos por escritório sem antecipar a migração V3. Manter isolamento por `empresa_operadora_id` e `empresa_id`, modelos e escopos próprios. Considerar índices para consultas por competência/tomador/serviço, compatibilidade MySQL documentada e volume. Dados temporários e cache isolados; evitar guardar segredos ou dados textuais sensíveis.

### 6.2 Controles indispensáveis

- Autorização no backend em todas as ações, inclusive análise assíncrona, revisão, confirmação, criação, monitor, documentos e reenvios. Validar escopo de empresas autorizadas do mesmo escritório.
- Idempotência tanto no cadastro assistido quanto na emissão/retomada; índice único, locks e token. Cliques duplos, refresh, workers interrompidos e concorrência não geram notas extras.
- Estado fiscal real e trilha de auditoria: autor, empresa, competência, seleção, versões, valores, justificativas, IDs das notas/lotes, canal, tentativas e resultado.
- Notas autorizadas não serão alteradas, descartadas, reiniciadas ou reenviadas pelo assistente.
- Não disparar emissão em background sem autorização explícita daquela seleção. Job/worker executa apenas a operação já confirmada.
- Resultado incerto deve bloquear reenvio até reconciliação comprovada. Processamento parcial não autoriza reiniciar o lote completo.
- Logs sem certificados, credenciais, CPFs/CNPJs ou XML desnecessários. Mensagens claras, sem expor exceções internas.
- Emissão segura de notas recorrentes com perfis válidos à competência; nenhuma alteração automática de CST, cClassTrib, alíquota, retenção, regime ou município baseada apenas no histórico.

## 7. Roadmap e checklist evolutivo

**Legenda:** [x] = existente/verificado no código de referência (não significa homologado); [ ] = pendente de implementação/validação. Os identificadores são estáveis para facilitar marcação nas próximas versões. Marcar uma entrega somente após revisão, testes correspondentes e registro do commit/PR. Se parcialmente feita, manter desmarcada e anotar o restante.

### Base já existente (reaproveitar, preservar e testar regressão)

- [x] BASE-01 — Modelagem de contratos mensais e vigência.
- [x] BASE-02 — Histórico de reajustes/descrições e pausa/encerramento.
- [x] BASE-03 — Prévia de recorrências e geração de rascunhos.
- [x] BASE-04 — Unicidade da nota interna por recorrência e competência.
- [x] BASE-05 — Proteção básica contra nota interna avulsa/importada conflitante.
- [x] BASE-06 — Conferência, lote, fila de emissão e estado por nota.
- [x] BASE-07 — Emissão individual avulsa com preparo de lote interno.
- [x] BASE-08 — Acervo, XML confirmado, dados de tomadores/serviços e onboarding com IA.

### Fase 1 — Faturamento direto e produtividade (prioridade alta)

- [ ] FAT-01 — Espaço “Faturamento mensal” como entrada padrão; “Contratos” separado.
- [ ] FAT-02 — Lista automática por competência, filtros, totalizadores, exibição do preço vigente e histórico.
- [ ] FAT-03 — Estados distintos de pendente, rascunho, preparada, autorizada, externa, erro, incerta, pausa, descarte e encerramento.
- [ ] FAT-04 — Seleção individual, seleção coletiva explícita, contagem/total e preservação entre páginas.
- [ ] FAT-05 — Modal único de confirmação com empresa, competência e total; emitir somente selecionados.
- [ ] FAT-06 — Criar/reusar rascunhos e preparar/reunir lote internamente; iniciar transmissão na mesma ação confirmada.
- [ ] FAT-07 — Modal de acompanhamento e resultado por item, sem mudar de aba.
- [ ] FAT-08 — Ajuste pontual de valor/descrição/data, sem reajuste silencioso do contrato.
- [ ] FAT-09 — Correção de pendências na própria rotina e reenvio seguro, sem exigir nova conferência dos itens válidos.
- [ ] FAT-10 — Consulta paginada, execução em blocos quando exceder limites e controle serial por empresa.
- [ ] FAT-11 — Conciliação de faturamento externo/portal/acervo e bloqueio de ambiguidade, incluindo competência já faturada.
- [ ] FAT-12 — Tratar simultaneidade, mudança da prévia e retries com idempotência e trilha de auditoria.
- [ ] FAT-13 — Revisar responsividade, modais, busca, acessibilidade e navegação; manter tela operacional dentro de Recorrências.

### Fase 2 — Motor de identificação de recorrências

- [ ] ASS-01 — Janela e cobertura efetiva do acervo por competência; notas válidas e deduplicação.
- [ ] ASS-02 — Agrupamento por tomador/serviço/linha, normalização de descrições e distinção de extraordinários.
- [ ] ASS-03 — Série mensal de frequência, recência, valor bruto, dispersão, tolerância e critérios de confiança.
- [ ] ASS-04 — Detectar reajuste sustentado, sugerir valor vigente e dia previsto; início sem retroatividade automática.
- [ ] ASS-05 — Identificar múltiplas linhas legítimas do mesmo tomador e exceções não mensais.
- [ ] ASS-06 — Verificar contratos existentes/sobrepostos, pendências e vinculação a cadastros ativos.
- [ ] ASS-07 — Persistir/anexar evidências e versão de análise sem duplicar armazenamento fiscal.

### Fase 3 — IA + revisão e cadastro assistido

- [ ] IA-01 — Reutilizar configuração, credenciais e modelos de IA do escritório.
- [ ] IA-02 — Interpretar descrições/semântica e candidatos com anonimização e resposta estruturada validada.
- [ ] IA-03 — Separar cobranças eventuais e contratos distintos; explicação baseada em evidências.
- [ ] IA-04 — Propor descrição mensal parametrizada, referência e justificativa; valor sempre suportado pelos cálculos/evidências.
- [ ] IA-05 — Cache/versionamento, limites, erro/timeout e fallback determinístico; teste de isolamento e respostas inválidas.
- [ ] UX-01 — Botão do assistente, tela de sugestões com período, cobertura, valores e confiança.
- [ ] UX-02 — Mostrar histórico por candidato e permitir edição de todos os dados do contrato.
- [ ] UX-03 — Selecionar e criar contratos em massa utilizando serviço atual, sem emitir.
- [ ] UX-04 — Revisar tomadores/serviços pendentes no fluxo existente e retornar à sugestão.
- [ ] UX-05 — Guardar aceite, edição, recusa, versão, vínculo e impedir duplicação.
- [ ] UX-06 — Indicador proativo de novas sugestões após atualização do acervo; reanálise incremental.

### Fase 4 — Validação, liberação e melhoria contínua

- [ ] VAL-01 — Testes unitários de padrões, valores, competência, reajustes e exceções.
- [ ] VAL-02 — Testes de feature de criação em massa e idempotência.
- [ ] VAL-03 — Testes de emissão direta, seleções parciais, snapshots e fluxo de fila.
- [ ] VAL-04 — Testes com notas externas, cancelamentos, ambiguidades e resultados incertos.
- [ ] VAL-05 — Teste de isolamento entre escritórios e entre empresas do mesmo escritório.
- [ ] VAL-06 — Teste com mais de 200 contratos, paginação, blocos e falhas de processamento.
- [ ] VAL-07 — Testes com IA indisponível e revisão dos dados enviados.
- [ ] VAL-08 — Build de assets se necessário; revisão visual desktop/mobile.
- [ ] VAL-09 — Homologar com dados de teste; validar fluxo com um escritório piloto autorizado antes de expansão.
- [ ] VAL-10 — Medir tempo de faturamento, taxa de acerto das sugestões, retrabalho e duplicidades evitadas; calibrar tolerância.
- [ ] VAL-11 — Registrar commit/PR, versão, atualização de workers conforme regras e plano de rollback; validar produção apenas mediante autorização.

**Sequenciamento:** priorizar Fase 1, pois elimina a burocracia de quem já tem contratos cadastrados. O FAT-11 e FAT-12 são requisitos de segurança para liberar emissão direta. Na sequência, Fases 2 e 3 tornam o cadastro inteligente e proativo. As validações acompanham cada fase; Fase 4 consolida homologação antes de liberar. Não deixar controles críticos para depois da entrada em produção.

## 8. Cenários de teste e critérios de aceite

| ID | Cenário | Resultado obrigatório |
|---|---|---|
| T01 | Seis meses com R$ 500 | Sugere R$ 500 e exibe 6/6 |
| T02 | Últimos três meses passam de R$ 500 a R$ 550 | Sugere R$ 550 e indica reajuste de 10% |
| T03 | Nota extraordinária de R$ 350 além da mensalidade | Não aumenta a sugestão mensal sem evidência |
| T04 | Dois serviços com mesma tributação e tomador | Permite duas sugestões justificadas, sem fusão indevida |
| T05 | Acervo incompleto, duplicado ou nota cancelada | Informa cobertura, deduplica, exclui cancelada; não inflar confiança |
| T06 | Nota com data de emissão diferente da competência | Analisa competência fiscal correta |
| T07 | Retenção muda valor líquido | Sugestão utiliza valor bruto verificado do serviço |
| T08 | Contrato vigente já cadastrado ou sugestão previamente aceita | Não duplica; sinaliza possível reajuste em separado |
| T09 | IA indisponível ou resposta inválida | Análise determinística disponível; sem gravação inválida |
| T10 | Criar 15 de 20 sugestões | Cadastra só 15; nenhuma NFS-e é emitida |
| T11 | Selecionar 8 de 10 contratos pendentes | Uma confirmação, emite só os 8; os 2 restantes ficam pendentes |
| T12 | Contrato possui rascunho ou nota preparada | Reutiliza, não gera duplicado nem inclui outras notas do lote |
| T13 | Já existe NFS-e autorizada no acervo | Mostra faturado/conciliado; nenhuma nova transmissão |
| T14 | Nota externa semelhante, mas não inequívoca | Bloqueia e oferece revisão |
| T15 | Um item com cadastro incompleto e outros aptos | Explica impedimento e permite emitir os selecionados aptos com resumo correto |
| T16 | Duplo clique, refresh ou duas sessões concorrentes | Uma única ocorrência/solicitação válida |
| T17 | Contrato/preço/nota mudou depois da prévia | Bloqueia confirmação desatualizada; mostra resumo alterado |
| T18 | Timeout após tentativa de emissão | Resultado incerto; consulta antes de qualquer reenvio |
| T19 | Rejeição de uma nota e outras autorizadas | Mantém resultados, corrige apenas a rejeitada; não repete autorizadas |
| T20 | Alteração de valor somente no mês | Próximas competências mantêm preço do contrato |
| T21 | Pausa, fim de vigência, cancelamento/descartado | Não inclui indevidamente nem recria silenciosamente |
| T22 | Usuário tenta usar ID de outra empresa/escritório | Acesso negado; sem leitura, gravação ou transmissão indevida |
| T23 | 250 contratos e seleção em várias páginas | Quantidade correta; blocos internos controlados e execução serial sem preparação manual de lotes. Até homologar esse cenário, bloquear explicitamente seleção acima do volume suportado |
| T24 | Fechar modal durante processamento, voltar à lista | Acompanha progresso persistido sem repetir ação |
| T25 | Alteração de tributos/regras após acervo histórico | Utiliza perfil vigente validado na competência, não presume valores fiscais antigos |
| T26 | Filtrar competência e selecionar apenas alguns itens | Seleção explicitamente delimitada; nenhuma seleção vazada de outra competência |

**Aceite funcional principal:** um usuário habilitado, com contratos e cadastros válidos, consegue faturar o mês inteiro permanecendo em Recorrências, com seleção e uma única confirmação de emissão. O sistema prepara, valida e despacha internamente. O usuário acompanha o resultado na mesma tela e resolve apenas exceções.

**Aceite do assistente:** o usuário consegue revisar evidências históricas, receber valor vigente e descrição sugerida com IA quando configurada, ajustar e aprovar várias sugestões simultaneamente, sem digitar cada contrato do zero e sem duplicar recorrências.

**Aceite de segurança:** não há emissão em nome de empresa indevida, emissão automática não autorizada, reenvio de item incerto, dupla emissão por concorrência, nem perda de resultados de processamento parcial.

## 9. Operação e medição

Indicadores recomendados para comparar antes e depois:

| Métrica | Comparação pretendida |
|---|---|
| Ações e navegações para faturamento | Eliminar preparo manual e mudança obrigatória para lote; seleção + confirmação |
| Tempo para faturar 20, 100 e 200+ contratos | Medir tempo ativo do operador separadamente da latência da fila |
| Taxa de sugestões aprovadas sem alteração | Medir qualidade real do assistente por perfil de empresa |
| Percentual de valores sugeridos corrigidos | Identificar necessidade de recalibrar tolerância/modelo |
| Pendências por motivo | Priorizar correções recorrentes de cadastro, perfil, acervo e acesso |
| Duplicidades bloqueadas e estados incertos | Monitor de segurança, sem confundir bloqueio com nota emitida |
| Latência e custo de IA | Controlar tamanho das análises, reaproveitamento de cache e fallback |
| Emissões selecionadas vs autorizadas | Acompanhar resultado efetivo e pendências |

Não definir metas percentuais sem coletar uma linha de base. Durante homologação, usar dados sintéticos ou autorizados, sem transmitir em ambiente real por engano. Em produção, seguir procedimentos de atualização, backup, rollback e reinício controlado de workers. Para testes Laravel no ambiente de desenvolvimento, seguir instruções do repositório (Docker Compose); executar build do Vite se houver alteração de assets/classes novas. Nenhuma operação de produção está autorizada por este documento.

## 10. Registro de evolução

Atualizar o documento a cada entrega, preservando os IDs do checklist acima. Registrar evidências reais de execução, não marcar tarefas apenas porque um arquivo foi criado.

| Versão | Data | Entrega | Commit/PR | Testes | Homologação |
|---|---|---|---|---|---|
| 1.0 | 30/12/2026 | Diagnóstico do fluxo, especificação do assistente IA, faturamento direto, checklist e critérios de aceite | Referência: 92c1fb3 (somente consulta) | Não executados | Não realizada |
| Próxima | — | FAT-01 a FAT-13: faturamento direto | — | — | — |
| Próxima | — | ASS-01 a ASS-07: análise do acervo | — | — | — |
| Próxima | — | IA-01 a IA-05 + UX-01 a UX-06 | — | — | — |

### Decisões de projeto ainda ajustáveis

- Tolerância inicial de 10%, faixas de confiança e regra de reajuste sustentado em duas competências são parâmetros recomendados, não requisitos legais ou métricas demonstradas em produção.
- A ordem das fases prioriza a produtividade imediata; o assistente e a emissão direta devem formar uma experiência integrada.
- Frequências não mensais ficam fora da criação automática nesta versão, pois a estrutura de recorrência atual é mensal.
- Persistência adicional, política exata de atualização do acervo no pré-voo, limites de volume e configuração de IA precisam ser definidos/validados durante implementação, respeitando a arquitetura existente.
- A revisão é baseada no código da referência indicada. Não houve acesso ao acervo de clientes nem execução da interface em produção. Os exemplos são fictícios.
- A criação de contratos e a emissão continuarão sendo confirmadas pelo usuário; não foi proposta emissão agendada sem intervenção. Esta especificação não constitui autorização para commit, push, deploy ou transmissão fiscal.

**Resultado esperado:** o IntegraExpert identifica sozinho as oportunidades de recorrência, auxilia o usuário no cadastro, apresenta exatamente o que falta faturar e transforma a emissão mensal em uma operação única, simples, auditável e segura.
