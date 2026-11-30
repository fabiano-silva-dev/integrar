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
- Fluxo orientado e retomável: cadastro, configurações fiscais, certificados e acessos (senha, certificado digital e procuração conforme recursos existentes), serviços, verificação de prontidão. Não considerar cadastro equivalente a autorização para emissão.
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
