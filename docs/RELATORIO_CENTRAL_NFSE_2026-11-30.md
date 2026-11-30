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

## Ambiente efetivamente utilizado

Docker não está instalado no executor Work; `docker compose` retornou comando não encontrado. Foram instaladas as dependências dos arquivos de lock, sem atualização de versões: PHP 8.3.28, Composer, Node 24 e dependências do frontend/runner. MySQL 8.4.9 foi iniciado exclusivamente para estes testes, em porta própria e diretório de dados novo.

Bancos separados: `integrar_test` para a suíte e `integrar_browser_test` para fixtures. Migrations históricas aplicadas conforme a preparação do projeto, antecipando `create_empresas_table` na base vazia. A nova migration `2026_11_30_103500_create_nfse_atividades` foi aplicada com sucesso nos dois bancos. Foram preparados escritório, empresas, usuários por perfil, tomadores, serviços, perfis, planilha e certificado autofirmado sintéticos. O certificado não é credencial de cliente e não foi usado em serviço fiscal.

A aplicação Laravel iniciou localmente na porta 8093. Isso confirma inicialização do servidor, sem comprovar sua navegação em navegador.

## Testes executados e resultados

A primeira execução completa produziu 468 aprovados e 26 reprovados: duas expectativas antigas de permissão do operador; testes de autenticação/perfil falhando nas migrations SQLite; expectativa incorreta do teste da raiz. As falhas foram investigadas e corrigidas sem remover testes. Durante a implementação, as regressões novas também foram executadas e corrigidas.

**Resultado final da suíte PHP: 516 aprovados, 0 reprovados, 4.589 assertions; duração 49,82 segundos.** Foram executadas todas as classes, sem `--exclude-filter`. Os testes `Tenant` usaram MySQL; testes unitários e componentes com schema próprio mantiveram sua preparação existente.

Cobertura executada inclui preparação avulsa, notas, tomadores, serviços, importação, recorrências, conferência/lotes, configuração fiscal, perfis, certificados/acessos, visão geral, simulação e homologação com transportes falsos. Inclui isolamento por escritório/empresa, acesso indevido por parâmetros, permissões de operador/admin/gerente/super_admin, acesso direto a componentes Livewire, seleção automática, CNPJ normalizado, rejeição de perfil obsoleto, gestão coletiva, preservação das versões anteriores, upload sintético e sigilo da auditoria. A simulação de troca de empresa entre abas foi executada em testes Livewire; não constitui teste com duas abas reais.

Também executados:

- Build Vite aprovado, incluindo as novas classes das views.
- Runner: typecheck, lint e build TypeScript aprovados; 39 testes unitários aprovados via `node --import tsx --test` — o CLI padrão do tsx depende de socket Unix indisponível no executor.
- Máscara monetária: 1 teste JavaScript aprovado.
- Leitor de planilhas: 5 testes Python aprovados.
- Scripts de atualização de produção e instalação nativa: testes aprovados, em modo de testes/dry-run, sem atualizar servidor.
- Compilação das views Blade e cache de rotas aprovados; cache de rotas de teste removido em seguida.
- Sintaxe dos PHP alterados, sintaxe dos scripts de navegador e `git diff --check` verificados.

Não houve transmissão fiscal real. Resultados de portal, emissão, rejeição, resultados incertos e reconciliação nos testes PHP são simulados, não respostas oficiais.

## Navegador e screenshots — impedimento

A homologação visual solicitada **não foi concluída**. O navegador integrado retornou `ERR_CONNECTION_REFUSED` ao abrir a aplicação local isolada. O navegador local fornecido estava incompleto; a execução do Chrome instalado para testes falhou porque o executor proíbe o socket necessário à inicialização. A revisão automática rejeitou a tentativa de usar outro executável de navegador, classificando-a como contorno dessa restrição. Não foram feitas novas tentativas de contornar o bloqueio.

Consequentemente, não existem screenshots novas comprovando a interface deste commit. As imagens da revisão anterior no repositório não são evidência de homologação da nova Central.

Permanecem sem execução visual nesta sessão: abertura autenticada em outra aba, navegação/voltar/avançar/atualizar, responsividade, cadastros completos por interação, seletor móvel, uso de duas abas reais e ausência de erros de console/HTTP durante esses fluxos. Esses pontos foram inspecionados no código e têm parte das regras coberta por testes PHP, mas não devem ser apresentados como homologados no navegador.

O roteiro `tests/browser/nfse.mjs` foi adaptado para links laterais; `tests/browser/central-nfse.mjs` cobre as entradas da Central, cadastro/seleção, menus por perfil, gestão de perfis, upload fictício, responsividade e duas abas. Foram verificadas suas sintaxes; sua execução completa permanece pendente. O procedimento Docker existente passa a executar a suíte PHP integral e ambos os roteiros. Não há declaração antecipada de sucesso do pipeline remoto.

## Pendências e parecer para produção

1. Executar o procedimento Docker de homologação em ambiente compatível, com MySQL 5.7 e navegador permitido. MySQL 8.4 local não comprova compatibilidade executada com 5.7.
2. Executar e ajustar, se necessário, os roteiros de navegador e preservar as capturas de todas as telas solicitadas. Validar console/HTTP e duas abas reais.
3. Homologação fiscal externa continua dependente de ambiente e credenciais autorizadas, sem habilitação automática de produção. Não foi parte executada desta sessão.
4. Não havia worker de homologação ativo neste checkout para reiniciar. Nenhum worker de produção foi acessado ou reiniciado.

**Parecer:** backend e build podem ser avaliados pelos resultados automatizados registrados. Não considerar a homologação completa e não recomendar liberação operacional de produção antes de concluir a validação visual e a execução em MySQL 5.7. A migration é aditiva; não remove tabelas nem altera os snapshots fiscais existentes. Nenhuma flag de transmissão é habilitada pelo código desta entrega.

## Registro de fechamento

- Suíte completa: **516 aprovados, 0 reprovados, 4.589 assertions**, em 49,82 segundos.
- Build Vite: aprovado, em 1,82 segundo.
- Runner unitário: **39 aprovados, 0 reprovados**. Typecheck, lint e build aprovados.
- Máscara monetária: **1 aprovado**. Leitor Python: **5 aprovados**.
- Não houve testes excluídos, transmissão externa nem produção alterada.
- Homologação visual e screenshots deste incremento: **pendentes**, pelos impedimentos descritos acima.
- Alterações preparadas para commit em português e push direto à `master`, sem pull request. O resultado da publicação deve ser conferido pelo hash e pelo estado remoto da branch; esta seção não declara sucesso antecipado do push ou do CI.


## Publicação e primeira execução do CI

Código publicado diretamente na `master` pelo conector autenticado do GitHub no commit `6f9d03b44d5bcd644914d501e9ab609e2e0a592a`; a árvore `b3c8f6c71e751e9a944f0dd886df6725637f0b6e` é idêntica à versão local testada. O push pelo Git CLI não tinha credencial; não houve pull request.

No [CI 46404786788](https://github.com/fabiano-silva-dev/integrar/actions/runs/46404786788), PHP, frontend, runner e scripts passaram. O runner executou efetivamente **19 testes Chromium de portal simulado**, sem falhas; isso não comprova navegação na Central. No Docker/MySQL 5.7, a suíte integral chegou a **515 aprovados e 1 reprovado**: o teste de webhook esperava processamento síncrono, mas a composição mantinha `QUEUE_CONNECTION=database` no ambiente do PHPUnit. O comando de teste da homologação passa a fixar fila síncrona, cache e sessão isolados, preservando a fila da aplicação usada pelo roteiro de navegador. As validações do webhook não foram removidas nem afrouxadas. A execução Docker parou antes da navegação e não gerou screenshots nessa rodada.
