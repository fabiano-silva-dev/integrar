# IntegraExpert: instruções para agentes

Antes de implementar, ler e respeitar as regras aplicáveis em `.cursor/rules/`, especialmente `integrar.mdc`, `qualidade-mudancas.mdc`, `multi-tenant.mdc`, `frontend-vite-livewire.mdc` e `ui-ux.mdc`.

## Navegação de cadastros, edição e detalhes (obrigatório)

- A partir de listagens, tabelas ou cards, abrir inclusão, edição e visualização de detalhes preferencialmente em modal.
- Usar página própria quando a complexidade do formulário, quantidade de seções ou espaço de trabalho justificar. Modal é a primeira escolha.
- É proibido abrir formulários ou painéis de detalhes abaixo da listagem, mesmo com rolagem automática. Edição pontual inline de uma célula não equivale a abrir um formulário completo.
- Reutilizar componentes, estilos e padrões de interação existentes; não inventar layouts sem necessidade.
- Preservar pesquisa, filtros, ordenação e paginação ao fechar ou retornar; atualizar os registros afetados após salvar.
- Exibir carregamento, erros de validação e confirmação de gravação; manter foco acessível e comportamento responsivo.
- Aplicar a regra em todos os módulos, novas telas e telas existentes afetadas pela manutenção, sem ampliar o escopo para módulos não relacionados.
- Critério de aceitação: verificar inclusão, edição e detalhes em listagens, inclusive no mobile; nenhum formulário completo ou painel de detalhes pode aparecer abaixo da listagem.

## Confirmações e processos (obrigatório)

- Nunca usar `confirm()`, `alert()` ou `prompt()` do navegador. Usar `wire:confirm` (abre o modal do sistema `<x-confirmacao-acao>`) ou `window.confirmarAcao()` fora do Livewire.
- A confirmação explica o que vai acontecer, com os dados do registro, e o botão leva o nome da ação, não "OK".
- Processos demorados ou externos (emissão, transmissão, cancelamento, importação) usam modal próprio que acompanha o andamento até o resultado final (sucesso, pendência ou resultado incerto), sem passos intermediários desnecessários.
- Detalhes em `.cursor/rules/ui-ux.mdc`, seção "Confirmações e processos".

Não realizar commit, push ou alterações em produção sem autorização explícita.
