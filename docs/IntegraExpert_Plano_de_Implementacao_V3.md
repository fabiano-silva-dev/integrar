# IntegraExpert Control
## Plano de implementação de bancos por escritório e revisões independentes

**V3 · 29 de dezembro de 2026 · Proposta técnica para desenvolvimento e homologação**

Esta versão substitui a sequência de implantação da V2. O primeiro marco é provar que dois escritórios podem operar com bancos separados e que o Dal Ongaro pode migrar sem perder dados. A publicação de revisões vem depois dessa prova.

| Decisão | Diretriz proposta |
|---|---|
| Unidade de isolamento | Um banco operacional por escritório e ambiente. Todas as empresas atendidas pelo escritório permanecem juntas. |
| Administração | Um banco central do Control para os escritórios, ambientes, domínios, acessos técnicos, revisões e histórico. |
| Primeiro escritório | Dal Ongaro. A existência de um único escritório é informação do responsável, a confirmar nos dados antes da migração. |
| Primeiro modelo de execução | Um ambiente de execução configurado por escritório, com processos e armazenamento próprios. O servidor físico pode ser compartilhado. |
| Resultado esperado | O suporte escolhe um commit, compila uma vez, homologa e troca a revisão do escritório selecionado pelo navegador. |
| Limite desta entrega | Planejamento baseado no código. Não houve inspeção do servidor, levantamento do banco real, migração ou execução dos testes propostos. |

## 1. Como o sistema ficará organizado

~~~text
                        IntegraExpert Control
                 catálogo e banco administrativo
                                |
                   seleciona o destino autorizado
              +-----------------+-----------------+
              |                 |                 |
        Dal Ongaro         Dal Ongaro       Escritório B
        homologação         produção          produção
        revisão 1.0.9      revisão 1.0.8     revisão 1.0.7
        banco H-A          banco P-A         banco P-B
        arquivos H-A       arquivos P-A      arquivos P-B
        filas H-A          filas P-A         filas P-B
~~~

Exemplo ilustrativo. A revisão 1.0.9 pode ser testada sem mudar a 1.0.8 em produção. Para um mesmo escritório, teste e produção recebem identificadores distintos. O Control mantém uma relação entre escritório, ambiente e instalação. Cada instalação tem uma única revisão operacional ativa.

**Escolha para o piloto.** Usar VirtualHost, configuração Laravel, pool PHP-FPM e unidades systemd identificados por instalação. O Apache entrega apenas o diretório público da revisão ativa. O processo já inicia com o banco, as chaves e os diretórios do destino correto. Isso reduz as mudanças em consultas, jobs e sessões já existentes. O custo é manter mais processos por escritório. Medir memória, CPU e duração das filas com duas instalações antes de ampliar. Se esse custo justificar um runtime dinâmico no futuro, exigir testes de limpeza de contexto entre requisições e jobs.

O Control tem implantação própria. Uma falha de atualização do escritório deve deixar o painel disponível para diagnóstico. Se o Control ficar indisponível, as instalações saudáveis continuam com a última configuração válida. Novas trocas e acessos técnicos dependentes de autorização central ficam suspensos.

## 2. O que já existe e onde intervir

| Evidência no Integrar | Mudança necessária |
|---|---|
| OperadoraContext, SetOperadoraContext e a rota de troca de escritório usam usuário e sessão. | Fixar a identidade da instalação antes de abrir sessão ou autenticar. Validar a operadora local contra essa identidade. |
| BelongsToOperadora e User usam empresa_operadora_id. O super_admin pode ter vínculo nulo. | Manter chaves e filtros durante a transição. Inventariar usuários globais, vínculos e consultas sem escopo. |
| User e AcessoEmpresas tratam permissões por empresa. | Preservar os modos todas, somente e exceto dentro de cada escritório. Testar acesso por ID, download e chamadas Livewire. |
| OperadoraStorage organiza caminhos por operadora e pode consultar caminhos globais antigos. | Separar raízes físicas, classificar arquivos legados e eliminar a consulta global após a conferência. |
| config/session.php e config/queue.php usam database por padrão. | Verificar valores efetivos. Sessões, jobs, lotes e falhas devem usar o banco local da instalação. |
| EmitirNotaLoteJob usa database/default, recebe IDs e token e possui tratamento de falha. | Incluir default na drenagem fiscal. Validar contexto em handle e failed e preservar o token da tentativa. |
| routes/console.php despacha automações e limpa temporários e exportações. | Executar cada agenda uma única vez por instalação ativa. Revisar as consultas sem escopo. |
| Scripts atuais tratam Composer, Vite, runner, migrations, caches e serviços. | Dividir as tarefas entre compilação, provisionamento e ativação. Impedir que o fluxo legado altere instalações já gerenciadas. |

A lista orienta o levantamento. A equipe deve produzir um inventário completo das tabelas e dependências antes da primeira cópia. O repositório sozinho não informa quais dados legados, flags e serviços existem em produção.

## 3. Contrato de dados

### 3.1 Banco central sugerido — integraexpert_control

| Entidade proposta | Dados e restrições |
|---|---|
| escritorios | ID estável, identificador público único, nome, situação e referência ao cadastro legado. |
| instalacoes | Escritório, ambiente, host técnico, referência ao banco e aos segredos, revisão desejada, revisão verificada, estado e última comunicação. Unicidade por escritório e ambiente no piloto. |
| dominios | Host normalizado único, instalação, verificação de titularidade, situação do TLS. Bloquear host desconhecido. |
| usuarios_control e permissoes | Contas técnicas, escopos por instalação, ações permitidas, autenticação reforçada e revogação. |
| compilacoes e revisoes | SHA completo, branch, versão única, hash do pacote, requisitos, resultado dos testes e aprovação. Versão liberada é imutável. |
| operacoes e eventos | Identificador idempotente, destino, origem, alvo, solicitante, aprovação, fase, horários, backup, resultado e erro sanitizado. |
| planos, contratos e modulos | Fase comercial posterior. Definir vigência, limites e histórico antes de habilitar cobrança ou bloqueios. |

Guardar referências aos segredos em vez dos valores em texto aberto. A conta web do Control não precisa de leitura geral das notas, certificados ou movimentos contábeis. O executor usa credenciais restritas à instalação autorizada. Separar as permissões de provisionamento, alteração de schema e operação diária.

### 3.2 Banco do escritório

Manter empresas_operadoras como cadastro local de compatibilidade com um único escritório ativo. Conservar o ID original do Dal Ongaro, empresa_operadora_id, chaves estrangeiras, sequências, usuários locais e vínculos. O Control mantém a identidade e situação administrativa. O cadastro local conserva os parâmetros operacionais. Definir um responsável por cada campo repetido e sincronizar mudanças administrativas por operação auditada e repetível.

Manter no banco local as empresas, permissões, lançamentos, importações, serviços, tomadores, perfis, documentos, notas, lotes, tentativas, evidências, recorrências, automações e configurações do escritório. Manter no armazenamento privado local certificados, XML, PDFs, anexos e exportações. Preservar a relação dos arquivos com o banco.

Para tabelas de referência comuns, começar com cópias locais atualizadas por versão, quando compatíveis com as dependências existentes. Evitar transações que dependam de dois bancos. Vincular registros centrais e locais por identificadores estáveis. Em operações que atravessam bancos, persistir etapas e confirmar a execução no destino antes de marcar sucesso.

### 3.3 Usuários e suporte

1. O domínio autorizado identifica a instalação antes do acesso ao banco de sessão. A configuração de servidor determina o destino. Um ID enviado pelo navegador não escolhe conexão, diretório ou credencial.
2. Manter login dos usuários comuns no banco local no piloto. Preservar hashes, papéis e restrições. Isolar cookies por host, nome de sessão, cache e chave de aplicação. Invalidar sessões antigas no corte.
3. Migrar o acesso técnico global para o Control. Mapear referências históricas aos antigos super_admin, bloquear seu login operacional amplo após validar o substituto e preservar autoria de registros.
4. Para entrar em um escritório, exigir permissão sobre o destino e motivo. Emitir autorização temporária de uso único, vinculada ao usuário, host e instalação. Criar sessão local de suporte limitada e auditada. Exibir o escritório e permitir encerrar o acesso.
5. Substituir a troca de operadora na sessão pelo acesso explícito à instalação. Recusar contexto ausente, inativo ou divergente. Remover listagens globais de dados operacionais do fluxo comum. Relatórios consolidados exigem autorização e escopo próprios.

## 4. Ordem de implementação e entregas

| Etapa | O que entregar | Condição para avançar |
|---|---|---|
| 0. Inventário | Matriz de tabelas, arquivos, jobs, serviços, chaves e integrações. Medidas de volume e tempo de restauração. | Todos os dados classificados e restore ensaiado em ambiente isolado. |
| 1. Control mínimo | Cadastro de escritórios, instalações e domínios, banco administrativo e permissões. | Dois destinos fictícios cadastrados e acessíveis apenas pelas contas autorizadas. |
| 2. Isolamento | Configuração por instalação, autenticação local, arquivos, filas, agenda, integrações e testes de acesso cruzado. | Dois escritórios com IDs locais iguais passam pela matriz de isolamento. |
| 3. Provisionamento | Criar base vazia, aplicar estrutura, preparar arquivos, domínio, serviços e primeiro administrador. | Criar B sem dados de A. Repetir a operação sem duplicar recursos. |
| 4. Ensaio Dal Ongaro | Cópia controlada, ensaio do corte e da volta, conferência de banco, arquivos e vínculos. | Relatório sem divergências inexplicadas e tempo de indisponibilidade medido. |
| 5. Migração piloto | Corte autorizado, validações e acompanhamento. | Plataforma estável e somente um conjunto de serviços operando a base. |
| 6. Compilação e revisões | Catálogo, build, publicação, aprovação e atualização pelo Control. | Homologar a mesma compilação e ativá-la só na instalação selecionada. |
| 7. Gestão comercial | Planos, módulos, limites, licenças e situação contratual. | Regras comerciais aprovadas e testadas sem apagar ou ocultar indevidamente dados. |

### 4.1 Inventário obrigatório da etapa 0

Gerar uma linha por tabela com nome, finalidade, dono, destino, vínculo direto ou indireto com escritório, chaves estrangeiras, contagem, volume, campos criptografados, caminhos de arquivos e regra de reconciliação. Incluir tabelas auxiliares, pivôs, históricos, registros excluídos logicamente, migrations, cache, sessões, filas, tarefas agendadas, views, triggers e eventos de banco quando existirem.

Conferir a quantidade de operadoras ativas e inativas. Procurar IDs distintos, vínculos nulos, órfãos e referências a outras operadoras, inclusive pelo caminho empresa → importação → lançamento. Documentar exceções legítimas, como administradores globais. **Se houver dados de outro escritório, bloquear a cópia integral** e definir a extração por dependências antes de seguir.

Mapear consultas diretas, conexões fixas, joins, validações exists/unique, operações em lote, uso de withoutGlobalScope, comandos Artisan, scripts Python, URLs assinadas, Livewire, webhooks, OAuth e credenciais criptografadas. Conferir onde PHP, Node e Python gravam arquivos fora de storage. Levantar diretórios, bancos, permissões e filas reais sem expor segredos no relatório.

### 4.2 Construção do Control e provisionamento

Separar migrations administrativas das operacionais. O Control usa sua própria tabela de migrations. Para o banco atual, manter o histórico operacional já aplicado e conferir diferenças antes de executar alterações. Para um novo escritório, provar que a cadeia de migrations constrói uma base vazia. Se depender de dados antigos, gerar uma estrutura inicial revisada e testar equivalência com uma base atualizada. Nunca executar a mesma mudança duas vezes para corrigir o histórico.

O fluxo **Novo escritório** deve reservar identificadores e domínio, criar banco e credenciais exclusivas, preparar diretórios, aplicar estrutura e dados mínimos, criar a operadora local e convidar o administrador. Em seguida, configurar TLS e serviços, validar o acesso e ativar o escritório. Se falhar, manter o destino inativo, registrar a última fase confirmada e permitir retomar. Não apagar automaticamente uma base que possa conter dados.

## 5. Migração piloto do Dal Ongaro

**Estratégia recomendada para um único escritório confirmado.** Fazer cópia consistente da base inteira para um novo banco operacional e preservar os IDs. Extrair para o Control somente os cadastros administrativos necessários. Evitar recriar empresas, notas e lançamentos individualmente. A base de origem permanece protegida para recuperação durante o prazo definido.

### 5.1 Ensaio fora da produção

- [ ] Desativar saídas para emissão, pagamentos, e-mails, WhatsApp e sincronizações externas no destino antes de iniciar processos. Usar simulações e dados sanitizados para testes funcionais.
- [ ] Restaurar backup em ambiente restrito. Para provar recuperação de dados criptografados, usar procedimento controlado com acesso temporário à chave original. Não distribuir a chave de produção à homologação permanente.
- [ ] Executar a migração em modo de simulação, gerar a matriz de diferenças, medir tempo e espaço. Ensaiar também a restauração de arquivos e a volta ao ambiente anterior.
- [ ] Conferir acesso dos perfis, documentos, amostras de notas autorizadas, vínculos de empresa, restrições e leitura de credenciais sem registrar valores secretos.
- [ ] Registrar duração do corte, tempo para recuperação, ponto de decisão e responsáveis. Definir a janela real a partir das medições.

### 5.2 Roteiro do corte autorizado

| Ordem | Ação | Evidência de conclusão |
|---|---|---|
| 1 | Registrar versão em uso, banco de origem e destino, serviços ativos, horário, responsável e plano de retorno. Manter a mesma versão funcional durante a migração. | Identificação dos dois ambientes e autorização registrada. |
| 2 | Interromper novos lotes, escritas e agendamentos. Reter webhooks de forma durável ou comprovar retentativa do fornecedor. Aguardar trabalhos iniciados. | Nenhuma escrita em andamento. Pendências inventariadas e resultados incertos identificados. |
| 3 | Pausar consumo das filas e processos externos após drenagem. Conferir default, automacoes, documentos e demais filas descobertas. | Nenhum worker antigo capaz de voltar a consumir durante a cópia. |
| 4 | Gerar backup final consistente do banco, arquivos e configurações. Verificar integridade e confirmar acesso para recuperação. Tornar a origem indisponível para escrita da aplicação. | Identificador de backup, horário, tamanho, hash e resultado das verificações. |
| 5 | Restaurar no banco de destino. Preservar a APP_KEY original do Dal Ongaro em produção para ler dados já criptografados. Copiar arquivos com permissões restritas e validar os caminhos. | Banco e arquivos conferidos. Chaves independentes para todos os novos escritórios. |
| 6 | Aplicar apenas migrations pendentes revisadas. Conferir schema e executar a reconciliação abaixo. Invalidar sessões antigas e impedir execução duplicada das filas copiadas. | Relatório assinado pelo responsável técnico e validação funcional do escritório. |
| 7 | Direcionar o domínio ao novo ambiente em manutenção. Verificar login, navegação, documentos, revisão efetiva, recursos fiscais, filas e agenda sem produzir efeitos externos. | Testes aprovados ou retorno antes da liberação. |
| 8 | Liberar o destino como escritor único. Retomar filas, webhooks e agenda gradualmente. Conferir eventos recebidos durante a janela. | Uma execução por tarefa, sem duplicidade e sem acesso à origem antiga. |

### 5.3 Relatório de reconciliação

| Grupo | Comparação entre origem e destino |
|---|---|
| Estrutura e registros | Tabelas, colunas, índices, chaves, migrations, contagens, IDs, sequências e órfãos. Justificar diferenças previstas em sessões, cache e tabelas centrais. |
| Contabilidade | Totais de débitos e créditos por empresa e competência, quantidade de lançamentos e importações, saldos e vínculos de origem. |
| NFS-e | Quantidade e valor por prestador, competência e estado, chaves de autorização, lotes, tentativas, pendências, perfis e evidências tributárias. |
| Usuários | Papéis, vínculos, permissões por empresa e negativas de acesso. Separar contas técnicas das operacionais. |
| Arquivos | Manifesto de caminhos, tamanhos e hashes, arquivos ausentes ou órfãos, leitura de XML, DANFSE e certificados por usuário autorizado. |
| Processamento | Jobs pendentes, reservados e falhos, tokens de idempotência, eventos retidos e responsáveis pela reconciliação. |

Toda divergência deve ter explicação verificável. Diferença de saldo, nota autorizada ausente, falha de descriptografia ou acesso cruzado impede abrir a base. A equipe técnica registra a evidência e o responsável do escritório valida os totais.

### 5.4 Recuperação

**Antes de novas gravações**, interromper o destino, confirmar que nenhuma operação externa ocorreu e restaurar o apontamento e os serviços da origem. Verificar saúde antes de liberar o acesso.

**Depois de novas gravações**, bloquear novas escritas e preservar uma cópia do estado atual. Identificar o que ocorreu após o corte, inclusive notas autorizadas externamente. Corrigir no destino ou reconciliar as diferenças antes de uma restauração autorizada. Nunca colocar as duas bases em operação simultânea. Manter a origem restrita até a aprovação formal do encerramento e aplicar a política de retenção.

## 6. Filas, arquivos e integrações fiscais

- **Filas.** Configurar banco, jobs, falhas e lotes por instalação. O worker deve iniciar no destino correto antes de restaurar modelos do job. Validar instalação, operadora e empresa também nas falhas e retentativas. IDs locais podem coincidir entre bases. Jobs incompatíveis ficam retidos para análise.
- **Emissão.** Preservar tentativas, tokens, snapshots e chaves. O job EmitirNotaLoteJob usa a fila default. Se o portal puder ter autorizado uma nota antes de uma interrupção, reconciliar o retorno antes de qualquer novo envio. Não limpar jobs para concluir a troca.
- **Agenda.** Habilitar um agendador por instalação ativa. Conferir despacho de automações, limpeza de temporários e expiração de exportações. Impedir que versão anterior e nova executem a mesma tarefa. Validar timeout e retry_after efetivos, mantendo o segundo superior ao primeiro.
- **Arquivos e cache.** Raízes privadas e usuários de serviço separados. Manter prefixos de operadora existentes durante a conversão. Isolar temporários, exports, logs, locks e sessões. Identificar e migrar caminhos legados antes de desativar a leitura global.
- **Integrações.** Vincular o retorno OAuth ao escritório, usuário e sessão de origem. Validar assinatura ou segredo de webhook e resolver o destino pela integração cadastrada. Rejeitar divergências. Deduplicar pelo identificador do evento e instalação. Validar callbacks do Google, Drive, WhatsApp e Emissor Virtual conforme habilitação.
- **Operação.** Exibir no Control estado do banco, revisão, último contato, filas, última execução da agenda, último backup e resultado do teste de recuperação. Restringir logs a metadados técnicos. Alertar sobre agente sem comunicação, falhas repetidas ou backup vencido segundo a política definida.

## 7. Compilações e revisões pelo navegador

O Eficere Control já separa compilação, publicação e atribuição. A adaptação conserva esse fluxo e usa a branch master do Integrar. O Control gerencia os ambientes e o executor local continua mesmo quando o navegador é fechado.

| Tela proposta | Ações e resultado |
|---|---|
| Escritórios | Criar, consultar provisionamento e abrir suporte autorizado. Mostrar separadamente homologação e produção. |
| Compilações | Atualizar catálogo, selecionar branch e SHA, ver autor, data e mensagem, compilar e liberar ou aproveitar compilação pronta. |
| Revisões | Consultar versão, origem, testes, compatibilidade, aprovação e instalações em uso. |
| Alterar revisão | Mostrar escritório, ambiente, versão atual e alvo, alterações de banco, atividade fiscal e condições de retorno. Confirmar ou agendar. |
| Histórico | Consultar etapas, logs sanitizados, resultado, backup e versão efetivamente servida. |

### 7.1 Preparação e publicação

1. Sincronizar as referências remotas em conta de leitura, sem alterar a versão ativa. Sugerir atualização a cada cinco minutos e botão manual. Validar SHA completo e branch permitida. Restringir outras branches à homologação autorizada.
2. Reservar número único no padrão 1.0.0, 1.0.1 e seguintes, adaptando a sequência às versões existentes. Registrar solicitante e operação. Impedir duplicação por clique repetido ou concorrência.
3. Compilar em diretório isolado por SHA, sem banco, chaves ou storage produtivos. Usar lockfiles, Composer de produção, Vite e runner TypeScript. Conferir vendor, public/build/manifest.json, assets, dist do runner, Node 24 ou superior compatível, Playwright, Chromium e conversores Python.
4. Testar com dados descartáveis. Registrar resultados reais. Publicar manifesto assinado com versão, branch, SHA, hash, requisitos de ambiente e migrations. Excluir arquivos de ambiente, certificados, dados, logs, dumps e caches com segredos.
5. Reutilizar a compilação aprovada por hash. Se houver mudança de dependências ou ferramenta que exija recompilar, gerar nova identidade de artefato e homologar novamente. Uma revisão publicada nunca muda de conteúdo. Nenhuma instalação muda ao publicar.

### 7.2 Ativação por escritório

Selecionar o escritório e o ambiente. Verificar aprovação de produção, assinatura, hash, espaço, serviços, banco e migrações. Adquirir bloqueio exclusivo por instalação que também impeça deploy manual concorrente. Preparar a nova revisão sem sobrescrever arquivos ativos. Manter os dados persistentes fora do diretório de releases.

Aplicar a drenagem da seção 5.2 e validar backup. Comparar migrations já executadas com as reconhecidas pela revisão. Bloquear divergências sem plano validado. Executar pendências com o código de destino e revisar a idempotência de nfse:instalar-recursos. Preservar configurações tributárias revisadas.

Trocar o link current da instalação de forma atômica e recarregar apenas os processos correspondentes. Conferir domínio HTTPS, rota /up, SHA efetivo, login, Livewire, assets, storage, schema, runner, filas e agenda. Reabrir o tráfego após validação. Avisar usuários com telas antigas para recarregar sem perder uma edição em andamento. Registrar o resultado e testar que o outro escritório permaneceu na mesma revisão.

**Retorno de versão.** Confirmar compatibilidade de schema, configurações e jobs antes de voltar o código. Não desfazer migrations automaticamente. Se houver alteração incompatível ou execução parcial, manter manutenção e corrigir para frente ou seguir o procedimento de recuperação. O Control deve continuar acessível durante o incidente.

### 7.3 Permissões e infraestrutura

Separar permissões para preparar, homologar, ativar, retornar e conceder suporte. Exigir confirmação reforçada para produção. O navegador envia uma intenção autenticada com destino e revisão. O serviço local aceita ações predefinidas, valida expiração e repetição e mantém histórico durável fora do banco em migração. Os comandos privilegiados ficam limitados às unidades necessárias.

No primeiro servidor, usar worker administrativo independente e fila própria do Control. Em hosts separados, distribuir o mesmo pacote verificado por canal privado e autenticado. Instalar inicialmente os serviços com acesso técnico autorizado, simulação e backup de configuração. A atualização rotineira deve funcionar sem SSH. Atualizar o próprio Control em processo separado, com testes de compatibilidade e sem trocar as revisões dos escritórios.

## 8. Homologação e critérios de aceite

Executar com dois escritórios fictícios A e B, cada um com empresas e usuários que tenham os mesmos IDs numéricos e dados diferentes. Usar MySQL descartável e ambiente nativo representativo para a implantação. Os testes são previstos e ainda não foram executados.

| Caso | Resultado exigido |
|---|---|
| Acessar B com sessão de A ou alterar o ID em uma chamada Livewire | Acesso negado e nenhuma gravação. Domínio desconhecido não abre o primeiro escritório. |
| Usuário restrito solicita XML, exportação ou certificado de outra empresa de A | Acesso negado mesmo dentro da base correta. |
| Executar jobs de A e B com IDs iguais, incluindo falha e retentativa | Cada execução acessa apenas o banco e arquivos do destino autorizado. |
| Criar B e interromper o provisionamento pela metade | B permanece inativo. A retomada não duplica cadastros nem afeta A. |
| Receber callback de A no contexto de B ou webhook repetido | Divergência rejeitada e evento válido processado uma única vez. |
| Restaurar o backup de A em ambiente isolado | Relatório confere saldos, notas, arquivos e vínculos. B permanece intacto. |
| Publicar uma revisão e fechar o navegador | Operação continua, log disponível e nenhuma instalação é atualizada. |
| Ativar em A com nota em envio ou backup inválido | Troca adiada ou bloqueada. Nenhuma transmissão duplicada. |
| Atualizar A com B na versão anterior | Somente A muda de código, schema, workers e agenda. B continua funcional. |
| Interromper a ativação ou falhar no teste de origem | Estado recuperável, sem falso sucesso. Retorno condicionado à compatibilidade. |
| Tentar instalar versão incompatível ou pacote alterado | Operação recusada antes de modificar o banco ou o código ativo. |
| Atualizar o Control | Administração funcional após a troca e versões operacionais preservadas. |

No desenvolvimento, seguir tests/TestCase.php e usar Tenant no nome das classes que precisam de MySQL real. Adaptar o ambiente de teste para criar e proteger as duas bases descartáveis. Executar a suíte PHP pelo Docker de desenvolvimento, build do Vite quando aplicável, testes do runner, scripts e smoke tests nativos. Registrar commit, comandos, contagens de testes, falhas, duração, divergências e evidências. Não usar credenciais ou transmissões fiscais reais nos testes.

## 9. Gestão comercial após estabilização

Cadastrar planos, módulos habilitados, limites e vigências por escritório. Definir quais funcionalidades pertencem a cada plano antes de iniciar cobrança. Aplicar permissões no backend e respeitar restrições por empresa. Auditar mudanças e prever comportamento durante indisponibilidade do Control. Evitar bloquear a consulta a registros históricos ou interromper uma transmissão em andamento por mudança contratual. Preços, carência, suspensão e política de exportação dependem de decisão comercial.

## 10. Primeiro pacote de desenvolvimento

**Objetivo do primeiro ciclo** — entregar em desenvolvimento o inventário de dependências, um Control mínimo e duas instalações descartáveis com isolamento comprovado. Manter a base real intocada.

- [ ] Gerar relatório de schema e dependências em modo somente leitura com totais agregados e nenhuma credencial.
- [ ] Definir migrations e conexão do Control, cadastro de instalações e resolução do domínio antes da sessão.
- [ ] Preparar duas bases MySQL de teste, credenciais distintas, arquivos e filas separados. Preservar empresa_operadora_id e os filtros por empresa.
- [ ] Validar login, suporte, Livewire, downloads, jobs e scheduler com IDs coincidentes. Demonstrar que o segundo escritório pode nascer vazio.
- [ ] Entregar relatório dos testes e roteiro de ensaio do Dal Ongaro com estimativa baseada nas medições disponíveis.

A passagem à produção depende da conferência da topologia real, do inventário de dados, da restauração de teste e de janela autorizada. As decisões sobre domínios, infraestrutura dedicada, quantidade de revisões retidas e tempo máximo de recuperação ficam para o levantamento. O desenvolvimento isolado pode começar antes dessas definições.

## 11. Referências para a equipe

**Integrar** · [master consultada em 5425391](https://github.com/fabiano-silva-dev/integrar/tree/5425391de76c5f43ff43ecb5523a7318060b9f55)

- [Regras de isolamento](https://github.com/fabiano-silva-dev/integrar/blob/5425391de76c5f43ff43ecb5523a7318060b9f55/.cursor/rules/multi-tenant.mdc), [contexto](https://github.com/fabiano-silva-dev/integrar/blob/5425391de76c5f43ff43ecb5523a7318060b9f55/app/Services/OperadoraContext.php) e [filtro por operadora](https://github.com/fabiano-silva-dev/integrar/blob/5425391de76c5f43ff43ecb5523a7318060b9f55/app/Models/Concerns/BelongsToOperadora.php).
- [Arquivos por escritório](https://github.com/fabiano-silva-dev/integrar/blob/5425391de76c5f43ff43ecb5523a7318060b9f55/app/Services/OperadoraStorage.php), [emissão em lote](https://github.com/fabiano-silva-dev/integrar/blob/5425391de76c5f43ff43ecb5523a7318060b9f55/app/Jobs/Nfse/EmitirNotaLoteJob.php), [agenda](https://github.com/fabiano-silva-dev/integrar/blob/5425391de76c5f43ff43ecb5523a7318060b9f55/routes/console.php) e [scripts operacionais](https://github.com/fabiano-silva-dev/integrar/blob/5425391de76c5f43ff43ecb5523a7318060b9f55/script-manutencao/README.md).

**Eficere** · referência do estudo anterior em [7dd45a9](https://github.com/Iconeweb-dev/eficere/tree/7dd45a94318acfccf1db8219373dd124517f08b8)

- [Revisões por tenant](https://github.com/Iconeweb-dev/eficere/blob/7dd45a94318acfccf1db8219373dd124517f08b8/docs/RELEASES_POR_TENANT.md), [resolução do banco](https://github.com/Iconeweb-dev/eficere/blob/7dd45a94318acfccf1db8219373dd124517f08b8/backend/app/Domains/Core/Services/TenantResolver.php), [troca de revisão](https://github.com/Iconeweb-dev/eficere/blob/7dd45a94318acfccf1db8219373dd124517f08b8/backend/app/Domains/Control/Services/ReleaseManager.php) e [atualização isolada do Control](https://github.com/Iconeweb-dev/eficere/blob/7dd45a94318acfccf1db8219373dd124517f08b8/script-manutencao/atualizar-control.sh).

Antes de codificar, conferir as branches atuais e as regras do repositório. As referências identificam o ponto de partida e não comprovam o estado dos servidores.
