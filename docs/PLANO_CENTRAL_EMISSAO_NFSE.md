# Central de Emissão de NFS-e — plano aprovado de reorganização

Data: 30/11/2026. Estado: implementação iniciada; itens abaixo são critérios de entrega, não confirmação de funcionalidades prontas.

## Objetivo
Transformar a emissão de NFS-e em módulo com navegação e página inicial próprias, sem separar aplicação, autenticação, banco ou cadastro de empresas. Preservar Laravel/Livewire e os fluxos já existentes, sem modificar regras de transmissão fiscal fora do necessário.

## Entrada e navegação
- Primeiro atalho da página inicial do IntegraExpert: **Central de Emissão de NFS-e**.
- Mesmo nome no menu principal. Ambos abrem outra aba do navegador (target="_blank", rel="noopener"); navegação interna permanece na aba do módulo.
- Layout dedicado, reaproveitando shell, identidade, autenticação, seleção de escritório e componentes existentes; link para retornar ao IntegraExpert.
- Página inicial exclusiva com atalhos e indicadores reais de competência, notas emitidas, pendências, erros e recorrências, sem números fictícios em produção.
- Menu Operação: Página inicial, Emitir NFS-e/Notas de serviço, Recorrências, Importar planilha, Conferência e lotes.
- Menu Cadastros: Empresas emissoras, Tomadores, Serviços (listagem e formulário próprios).
- Menu Configurações: Configurações fiscais (incluindo perfis tributários da empresa e dos serviços), Certificados e acessos.
- Menu Administração: Visão geral do escritório, Gerenciamento de perfis, Permissões de usuários, Simulações, Homologação, Fila de homologação, Configurações gerais, Histórico de atividades. Reaproveitar rotas existentes e não expor links sem funcionalidade.
- Migrar todas as seis abas atuais (notas, tomadores, serviços, importar, conferência, recorrências) para navegação lateral, preservar links antigos e deep links.

## Empresa emissora
- Seletor em destaque, permanentemente visível no início do menu lateral; exibir razão social e CNPJ da empresa prestadora.
- Reaproveitar seleção válida ao entrar. Sem seleção, apresentar imediatamente seleção pesquisável por nome/CNPJ e ação **Cadastrar empresa emissora**. Não permitir operações dependentes de empresa sem contexto válido.
- Ação **Cadastrar empresa emissora** também disponível no menu e listagem, inclusive para operador. Reaproveitar cadastro central; prevenir duplicidade por CNPJ dentro do escritório; não exigir seleção prévia para cadastrar.
- Na inclusão pelo CNPJ, o foco começa no documento. **Buscar dados** consulta o cadastro e apresenta o retorno para conferência em modo somente leitura. **Salvar empresa** grava os dados consultados, com o código IBGE no formato de sete dígitos quando o município é identificado.
- Se o escritório tem um certificado A1 vigente, salvar abre a confirmação **Empresa salva** com **API Nacional** e **Certificado por procuração** selecionados. Após confirmar, o modal mostra o cadastro concluído, a gravação do acesso, a consulta à SEFIN e o tempo decorrido. Se a resposta for inconclusiva, a numeração da DPS fica pendente e a consulta pode ser retomada. Sem A1 vigente do escritório, a ativação segue pela ficha da empresa.
- A preparação segue a ordem **Cadastro da empresa**, **Certificados e acessos**, **Configuração tributária da empresa** e **Serviços**. O atalho **Configurar tributação** abre o perfil da competência escolhida. Para um novo perfil do mês atual, o formulário reaproveita o regime salvo ou sugere o enquadramento cadastral quando ele é identificado. A gravação do perfil vigente também atualiza o regime de emissão.
- Ao abrir a configuração tributária do mês atual, o sistema pode aprovar o perfil da empresa se o acervo estiver completo e a IA confirmar os mesmos dados fiscais dos XMLs. A análise exige duas notas conferidas, incluindo pelo menos uma da competência atual, e registra o resultado no histórico. Pendências ou divergências exigem revisão fiscal.
- Proteger operações em abas simultâneas: contexto explícito ou bloqueio de operação obsoleta após troca da empresa; nunca gravar na empresa errada. Resolver empresa e escritório no backend.

## Permissões
- Operador: notas, tomadores, serviços, cadastro de empresa emissora, importação, recorrências, conferência/lotes, **Configurações fiscais**, configurar perfis da empresa e vincular serviços, **Certificados e acessos**.
- Administrador: operações anteriores, gestão coletiva de perfis (copiar entre empresas, duplicar e mesclar), gestão de permissões e configurações gerais. Separar gestão coletiva da configuração fiscal individual. Simulações/homologação e visão geral gerencial conforme permissões administrativas existentes; revisar papel gerente e super_admin sem ampliar acesso por acidente.
- Operador não pode copiar/mesclar perfis nem gerenciar permissões; proteger ações no backend, inclusive chamadas diretas Livewire, não apenas ocultar botões.
- Mesclagem: prévia de diferenças e vínculos afetados, confirmação, transação, auditoria, preservação de snapshots fiscais e histórico; proibir cruzamento de escritórios.
- Certificados e credenciais: não exibir segredos, preservar criptografia, isolamento e auditoria; separar acesso a credenciais da autorização de homologar/transmitir.

## Etapas
1. Inventário das rotas, componentes, menus e verificações de acesso; layout e entrada em nova aba, migração da navegação atual.
2. Seleção obrigatória e cadastro de empresa emissora integrado ao cadastro existente.
3. Permissões individuais e administrativas separadas; ajustes de serviços/perfis e acessos.
4. Gestão coletiva de perfis e painel com indicadores reais; histórico conforme recursos existentes.
5. Testes de autorização e isolamento, navegação direta, voltar/avançar, nova aba, seleção/troca, criação de empresa, formulários e fluxos existentes; regressão de importação, recorrência e conferência. Não transmitir notas reais nem alterar produção.

## Validação
Executar testes em Docker (docker compose exec app php artisan test); se houver novas classes Tailwind/JS/CSS, docker compose exec app npm run build. Homologar no navegador, inclusive mobile e múltiplas abas. Registrar resultados reais e impedimentos. Sem deploy automático de produção.

## Registro de implementação — 30/11/2026

Primeira etapa publicada diretamente em master (até 6df1ed2):
- Nova página inicial em /nfse/inicio e primeiro cartão da página inicial principal, com abertura em nova aba.
- Acesso pelo menu principal em nova aba.
- Shell compartilhado com sidebar própria da NFS-e, seletor de empresa no início da sidebar, atalhos para as rotinas existentes e retorno ao IntegraExpert.
- Seleção de empresa ativa do escritório, com busca por razão social/CNPJ quando não houver seleção válida.
- Rota /nfse/empresas reutiliza GerenciadorEmpresas; atalho abre formulário sem empresa previamente selecionada e utiliza o rótulo Cadastrar empresa emissora.
- As seis abas operacionais foram substituídas por links no menu lateral, mantendo os parâmetros de URL existentes e os componentes Livewire.
- Não houve mudança nas regras de transmissão nem nas permissões fiscais nesta etapa.

### Pendências de continuidade — registro da primeira etapa
- Separar autorização de configuração individual do prestador da autorização administrativa. PreparacaoNfse::podeConfigurar e AcessoEmissaoNfse::empresa são reutilizadas por homologação, simulações, fila, perfis e transmissão; não ampliar genericamente essas verificações. Criar verificações específicas, incluindo autorização do worker de teste de acesso, proteção contra troca de empresa em outra aba e testes de operador autorizado / acesso a outro escritório negado.
- Permitir ao operador Configurações fiscais, Certificados e acessos e perfis da empresa; restringir cópia e mesclagem ao administrador. O teste test_operador_nao_configura_credenciais em NfseAcessoSimulacaoTenantTest deve ser ajustado à nova regra, preservando os testes de negação de acesso a outras empresas/escritórios.
- Completar gerenciamento coletivo de perfis, indicadores reais da página inicial, fluxo guiado de preparação e revisão de visibilidade das opções administrativas. Visão geral do escritório mantém por enquanto a permissão já existente no código.
- Revisar os links internos do cadastro reaproveitado para permanecer no contexto da NFS-e e concluir seleção após cadastro.
- Homologar o comportamento em navegador desktop/mobile e múltiplas abas, executar suíte automatizada e build Vite. Nesta sessão as alterações foram realizadas pela API do GitHub, sem checkout executável do repositório ou Docker. Testes e build não executados. Não considerar pronto para produção.


## Continuidade de 30/11/2026 — implementação e testes

Base inicial: `f2faaf53eb63f66babfee4fa4e889d47ba43fa0e`. Os itens desta seção atualizam as pendências históricas acima.

Implementados: autorização individual do operador separada das verificações administrativas; emissão operacional com permissão explícita; worker de teste de acesso com revalidação do operador; bloqueio de mutações obsoletas em acessos; gestão coletiva de perfis com cópia, duplicação e mesclagem por nova versão, prévia, confirmação, transação e auditoria; indicadores reais por competência; preparação retomável; seleção após cadastro manual/certificado; normalização de CNPJ legado; links internos da visão geral; histórico de atividades e upload de A1 próprio sem sair do módulo. Operador não administra perfis coletivos, usuários, simulações ou homologação. Gerente mantém os acessos administrativos existentes; gestão coletiva fica para admin/super_admin. Super_admin exige contexto de escritório nas gravações.

A mesclagem preserva os perfis anteriores e os snapshots das notas. Não redireciona vínculos históricos. A versão de origem prevalece nas diferenças exibidas na prévia; serviços de destino usam o regime vigente da empresa de destino.

Suíte PHP integral concluída localmente e em Docker/MySQL 5.7: **517 aprovados, zero reprovados, 4.594 assertions**. Build Vite aprovado. Runner: 39 testes unitários e 19 testes Chromium de portal simulado aprovados; typecheck, lint e build aprovados. Máscara JavaScript, leitor Python e scripts de instalação/atualização também aprovados.

**Homologação no navegador concluída:** os dois roteiros Chromium executaram navegação desktop/mobile, nova aba autenticada, cadastros e edições, configuração fiscal, acesso fictício e upload de certificado autofirmado, seleção automática após cadastro, cópia administrativa de perfis, importação, recorrência, lotes, histórico e menus por perfil. Duas abas reais comprovaram bloqueio HTTP 403 de gravação após troca de empresa, sem credenciais na empresa incorreta. Nenhum erro JavaScript/console ou HTTP inesperado. Foram capturadas 33 screenshots, incluindo todas as telas solicitadas.

A homologação identificou e corrigiu também o recolhimento do formulário após selecionar o certificado e o tratamento da exclusão de empresa com histórico NFS-e. O histórico é preservado e o usuário é orientado a inativar a empresa.

Código homologado: `c9aaf07b91df436124734f97ebcbd002338cfbb4`. [CI final aprovado em todos os jobs](https://github.com/fabiano-silva-dev/integrar/actions/runs/46409307402). [Screenshots e evidências](https://github.com/fabiano-silva-dev/integrar/actions/runs/46409307402/artifacts/15374510090). Escopo, correções, commits e limites: [relatório final](RELATORIO_CENTRAL_NFSE_2026-11-30.md).

Publicação direta em master, sem pull request. Nenhuma produção, credencial real ou emissão fiscal utilizada. A atualização controlada do código pode ser programada; a liberação da emissão externa continua dependente da homologação fiscal autorizada com o provedor oficial. Os registros anteriores de pendências representam a primeira etapa e são substituídos pelos resultados desta continuidade.
