# IntegraExpert Control — avaliação da V3 e da produção

Inspeção em 29/12/2026, por volta das 17h43 (UTC−3). Leitura via SSH, configurações em cache do Laravel, metadados e consultas agregadas em transações MySQL somente de leitura. Nenhum teste de escrita, restauração ou transmissão. O inventário é preliminar e não certifica a integridade da origem.

**Decisão recomendada** — iniciar o piloto com dados fictícios. Bloquear a cópia integral e o corte. A regra da seção 4.1 da [V3](../IntegraExpert_Plano_de_Implementacao_V3.md) se aplica mesmo com a segunda operadora inativa.

## Prioridades antes de usar dados reais

1. **Segurança da origem.** A tabela readme_to_recover tem duas linhas. Ambas correspondem a pelo menos um termo de uma busca por indicadores de resgate. O próprio script hardening_seguranca_servidor.sh, linhas 425–432, sinaliza essa tabela. A criação registrada em 14/06/2026 às 17h06 coincide com a de outras tabelas. Uma importação antiga pode explicar a data. Não se pode datar um incidente ou concluir comprometimento atual por esse achado. Preservar evidências, confrontar backups anteriores e logs de acesso e confirmar a integridade da fonte antes de migrar. Excluir a tabela do conjunto operacional de destino sem apagar o original. O script antigo pressupõe Docker para MySQL e não foi executado.
2. **Recuperação.** Cron do usuário de deploy às 02h, dump de 254.607.121 bytes em 29/12 e 7,8 GiB na pasta local de backups. O script backup-automatico.sh cobre SQL. Não foi possível confirmar cópia externa, retenção imutável ou cobertura do storage por outros processos. Verificar cópia independente de banco, arquivos e chaves sob custódia separada. Restaurar em rede isolada, bloquear saídas, validar leitura de documentos e dados cifrados e medir tempo e perda máxima aceitável. [Orientação da CISA sobre backups e restauração](https://www.cisa.gov/sites/default/files/2023-12/aa23-352a-stopransomware-play-ransomware.pdf#page=9).
3. **Separação.** Preservar os dois conjuntos até definir o destino do segundo. Usar lista explícita de tabelas e registros permitidos, com IDs originais, tabelas filhas por vínculo e catálogo revisado. Não derivar a seleção apenas das empresas ativas.

## Dados medidos

| Indicador | Dal Ongaro, ID 1 | ID 2 |
|---|---:|---:|
| Escritório | Ativo | Inativo |
| Empresas ativas | 24 | 1 |
| Usuários locais marcados ativos | 12 | 2 |
| Importações | 352 | 7 |
| Lançamentos | 78.965 | 2.212 |
| Terceiros | 427 | 287 |
| Conversões de extrato | 168 | 31 |
| Notas em nfse_notas | 341 | 0 |
| Documentos em documentos_fiscais | 77.839 | 0 |

A marca de usuário ativo não implica acesso efetivo. User::podeAcessarSistema verifica também a situação do escritório. Há um super_admin global ativo. Nos 153 relacionamentos por ID entre tabelas com empresa_operadora_id, não apareceram pais ausentes para chaves preenchidas nem IDs de operadora não nulos divergentes. Doze referências em oito relacionamentos apontam para o usuário global, inclusive em notas e importações. Preservar o autor histórico sem transferir permissão global.

Os 81.177 lançamentos conferem com a empresa e a importação nos vínculos testados. Duas importações de A não têm empresa_id e seriam perdidas por um filtro baseado em INNER JOIN com empresas. As 148 linhas de historicos_padrao_descricoes pertencem a B via historicos_padrao_layout. Os 20 acessos usuário–empresa apontam para empresas de A, sem divergência de operadora não nula.

**Como ler o [inventário CSV](inventario.csv)** — 101 tabelas, 247 referências de chave estrangeira e aproximadamente 330 MiB com índices. Contagens de linhas por consulta, tamanhos estimados. 77 tabelas com coluna direta, uma de operadoras, cinco atribuídas por vínculo e 18 sem divisão automática. Células vazias são medições não atribuídas. Não foram vistas views, triggers ou eventos no escopo da conta da aplicação. As consultas complementares ocorreram em momentos distintos. Repetir a conferência em cópia consistente. Completar a matriz com finalidade, campos cifrados, caminhos, registros excluídos logicamente e regras de conciliação por tabela.

Todos os 127 arquivos de migration constam no histórico. Há 128 registros porque 2025_01_27_000001_create_layouts_importacao_table aparece duas vezes. Comparar a estrutura restaurada com uma instalação vazia antes de automatizar a validação de versões. Não alterar o histórico sem entender a duplicidade.

## Infraestrutura e impacto na V3

| Observado | Consequência para o piloto |
|---|---|
| Local em 148c2ca e servidor em 5425391. A diferença é apenas o documento. Ubuntu 24.04.2, 3 vCPUs, 7,8 GiB RAM, 5,3 GiB disponíveis, sem swap, 81 GiB livres na raiz. | A fotografia não dimensiona duas instalações. Medir picos com Chromium, filas e restauração concorrentes. Três cópias adicionais de 22 GiB deixariam cerca de 15 GiB antes de builds, logs e crescimento. |
| Apache atende o domínio principal e o alias www, PHP-FPM 8.3 com um pool www de até cinco processos, MySQL 8.0.46 nativo, Node 24.20.0. Evolution API e PostgreSQL em Docker. | Criar host padrão de recusa, host e socket por instalação, usuários e permissões separados. Mapear sessões e callbacks da Evolution. Para recarga independente, usar serviços FPM separados ou provar que trocar uma revisão não exige recarregar o serviço comum. |
| /var/www/html aponta para a pasta da aplicação. public/storage usa esse alias. ImportadorAvancado e DetectorTabelaPlanilhaService resolvem scripts pelo mesmo caminho absoluto. | Uma revisão pode executar o conversor de outra. Resolver scripts pela raiz da revisão e arquivos pela raiz persistente da instalação. Testar duas versões distintas e verificar o caminho efetivamente executado. |
| storage/app/1/automacao-fiscal ocupa 22 GiB. A pasta 2 ocupa 1,4 MiB. Há caminhos globais, inclusive nfse-autorizadas, exports, temporários, runner e um dump antigo. | Gerar manifesto por proprietário, caminho, tamanho e hash. Reconciliar com registros e separar arquivos sem vínculo. Medir pré-cópia e sincronização final durante a pausa. |
| Sessão, cache e filas usam banco. Cookie configurado para todo o domínio. | Antes de abrir subdomínios, usar cookie restrito ao host, nomes distintos e expirar o cookie amplo. Separar chaves, cache de configuração e diretórios graváveis por instalação, inclusive ao reutilizar um artefato. |
| integrar-queue e integrar-scheduler rodam como usuário de deploy. integrar-queue-automacoes roda como www-data e lê automacoes, documentos e default. Fila geral também atende default. Jobs e falhas estavam zerados na consulta. | Drenar os dois consumidores e pausar produtores. Separar o usuário de deploy do runtime. O script atual reinicia unidades globais. Impedir seu uso nas instalações gerenciadas. |
| retry_after de 960 s. EmitirNotaLoteJob pode usar 900 s. O systemd concede 360 s ao worker geral e 960 s ao de automações. | Uma parada do geral durante emissão pode encerrar o processo antes da conclusão. Alinhar o prazo de parada ao job mais longo com margem, verificar drenagem e reconciliar resultados incertos antes de reenviar. |

## Sequência sugerida

Manter o Control independente e adiar o catálogo de revisões. Permitir o desenvolvimento com bases sintéticas em paralelo à investigação. Exigir o encerramento da etapa 0 antes do ensaio real. Incluir no primeiro ciclo um teste de extração com operadora inativa, importação sem empresa, autor global, tabelas filhas e arquivos legados. Demonstrar que B permanece intacto durante a troca de A. Só definir janela após restauração, conciliação de saldos e documentos e ensaio de retorno com escrita bloqueada.

O acesso sem senha de sudo não estava disponível. Não foram auditados serviços restritos, backups do provedor, logs históricos ou conteúdo dos documentos. Não foram executados testes funcionais ou de carga. Nenhum deploy ou alteração de produção.
