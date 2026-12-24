# IntegraExpert | Módulo de emissão de NFS-e

**Especificação funcional e técnica — versão 1.16 — 27/11/2026**

**Repositório:** `fabiano-silva-dev/integrar` · branch `master`  
**Situação:** fases 1 parcial, 2A, 2B.1, 3A e 3B publicadas; incremento 2B.2 de acesso e simulação em fila publicado; incremento 2B.3 publicado; núcleo experimental de DPS local (2B.4) publicado; numeração e persistência local (2B.5) publicadas; transporte e aprovação restritos (2B.6) publicados; interface e artefatos de homologação (2B.7) publicados; fila coletiva de homologação (2B.8) publicada; perfis tributários declaratórios (2B.9) publicados; catálogo tributário versionado (2B.10) publicado; catálogo de indicadores de operação (2B.11) incluído, pendente de carga oficial e homologação. Ver também `docs/NFSE_ACESSOS_E_SIMULACAO.md`. Ver seção 14 para o estado de execução. Nenhuma transmissão fiscal real realizada.

## 1. Objetivo e escopo

### Atualização 2B.13 — Autenticação Web e representação

Implementados teste em fila e histórico para senha própria, senha do representante,
A1 próprio e A1 do escritório. O runner confirma o titular no cabeçalho e, quando
aplicável, seleciona Procuração/Representação e confere o prestador representado.
Credenciais transitam em pipe privado; sessões não são persistidas. Mudanças de
configuração ou permissão invalidam o resultado. O atualizador prepara automaticamente
Node, Chromium e runner, sem habilitar transmissão. Detalhes e limites em
`docs/NFSE_ACESSOS_E_SIMULACAO.md`, incremento 2B.13.

A confirmação no portal não autoriza emissão nem comprova acesso à API. A tela
pública foi conferida; seleção de perfil autenticado precisa de homologação com
credenciais e procuração autorizadas. Não foram realizadas emissões fiscais.

### Atualização 2B.12 — Recursos oficiais instalados pelo atualizador

Os bloqueios de obtenção de arquivos descritos nos incrementos históricos abaixo
foram resolvidos: os XSD de 24/11/2026, anexos I/C/VI/VII/VIII, exportações SVRS
e a planilha oficial CST/cClassTrib IT2025.002 v1.71 estão no repositório.
`resources/nfse/pacote-oficial.json` registra fontes, hashes e mapeamentos.

`./atualizar-producao.sh` e o instalador nativo executam `nfse:instalar-recursos`
após as migrations: conferem os arquivos e carregam em uma transação os 173
cClassTrib (73 permitidos para NFS-e) e 26 cIndOp do Anexo C atual. Repetir a
atualização não duplica versões. O caminho do XSD DPS é resolvido por padrão,
sem editar o `.env`. Anexo VII v1.03.00 e Anexo VIII ficam em acervo e não
habilitam novas regras. Detalhes em `docs/NFSE_CATALOGO_TRIBUTARIO.md`.

A conferência com o XSD revelou `finNFSe` e `indDest` obrigatórios ausentes no
gerador experimental. O cenário limitado agora informa `finNFSe=0` (nota regular)
e `indDest=0` (destinatário igual ao tomador); a confirmação visual foi atualizada.
Testes com os originais conferem todas as linhas do CST/cClassTrib, códigos do
Anexo C, XML assinado contra o XSD real, rejeição por campo obrigatório ausente,
carga idempotente, reversão de transação em conflito e ausência de ativação futura.

Ainda falta homologar o contrato e as respostas reais da API, certificado próprio
e representação, rejeições/timeouts/reconciliação e DANFSe real de teste. Retenções,
deduções, regimes especiais e geração dos grupos IBS/CBS continuam fora do XML
simplificado. A inclusão dos arquivos não comprova homologação fiscal. Nenhuma
flag de transmissão é alterada por esta atualização; não houve emissão nem deploy.

Validação do commit `da8f33d`: [CI 46039471387](https://github.com/fabiano-silva-dev/integrar/actions/runs/46039471387).
Os cinco testes do pacote passaram (1.784 assertions), incluindo o XSD real e
carga MySQL; todas as classes NFS-e passaram na suíte geral. Resultado global:
357 aprovados e as mesmas 27 falhas do commit-base `8531b3e`, comparadas por
nome do teste (sem nova falha funcional). Frontend, runner e scripts aprovados.

Criar uma central de emissão de notas fiscais de serviço para escritórios contábeis, com operação multiempresa, utilizando o Portal Nacional da NFS-e e, preferencialmente quando homologada, a API oficial da SEFIN Nacional. A plataforma deve reduzir a digitação repetitiva e permitir emissão avulsa, importação de planilhas com layouts reutilizáveis, recorrências e emissão em lote com conferência prévia.

Princípio operacional: **Selecionar empresa → Preparar notas → Conferir → Emitir → Acompanhar**. O operador não precisa acessar o portal a cada nota nem preencher novamente dados já conhecidos. A aprovação deve ser simples, mas toda transmissão fiscal precisa ser explícita, rastreável e protegida contra duplicidade.

O MVP contempla NFS-e de serviços nacionais com prestador sendo a empresa cliente, conforme as situações fiscais efetivamente homologadas. Não inclui emissão por municípios sem suporte ao emissor nacional, faturamento financeiro, cobrança, ERP completo, importação de serviços ou emissão automática sem aprovação. Cenários fiscais complexos devem ser bloqueados até validação específica, não preenchidos com valores presumidos.

## 2. Diagnóstico do IntegraExpert e decisão de integração

Consulta ao código em `master` e aos resultados de busca no snapshot `94fadb4e1fc4b27a7d7d48ea39cd9097fd39b0d8`. Confirmado por inspeção de código, sem teste de acesso real:

- `app/Models/Empresa.php`: cadastro existente de empresas clientes, associado à operadora, integrações e certificados. Não criar novo cadastro de prestador.
- `app/Services/AutomacaoFiscal/Portais/NfseNacionalPortal.php`: valida certificado A1, aciona `NodeRunnerBridge`, registra eventos e importa extratos. Mapeia validação e extração de notas, não emissão; operação desconhecida atualmente cai em validação de acesso.
- `scripts/automacao-fiscal/runner/src/portals/nfse-emissor/NfseEmissorAdapter.ts`: suporta `extract-nfse`, e valida acesso por descoberta/certificado; operações não implementadas são rejeitadas. `NfseEmissorCertificateFlow.ts` é a base de autenticação do navegador.
- `app/Services/AutomacaoFiscal/Sefaz/NfseSefinNacionalClient.php`: já faz `GET /nfse/{chaveAcesso}` com mTLS, materialização temporária do certificado, verificação TLS, tratamento HTTP e descompactação XML GZip/Base64. Ainda não possui transmissão de DPS. Reaproveitar transporte, certificado e decodificação; separar a interpretação de respostas de emissão e reforçar a validação de identidade do XML.
- `NfseXmlDownloadService`, `NfseDanfseGenerator`, `BaixarNfseXmlJob` e `DocumentoFiscal`: estruturas existentes de documentos fiscais, download XML, DANFSe e processamento em fila; avaliar integração sem duplicar o acervo fiscal.
- `app/Livewire/ImportadorPersonalizado.php` e `ImportadorAvancado.php`: referências para UX de mapeamento e leitura de arquivos; avaliar extrair componentes genéricos, sem reutilizar regras de amarração bancária no fiscal. Existe também `Terceiro`, cuja compatibilidade com tomadores deve ser analisada antes da migration.

### 2.1. API oficial já disponível

A documentação do Sistema Nacional apresenta `POST /nfse` para receber a Declaração de Prestação de Serviço (DPS) e gerar uma NFS-e de forma síncrona, ou retornar rejeição. Há consulta de NFS-e por chave, consulta por identificador de DPS (`GET /dps/{id}` e `HEAD /dps/{id}`), parâmetros municipais e registro de eventos. A API permite que o IntegraExpert implemente um lote operacional por meio de transmissões individuais, sem presumir a existência de endpoint de lote nativo.

A utilização depende de elegibilidade do contribuinte/município, credenciamento quando exigido e certificado aceito. Para o MVP, utilizar certificado A1 autorizado da própria empresa, sem presumir que o certificado do escritório permite emitir por qualquer cliente. Validar leiaute/XSD, assinatura XML, envelope de transmissão, parâmetros tributários e credenciamento com a documentação e Swagger vigentes.

Ambientes oficiais (consultados em 27/11/2026):
- Produção: https://sefin.nfse.gov.br/SefinNacional/docs/index
- Produção restrita: https://sefin.producaorestrita.nfse.gov.br/API/SefinNacional/docs/index

**Recomendação:** começar por uma prova de conceito da API direta, pois o mTLS já existe. Se a prova for aprovada, usar a API como driver principal desde o MVP. Manter o portal/Playwright como alternativa de evolução, apenas se necessário e permitido, reaproveitando login e runner. Se a API não estiver disponível para uma empresa, informar o motivo e permitir fluxo manual autorizado; não fazer fallback automático após tentativa ambígua de transmissão. Não contornar CAPTCHA ou controles de acesso.

## 3. Modelo de negócio e cadastros

Hierarquia: Escritório (`empresas_operadoras`) → Empresa cliente/prestador (`empresas`) → Tomadores de serviço, serviços, recorrências, layouts, lotes e notas. Exemplo: Escritório Alfa atende Clínica Exemplo Ltda.; a clínica presta serviço a Maria e a Empresa Beta. As notas são emitidas pela clínica para seus tomadores, nunca pelo escritório, salvo quando o próprio escritório for cadastrado como prestador autorizado.

### 3.1. Habilitação e configuração por empresa prestadora

Na empresa existente, criar aba **Emissão de NFS-e** com habilitação independente da coleta de documentos, situação de acesso, ambiente, driver homologado, integração/certificado referenciado e validade, identificação fiscal do prestador, inscrição municipal, município IBGE, regime tributário (incluindo Simples/MEI quando aplicável), regime especial, série DPS e configuração de sequência, quando exigida pela API.

Permitir serviço padrão, município de prestação padrão, forma de competência e parâmetros fiscais padrões explícitos. Exibir somente campos pertinentes ao regime e cenário; regras fiscais devem ser validadas por profissional e por parâmetros oficiais. Credenciais, dados sensíveis e configuração de homologação não devem aparecer em logs. Botão **Testar configuração** executa validações não emissoras; não confundir acesso bem-sucedido com autorização de emissão. A habilitação em produção exige permissão e homologação.

### 3.2. Tomadores (clientes das empresas)

CRUD por empresa: tipo PF/PJ (exterior apenas quando suportado), CPF/CNPJ normalizado, nome/razão social, fantasia opcional, e-mail, telefone, endereço (CEP, logradouro, número, complemento, bairro, município IBGE, UF, país), inscrição municipal quando aplicável, código externo para importação, observações e situação ativo/inativo. Campos obrigatórios variam por cenário e versão fiscal.

Pesquisa por nome, documento e código externo, criação rápida durante emissão e importação. Documento único por empresa para tomadores identificados; mesmo CPF/CNPJ pode existir em empresas diferentes, com dados próprios. Nunca compartilhar automaticamente dados entre empresas. Permitir inativação sem apagar histórico. Avaliar reaproveitar `Terceiro` como referência cadastral, sem misturar sua finalidade contábil; decisão final após inspecionar schema e vínculos.

### 3.3. Catálogo de serviços da empresa

Cadastro por prestador: nome curto, código interno, descrição padrão, código de tributação nacional, código municipal quando exigido, NBS quando aplicável, município/local de prestação e incidência segundo regra fiscal, natureza/exigibilidade, retenção ISS, alíquota quando pertinente, deduções e tributos federais/IBS/CBS conforme leiaute vigente e situação fiscal. Valor padrão opcional, unidade se pertinente, vigência, ativo/inativo.

Permitir descrição com variáveis controladas de competência (ex.: `{mes}/{ano}`), prévia do texto e alteração por nota. O padrão da empresa facilita preenchimento, o serviço define parâmetros do tipo de prestação e o vínculo com tomador pode sobrescrever descrição/valor autorizados. Não calcular ou presumir impostos sem regra validada. Alterações cadastrais não modificam notas antigas.

### 3.4. Serviços recorrentes por tomador

Um tomador pode possuir diversos vínculos de serviço. Campos: serviço, valor contratado, descrição específica, periodicidade (mensal inicialmente), início/fim, dia previsto de emissão, data de competência padrão, código de contrato/referência, status ativo/pausado e observações. Permitir pausa por competência, reajuste com vigência, geração de rascunhos e alteração pontual do valor sem alterar o contrato padrão. Recorrência não é cobrança nem emissão automática no MVP.

## 4. Navegação e experiência operacional

Novo menu **Emissão de NFS-e**, separado da coleta em Automação Fiscal: Visão geral; Central de emissão; Notas emitidas; Tomadores; Serviços; Recorrências; Layouts de importação; Configurações. Pode usar abas em vez de novos menus se o padrão existente favorecer navegação mais enxuta.

### 4.1. Visão geral do escritório

Competência padrão atual, com troca de período e filtro por empresa. Indicadores clicáveis: empresas habilitadas, notas a conferir, prontas, em processamento, emitidas, rejeitadas, pendentes de confirmação e total de serviços autorizados no período. Listagem por empresa com CNPJ, status de certificado, origem das demandas, quantidade prevista (somente recorrências/planilhas já conhecidas), pendências, emitidas e valor autorizado. Não confundir valor de serviço com faturamento do escritório.

Atalhos: **Nova nota**, **Importar planilha**, **Gerar recorrências**, **Continuar conferência**. A empresa selecionada globalmente deve preencher o contexto, mas toda tela de emissão deve mostrar prestador e CNPJ com clareza. Visão global permite abrir qualquer empresa autorizada; lote inicialmente limitado a um prestador.

### 4.2. Emissão avulsa

1. Escolher empresa (já selecionada por padrão), clicar em Nova nota.
2. Pesquisar tomador; se novo, cadastrar em modal. Selecionar serviço, confirmar competência, descrição e valor. Se houver vínculo recorrente, oferecer preenchimento automático.
3. Mostrar resumo fiscal e identificação do prestador/tomador; clicar **Emitir NFS-e**, com confirmação compacta e explícita. Oferecer **Salvar rascunho** e **Emitir e preparar outra**.

Formulário compacto com campos frequentes visíveis, tributação em bloco expansível e validações em linha. Em caso de sucesso, número, chave, valor, XML e DANFSe; em caso de rejeição, indicar campo/motivo e permitir corrigir. Meta de UX: até três ações principais depois da seleção da empresa, sem contar digitação/pesquisa e eventual cadastro novo; não sacrificar confirmação fiscal.

### 4.3. Importação de planilhas e layouts reutilizáveis

Aceitar XLSX, XLS e CSV (com leitores seguros), selecionar empresa e competência. No primeiro envio, assistente de configuração: escolher aba, linha do cabeçalho e primeira linha de dados; mapear documento/nome/código externo do tomador, código ou nome do serviço, descrição, valor, competência, referência externa e campos fiscais permitidos. Permitir valores fixos por layout e transformações declarativas (datas, decimal brasileiro, espaços, zeros à esquerda, concatenar texto), sem executar fórmulas/macros ou código do usuário.

Salvar layout com nome, versão, empresa, assinatura de cabeçalho, mapeamentos, formatos e valores padrão. Prévia de algumas linhas antes de salvar. Layouts pertencem à empresa e podem ser copiados explicitamente para outra empresa da mesma operadora, sem dados de tomadores nem credenciais. Mudança do cabeçalho deve exigir remapeamento, nunca trocar colunas silenciosamente. Em importações seguintes: escolher layout → enviar arquivo → conferir → emitir selecionadas.

Relacionar tomador por CPF/CNPJ normalizado ou código externo vinculado, serviço por código mapeado; nomes aproximados apenas como sugestão a confirmar. Tomador novo: permitir criação em massa explícita após validação de dados mínimos; impedir cadastro por mera semelhança de nome. Linhas vazias, totais e cabeçalhos repetidos são ignorados conforme regra explícita do layout, com contagem de descartes. CPF/CNPJ importados como número precisam ser tratados sem truncar/alterar identidades; valores inválidos ficam pendentes.

Cada importação guarda arquivo original privado, hash, layout/versão, competência, operador, linhas de origem, resultado e erros. Padrão inicial: uma linha = uma nota; agrupamento de várias linhas por referência somente em evolução específica, sem juntar serviços incompatíveis. Reimportação exata sinalizada; notas já autorizadas nunca são sobrescritas. Permitir novo upload corrigido, conciliando referências e rascunhos sem reemitir automaticamente.

### 4.4. Geração por recorrência

Selecionar empresa e competência, listar vínculos ativos no período e gerar rascunhos. Mostrar valor atual, valor anterior, descrição, dia previsto e status de emissão. Permitir marcar/desmarcar, alterar valor/descrição para o mês, pausar item e incluir nota avulsa. A geração é idempotente por vínculo e competência; uma nova geração não recria notas já existentes, salvo ocorrência adicional explicitamente identificada. Opcionalmente agendar geração de rascunhos e aviso de pendências, sem transmitir automaticamente.

## 5. Tela única de pré-conferência e lote

Todas as origens convergem para uma grade editável de rascunhos. Cabeçalho fixo: empresa/CNPJ, competência, origem, lote, certificado e ambiente. Indicadores: quantidade importada/gerada, prontas, alertas, erros impeditivos, selecionadas e soma dos valores. Total selecionado atualizado conforme seleção/edição, sem arredondamento binário.

Colunas propostas: seleção, status, tomador, CPF/CNPJ, serviço, competência, descrição resumida, valor, retenção ISS (quando pertinente), diferença em relação ao mês anterior, referência e ações. Filtros por status/tomador/serviço e pesquisa. Linha expansível ou modal para dados completos; edição rápida de valor, descrição e competência; alterações fiscais protegidas por permissão. Paginação/virtualização conforme volume, seleção explícita de página ou de todos os resultados elegíveis.

Estados visuais com texto e ícones: **Pronta**, **Atenção**, **Impedimento**, **Já emitida**. Cor é complementar. Alertas: variação de valor, possível duplicidade, tomador novo, alteração de serviço ou dados fiscais. Impedimentos: identificação inválida, valor não permitido, dados obrigatórios ausentes, competência inválida, serviço não homologado, certificado inválido, empresa não elegível, incompatibilidade de tributação. Exigir resolução ou reconhecimento explícito dos alertas permitidos; erros nunca são ignorados.

Ações: validar novamente, editar em massa campos permitidos, criar tomadores pendentes, excluir rascunho (auditado), exportar relatório de conferência, selecionar prontas, emitir selecionadas. Confirmação apresenta CNPJ, competência, quantidade e valor total; dados são congelados em snapshot no momento da aprovação. Se algo mudar antes de transmitir, revalidar e exigir nova aprovação se o conteúdo fiscal mudou.

Exemplo ilustrativo: planilha de 50 notas, 45 prontas, 3 com alertas e 2 impedidas. O usuário resolve os alertas e emite as 48 aptas; as outras duas permanecem disponíveis para correção. O lote não é uma transação fiscal atômica: cada nota tem resultado independente.

## 6. Processamento, estados e prevenção de duplicidade

Criar lote e itens em transação local; registrar usuário, horário, versão fiscal, driver e ambiente. Despachar jobs após commit; fila dedicada ou segregada de emissão, reaproveitando infraestrutura Laravel existente. Processamento sequencial por prestador/série no início, concorrência controlada entre prestadores, backoff para indisponibilidade e circuit breaker para erro sistêmico. Não bloquear a navegação do operador.

Estados da nota: rascunho → pronta/conferida → aprovada → enfileirada → transmitindo → autorizada ou rejeitada ou pendente de confirmação. Estados adicionais: impedida, descartada antes de transmissão, cancelada e substituída (quando implementados). Lote: preparando, aguardando conferência, em processamento, concluído, concluído com pendências, interrompido. Estado derivado dos itens, não de mero retorno HTTP.

DPS: reservar série/número e identificador de forma atômica quando aplicável, persistir antes do envio e não reutilizar em outra operação. Verificar convivência com outros emissores e regra oficial de numeração; escolher série exclusiva se permitido. Armazenar payload aprovado, hash, tentativas, correlação externa, resposta protegida e timestamps. Usar chave idempotente interna por operação, restrições únicas de banco e locks por nota/empresa/série. Mesmo clique duplo, reenvio de job, sessão concorrente ou queda de worker não pode gerar duas transmissões independentes da mesma intenção.

Se houver timeout, desconexão ou resposta incompleta após início da transmissão, marcar **Pendente de confirmação**, não rejeitada. Consultar DPS/nota na API ou evidência inequívoca do portal; só permitir reenvio seguro após reconciliação e conforme contrato oficial. Não criar nova DPS para contornar resposta desconhecida. Para portal sem identificador confiável, exigir intervenção manual em vez de reenviar por similaridade. Erros de validação definitivos permitem correção com nova aprovação e tratamento da DPS conforme regra fiscal vigente. Erro de rede anterior a envio confirmado pode ser retentado com o mesmo identificador quando seguro.

Cancelar lote interrompe apenas itens ainda não enviados; não cancela documentos autorizados. Se certificado vencer ou portal ficar indisponível, pausar itens afetados. Após retomar, revalidar contexto. Interface de progresso com contadores, última atualização, mensagem amigável por nota, filtros, download de relatório de falhas e reprocessamento somente do que for comprovadamente seguro.

## 7. Persistência proposta e integração fiscal

Nomes abaixo são propostas; alinhar convenções e migrations atuais antes de implementar. Todas as tabelas de negócio devem respeitar `empresa_operadora_id` e `empresa_id`, inclusive relações filhas e jobs. Preservar MySQL 5.7 conforme escopo-base, até confirmação da stack atual.

| Entidade proposta | Responsabilidade e vínculos principais |
| --- | --- |
| `nfse_configuracoes` | 1 por empresa; parâmetros, habilitação, integração, driver, ambiente e vigência. |
| `nfse_tomadores` | Cadastro de tomadores, documento normalizado, endereço, código externo e situação. |
| `nfse_servicos` | Catálogo fiscal e comercial por prestador, códigos, descrição, padrões e vigência. |
| `nfse_recorrencias` | Tomador + serviço + contrato, frequência, valor, início/fim, próxima previsão. |
| `nfse_layouts_importacao` | Layout e versões imutáveis utilizadas em importações, mapeamento JSON validado. |
| `nfse_importacoes` | Arquivo privado, hash, versão do layout, competência, origem e operador. |
| `nfse_lotes` | Agrupamento operacional, origem, aprovação, estado e totais derivados. |
| `nfse_notas` | Intenção fiscal, snapshot, vínculo a lote/importação/recorrência, DPS, chave, número e status. |
| `nfse_tentativas` | Histórico de transmissão, reconciliação, correlação, retorno e erros sanitizados. |
| `nfse_sequencias` | Reserva concorrente de numeração por prestador/ambiente/série, se exigida. |

Usar DECIMAL para valores monetários e alíquotas com escala definida pelo leiaute; CPF/CNPJ e códigos como texto, não inteiros. Competência fiscal como data real, com filtro mês/ano; timestamps de auditoria consistentes. Índices por tenant, empresa, competência, status, lote, documento e chave. Chaves únicas compostas para recorrência/competência, referência externa estável quando presente, identificador DPS e chave oficial por ambiente/prestador, de acordo com cardinalidade. Não usar hash de valor/tomador como bloqueio absoluto: notas legítimas podem ter conteúdo igual; similaridade gera alerta e requer justificativa.

A nota autorizada deve referenciar `DocumentoFiscal` ou o serviço atual responsável pela sua persistência, com chave oficial e direção emitida, sem duplicar registros coletados pelo portal. Implementar upsert seguro por empresa/ambiente/chave e testar emissão seguida de coleta e coleta seguida de reconciliação. Separar dados de homologação e produção. XML oficial e DANFSe ficam no storage privado; documento fiscal autorizado permanece imutável, exceto atualização de estado por evento oficial. Se a geração de DANFSe falhar, a nota continua autorizada e o PDF pode ser regenerado.

## 8. Arquitetura, segurança e regras fiscais

Manter o monólito Laravel + Livewire/Blade/Tailwind existente e os padrões do repositório. Criar namespace modular `App/Services/Nfse` (nome sugerido), componentes Livewire enxutos, DTO de emissão normalizado, serviços de importação/validação, recorrência, lote, transmissão e reconciliação. Definir contrato `NfseEmissionDriver` com operações de verificar elegibilidade, emitir e consultar resultado; implementar `SefinNacionalDriver` e driver fake para testes. `PortalNacionalDriver` só se necessário, com fluxo específico de emissão, autenticação e confirmação, isolado da extração atual. Operação desconhecida deve falhar explicitamente, sem cair em validação de acesso.

Na API: obter parâmetros municipais e vigência; construir DPS conforme XSD aplicável; assinar conforme regras oficiais usando certificado A1 autorizado; transmitir com TLS validado, envelope exigido e identidade consistente; validar resposta e XML estruturado, prestador, chave e DPS antes de marcar autorizada. Não confiar em texto de sucesso ou HTTP 200 isoladamente. Guardar versão de schema e regras; tratar alterações da Reforma Tributária (IBS/CBS e campos correlatos) com versionamento, sem valores fictícios ou hardcode de tributos. O motor deve suportar evolução incremental, não um motor tributário universal.

Permissões propostas: visualizar, configurar prestador, gerenciar tomadores/serviços/layouts/recorrências, preparar/importar, aprovar/emitir, consultar/baixar documentos, cancelar/substituir (futuro). Admin/gerente atribuem permissões conforme padrão atual; possibilidade de operador preparar e outro aprovar. Toda ação valida autorização no servidor. Registrar quem aprovou e o conteúdo aprovado. Usuário super_admin seleciona operadora e não recebe poderes de emissão indiscriminadamente.

Multi-tenancy: `BelongsToOperadora`, `OperadoraContext`, `EmpresaDoEscritorio` e `OperadoraStorage`; revalidar vínculos entre prestador, tomador, serviço, lote e certificado, inclusive IDs de requisição. Nos workers, restaurar tenant explicitamente e limpá-lo ao fim. Restringir consultas sem Global Scope por operadora e empresa; não copiar padrões de coleta sem revisar. Usar `insertMany()` ou mecanismo aprovado pelo projeto em inserts de models com tenant; não ignorar eventos de preenchimento. Testes IDOR/BOLA inclusive downloads e reprocessamento.

Certificados: reutilizar `CertificadoDigitalService`, criptografia e armazenamento privado; jamais gravar senha/chave privada em rascunhos, logs, JSON de jobs ou planilhas. Limpar arquivos temporários de mTLS e limitar permissões de filesystem. Permitir somente hosts oficiais/configurados e TLS verificado. Não incluir dados pessoais desnecessários em logs, capturas de tela ou mensagens. Limitar tamanho, linhas, descompactação e MIME dos arquivos, impedir macros e fórmulas executáveis; proteger exportações CSV contra injeção de fórmulas. Definir retenção de arquivos de importação/logs conforme LGPD e obrigações fiscais, sem apagar documentos oficiais indevidamente. Backups e restauração devem ser testados.

## 9. Histórico, entrega e pós-emissão

Listar notas por empresa, competência, data de emissão, tomador, número, chave, situação, origem e lote. Exibir totais de documentos autorizados e cancelados separadamente. Permitir visualizar/baixar XML e DANFSe individualmente ou ZIP dos selecionados; relatório CSV/XLSX de controle de emissão. A coleta fiscal existente deve reconhecer as notas emitidas internamente sem criar duplicatas. Diferenciar notas externas coletadas de notas geradas pelo módulo.

Evolução: envio de documentos por e-mail/WhatsApp com autorização explícita, relatórios de pendências e integração com exportação fiscal para Domínio. Cancelamento/substituição por eventos oficiais deve ter homologação própria, motivo, permissão, confirmação e atualização do acervo; no MVP, oferecer instrução para operação externa e sincronização do status, sem apagar nota autorizada. Não prometer cancelamento automático em todos os municípios.

## 10. Plano de implementação incremental

**Fase 0 — Inventário e prova técnica (bloqueante).** Inspecionar `.cursor/rules`, models, migrations, permissões, integrações, certificados, importadores, documentos e filas. Verificar Swagger/XSD de produção restrita e vigência. Com empresa de teste autorizada, provar credenciamento, parâmetros, assinatura DPS, emissão em homologação, retorno XML, consulta por DPS e recuperação de resultado incerto. Não emitir em produção. Decidir API ou portal com evidência. Se não houver credencial/empresa de teste, registrar impedimento e desenvolver apenas com fake driver até liberação.

**Fase 1 — Base e emissão avulsa.** Configuração por empresa, permissões, tomadores, serviços, snapshots, sequência e estados; emissão avulsa via driver homologado, reconciliação, XML/DANFSe e vínculo com acervo. Entrega: emitir nota simples de teste em poucos passos com rastreabilidade e sem duplicidade.

**Fase 2 — Planilhas e lotes.** Assistente de mapeamento, persistência/versionamento de layouts, importação, grade de conferência, edição e seleção, lote assíncrono, resultados e reprocessamento seguro. Entrega: importar layout novo e reutilizar no próximo mês sem remapear; lote parcialmente rejeitado recuperável.

**Fase 3 — Recorrências e visão geral multiempresa.** Vínculos de serviços, competência, geração idempotente de rascunhos, alterações pontuais, alertas e indicadores por escritório. Entrega: preparar todas as notas mensais de uma empresa, conferir e emitir selecionadas.

**Fase 4 — Piloto e evolução.** Homologar perfis fiscais de empresas reais em ambiente permitido, validar integração com coleta e UX com operadores, endurecer logs, limites, backup, monitoramento e documentação. Após aprovação explícita, habilitação controlada em produção por empresa. Depois: cancelamento/substituição, entrega automática autorizada, outros cenários fiscais e eventuais lotes multiempresa (sempre particionados por prestador).

Cada fase deve gerar migrations reversíveis quando possível, testes automatizados, documentação de operação e roteiro de rollback. Usar Docker para desenvolvimento, comandos reais do repositório e build Vite quando necessário. Se runner TS for alterado, recompilar e reiniciar serviço conforme procedimento existente. Não executar deploy, commit/push ou migrations produtivas sem autorização específica.

## 11. Critérios de aceitação e matriz mínima de testes

- Empresa habilitada utiliza seu certificado e dados corretos; acesso de outro escritório/empresa a tomadores, notas, layouts, filas, XML e DANFSe retorna negado.
- Emissão avulsa usa padrões e permite correção; dados obrigatórios condicionais e cenários fiscais não suportados são bloqueados. Nota só fica autorizada com evidência oficial consistente.
- Importar XLS/XLSX/CSV, reconhecer cabeçalho, decimal brasileiro e CPF/CNPJ; layout salvo reutiliza mapeamento no segundo mês; mudança de coluna exige revisão; linha inválida não impede conferir outras.
- Tomador existente é encontrado por documento/código; desconhecido não é cadastrado sem confirmação; duplicatas são tratadas sem mesclar dados de empresas distintas.
- Recorrência gera uma intenção por vínculo/competência, respeita vigência/pausa e alteração pontual; segunda geração não duplica. Conflito entre recorrência e planilha é sinalizado para revisão.
- Conferência calcula corretamente valores e contadores, destaca alertas e impedimentos, mantém edição após recarregar, exige confirmação do prestador e selecionadas; alterações posteriores invalidam aprovação quando necessário.
- Lote de referência de 100 rascunhos (meta inicial de UX, não limite contratual) mantém interface responsiva; 100 transmissões simuladas têm status individual, rejeição parcial e retomada segura.
- Testar duplo clique, concorrência de workers, repetição de job, falha antes/depois do envio, resposta HTTP ambígua, certificado vencido, portal indisponível e parada de worker. Nenhuma emissão duplicada em testes.
- Consulta por DPS recupera autorização após timeout; arquivo XML inválido, de outro prestador ou chave divergente não autoriza; falha de PDF não reenvia nota. Coleta posterior não duplica documento fiscal.
- Testes unitários do mapeador/validador, assinatura e decodificação; feature tests de permissões, tenant, CRUD, lotes, recorrência; contratos com fake driver; integração real somente em produção restrita autorizada; teste de navegação com operador contábil.

Indicadores do piloto: tempo para preparar/emitir nota avulsa, tempo de conferência de lote, percentual de linhas prontas sem edição, quantidade de erros/rejeições, pendências de confirmação, duplicidade (meta zero) e horas de trabalho economizadas. Metas de desempenho definitivas após medir dados reais; não confundir latência governamental com tempo de interface.

## 12. Decisões pendentes e limites desta especificação

- A arquitetura e os nomes de entidades são recomendações, não alterações realizadas. A API direta foi priorizada porque já existe transporte mTLS no IntegraExpert; a habilitação e a transmissão não foram testadas com certificado real.
- Confirmar compatibilidade de `Terceiro`, importador personalizado, modelo de permissões, schema de `DocumentoFiscal`, fila e versão atual da stack durante a fase 0. O escopo-base do projeto é anterior aos recursos fiscais encontrados no GitHub.
- Validar regimes, códigos, requisitos de inscrição/credenciamento, municípios e leiautes vigentes, incluindo RTC, com os primeiros clientes piloto e responsável fiscal. Não assumir suporte universal.
- Recorrências mensais, aprovação humana, lote por prestador e uma linha por nota são escolhas iniciais propostas para reduzir risco. Definir futuramente outras frequências, agrupamento, cancelamento no sistema e planos comerciais.
- Não foi executada homologação real. O repositório já recebeu a base de preparação (ver seção 14). A visualização por screenshot do PDF oficial retornou erro de acesso; a consulta textual ao manual e às páginas oficiais foi possível. Confirmar o contrato exato no Swagger vigente antes de codificar.

## 13. Referências para desenvolvimento

Fontes consultadas em 27/11/2026:
- Repositório: https://github.com/fabiano-silva-dev/integrar/tree/master — arquivos listados na seção 2; escopo-base do projeto ChatGPT IntegraExpert (13/07/2026).
- Documentação técnica de produção: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual
- Homologação, XSD e notas técnicas: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita
- Endereços oficiais das APIs: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/apis-prod-restrita-e-producao
- Manual de contribuintes do Emissor Público: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/manual-contribuintes-emissor-publico-api-snnfse-v1.0-20250317.pdf/view
- Serviço oficial e requisitos de acesso: https://www.gov.br/pt-br/servicos/emitir-nota-fiscal-de-servico-eletronica

**Orientação ao desenvolvimento:** iniciar pela Fase 0; apresentar diagnóstico de reaproveitamento e resultado da prova de conceito antes de consolidar migrations ou driver definitivo. A entrega deste documento não autoriza emissão fiscal real nem alteração de produção.


## 14. Acompanhamento da implementação — 27/11/2026

### 14.1. Estado confirmado no GitHub

- Documento original publicado no commit `e7b873c8d3eb73a70e4f00e0e84067cb11d7ffa6`.
- Base de preparação publicada na `master` no commit `300a515f62c734aa57c612035178f4ac5440a4c8`: menu Emissão de NFS-e, central Livewire, configuração por prestador, tomadores, catálogo de serviços, rascunhos avulsos, snapshot cadastral, idempotência por intenção e testes de isolamento. São quatro tabelas e oito testes de feature previstos. A existência do código foi confirmada, mas a execução integrada dos testes e o deploy não foram comprovados.
- A fase 0 continua bloqueada para transmissão: falta empresa/certificado de homologação autorizados e prova do contrato de DPS, assinatura, resposta e reconciliação. A fase 1 não está concluída: não há emissão avulsa efetiva, sequência DPS, driver de emissão ou integração do documento autorizado ao acervo.

### 14.2. Incremento 2A — Importação de planilhas (publicado)

Foi priorizada a preparação de lotes de rascunhos, que é independente da autorização fiscal. O incremento foi publicado na `master` no commit `41f062c4471d4c7eed6b26d1d4015e4279a9e1b7`. Ainda deve ser homologado antes de uso. Não libera transmissão, não cria DPS, não altera coleta existente e não equivale à fase 2 completa.

- Nova aba **Importar planilha** na Central de emissão, com leitura de CSV UTF-8, XLS e XLSX utilizando o PhpSpreadsheet já declarado no projeto. Seleção por índice da aba, linha do cabeçalho e separador do CSV; limite inicial conservador de 2 MB, 200 linhas de dados, 40 colunas e 20 linhas de cabeçalho. XLSX com limite de expansão de 16 MB e 500 entradas. Não avalia fórmulas; rejeita planilhas Excel que as contenham. Exige exportação apenas de valores.
- Mapeamento de identificador do tomador (documento ou código externo cadastrado), valor, código interno do serviço ou serviço fixo e descrição opcional. Competência fiscal única por importação. Formato de valores escolhido explicitamente: brasileiro ou decimal; não adivinhar separadores ou completar documentos truncados. Células numéricas Excel devem usar formato decimal.
- Layouts imutáveis versionados por nome e prestador (`nfse_layouts_importacao`). Próximo mês: escolher layout, arquivo, competência e pré-conferir. Mudança de cabeçalho, ordem de colunas ou tipo de arquivo exige nova versão. Não copia layouts entre prestadores nesta entrega.
- Pré-conferência com total exato, quantidade apta, pendências por linha, tomador/serviço/descrição/valor; confirmação explícita gera **somente todos os rascunhos aptos**. Na tela de importação ainda não há seleção individual, edição em linha, criação de tomadores em massa ou agrupamento de linhas; a etapa de conferência posterior permite editar e selecionar os rascunhos gerados. Aptidão para rascunho não significa aptidão fiscal para transmitir.
- Revalidação no servidor e hash da conferência antes de confirmar, transação com lock por prestador, vínculo de nota à importação/linha, bloqueio de arquivo idêntico na mesma competência, sinalização impeditiva de conteúdo idêntico na planilha ou em nota existente da mesma competência. Possíveis duplicidades com valor ou descrição alterados ainda exigem conferência manual. Se a mesma prestação tiver de gerar notas legitimamente idênticas, usar emissão avulsa após conferência; a grade de conferência do incremento 2B prevê reconhecimento auditado de alertas na preparação do lote.
- Histórico de importações (`nfse_importacoes`) com arquivo original privado por operadora/prestador, hash, layout, usuário, competência e relatório de todas as linhas. Pendências ficam no histórico; corrigir e enviar arquivo com as linhas pendentes, sem reenviar o arquivo idêntico já processado. Se nenhuma linha estiver apta, não é criada importação nem versão de layout. O histórico exibe as últimas 20 importações neste incremento.
- Os rascunhos da planilha entram na central existente com indicação de origem e linha. Se a competência importada for diferente do mês corrente, selecione o mês correspondente na central.

**Arquivos principais:** `app/Services/Nfse/LeitorPlanilha.php`, `ImportacaoPlanilha.php`, `app/Livewire/Nfse/ImportarPlanilha.php`, models `LayoutImportacao` e `Importacao`, migration `2026_11_27_130000_create_nfse_importacao_tables.php`, view `livewire/nfse/importar-planilha.blade.php`. Alterações na central são restritas à aba e à identificação de origem.

**Validação do incremento:** lint PHP e sete verificações isoladas de normalização monetária executadas; três métodos de teste unitário e cinco de feature adicionados (não executados no framework). Pendentes: migrations MySQL, testes completos de CSV/Excel, upload Livewire, storage, bloqueio de duplicidade sob concorrência, isolamento de tenant e build Vite. O ambiente de elaboração não possui Composer, dependências Laravel, MySQL, Docker, extensões PHP necessárias à leitura Excel e pipeline de frontend.

### 14.3. Incremento 2B.1 — Conferência e preparação de lotes (publicado em 7e98eabe)

Base verificada: `41f062c4471d4c7eed6b26d1d4015e4279a9e1b7`. A nova aba **Conferência e lotes** utiliza a mesma tabela de rascunhos de notas avulsas e importadas, sem criar uma nova intenção fiscal. O componente separado mantém a central de avulsas e o importador existentes.

- Filtro por competência, situação e pesquisa textual de tomador, documento, serviço e descrição. Listagem paginada de 20 notas. Seleção individual ou de todos os rascunhos do filtro, até 200 itens, inclusive em páginas diferentes. Exibe quantidade e total em centavos inteiros, sem soma em ponto flutuante. A seleção é invalidada quando mudam os filtros ou quando a versão de alguma nota não corresponde ao banco.
- Edição individual em linha de tomador, serviço, data de competência, valor e descrição; edição coletiva de valor, serviço e descrição (somente campos preenchidos). Alterar o serviço não substitui a descrição automaticamente. O snapshot cadastral é reconstruído a cada revisão e a origem da nota permanece registrada. Descarte lógico com preservação de histórico. Não permite alterar rascunhos vinculados a lote preparado.
- Comparação com o único registro não descartado do mesmo tomador e serviço na competência anterior; quando não houver correspondência única, não exibe um valor presumido. O valor anterior pode corresponder a rascunho, não necessariamente documento autorizado. Possível duplicidade: mesmo tomador, serviço, valor e descrição no mês, excluindo descartadas. A preparação do lote exige justificativa quando houver alerta; não é uma validação fiscal completa.
- `nfse_lotes`: lote operacional de um prestador e mês, quantidade, valor, autor, instante de criação, snapshot dos itens e justificativa. Confirmação explícita para preparar; estado `preparado` no lote e `em_lote` nas notas, **sem aprovação fiscal, DPS, fila ou transmissão**. Pode desfazer lote preparado, devolver notas a rascunho e preservar o snapshot histórico. Nenhuma nota pode pertencer simultaneamente a dois lotes ativos.
- `nfse_conferencia_eventos`: auditoria de edição, descarte, preparação e desfazimento, com operador, antes e depois. `nfse_notas.versao` e `lote_id` suportam proteção contra alterações concorrentes. Ações de gravação revalidam escritório, prestador, status e versão no servidor; locks de empresa e registros dentro de transação. Antes de preparar lote, comparar estritamente o snapshot com o cadastro atual, ignorando apenas a ordem das chaves JSON. Cadastros alterados exigem revisão; inativos não são aceitos para preparação.
- Arquivos principais: `app/Services/Nfse/ConferenciaNfse.php`, `app/Livewire/Nfse/Conferencia.php`, `resources/views/livewire/nfse/conferencia.blade.php`, models `Lote` e `ConferenciaEvento`, migration `2026_11_27_140000_create_nfse_lotes_tables.php`. A montagem de snapshot foi compartilhada com `PreparacaoNfse` para manter a mesma estrutura.

**Validação:** lint PHP dos arquivos do módulo e quatro verificações isoladas de totalização e formatação monetária executadas com PHP 8.4. Dez métodos de feature e um método de teste unitário adicionados, não executados pelo PHPUnit neste ambiente. Homologar migrations MySQL, navegação Livewire, build Vite, ações simultâneas com duas sessões, limite de seleção, performance da comparação e alertas, confirmação e rollback. Aplicar somente em ambiente de desenvolvimento/homologação até os testes passarem.

**Pendente na fase 2B:** preparar fluxo de aprovação distinto, fila e driver simulado com estados separados dos fiscais, reconciliação, cadastro de tomadores novos durante importação, importação conciliada por referência externa, histórico paginado de importações e exportação de relatório. A preparação do lote não libera emissão. A comparação e o reconhecimento de alertas são operacionais e não substituem as regras fiscais do leiaute oficial.

### 14.4. Incremento 3A — Recorrências mensais (publicado em 9ec9fe6)

- Nova aba Recorrências: referência única por prestador, vínculo com tomador e serviço, vigência mensal inclusiva, dia previsto (ajustado ao último dia dos meses menores), preço e descrição com variáveis {mes} e {ano}. Reajustes têm vigência própria e não sobrescrevem versões anteriores nem notas existentes. Encerramento ao final da competência escolhida; pausa e retomada de uma competência antes da geração.
- Prévia de até 200 contratos vigentes por prestador, com quantidade, total e situações. Geração explícita de todos os aptos, após revalidação e comparação do hash de conferência sob lock da empresa; gravação na mesma tabela de notas, sem DPS ou transmissão. Restrição única por recorrência e competência mantém idempotência inclusive após descarte. Notas avulsas/importadas do mesmo tomador e serviço no mês impedem geração automática daquela recorrência até revisão; contratos diferentes têm identidades distintas.
- Na conferência, rascunhos de recorrência exibem origem, permitem ajustar valor, descrição e dia dentro do mês, mas não trocar tomador, serviço ou mês. A preparação de lotes continua sem autorização fiscal.
- Migration 2026_11_27_150000_create_nfse_recorrencias_tables.php, modelos Recorrencia, RecorrenciaReajuste e RecorrenciaPausa, serviço RecorrenciasNfse, componente e view Recorrencias; seis testes de feature escritos. A geração usa as regras de tenant e a preparação existentes.
- Limites iniciais: mensalidade apenas, todos os aptos por competência (seleção e alterações pontuais na conferência posterior), sem execução agendada, reativação de contrato encerrado, histórico visual de reajustes, reconhecimento de conflito de outra origem ou recriação de ocorrência descartada. Encerramento e pausa são operacionais, não cancelam notas.
- Homologação pendente: migrations MySQL, testes Laravel, navegação Livewire, build Vite e concorrência real. A próxima etapa é o painel multiempresa e a fila simulada, mantendo a API real condicionada à prova técnica.

### 14.5. Incremento 3B — Painel multiempresa

- Menu Emissão de NFS-e > Visão geral, rota /nfse/visao-geral. A empresa selecionada no cabeçalho não limita o consolidado. Somente empresas ativas do escritório atual; sem contexto de operadora não há consulta. Consultas agregadas no banco com filtro explícito de operadora inclusive nas junções, sem carregar notas/credenciais completas e sem migration nova.
- Competência mensal, busca por nome/CNPJ, filtros de preparo habilitado, rascunhos, lotes, recorrências, histórico de importação e ausência de A1 próprio vigente. Indicadores do escritório inteiro são clicáveis; filtros atuam apenas na lista paginada.
- Contadores de rascunhos, notas em lotes preparados, lotes, descartadas, contratos previstos e pausados, ocorrências recorrentes sem nota e recorrências descartadas. Previsão monetária usa a última condição contratual vigente, exclui pausas e não pressupõe aptidão fiscal; valor preparado soma somente rascunhos e notas em lote. Os dois valores não devem ser somados como se fossem receitas distintas. Linhas pendentes de planilha são histórico, não saldo atualizado de erros. Nenhuma contagem de documentos autorizados sem implementação de autorização fiscal.
- Certificado próprio ativo do tipo A1 vigente por datas atuais, sem consultar senha, arquivo ou validade de credenciamento. Não equivale a certificado selecionado para emissão ou prova de elegibilidade. Status específico de emissão fica para homologação da API.
- Atalhos por empresa para nota avulsa, recorrências, importação, conferência e lotes, com seleção de empresa revalidada no servidor e competência preservada; configuração somente para administrador/gerente. A competência inicial também é usada nos componentes de destino. Importações anteriores continuam limitadas ao histórico existente das últimas 20.
- Arquivos principais: PainelNfse, Livewire/Nfse/Painel, view painel, menu, rota, inicialização da central e componentes filhos. Seis testes de feature escritos para isolamento, totais, vigência, pausa e atalhos. Pendentes: execução em MySQL/Laravel, build Vite, testes de navegador e plano de execução/medição das consultas com carteira grande.
- Não foram criadas filas, DPS, transmissão ou documentos fiscais. Próximo incremento: aprovação e processamento em fila exclusivamente simulados, com reconciliação e estados independentes de autorização real.

### 14.6. Próximas entregas e critérios de saída

1. **Homologar a preparação e a importação:** aplicar migrations apenas em ambiente de desenvolvimento/homologação, executar `docker compose exec app php artisan test --filter=Nfse` e `docker compose exec app npm run build`; verificar cadastro, importação em dois meses, alteração de cabeçalho, arquivo com pendências, troca de empresa, usuário sem contexto e ausência de transmissão. Resolver falhas antes de disponibilizar a operadores.
2. **Homologar a grade e concluir a fase 2B:** publicar/testar o incremento 2B.1; completar criação de tomadores em importação, referência externa e histórico paginado; implementar aprovação explícita, fila e estados com driver simulado, sem confundir sucesso simulado com autorização fiscal.
3. **Recorrências e painel (fase 3):** homologar os incrementos 3A e 3B; completar histórico visual e tratamento de conflitos. Pode avançar enquanto a prova técnica da API aguarda credencial.
4. **Prova técnica nacional (fase 0/1, bloqueante para emissão real):** com empresa de teste e autorização, verificar Swagger/XSD vigente, parâmetros municipais, identificação do certificado, assinatura e transmissão de DPS em produção restrita, consulta por DPS e resultado desconhecido. Somente após aprovação integrar a emissão avulsa, a fila de lotes e o acervo fiscal. Reusar `CertificadoDigitalService` e o transporte do cliente `NfseSefinNacionalClient`, sem mudar o fluxo de coleta.
5. **Piloto e evolução (fase 4):** XML/DANFSe, reconciliação com coleta, cancelamentos/substituições, exportação e entrega de documentos, revisão de permissões, retenção de arquivos, observabilidade e homologação com operadores. Produção somente após aprovação específica.

Os incrementos 2A e 2B são subdivisões da fase 2 original para facilitar entregas verificáveis. Nenhuma etapa marcada como código preparado equivale a funcionalidade homologada. Esta atualização de acompanhamento substitui apenas a indicação de situação inicial; os requisitos das seções anteriores continuam válidos.


### Incremento 2B.3 — diagnóstico de API

Cadastro de acessos e simulador publicados em 1bffaae. Diagnóstico de consulta autenticada incluído nesta atualização, desligado por padrão e sem emissão. Ver [complemento de acessos e simulação](NFSE_ACESSOS_E_SIMULACAO.md), seção 5. A autorização fiscal, assinatura DPS, autenticação e representação no Emissor Web continuam pendentes de homologação/implementação.


### Incremento 2B.4 — Núcleo local de DPS em produção restrita

- Serviços internos GeradorDps, AssinadorDps, ValidadorDps e PrepararDpsHomologacao. Geração em DOM, versão 1.01, identificador DPS composto por município, tipo e documento federal, série e número, tpAmb fixo 2, prestador distinto do certificado do procurador. Valor decimal e texto preservados. Nenhum número reservado, nenhuma rota, job, XML persistido, transmissão ou autorização fiscal.
- Escopo inicial estrito: serviço nacional comum tributado pelo ISS, sem retenções, deduções, regime especial, benefícios, tributos federais retidos ou grupo IBS/CBS. Exige confirmação fiscal expressa da adequação do recorte e dispensa de IBS/CBS; município de prestação, regime de apuração do SN quando aplicável e percentuais de tributos fornecidos explicitamente. Não calcula tributos nem confirma legalmente o enquadramento. Casos não compatíveis devem aguardar a ampliação do modelo fiscal. A série e o número são exclusivamente de teste; não utilizar em produção.
- Integração interna por nota em lote preparado, com empresa e certificado selecionados no acesso, verificação da versão e do documento do prestador. Reutiliza CertificadoDigitalService::extrairPem e confere fingerprint. Assinatura XMLDSig enveloped/C14N sobre infDPS, RSA com algoritmo explicitamente selecionado (sha1 legado do manual ou sha256 para teste, nenhum padrão automático). Verificação local de digest e assinatura após serialização. O teste usa certificado gerado localmente, não ICP-Brasil. Confirmação do algoritmo aceito na revisão vigente é obrigatória.
- Validação XSD antes de abrir a chave e depois de assinar. NFSE_DPS_LOCAL_ENABLED=false por padrão, NFSE_DPS_XSD_RESTRITA e NFSE_DPS_ALGORITMO vazios. Instalar somente o pacote oficial confiável no diretório resources/nfse/xsd/restrita, preservando dependências locais. A página oficial de homologação foi atualizada em 25/11/2026, com pacote XSD e anexo I de 24/11/2026; o ZIP/XLSX não pôde ser baixado neste ambiente. Portanto o mapeamento inicial é experimental e não validado contra o XSD vigente. O manual integrado disponível descreve o perfil XMLDSig legado. Não habilitar antes da conferência dos campos, algoritmos e regras atuais.
- Quatro métodos de teste unitário escritos para identidade, estrutura, exigência de parâmetros e assinatura/digest. Ambiente de execução sem extensão DOM/mbstring e sem vendor/MySQL; testes não executados. Próxima etapa: obter XSD oficial, conferir regras fiscais/RTC, executar testes e homologar assinatura com certificado de teste; implementar reserva idempotente de DPS por prestador/ambiente/série, persistência privada, POST restrito e reconciliação por ID somente após essa revisão. Autenticação real por senha e alternância de perfil do portal continuam pendentes.

Referências: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita ; https://www.gov.br/nfse/pt-br/biblioteca/manuais-e-tutoriais/manual-integrado-nfse ; https://documentacao.senior.com.br/documentoseletronicos/5.8.16/html_ajuda/emissao-nfse-reforma-tributaria-infsenior-v2-00.htm (exemplo auxiliar, não substitui XSD).

**CI anterior:** execução 46003385086 (commit 8871d93): frontend, scripts e runner aprovados; job PHP interrompido na migration histórica `2025_01_27_000001_create_layouts_importacao_table.php` com MySQL 1824 (tabela `empresas` ainda inexistente). Pint e PHPUnit não executados. Corrigir a ordem/estratégia de inicialização da base de teste em incremento independente, preservando instalações existentes. Ver https://github.com/fabiano-silva-dev/integrar/actions/runs/46003385086.


### Incremento 2B.5 — Numeração e persistência de DPS exclusivamente local

- Serviço interno NumeracaoDpsHomologacao: inicialização explícita pelo último número conhecido da série de produção restrita. Não assume zero, não permite reinicializar e não reutiliza números de DPS persistidas. Série normalizada e sequência por escritório, prestador/documento, ambiente 2 e série; limite de 15 dígitos. Não há consulta automática da numeração utilizada por outros emissores. Antes de qualquer transmissão, confirmar série/numeração disponível e regras oficiais; não migrar automaticamente para produção.
- Dentro de transação com lock do prestador, configuração, nota, lote, certificado e sequência: revalidar identidade, versão, acesso e parâmetros fiscais, obter próximo número, gerar/assinar/validar localmente e persistir XML criptografado no banco com hash SHA-256. Restrições únicas por sequência/número, nota/versão/ambiente e identidade DPS no escritório. Reentrega com mesma versão e configuração devolve o mesmo registro; divergência exige revisão e nova versão de lote. Falha antes da persistência reverte a transação, sem avanço de numeração. A DPS histórica não muda quando o lote é desfeito; não representa autorização, nem é elegível a transmissão automática.
- O coordenador utiliza PrepararDpsHomologacao como rotina de baixo nível. Verifica que o XML gerado possui o ID, referência da assinatura, ambiente, prestador, município, série e número esperados. A validação XSD integral ocorre depois da assinatura; antes dela exige que o pacote oficial esteja instalado, pois o schema pode exigir Signature. Não há mudança no modelo tributário, nem aprovação fiscal.
- Migration 2026_11_27_180000_create_nfse_dps_locais_tables.php e modelos DpsSequencia/DpsLocal. XML oculto da serialização e criptografado pelo APP_KEY, sem arquivos públicos ou chave privada. A gestão de chave/backup precisa preservar acesso a esses documentos. Nenhum botão, rota, job, POST, XML autorizado, DANFSe ou alteração dos estados das notas.
- Seis testes de feature escritos (mock somente do preparador de baixo nível, não prova assinatura/XSD). CI: etapa MySQL antecipa a migration de empresas com --path exclusivamente na base descartável e depois executa as migrations normais, sem alterar nomes históricos. Testes unitários de DPS e identidade rodam mesmo se a migration MySQL falhar, para diagnosticar de forma independente. A inicialização de instalações novas fora do CI continua dependente de revisão da estratégia de migrations.
- Pendências: executar CI e sanar eventuais falhas adicionais, obter pacote oficial XSD de 24/11/2026, testar assinatura e XSD reais, revisar regras RTC e verificar sequência externa. Somente após isso implementar aprovação fiscal, transporte POST restrito, reconciliação e retorno de documentos. A flag NFSE_DPS_LOCAL_ENABLED permanece false por padrão.


### Incremento 2B.6 — Aprovação individual, transporte e reconciliação em produção restrita

- CI anterior (46006275552, d90806f): migrations aprovadas, todas as classes NFS-e passaram, incluindo numeração e assinatura; testes unitários independentes 6/23 assertions aprovados. Suíte global 312 aprovados/27 falhas em outras rotinas; frontend, scripts e runner aprovados. Não confundir assinatura local com homologação SEFIN.
- EmissaoRestrita (serviço interno, sem UI/rota/job): aprovação explícita por administrador/gerente de uma DPS persistida com hash revisado, revalidação de empresa, versão, lote, configuração, certificado, XML e XSD. Uma aprovação por nota de teste, mesmo entre versões; um único POST por registro, sem reenvio automático. Registro de tentativa antes da rede, recuperação por consulta inclusive após interrupção do processo, sem promover resultado de homologação aos estados de produção. Não há cancelamento de aprovação neste piloto; lote/versão alterados impedem envio. Aprovação coletiva/filas fiscais reais ficam para incremento posterior.
- TransporteSefinRestrita: URLs oficiais fixas, POST /nfse com dpsXmlGZipB64, GET /dps/{id}, GET /nfse/{chave}; mTLS, fingerprint do certificado, TLS com verificação de servidor, sem redirecionamentos, sem retry, resposta limitada. Flags NFSE_DPS_LOCAL_ENABLED e NFSE_DPS_RESTRITA_ENABLED desativadas por padrão; NFSE_DPS_RESTRITA_PRESTADOR vazio (piloto de um documento específico). Somente após revisão do pacote XSD, contrato Swagger, certificado, série e autorização de teste habilitar em ambiente controlado.
- Estados de teste: aprovada_teste, envio_iniciado, incerta, rejeitada_teste (400 com código e id correspondente), confirmada_teste (XML coerente com chave, DPS integral, prestador, ambiente e status 100). Resposta malformada, divergência ou timeout não confirma emissão. Reconciliação somente GET, intervalo mínimo de 90 segundos, 404/403 não autorizam novo POST. Preserva confirmação terminal. Não transmite substituição, cancelamento ou produção.
- Armazena XML retornado criptografado, hash e chave em tabela própria, sem importar para documentos_fiscais. Eventos com operador, operação, status, HTTP e códigos sanitizados; sem corpo bruto/descrição de rejeição em logs. Comparação de todo infDPS é deliberadamente conservadora e pode deixar respostas legítimas normalizadas como incertas até revisão do contrato. Não verifica cadeia/signatura da NFSe retornada nesta etapa; confiança limitada à sessão mTLS e conferência de conteúdo. Não disponibiliza DANFSe.
- A documentação oficial confirma POST síncrono e GET/HEAD por DPS; a atualização de 25/11/2026 registra procuração em produção restrita e anuncia futura mudança na chave de acesso (Release 3 prevista para 07/12/2026). O transporte aceita 50 caracteres alfanuméricos para consulta restrita, sem afirmar conformidade do novo formato. O Swagger oficial e ZIP não foram acessíveis nesta sessão, então a estrutura JSON e códigos seguem contrato conhecido e devem ser confirmados antes de habilitar. Fontes: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita ; https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/apis-prod-restrita-e-producao ; https://www.gov.br/nfse/pt-br/noticias/cgnfs-e-informa-disponibilizado-no-ambiente-de-testes-o-release-2-das-evolucoes-da-nota-tecnica-009 ; manual de contribuintes da documentação atual.
- Seis testes unitários de interpretação/escopo e dois testes de feature de aprovação/reconciliação com transporte falso escritos. Nenhuma chamada fiscal real executada. Próximo passo: executar os testes integrados, ampliar testes de concorrência, instalar XSD oficial, validar acesso e transmissão restrita com empresa piloto autorizada, ampliar regras fiscais, disponibilizar interface e DANFSe de teste.

O transporte recusa rede quando existe transação externa de banco aberta; os testes de feature usam transporte falso para validar a máquina de estados sem comunicação externa.


### Incremento 2B.7 — Interface e documentos de homologação

- CI anterior (46007967706, 9cc6625): migration de transmissão aprovada; testes integrados de emissão restrita passaram; 319 aprovados, 27 falhas em outras rotinas e um aviso no teste de GZIP inválido. Build frontend, scripts e runner aprovados. Retorno GZIP inválido agora é rejeitado sem aviso PHP.
- Menu Emissão de NFS-e > Homologação para administrador/gerente. Empresa selecionada no cabeçalho e contexto revalidados a cada ação; competência, lotes preparados, histórico de DPS e resumo dos dados fiscais. Flags e prestador piloto bloqueiam ações no servidor. Preparação local exige NFSE_DPS_LOCAL_ENABLED e NFSE_DPS_RESTRITA_PRESTADOR; aprovação, envio e reconciliação exigem também NFSE_DPS_RESTRITA_ENABLED. Não se habilitam flags pela interface.
- Inicialização explícita da sequência, confirmação de escopo/IBS-CBS, percentuais e município informados manualmente; seleção individual de nota, geração e assinatura local. Revisão pelo resumo e download do XML integral, confirmação de leitura e hash bloqueado, aprovação explícita e confirmação separada do único envio de teste. Reconciliação manual sem reenvio, histórico de códigos sanitizados. Não há lote fiscal coletivo, cálculo de tributos, cancelamento, substituição ou emissão real.
- Downloads autenticados com revalidação da empresa/escritório e perfil, ambiente e hashes. XML da DPS local e retorno de NFS-e de teste somente quando coerente com a DPS e confirmado. Respostas privadas no-store, nomes HOMOLOGACAO, sem inserção no acervo real. DANFSe de teste reaproveita parser e template da biblioteca instalada, Dompdf com recursos remotos/PHP/JS desativados, marca textual em todas as páginas: HOMOLOGACAO - SEM VALOR FISCAL. Rotina separada do gerador de produção. Renderização visual e compatibilidade com XML real de teste precisam ser verificadas.
- O pacote XSD oficial e a revisão do Swagger continuam requisitos para liberar o piloto; não foram obtidos nesta sessão. Não presumir dispensa de IBS/CBS, não usar certificado sem autorização, nem habilitar flags em produção. A próxima etapa é homologação externa com prestador autorizado, conferir documentos retornados, revisar regras fiscais e avançar no fluxo coletivo. Autenticação efetiva do Emissor Web por senha e alternância de perfil continuam pendentes.

- Testes adicionados: três de feature (tela/download autorizado, perfil operador bloqueado, XML adulterado e flag de comunicação desativada) e dois unitários (DANFSe de teste com marca no conteúdo PDF e rejeição de XML de produção). Execução aguardando CI. Nenhuma migration ou dependência nova nesta etapa.


### Incremento 2B.8 — Aprovação coletiva e fila de homologação

- CI anterior 46009828469 (7ce0b1c): 325 testes aprovados, 27 falhas preexistentes na suíte geral, sem aviso GZIP; testes NFS-e, DANFSe, frontend, scripts e runner aprovados. Não comprova comunicação externa.
- Nova tela Emissão de NFS-e > Fila de homologação, restrita a administrador/gerente e ao prestador piloto. Seleção de até 20 DPS já assinadas e preparadas da mesma competência, com revisão individual de XML e confirmação coletiva explícita. Não gera DPS automaticamente nem pressupõe regras fiscais. Valida cada hash, lote, versão, acesso e XSD no serviço de aprovação existente; reserva toda a seleção na mesma transação ou nenhuma. Não há envio na transação de aprovação.
- Uma fila persistida com usuário autorizador e competência; cada transmissão fica vinculada e não pode ser enviada diretamente pela interface individual. Despacho após commit, conexão database e fila dedicada nfse-homologacao; um job por transmissão, tries=1, timeout=75s. Worker reconstitui exclusivamente o contexto do autorizador persistido, valida tenant/empresa/perfil e flags, restaura o contexto anterior ao sair. Reentrega não reivindica item já iniciado. Envio único e reconciliação do serviço EmissaoRestrita continuam obrigatórios.
- Habilitação adicional NFSE_DPS_FILA_ENABLED=false por padrão. Somente habilitar após prova técnica individual e autorização do piloto. Executar um worker dedicado, após configuração/migration: php artisan queue:work database --queue=nfse-homologacao --tries=1 --timeout=75 ; confirmar retry_after > 75 e monitorar worker. A fila não depende da conexão padrão sync. Despacho que falhar deixa item pendente, recuperável por botão explícito. Apenas pendentes sem tentativa podem ser despachados novamente. Itens processando interrompidos ou bloqueados exigem análise individual; não há liberação automática, mesmo se falha antes do POST. O status da fila (pendente/processando/concluido/bloqueado) é separado do resultado fiscal de teste; concluido significa execução da tentativa, não autorização.
- Histórico de filas e resultados por DPS, consulta individual para resultados incertos, downloads de XML/DANFSe confirmado de teste. Não altera notas/acervo real. Migration 2026_11_27_200000_create_nfse_filas_homologacao.php. Sem novos pacotes. Permanece pendente homologação real, ampliação tributária IBS/CBS, autenticação Web e produção. Nenhuma transmissão externa realizada.

- Quatro testes integrados adicionais escritos: reserva e reentrega do job, isolamento e revogação do autorizador, atomicidade da seleção inválida, interface bloqueada e confirmação explícita. Transporte falso; não exercitam rede nem worker real. O serviço verifica driver database e retry_after superior ao timeout. CI desta entrega pendente.


### Incremento 2B.9 — Perfis tributários declaratórios por empresa e serviço

- CI anterior 46015779624 (6517cbb): 328 testes aprovados, 28 falhas (27 anteriores e uma regressão na tela de fila: propriedade layout ausente). Os três outros testes novos de fila passaram, bem como frontend, runner e scripts. Corrigida a declaração de layout neste incremento; confirmar no próximo CI.
- Menu Emissão de NFS-e > Perfis tributários, somente administradores/gerentes. Cadastro geral do prestador e perfil completo específico de serviço, com vigência mensal, autor, fundamento obrigatório e cópia para nova vigência. Versões anteriores não são sobrescritas. A última versão específica aplicável prevalece sobre o padrão geral mesmo se impedida; não existe fallback silencioso. Não há edição/exclusão de versão, vigência final ou exceção por tomador neste recorte.
- Campos declaratórios: regime tributário/apuração SN, município de prestação, tratamento e retenção ISS, alíquota opcional, regime especial, deduções/benefícios, incidência de retenções IRRF/PIS/COFINS/CSLL/INSS, situação IBS/CBS, CST, cClassTrib, indicador de operação e percentuais aproximados de tributos. Validação de formato, completude e prefixo CST/cClassTrib, sem consulta a catálogo oficial ou validação jurídica. Percentuais de transparência não são alíquotas de retenção.
- Na homologação, ao selecionar uma nota (avulsa, planilha ou recorrência), recupera a regra vigente na competência; preenche os dados compatíveis, não marca confirmações automaticamente. O serviço de numeração revalida o perfil dentro do lock da empresa, rejeita divergências e casos fora do gerador simplificado (retenções, benefício, regime especial, alíquota ISS explícita, grupo IBS/CBS exigido/indefinido ou códigos RTC preenchidos). Não transmite silenciosamente dados ainda não suportados. Empresas sem perfil vigente mantêm a preparação manual limitada anterior. DPS registra FK da versão e incorpora ID no hash; aprovação/envio revalidam versão vigente e compatibilidade, inclusive na fila. Alteração retroativa bloqueia DPS anterior, sem modificar documentos históricos; reconciliar retorno existente continua permitido.
- Migration 2026_11_27_210000_create_nfse_perfis_tributarios.php. Seis testes integrados escritos para vigência/prioridade, bloqueio RTC, mudança de perfil, preenchimento, tenant e coerência sintática. Não executados nesta sessão.
- A NT 009 v1.01 teve Release 2 publicado no ambiente de testes em 25/11/2026, inclusive reposicionamento de CST/cClassTrib. Não se declara conformidade do XML com RTC nem se presume dispensa; cadastro é base para futuro mapeamento conforme XSD e tabelas oficiais. Referências: https://www.gov.br/nfse/pt-br/noticias/cgnfs-e-informa-disponibilizado-no-ambiente-de-testes-o-release-2-das-evolucoes-da-nota-tecnica-009 ; https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita ; https://www.gov.br/nfse/pt-br/noticias/cgnfs-e-informa-ato-conjunto-rfb-cgibs-no-7-2026-atualiza-o-cronograma-de-obrigatoriedade-de-emissao-da-nfs-e-para-ibs-e-cbs .
- Próximo passo: obter XSD/anexo oficial, implementar mapeamento e validações tributárias por regime/serviço (incluindo regras de retenção, IBS/CBS e exceções por tomador/operação), homologar assinatura/transmissão individual por procuração antes de fila externa. Nenhuma flag de produção ou homologação externa habilitada nesta entrega.


### Incremento 2B.10 — Catálogo versionado de classificações IBS/CBS

- CI 46018187747 (bdfd960): 335 testes aprovados, 27 falhas preexistentes em outras rotinas; regressão de layout corrigida, testes NFS-e e demais jobs aprovados. Não houve homologação externa.
- Catálogo nacional público, compartilhado entre escritórios, sem dados de empresas/credenciais. Importação exclusivamente por comando administrativo, de CSV normalizado conferido, com fonte, versão, data de publicação e SHA-256; histórico imutável e carga transacional. A versão de publicação mais recente é consultada (desempate pela ordem de importação); não sobrescrever versões. Valida código/prefixo, datas e intervalos sem sobreposição, flags e percentuais, rejeita arquivo vazio. Até 5 MB/10 mil linhas, preserva zeros à esquerda. O hash confirma integridade dos bytes importados, não autentica a fonte ou completude do conteúdo.
- Seleção na tela Perfis tributários: busca por CST, cClassTrib e descrições, até 25 resultados, somente indNFSe=1 e vigência inclusiva durante todo o mês. Não assume que o indicador ind_gIBSCBS determine sozinho dispensa do grupo RTC. A escolha preenche os códigos, não confirma o enquadramento, não altera a opção IBS/CBS. Com catálogo presente, gravação exige par válido no catálogo atual e preserva FK da classificação consultada; se a versão selecionada mudou, exige nova revisão. Sem catálogo, mantém cadastro manual declaratório sem vínculo e sem validação oficial. Perfis históricos continuam intactos. A geração RTC permanece bloqueada.
- Tabela oficial publicada no Portal NF-e em 30/10/2026; o portal SVRS oferece exportação e consulta API gratuita GET https://cff.svrs.rs.gov.br/api/v1/consultas/classTrib com certificado ICP-Brasil. Não foi possível baixar a tabela nem inspecionar o contrato JSON autenticado neste ambiente; não se incluíram classificações fictícias como dados reais nem sincronização automática especulativa. O CSV é formato interno, não formato nativo dos portais. Ver docs/NFSE_CATALOGO_TRIBUTARIO.md para carga inicial.
- Migration 2026_11_27_220000_create_nfse_catalogo_tributario.php, cinco testes unitários do leitor e quatro integrados de catálogo e perfil escritos, execução pendente. Próximo passo: carga oficial conferida e homologação do contrato API/XSD, integração de cIndOp, validações RTC e emissão de teste. Nenhuma transmissão ou deploy realizado.


### Incremento 2B.11 — Catálogo cIndOp por edição e implantação

- CI anterior 46019141363 (faa4d7c): 344 testes aprovados, 27 falhas preexistentes em outras rotinas; os nove novos testes de CST/cClassTrib passaram, bem como os jobs frontend, runner e scripts.
- Catálogo nacional compartilhado, separado do CST/cClassTrib, sem dados privados. Edições do Anexo VII são importadas por administrador de servidor a partir de CSV normalizado integral, versão, publicação, hash SHA-256 e data efetiva de implantação restrita, se conhecida. Até 5 MB/10 mil linhas, validação estrita de seis dígitos, datas, duplicados e texto. Não cria datas de vigência inexistentes na fonte. Edições/linhas históricas preservadas. A liberação única de edição arquivada exige confirmação explícita da implantação, hash e data não futura; publicação e implantação não são equivalentes. Não ativa automaticamente por cronograma previsto.
- O Portal NFS-e anunciou em 25/11/2026 que a nova tabela cIndOp v1.03.00 (NT009 v1.01) faz parte do Release 3, previsto para 07/12/2026 em produção restrita e produção; em 27/11 ainda não corresponde ao Release 2 implantado em 24/11. Confirmar implantação real antes de liberar. A seleção de edição é pela data atual de consulta, não pela competência do serviço; quando houver vigência por código na fonte, exige cobertura integral do mês do perfil. Não representa validação em produção nem regra automática de incidência.
- Busca por código, descrição e fundamento na tela Perfis tributários (até 25 resultados), escolha preenche somente cIndOp, sem alterar CST/cClassTrib ou opção IBS/CBS. Gravação revalida edição escolhida, código e competência e referencia FK da linha histórica. Sem edição liberada, cadastro manual continua declaratório e não vinculado. A estrutura existente mantém emissão RTC bloqueada. Não há sugestão obrigatória pelo Anexo VIII, pois o próprio portal caracteriza a correlação item/NBS/cClassTrib/cIndOp como trabalho inicial sem regras de negócio baseadas nela.
- Migration 2026_11_27_230000_create_nfse_catalogo_indop.php, quatro testes unitários e quatro de feature escritos, execução pendente. Comandos e formato interno em docs/NFSE_CATALOGO_TRIBUTARIO.md. Anexos VII e VI oficiais em XLSX foram localizados, mas não foi possível ler os bytes nesta sessão (download não suportado no navegador de pesquisa e rede/DNS indisponível no ambiente local). Não foram carregados códigos reais nem inferidas estruturas XML. Próximo passo: obter os arquivos oficiais e conferir XSD/leiaute de RTC para implementar geração dos grupos tributários e retenções; homologar externamente por procuração antes de liberar produção.
- Fontes: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc ; https://www.gov.br/nfse/pt-br/noticias/cgnfs-e-informa-disponibilizado-no-ambiente-de-testes-o-release-2-das-evolucoes-da-nota-tecnica-009 ; Anexo VII https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc/anexovii-indop_ibscbs_v1-03-00-nt009.xlsx ; Anexo VI https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc/anexovi-leiautesrn_rtc_ibscbs-v1-04-01-nt009.xlsx .

## 15. Canal WhatsApp — Emissor Virtual (24/12/2026)

As empresas clientes do escritório podem pedir NFS-e pelo WhatsApp do escritório. O Emissor Virtual não tem motor fiscal próprio: cria o rascunho na Central ou, com emissão real liberada para o escritório, emite pelo mesmo caminho da emissão individual (Emissor Web ou API nacional), sempre depois de um resumo confirmado com SIM.

- Pelo WhatsApp: emissão; consulta de notas por período (hoje, ontem, semana, mês, mês pelo nome, intervalo, até 12 meses), total faturado e última nota; PDF pelo número ou pelo cliente; reenvio; situação do pedido; pedido de cancelamento (o escritório aprova); troca de empresa no meio do pedido; retomada ("vamos continuar") e referência à nota citada ("o PDF dela"); pedido para falar com uma pessoa, que avisa o responsável e pausa as respostas automáticas do número por até 4 h. Cada atendimento tem início e fim: a despedida ("obrigado, seria isso") encerra, assim como 2 h sem mensagem. Mensagens que não são pedido de nota não abrem pedido.
- No sistema: **Configurações › Emissor Virtual (WhatsApp)** (número, telefone de contato, mensagens de apresentação, de pedido de atendimento, de mensagem não entendida e de encerramento, empresas e números autorizados), configuração por empresa com simulação, e **NFS-e › Emissor Virtual** (acompanhamento, pedidos de atendimento, pedidos de cancelamento, indicadores). A liberação por escritório fica nas configurações da plataforma.
- Respostas: sempre textos fixos do sistema ou do escritório; a IA só complementa a extração de dados. O redesenho em que a IA decide a etapa do fluxo fixo está na seção 8.1 do plano de evolução.
- Documentos: `PLANO_EMISSOR_VIRTUAL_NFSE.md` (plano, decisões e roteiro de testes), `LEVANTAMENTO_TECNICO_EMISSOR_VIRTUAL_NFSE.md` (levantamento e contratos) e `PLANO_EVOLUCAO_ATENDIMENTO_EMISSOR_VIRTUAL.md` (evolução da conversa).
- Situação: implementado e testado automaticamente; sem homologação com WhatsApp real nem piloto (EV-12).

