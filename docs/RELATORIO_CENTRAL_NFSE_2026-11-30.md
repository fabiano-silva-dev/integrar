# Central de NFS-e — implementação e testes de 30/11/2026

## Versão e alcance

Repositório `fabiano-silva-dev/integrar`, branch `master`. Base obtida e conferida no remoto: `f2faaf53eb63f66babfee4fa4e889d47ba43fa0e`. A versão final é o commit que inclui este relatório e as correções descritas abaixo; o identificador publicado deve ser conferido no histórico da branch.

Implementação e testes em checkout exclusivo de desenvolvimento. Nenhum acesso ao servidor de produção, uso de dados de clientes, transmissão fiscal ou deploy. Nenhum backup versionado foi importado.

Não havia `AGENTS.md` no checkout. Foram consultadas as regras `.cursor/rules/`, o escopo do projeto, o planejamento da Central, a especificação do módulo, os documentos de acessos, catálogo tributário e revisão de 29/11, além dos componentes, serviços, models, migrations e testes relacionados.

## Correções e implementações

- Permissão individual `podeConfigurarEmpresa`, separada da autorização administrativa existente. Operador pode configurar a empresa, acessos, perfis próprios e de serviços. A permissão operacional de emissão foi explicitada em `podeEmitir`.
- Simulações, diagnóstico da API, homologação, fila e configurações administrativas mantêm proteção própria. Configurar credenciais não concede esses acessos ao operador. `super_admin` passa a ser reconhecido pela verificação administrativa, exigindo contexto de escritório nas operações que dependem dele.
- Worker de teste de acesso aceita operador autorizado e revalida atividade do usuário, escritório, empresa e hash das credenciais. Revogação invalida o resultado antes de confirmar o acesso.
- Acessos bloqueiam salvar, testar, diagnosticar, baixar log e enviar certificado quando a empresa selecionada mudou em outra aba. Empresa do cadastro fica em propriedade Livewire bloqueada.
- Upload de A1 próprio na página de acessos, com zona de upload compartilhada, validação de extensão/tamanho/conteúdo/titular, armazenamento segregado e senha criptografada. Senha recebida como argumento sensível, sem persistir em propriedade Livewire. Upload de certificado compartilhado do escritório permanece administrativo; o operador pode selecionar uma referência de representação disponível, sem substituir o certificado coletivo.
- Gestão coletiva de perfis em `/nfse/gerenciamento-perfis`, exclusiva de admin e super_admin. Cópia entre empresas do mesmo escritório, duplicação e mesclagem geram nova versão. Exigem prévia, confirmação, transação e revalidação da prévia por HMAC. O serviço de destino e seu regime vigente são validados.
- A mesclagem combina a base com a origem, que prevalece nas diferenças, e mostra o resultado antes da confirmação. Mostra a quantidade de notas que referenciam a base. Não reescreve notas, snapshots, vínculos históricos ou versões anteriores. Conflito na mesma vigência/escopo é recusado.
- Histórico em `/nfse/historico`, com escritório, empresa, usuário, ação, entidade, registro e dados relevantes. Configurações, tomadores, serviços, versões tributárias, gestão coletiva, acesso e cadastro de empresa passam a registrar eventos. Auditoria de acessos não inclui login, senha, material criptografado ou conteúdo do PFX.
- Indicadores da página inicial calculados dos registros da empresa/competência: notas emitidas no portal, rascunhos, itens em lote, erros/resultados incertos e recorrências vigentes. Nenhum indicador de exemplo foi inserido na aplicação.
- Preparação retomável na página inicial: cadastro, configurações fiscais, perfil da empresa, certificados/acessos e serviços. Os estados vêm do banco; não equivalem à autorização de emissão.
- Cadastro manual e por certificado selecionam a empresa e continuam nas configurações fiscais do módulo. Links da visão geral permanecem em `/nfse`. Entrada operacional sem seleção válida redireciona à seleção pesquisável.
- Seletor lateral próprio com razão social/CNPJ e largura compatível com a sidebar. Gestão de usuários reutilizada na rota `/nfse/usuarios`, preservando suas regras existentes.
- Duplicidade de CNPJ também é detectada em registros legados sem pontuação. Cadastro por certificado reaproveita esse registro em vez de cadastrar outra empresa.
- Testes antigos de autenticação/perfil migrados para transações no MySQL de testes e nomes `Tenant`, conforme a convenção do projeto. Nenhuma classe foi excluída da execução. A expectativa antiga de HTTP 200 na raiz foi corrigida para o redirecionamento efetivo e sua proteção de autenticação.

## Ambiente e versões

- Base inicial atualizada da master: `f2faaf53eb63f66babfee4fa4e889d47ba43fa0e`.
- Código final homologado e publicado: `c9aaf07b91df436124734f97ebcbd002338cfbb4`.
- Fechamento posterior restrito à documentação; não modifica o código testado.
- Ambiente local exclusivo: PHP 8.3.28, MySQL 8.4.9, dependências dos arquivos de lock, bancos novos para testes e fixtures, migrations aplicadas. Nenhum backup de cliente importado.
- Ambiente remoto de homologação: Docker, PHP 8.2, MySQL 5.7 e Chromium. Dados fictícios, usuários por perfil, escritórios, empresas, planilha e certificado autofirmado sintéticos.
- O navegador local não iniciou por restrições do executor. A validação efetiva da aplicação foi concluída no Chromium do procedimento existente de CI, sem contornar o bloqueio local.

## Testes efetivamente executados

**Suíte PHP integral: 517 aprovados, zero reprovados, 4.594 assertions**, tanto no ambiente local quanto no Docker/MySQL 5.7. Nenhuma classe foi excluída. A execução local final levou 49,17 segundos.

A primeira execução local teve 468 aprovados e 26 reprovados. Foram corrigidas expectativas anteriores das permissões do operador, preparação inadequada em SQLite dos testes de autenticação/perfil e expectativa de redirecionamento da raiz. As validações de segurança foram preservadas.

Os testes PHP executaram emissão preparada/simulada, notas, tomadores, serviços, importação, recorrências, conferência/lotes, configurações fiscais, perfis, certificados/acessos, visão geral, simulações e homologação com transportes falsos. Executaram permissões autenticadas de operador, administrador, gerente e super_admin; chamadas diretas Livewire; isolamento por escritório/empresa; manipulação de parâmetros; cadastro/seleção; duplicidade normalizada de CNPJ; cópia, duplicação e mesclagem; preservação histórica; prévia obsoleta; upload sintético e sigilo da auditoria.

Também aprovados:

- Build Vite local e build do frontend em Docker.
- Runner: typecheck, lint e build; 39 testes unitários.
- Chromium contra portal simulado: 19 testes de autenticação própria/representação por senha/certificado e respectivos erros.
- Máscara monetária: 1 teste JavaScript; leitor de planilhas: 5 testes Python.
- Scripts de instalação nativa e atualização: testes/dry-run, sem execução em produção.
- Compilação Blade, cache de rotas, sintaxe dos arquivos alterados e verificação de whitespace.

**CI final: todos os cinco jobs aprovados**, incluindo suíte integral em Docker, frontend, runner e scripts: [execução 46409307402](https://github.com/fabiano-silva-dev/integrar/actions/runs/46409307402).

## Homologação efetiva no navegador

Os dois roteiros `tests/browser/nfse.mjs` e `tests/browser/central-nfse.mjs` foram executados integralmente em Chromium contra a aplicação Laravel real no ambiente Docker. Foram usados desktop e resolução móvel de 390 × 844.

- Primeiro cartão da página inicial, acesso à Central em nova aba e preservação da autenticação.
- Seleção imediata sem empresa, pesquisa por razão social e CNPJ, seleção anterior, navegação lateral exclusiva, atalhos, links diretos, atualizar, voltar e avançar.
- Cadastro manual de empresa sem seleção anterior, seleção automática e continuidade nas configurações fiscais.
- Cadastro e edição de tomadores e serviços, pesquisa de códigos/NBS e navegação por teclado.
- Configuração fiscal e perfis com vigências; cadastro de acesso fictício sem autenticar em serviço oficial; upload de certificado autofirmado.
- Rascunho de nota, alteração de tributação, importação de planilha com conferência e processamento parcial, recorrência com pausa/retomada/geração, preparação e desfazimento de lote.
- Gestão administrativa de perfis com prévia e cópia efetivamente realizadas; histórico de atividades.
- Navegação às telas administrativas de visão geral, simulações, homologação, fila, configurações gerais e usuários. As regras e operações simuladas dessas rotinas também foram executadas nos testes PHP.
- Menu e autorização do administrador e operador. O operador recebeu HTTP 403 nas rotas administrativas testadas.
- Duas abas reais compartilhando sessão: após trocar a empresa na segunda aba, salvar o acesso pela aba antiga foi bloqueado com HTTP 403; a empresa de destino não recebeu credenciais indevidas.
- Menu móvel, troca de empresa e ausência de transbordamento horizontal do documento nas resoluções testadas.
- Zero erros JavaScript, erros de console ou respostas HTTP inesperadas nos roteiros. Os HTTP 403 esperados foram validados como bloqueios de segurança.

Duplicação e mesclagem de perfis foram executadas nos testes PHP; a cópia também foi executada pela interface. Gerente e super_admin foram validados autenticados em PHP; a interação visual por perfil foi feita com administrador e operador. Esta distinção evita apresentar análise de código como interação realizada.

## Problemas encontrados e corrigidos durante a homologação

- Permissões individuais compartilhavam verificações administrativas: foram separadas antes de liberar o operador.
- Risco de salvar acessos em contexto alterado por outra aba: bloqueio no backend e regressão com duas abas reais.
- Cadastro não retomava de forma consistente o contexto da Central: seleção e continuidade integradas.
- Duplicidade com CNPJ legado sem pontuação: normalização e reaproveitamento.
- Upload de certificado recolhia o formulário após selecionar o arquivo, escondendo a senha: painel permanece aberto durante o upload.
- Exclusão de empresa com histórico NFS-e podia falhar pela chave estrangeira: bloqueio explicado ao usuário, preservando o histórico e orientando inativação; teste de regressão aprovado.
- Ambiente Docker mantinha fila assíncrona no teste de webhook: fila/cache/sessão isolados no comando da suíte, mantendo a fila da aplicação do navegador.
- Roteiros tinham condições de corrida nos filtros e teclado: passaram a aguardar os estados reais da interface, sem reduzir as validações.

## Screenshots e evidências

Foram capturadas **33 screenshots** nesta versão. Incluem todas as telas solicitadas: página inicial do IntegraExpert, início exclusivo NFS-e, seleção e cadastro de empresa, tomadores, serviços, configurações fiscais, certificados/acessos, gerenciamento de perfis, menu do operador e menu do administrador. Incluem também histórico, certificado fictício, empresa selecionada após cadastro, importação, recorrência, lotes e versões móveis.

[Baixar screenshots, JUnit e log da aplicação — artefato homologacao-nfse](https://github.com/fabiano-silva-dev/integrar/actions/runs/46409307402/artifacts/15374510090). O acesso exige permissão no repositório e está sujeito à retenção de artefatos do GitHub Actions.

A estrutura, legibilidade e organização foram verificadas pelos fluxos, capturas e validações de layout dos roteiros. Não houve teste manual em dispositivos físicos.

## Commits publicados diretamente na master

- `6f9d03b44d5bcd644914d501e9ab609e2e0a592a` — Conclui permissões e gestão da Central de NFS-e com testes de regressão.
- `f7ca29f8af0edb5fdb0f16bd7cc45775bd63ee89` — Isola filas da suíte de homologação e ajusta verificações do navegador.
- `fbd0b7ccd708c0a44567801e61b2e75020df4771` — Sincroniza verificações da Central com a atualização da interface.
- `bc8ae79a230569095e2b9133dc997e31e9e0744b` — Estabiliza navegação por teclado e verifica edição e console na homologação.
- `c9aaf07b91df436124734f97ebcbd002338cfbb4` — Mantém upload de certificado aberto e preserva histórico ao excluir empresas.

A publicação usou o conector autenticado do GitHub, com atualização fast-forward e conferência da árvore de arquivos, pois o Git CLI não possuía credencial. Nenhum pull request foi criado. O fechamento documental é publicado na sequência, sem alteração do código homologado.

## Pendências e parecer para produção

A homologação funcional solicitada foi concluída no ambiente de testes, com suíte integral, build e navegação real aprovados. A atualização controlada do código pode ser programada com backup e aplicação da migration aditiva. A entrega preserva dados e snapshots e não habilita flags de transmissão automaticamente.

**Não houve deploy nem alteração de produção, transmissão fiscal real ou uso de credenciais de clientes.** Autenticação e transmissão nos testes usaram simuladores. A liberação da emissão fiscal externa depende da homologação autorizada com o provedor oficial e das configurações de cada empresa; o sucesso dos simuladores não substitui esse aceite fiscal.
