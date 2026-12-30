# IntegraExpert — Simplificação da importação de planilha de serviços

**Plano de melhoria e acompanhamento da implementação**
**Versão:** 1.0 · **Data:** 30/12/2026
**Módulo:** Central de Emissão de NFS-e — Importar planilha
**Referência de código:** `master` em `2f29488`, com alterações locais não versionadas

---

## 1. Objetivo

A rotina de planilha foi construída e homologada com etapas expostas ao operador para permitir acompanhar e corrigir cada passo. Agora que o processo está validado, essas etapas precisam virar processamento interno. O usuário leigo deve conseguir:

> **Enviar a planilha → corrigir o que o sistema apontar → gerar as notas → emitir → acompanhar o resultado**

sem passar por Conferência e lotes, que passa a ser uma ferramenta avançada.

Mesmo princípio aplicado em Recorrências (`IntegraExpert_Plano_Melhoria_Recorrencias_V1.md`): rascunho, lote, snapshot e fila continuam existindo por dentro; não são passos obrigatórios para o usuário. Uma confirmação final, com o resumo do que vai acontecer, substitui confirmações sucessivas.

## 2. Diagnóstico do fluxo atual

### 2.1 Percurso hoje (até a nota emitida)

| # | Tela | Ação do usuário |
|---|---|---|
| 1 | Importar planilha | Escolher layout e competência, enviar o arquivo |
| 2 | Importar planilha | Conferir "Colunas reconhecidas" e, se preciso, "Ajustes manuais" (linha do cabeçalho, separador, Aplicar leitura, Detectar novamente) |
| 3 | Importar planilha | Conferir 6 campos de mapeamento + serviço; opcionalmente "Refazer mapeamento com IA" e "Outros campos" (10 colunas, identificação, formato de valor) |
| 4 | Importar planilha | Aguardar o reconhecimento de endereços; "Completar próximos endereços agora" ou "Localizar CEPs faltantes / consultar pendências" |
| 5 | Importar planilha | "Buscar endereços via NFS-e (N)": botão separado com modal próprio |
| 6 | Importar planilha (modal) | Editar linha: corrigir endereço, marcar "Conferi o CEP…", **"Completar endereço no cadastro do tomador"** (botão separado) e "Salvar ajustes" |
| 7 | Importar planilha | Preencher "Salvar layout como" |
| 8 | Importar planilha | **"Conferir dados"**: abre uma segunda tabela com Aptas, Pendentes, Tomadores |
| 9 | Importar planilha | **"Cadastrar todos os tomadores válidos"** (passo separado e opcional, com confirmação própria) |
| 10 | Importar planilha | **"Confirmar importação (N rascunhos)"**: gera rascunhos; nada é emitido |
| 11 | Conferência e lotes | Filtrar a competência, selecionar os rascunhos, **"Preparar lote"** (confirmação) |
| 12 | Conferência e lotes | **"Emitir notas do lote"** (confirmação) e acompanhar |

São 12 passos, 3 telas e pelo menos 4 confirmações para emitir uma planilha.

### 2.2 Problemas encontrados

1. **Falta emitir a partir da planilha.** A listagem "Últimas importações" tem Conferência, Revisar planilha, Reprocessar pendências e Excluir, mas não tem Emitir. O usuário é obrigado a usar Conferência e lotes, uma rotina de baixo nível.
2. **Cadastro do tomador separado da geração.** "Cadastrar todos os tomadores válidos" e "Completar endereço no cadastro do tomador" são ações que o próprio "Confirmar importação" e o "Salvar" da linha já poderiam fazer.
3. **Conferência em duas tabelas.** A "Prévia completa" e a "Conferência para gerar rascunhos" mostram as mesmas linhas duas vezes, cada uma com seu botão Editar.
4. **"Conferir dados" é um passo manual** que o sistema pode fazer sozinho quando o reconhecimento de endereços termina e a cada linha salva.
5. **Detalhe abaixo da listagem.** "Conferência" na listagem abre o relatório abaixo da tabela, o que o `AGENTS.md` proíbe.
6. **Textos de homologação.** Explicações técnicas (Geoapify, BrasilAPI, "0 campo(s) sugerido(s) por IA", "Mapeamento pelo cabeçalho") e controles de leitura (linha do cabeçalho, separador) aparecem em primeiro plano para todos.
7. **Layout em primeiro plano.** O usuário escolhe "Novo layout" ou um layout salvo e precisa nomear o layout ao final, embora o sistema já identifique a estrutura pela assinatura do arquivo.
8. **Revisão cadastral** ("Revisar planilha") foi uma ferramenta de homologação para recuperar endereços de planilhas antigas. Não faz parte do fluxo do usuário comum.

### 2.3 O que reaproveitar

| Peça existente | Uso no novo fluxo |
|---|---|
| `RecorrenciasNfse::prepararFaturamento` / `emitirFaturamento` | Modelo para preparar o resumo e emitir com lote interno, revalidando tudo sob lock |
| `ConferenciaNfse::prepararLote` e `reunirPreparadas` | Lote interno, sem tela |
| `EmissaoLoteNfse::iniciar` | Início da emissão assíncrona |
| Situação da nota (`situacaoDaNota` de Recorrências) | Passa a ser compartilhada (`SituacaoEmissaoNfse`) para o acompanhamento |
| Modal de faturamento de Recorrências | Mesmo layout: resumo → Emitir N notas → acompanhamento com XML/PDF e pendências |
| `ImportacaoPlanilha::importar` | Já cadastra os tomadores novos junto com os rascunhos |

## 3. Fluxo proposto

1. **Enviar a planilha**: competência e arquivo. O layout salvo é aplicado automaticamente quando a estrutura do arquivo é reconhecida; caso contrário o sistema sugere o mapeamento.
2. **Conferir**: uma única tabela, com a situação de cada linha ("Pronta" ou o motivo da pendência) calculada automaticamente. Mapeamento exibido como resumo, aberto só quando falta campo obrigatório.
3. **Corrigir** (modal): um único "Salvar" grava a linha e completa o endereço vazio no cadastro do tomador.
4. **Gerar notas**: um botão, uma confirmação ("N notas, R$ X, M clientes novos serão cadastrados, P linhas com pendência ficam para depois").
5. **Emitir**: em seguida abre o modal de emissão da planilha (resumo → "Emitir N notas" → acompanhamento). O mesmo modal está disponível na listagem pelo botão **Emitir notas**.

A transmissão real continua exigindo uma confirmação própria, com resumo, porque não pode ser desfeita.

## 4. Etapas de entrega

### Etapa 1 — Emitir pela listagem de importações *(implementada em 30/12/2026, sem commit)*

- Botão **Emitir notas** em cada importação com notas a emitir (perfil com permissão de emissão).
- Modal com resumo (empresa, quantidade, total), lista das notas, pendências que impedem a emissão (possível duplicidade, competência alterada) e linhas da planilha que ainda não viraram nota.
- Confirmação "Emitir N notas": prepara o lote interno e inicia a emissão na mesma transação, revalidando as notas sob lock. Qualquer mudança desde a abertura do modal cancela a operação.
- O mesmo modal acompanha a emissão: emitidas (XML/PDF), em andamento e as que precisam de atenção (link para a nota). Pode ser fechado; a emissão continua.
- Depois de "Confirmar importação", o modal de emissão abre automaticamente com as notas geradas.
- "Conferência" vira **Ver notas**, em modal, com a situação real de cada nota da planilha (rascunho, em emissão, emitida, com pendência) em vez do painel abaixo da listagem.
- Listagem mostra quantas notas estão emitidas e quantas faltam emitir. "Reprocessar pendências" passa a se chamar **Corrigir pendências**.

### Etapa 2 — Uma confirmação para gerar as notas *(implementada em 30/12/2026, sem commit)*

- Remover "Cadastrar todos os tomadores válidos": o cadastro acontece ao gerar as notas (já é o comportamento de `importar`).
- Remover "Conferir dados": a conferência roda sozinha ao fim do reconhecimento de endereços e a cada linha salva.
- Unificar "Prévia completa" e "Conferência para gerar rascunhos" em uma tabela com a coluna Situação.
- Botão único **Gerar N notas** com confirmação resumida.
- Nome do layout gerado automaticamente (sem o campo "Salvar layout como").

### Etapa 3 — Corrigir a linha em um único salvamento *(implementada em 30/12/2026, sem commit)*

- "Salvar" grava o ajuste da linha e completa os campos vazios do endereço do tomador já cadastrado (sem sobrescrever o que existe). Remove o botão "Completar endereço no cadastro do tomador".
- Remover a caixa "Conferi o CEP, município/UF e código IBGE": salvar é a confirmação.
- "Dados originais da planilha" recolhido por padrão.

### Etapa 4 — Limpeza das telas de homologação *(implementada em 30/12/2026, sem commit)*

- Mapeamento como resumo ("Cliente, CPF/CNPJ, Endereço, Valor") com "Alterar colunas"; expandido só quando falta campo obrigatório.
- "Ajustes manuais" (cabeçalho, separador), "Refazer mapeamento com IA" e "Outros campos" em **Opções avançadas**.
- Remover textos técnicos (Geoapify, BrasilAPI, contagem de campos por IA).
- Reconhecimento de endereços e busca via NFS-e automáticos, acompanhados pelo modal de andamento; sem os botões "Completar próximos endereços agora", "Localizar CEPs faltantes" e "Buscar endereços via NFS-e".
- Layout aplicado automaticamente pela assinatura do arquivo; seletor de layout em Opções avançadas.

### Etapa 5 — Conferência e lotes como ferramenta avançada *(implementada em 30/12/2026, sem commit)*

- Rever a posição de Conferência e lotes no menu, conforme decisão da seção 5.

## 5. Decisões pendentes

1. **Revisar planilha (revisão cadastral):** remover da listagem ou manter apenas em um menu "Mais ações"?
2. ~~**Conferência e lotes**~~ **Decidido em 30/12/2026: ferramenta avançada.** Sai do menu de Operação e dos atalhos da página inicial; aparece em Administração só para administrador do escritório, gerente e superadmin. O endereço continua aberto, porque as notas com pendência de lote apontam para lá para a correção.
3. ~~**Busca de endereços via NFS-e automática (Etapa 4)**~~ **Decidido em 30/12/2026: automática.** Roda sozinha, uma vez por leitura da planilha, quando os endereços foram lidos e há cliente com endereço incompleto (`buscarEnderecosSePronto`), acompanhada pelo modal de andamento. Exige fila de processamento: com fila síncrona ou, no desenvolvimento, sem worker de automações, fica o botão "Procurar endereços" com o motivo. Na revisão cadastral continua manual.

## 6. Critérios de aceitação

- Um usuário comum emite as notas de uma planilha sem abrir Conferência e lotes.
- Nenhum formulário ou detalhe abre abaixo da listagem; inclusão, edição e detalhes em modal, inclusive no mobile.
- Nenhuma confirmação nativa do navegador; cada confirmação mostra o que será feito, com quantidade e valor.
- A emissão é acompanhada até o resultado final: emitida (XML/PDF), pendência (motivo e caminho para corrigir) ou resultado incerto (orientação para não repetir).
- Isolamento multi-tenant preservado: todas as consultas por `daEmpresa` e empresa selecionada na sessão.

## 7. Acompanhamento

| Etapa | Situação |
|---|---|
| 1 — Emitir pela listagem | Implementada: `EmissaoImportacaoNfse`, `SituacaoEmissaoNfse`, modais na listagem; 2 testes novos em `NfseImportacaoTenantTest`. Falta conferir na tela com uma planilha real |
| 2 — Uma confirmação para gerar | Implementada: conferência automática no `render` (`conferirSePronto`), grade única com coluna Situação e filtro de pendências, botão único Gerar N notas, layout com nome padrão. Removidos `cadastrarTomadores` (Livewire), "Conferir dados", "Salvar layout como" e a segunda tabela. `tests/browser/nfse.mjs` ajustado, não executado |
| 3 — Corrigir em um salvamento | Implementada: `salvarEdicao` confirma o endereço exibido e completa o cadastro do cliente existente (`completarCadastroDaLinha`); se o CEP não confirmar, a linha fica salva e o editor continua aberto com o motivo. Removidos `confirmarEndereco`, `completarCadastroTomador` e a caixa de confirmação, inclusive na revisão cadastral |
| 4 — Limpeza de homologação | Implementada: "Colunas da planilha" vira resumo com "Alterar colunas" (aberto só quando falta campo); leitura, IA, colunas de endereço e escolha de importação anterior em Opções avançadas; planilha com o mesmo cabeçalho reaproveita sozinha as colunas da última importação (`reaproveitarLayout`); reconhecimento de endereços só com barra de andamento, sem "Completar próximos endereços agora" e "Localizar CEPs faltantes"; textos técnicos removidos. A busca de endereços em notas emitidas passou a rodar sozinha (decisão 3), com o botão "Procurar endereços" só quando a fila de processamento não está disponível ou na revisão cadastral. "Revisar planilha" não foi alterado (decisão 1) |
| 5 — Conferência e lotes avançada | Implementada: item movido para Administração (perfis avançados), retirado dos atalhos da página inicial; selo "Ferramenta avançada" e orientação para emitir pela planilha, recorrências ou nota; em Notas de serviço o atalho dos rascunhos só aparece para perfis avançados, e o das pendências de lote continua para todos |
