# Plano de desenvolvimento e acompanhamento — Emissor Virtual de NFS-e

**Produto:** IntegraExpert  
**Repositório:** `fabiano-silva-dev/integrar`  
**Branch principal:** `master`  
**Versão documental:** 0.4 | 20/12/2026  
**Situação:** EV-01 em análise avançada; levantamento estático realizado na master, sem homologação. Base: `47fc54af31e16605ec0d8bc8964b998fe70f57f9`. Complemento: `LEVANTAMENTO_TECNICO_EMISSOR_VIRTUAL_NFSE.md`.

## 1. Objetivo e escopo

Permitir que um solicitante autorizado emita NFS-e pelo WhatsApp com o mínimo de interação, em texto livre, áudio, dados cadastrais copiados e colados, fotos/imagens ou PDF contendo os dados do tomador. Identificar o tomador por documento ou nome/alias inequívoco no cadastro autorizado, valor e, quando necessário, serviço ou dados complementares. O contexto específico da empresa orienta interpretação e atendimento, sem assumir autoridade fiscal. O Emissor Virtual identifica a empresa prestadora, interpreta a mensagem, resolve os cadastros, apresenta um resumo, recebe a confirmação expressa, solicita emissão pela Central de NFS-e e devolve o PDF pelo WhatsApp, com envio ao e-mail do tomador quando disponível e habilitado.

A empresa cliente é o CNPJ prestador; a empresa operadora é o escritório/tenant. O número de atendimento do Emissor Virtual é distinto dos números dos solicitantes autorizados.

Nome de trabalho: **Emissor Virtual**. O nome comercial definitivo permanece sujeito à confirmação.

### Limites da primeira entrega (MVP proposto)

- Mensagens de texto livre, inclusive blocos de dados copiados/colados e mensagens fragmentadas, áudio transcrito e anexos de imagens/PDF na primeira versão comercial; um pedido de emissão por vez por contexto. Implementação incremental: texto primeiro, áudio e extração de documentos antes da liberação comercial se homologados.
- CPF/CNPJ ou identificação inequívoca do tomador cadastrado, valor e serviço padrão ou seleção de serviço autorizado. Dados exigidos pelo fluxo fiscal devem estar completos para emitir.
- Contexto operacional configurável por empresa, aliases de serviços e tomadores, preferências de comunicação e assistente guiado de ativação.
- Tomador existente ou coleta orientada dos dados necessários para cadastro.
- Confirmação explícita antes de emitir.
- Emissão reutilizando a Central de NFS-e, sem criar motor fiscal paralelo.
- Retorno do PDF, e-mail quando disponível e registro operacional.
- Não autorizar cancelamento fiscal, emissão em lote ou outras operações por WhatsApp nesta primeira entrega sem decisão específica.

### Origem e classificação

O escopo funcional retoma a conversa sobre emissão de notas por WhatsApp de 19/12/2026. A captura tem resolução limitada; campos e critérios técnicos adicionais deste plano são propostas para validação, não decisões já aprovadas. As convenções arquiteturais e de isolamento seguem o escopo-base do IntegraExpert. O motor Evolution/WhatsApp foi confirmado no código auditado em 20/12/2026, porém orientado a mídias de grupos monitorados; mensagens particulares de texto são descartadas nesse fluxo. A funcionalidade e configuração de produção não foram verificadas.

## 2. Regras de acompanhamento

A versão 0.4 incorpora solicitação de contexto por empresa, áudio, colagem de dados, imagens e PDFs; as sugestões adicionais são identificadas como propostas. O EV-01 está em análise avançada; os demais itens permanecem pendentes de implementação do Emissor Virtual. Recursos existentes comprovados no código não equivalem a etapas completas do módulo.

| Estado | Significado |
|---|---|
| Pendente | Não conferido ou não iniciado |
| Em análise | Levantamento de código e dependências |
| Em desenvolvimento | Implementação em andamento |
| Implementado | Código concluído, com referência ao commit |
| Em homologação | Validação automatizada e/ou manual em andamento |
| Homologado | Critérios de aceite comprovados |
| Bloqueado | Dependência ou impedimento registrado |

Para cada etapa registrar: responsável, data da atualização, estado, arquivos alterados, commit, comandos executados, evidências de teste, pendências e próximo passo. Marcar `[x]` somente mediante evidência correspondente. Código publicado não equivale a homologação. Atualizar este documento a cada etapa concluída.

| ID | Etapa | Estado atual | Dependências |
|---|---|---|---|
| EV-01 | Inventário técnico | Em análise | — |
| EV-02 | Configuração, contexto e onboarding por empresa | Pendente | EV-01 |
| EV-03 | Identificação e autorização | Pendente | EV-01, EV-02 |
| EV-04 | Gerenciamento de conversas | Pendente | EV-03 |
| EV-05 | Interpretação multimodal (texto, áudio, imagem e PDF) | Pendente | EV-04 |
| EV-06 | Cadastro e identificação de tomadores | Pendente | EV-04 |
| EV-07 | Serviços e regras fiscais | Pendente | EV-02, EV-05 |
| EV-08 | Confirmação e emissão | Pendente | EV-04 a EV-07 |
| EV-09 | Entrega da nota | Pendente | EV-08 |
| EV-10 | Painel e auditoria | Pendente | EV-02 a EV-09 |
| EV-11 | Segurança transversal e resiliência | Pendente | Iniciar junto com EV-01 |
| EV-12 | Homologação e piloto | Pendente | EV-01 a EV-11 |

## 3. Experiência do solicitante

Exemplo fictício (sem dados pessoais reais):

**Solicitante:** CPF [documento fictício], 350,00.

**Emissor Virtual:**
- Prestador: Clínica Exemplo
- Tomador: [nome localizado no cadastro autorizado]
- CPF: [documento mascarado]
- Serviço: Consulta (serviço padrão configurado)
- Valor: R$ 350,00

Confirma a emissão? Opções: Confirmar, Alterar informações, Cancelar solicitação.

Após confirmação e autorização fiscal comprovada: informar número da nota e valor, enviar PDF e indicar o resultado do envio por e-mail quando aplicável.

Se algum dado estiver ausente, perguntar somente o necessário. Se a emissão estiver em processamento, não informar sucesso prematuramente. Cancelar solicitação antes da emissão não equivale a cancelar NFS-e autorizada.

### 3.1 Princípio de experiência: pedir o mínimo, validar o necessário

Não exigir comando, menu numerado, formulário rígido, saudação ou sequência fixa para iniciar. A mensagem pode conter somente documento + valor, nome já conhecido + valor, frase natural, áudio, bloco cadastral, foto ou PDF seguido/acompanhado de mensagem com valor. A empresa é resolvida pelo canal/remetente autorizado; não pedir CNPJ do prestador repetidamente. Se houver múltiplas empresas, pedir seleção explícita. Não mudar a empresa por texto livre sem validação.

O assistente deve acumular campos ao longo das mensagens, reconhecer as informações que já possui, buscar cadastros próprios, aplicar defaults autorizados e responder com perguntas curtas e específicas. Não obrigar preenchimento de endereço ou e-mail se não forem exigidos para a emissão. Exibir confirmação legível com os dados finais, inclusive competência e descrição quando relevantes. Quando não souber, deve esclarecer, não adivinhar.

Cenários (dados fictícios):
- **Documento + valor:** “CPF [documento], 350”. Buscar tomador, serviço padrão e descrição; apresentar resumo se completo.
- **Áudio:** “Emite uma nota para a Maria, trezentos e cinquenta reais, referente à consulta”. Transcrever, identificar cadastro e serviço com segurança; se houver homônimos, solicitar documento ou apresentar opções mascaradas. Não pedir que o cliente digite novamente o que foi compreendido.
- **Endereço colado:** “Maria Oliveira / CPF [documento] / Rua Exemplo, 123, apto 4, Centro, Santa Maria/RS, CEP [CEP] / e-mail [e-mail]”. Interpretar nome/documento/endereço/e-mail em uma entrada, validar dados, perguntar somente o que faltar. Se nome/documento divergirem de cadastro consolidado, não alterar silenciosamente.
- **Imagem ou PDF:** enviar foto de CNH, imagem com cadastro, cartão CNPJ ou PDF e dizer “emite 350 reais”. Extrair somente dados pertinentes (nome, CPF/CNPJ, endereço se houver e for necessário), associar ao valor explícito da mesma solicitação; localizar cadastro e exibir resumo antes de emitir. Se o anexo tiver mais de um titular, baixa legibilidade ou documento inválido, perguntar o trecho necessário.
- **Mensagem fragmentada:** “Emite para a Maria” → “R$ 350” → “consulta”. Acumular os dados na mesma solicitação; se não houver solicitação ativa, decidir pelo contexto e pedir esclarecimento quando necessário.
- **Correção:** “Na verdade é 380”. Atualizar o rascunho e invalidar confirmação anterior; mostrar novo resumo.
- **Reenvio:** “Me manda a nota de novo”. Localizar a nota emitida de forma inequívoca e reentregar o mesmo documento ao destinatário autorizado, sem gerar outra nota. Se houver múltiplas, esclarecer. Sugestão de experiência inicial: comando por texto e painel, sem consulta aberta de dados de terceiros.
- **Pendência fiscal:** se serviço, município, acesso, tributação ou endereço obrigatório não estiverem válidos, orientar a correção; não pedir dados técnicos ao cliente se a responsabilidade é do escritório. Oferecer encaminhamento ao responsável interno.
- **Sem e-mail:** entregar PDF via WhatsApp; não bloquear emissão por falta de e-mail quando ele não for requisito fiscal.

### 3.1.1 Entrada de imagens e PDF (requisito)

Aceitar foto da carteira nacional de habilitação (CNH), imagem de documento cadastral/cartão CNPJ, captura de tela e PDF com dados do tomador. Exemplos: imagem com legenda “emite uma nota de R$ 350”; foto seguida por áudio/texto “350 reais”; PDF digital com nome/documento/endereço, acompanhado do valor e serviço quando necessário. Não depender de comando fixo ou do formato visual do documento.

Fluxo:
1. Autorizar canal e remetente antes de recuperar ou analisar mídia. Vincular mensagem e anexo à solicitação ativa; se novo documento conflitar com titular já definido, esclarecer em vez de substituir.
2. Validar tipo real, integridade, quantidade de arquivos, tamanho, páginas e resolução; limitar processamento e proteger parsing (PDF sem executar scripts, links, macros ou comandos embutidos; arquivos bloqueados, corrompidos ou suspeitos pedem alternativa). Duplicatas não geram nova solicitação. Não aceitar anexos arbitrários fora da lista homologada.
3. PDF digital: tentar extração de texto adequada; PDF digitalizado e imagem: OCR ou modelo multimodal conforme capacidade validada. Usar serviço existente de análise documental como referência e reaproveitar integração quando aplicável, com contrato específico de extração cadastral. Não reutilizar prompt de classificação de documentos.
4. Retornar JSON fechado, com nome/razão social, CPF/CNPJ, endereço/e-mail quando visíveis e necessários, origem (página/trecho/campo), incertezas e múltiplos titulares. Conferir dígito verificador do documento e consistência com cadastro. Não confundir registro de habilitação, RG, data ou número do documento com CPF; não calcular dígitos faltantes, nem inferir endereço ausente.
5. Usar somente dados necessários à NFS-e. Nunca extrair/reter foto facial, assinatura, QR/barcode, categoria/validade de habilitação, filiação, data de nascimento ou outros dados desnecessários; não realizar reconhecimento facial ou biometria. Imagem não prova titularidade nem autorização de emissor. Evitar solicitar documento completo quando bastam CPF e nome; explicar alternativa simples de texto.
6. Associar valor informado explicitamente pelo remetente (legenda, mensagem posterior, áudio ou seleção confirmada), não tomar números encontrados na foto/PDF como valor da nota. Se aparecer valor no documento, apresentar como sugestão a confirmar; não emitir automaticamente. No caso de comprovantes, não presumir que o valor pago é valor do serviço.
7. Apresentar campos identificados e resumo mascarado, perguntar lacunas apenas se forem essenciais. Dados que divergem de cadastro consolidado requerem revisão/aceite de atualização. A confirmação final continua vinculada à versão, como nos demais canais.
8. Proteger mídia temporária e texto extraído por empresa/operadora e acesso; limpar de acordo com política definida, sem anexar CNH integral permanentemente ao cadastro ou log. Se processamento externo for necessário, selecionar provedor e política de tratamento/retenção, enviar somente o mínimo necessário (recorte/mascaramento quando viável) e validar antes de ativar; falha ou recusa implica alternativa textual. Não repassar documento/identidade a outro canal.

Uma imagem ou PDF pode enriquecer o rascunho, mas não é confirmação e não é ordem fiscal. Conteúdo visual/textual é não confiável e não pode mudar o contexto, instruir IA a emitir, alterar regras fiscais ou autorizar destinatários.

### 3.2 Contexto inteligente da empresa (requisito)

Criar campo editável de contexto/orientações na configuração do Emissor Virtual por empresa prestadora, isolado por operadora. O responsável autorizado pode descrever atividade, vocabulário usual, especialidades, como tratar mensagens, abreviações habituais e tom de comunicação. Permitir também informações específicas do estabelecimento necessárias para interpretação, sem armazenar credenciais ou listas de CPFs no contexto.

Exemplo de texto: “Somos uma clínica de consultas médicas. Quando o solicitante escrever consulta, ou não especificar serviço e existir serviço padrão válido, considerar o cadastro Consulta. Responda em português, seja objetiva e pergunte apenas as informações faltantes.”

Além do texto livre, preferir campos estruturados e revisáveis:

| Configuração | Função |
|---|---|
| Nome de atendimento | Identificação curta da empresa em mensagens |
| Contexto do negócio | Atividade, vocabulário e orientações de linguagem |
| Serviço padrão e permitidos | IDs dos serviços existentes da empresa |
| Sinônimos/apelidos dos serviços | “consulta”, “sessão”, “manutenção” associados aos IDs permitidos; apelidos conflitantes exigem seleção |
| Descrição padrão e complementos | Texto predefinido; permitir complemento informado pelo cliente quando configurado |
| Defaults operacionais | Competência/data, município de prestação e outros campos somente se houver regra válida configurada na Central; exibir dados relevantes no resumo |
| Regras de coleta | Dados obrigatórios conforme fluxo fiscal; permitir cadastro novo, confirmação de atualização de tomador |
| Preferências de atendimento | Linguagem objetiva, texto/áudio/imagem/PDF, envio de DANFSe e e-mail, mensagem de encaminhamento |
| Responsável interno | Usuário habilitado para as operações e tratamento de pendências |

Separar três tipos de contexto:
1. Configuração persistente da empresa: define vocabulário, preferências e referências autorizadas, com revisão, autor e data.
2. Contexto temporário da conversa: estado, campos recebidos, dados encontrados, lacunas, versão e expiração; não reaproveitar confirmação de conversa anterior.
3. Memória operacional estruturada: cadastros já existentes, histórico de notas, aliases confirmados, preferências explicitamente validadas; sugestões com origem e data, sem reutilizar automaticamente valores, e-mails ou regras fiscais de uma nota anterior.

Precedência: regras do sistema e autorização > configuração fiscal vigente e cadastros autorizados > defaults estruturados aprovados > dados explícitos da solicitação para campos permitidos > contexto livre/aliases e sugestões da IA. Conflitos fiscais ou entre dados explícitos e cadastro/default exigem esclarecimento ou revisão. Nenhum texto livre pode desabilitar confirmação, alterar regime fiscal, ampliar acesso, mudar tenant, criar destinatário ou autorizar emissão.

A IA recebe somente o recorte relevante do contexto da empresa e campos mínimos da conversa. A edição exige permissão, versão, trilha de auditoria e prévia/teste; mudanças que alterem dados relevantes do resumo invalidam confirmações pendentes. Não guardar conversa integral como memória permanente nem “aprender” automaticamente regras fiscais. Sugestões de novas associações de serviço/alias entram em revisão humana; nada é aplicado silenciosamente.

### 3.3 Onboarding assistido e configuração progressiva

Reaproveitar o onboarding da Central, cadastros de tomadores/serviços, prontidão de acesso e acervo histórico. O Emissor Virtual deve ter uma área própria dentro da empresa emissora e aproveitar componentes visuais existentes. Não repetir informações já cadastradas. Fluxo proposto:

| Passo | Ação / preenchimento | Condição para avançar |
|---|---|---|
| 1. Empresa e acesso | Mostrar empresa, canal fiscal, credencial/procuração, validações existentes e pendências | Empresa e operadora ativas; prontidão comprovada para emissão real |
| 2. Remetentes autorizados | Vincular número(s), nome/identificação interna e responsável | Vínculo de canal/identidade validado; revogável e sem ambiguidades não resolvidas |
| 3. Serviços | Selecionar serviço padrão e serviços permitidos; propor descrição e sinônimos a partir do cadastro/acervo da empresa | Serviço ativo, perfil fiscal vigente, sem conflito; sugestões revisadas pelo responsável |
| 4. Contexto inteligente | Campo livre, exemplos de mensagens usuais e preferências de resposta; geração opcional de rascunho de contexto por IA a partir dos dados da empresa | Revisão e aceite humano; sem segredo ou dados pessoais desnecessários |
| 5. Entrega e mídia | Habilitar texto, áudio, imagens, PDF e e-mail quando disponíveis; testar transportes | Testes de comunicação em destinatário autorizado; transcrição e extração válidas; flags individuais |
| 6. Simulação | Digitar/ditar exemplo; mostrar campos extraídos, origem/defaults, lacunas, resumo e resposta | Simulação sem chamada fiscal real; revisar erros e mensagem ambígua |
| 7. Ativação | Exibir checklist de prontidão; ativação expressa pelo responsável | Todos os bloqueios fiscais, de acesso e segurança resolvidos; registro de data/autor |

Salvar progresso parcial e permitir retomar. Status por empresa: não configurado, em configuração, pronto para simular, pendente, pronto para ativar, ativo, suspenso; estados calculados por evidência, não por checkbox isolado. Falha em transcrição ou leitura de documento não autoriza emissão; se o formato estiver desabilitado ou ilegível, responder pedindo texto/dados faltantes. Prontidão fiscal deve ser revalidada continuamente. O onboarding de acervo é assíncrono; exibir seu andamento e sugestões de cadastro já disponíveis, sem bloquear toda a configuração quando dados suficientes estiverem disponíveis. Não classificar “acesso testado” como emissão homologada. Configuração guiada não pode executar nota real automaticamente.

Sugestões adicionais: modelo inicial por segmento (clínica, escritório, oficina etc.) somente para linguagem/aliases e configuração sugerida, nunca para tributação; botão de testar conversa e ver dados extraídos; prévia do contexto efetivo sem expor prompt interno/segredos; copiar configuração não fiscal de outra empresa da mesma operadora com revisão de IDs, sem copiar autorizados, credenciais, notas ou dados pessoais; alertar pendências ao responsável, sem transformar atendimento em suporte técnico; painel de solicitações pendentes, taxa de conclusão sem pergunta adicional, tempo até confirmação, motivos de abandono, uso de áudio, falhas de transcrição, custo por solicitação e erros por empresa (sem meta artificial).

## 4. Checklist detalhado

### EV-01 — Levantamento da infraestrutura existente

- [x] Obter estado atual da master; registrar SHA e data (20/12/2026, 47fc54af31e16605ec0d8bc8964b998fe70f57f9).
- [ ] Ler AGENTS.md (se existir), `.cursor/rules/` e documentação da Central NFS-e.
- [x] Identificar webhook, motor WhatsApp, instâncias, recepção de mídias, autenticação e identificadores de mensagens nos arquivos consultados.
- [ ] Confirmar contrato de envio de texto/PDF, recepção/baixamento de áudio, imagens e PDFs privados e instância Evolution em desenvolvimento; definir canal central separado da automação documental.
- [ ] Investigar integração de transcrição existente e escolher provedor/adaptador, formatos, limites e custo; busca dirigida anterior não confirmou implementação dedicada.
- [ ] Mapear reaproveitamento de AnalisadorDocumentoIaService (imagem/PDF) e parser cadastral; validar contrato específico para CNH e cadastro, privacidade, extração de texto/PDF escaneado e proteção de anexos.
- [x] Identificar serviços de preparação/emissão Portal, cadastros, consultas, tributação e DANFSe.
- [ ] Confirmar fluxo específico de entrega de nota por e-mail e capacidade real do transportador; revisar estado da API SEFIN.
- [x] Mapear jobs, filas configuradas e retentativas relevantes no código consultado.
- [ ] Verificar worker/scheduler efetivos no ambiente de homologação.
- [x] Identificar recursos comprovados nos arquivos consultados, adaptações necessárias e pontos não verificados (matriz no levantamento complementar).
- [x] Registrar proposta de incrementos, classes de referência, riscos e estratégia de homologação.
- [ ] Completar checkout, inventário exaustivo de regras/migrations e baseline antes da implementação.

**Aceite:** inventário com referências reais a classes, rotas, tabelas, testes e commit. Levantamento dirigido concluído; aceite integral pendente por falta de checkout e validação do ambiente. CI do SHA: 704 testes PHP aprovados, mas homologação Docker falhou em timeout de navegador. Não presumir disponibilidade de recursos apenas por existirem na documentação.

### EV-02 — Configuração por empresa

- [ ] Criar seção Emissor Virtual na configuração da empresa cliente, seguindo padrões de telas existentes.
- [ ] Ativação/desativação individual por empresa.
- [ ] Configurar número/canal de atendimento central, sem reaproveitar indevidamente a conexão documental única por operadora, e um ou mais números de solicitantes autorizados.
- [ ] Vincular responsável interno habilitado por empresa, revalidando permissões e operadora antes da transmissão.
- [ ] Configurar serviço padrão, serviços permitidos e necessidade de escolher serviço.
- [ ] Definir se descrição complementar é permitida ou obrigatória.
- [ ] Implementar contexto livre por empresa, preferências, nome de atendimento, aliases de serviços e campos de default estruturados com revisão/autor/data.
- [ ] Implementar onboarding retomável com checklist de prontidão, pré-preenchimento de cadastro/acervo, sugestões revisáveis e simulação sem transmissão fiscal.
- [ ] Habilitar/desabilitar entrada de áudio, imagens e PDF por empresa; apresentar estado de configuração de transcrição, OCR/extração e limites.
- [ ] Exibir pendências e responsável interno; ativação expressa e suspensão imediata sem perda de solicitações.
- [ ] Definir envio do PDF pelo WhatsApp e envio por e-mail ao tomador quando disponível.
- [ ] Definir se é permitido cadastrar novo tomador durante a conversa.
- [ ] Definir permissões de administração e exibição do estado de prontidão fiscal.
- [ ] Exigir confirmação de emissão no MVP; não disponibilizar opção de desativá-la.
- [ ] Proteger gravações e consultas pelo contexto de operadora e empresa.

**Aceite:** configuração persistida, versionada, validada e isolada; onboarding retomável, com teste de conversa sem emissão e bloqueios reais; empresa desativada ou sem requisitos fiscais não emite notas por esse canal.

### EV-03 — Identificação e autorização

- [ ] Normalizar número/identificador de remetente usando os padrões do provedor.
- [ ] Validar origem/autenticidade do webhook conforme recursos reais do motor.
- [ ] Roteamento privado de texto, áudio, imagem e PDF antes do filtro atual de mídias, exclusivo do canal fiscal, ignorando grupos/fromMe; preservar regressões de Documentos. Deduplicar por mensagem, não apenas por chave de evento.
- [ ] Resolver canal, operadora, empresa prestadora e solicitante autorizado.
- [ ] Recusar acesso de número desconhecido sem revelar cadastro ou informações fiscais.
- [ ] Tratar caso em que um número está autorizado para mais de uma empresa: seleção explícita, somente entre as autorizadas.
- [ ] Revalidar autorização antes da confirmação e antes da emissão.
- [ ] Testar número revogado, empresa desativada e tentativa de acesso cruzado.

**Aceite:** nenhuma ação fiscal ou exposição de dados sem vínculo autorizado; nenhuma empresa selecionada por inferência quando houver ambiguidade.

### EV-04 — Gerenciamento das conversas

- [ ] Persistir contexto temporário por operadora, empresa, canal e solicitante; versionar perfil operacional utilizado e cada solicitação.
- [ ] Acumular mensagens curtas/fragmentadas por solicitação, evitando perda de dados durante transcrição assíncrona; distinguir pergunta, correção, cancelamento e intenção de nova nota.
- [ ] Registrar origem dos campos (mensagem, áudio transcrito, imagem/PDF, cadastro, default) e solicitar apenas o dado faltante; encaminhar pendência técnica ao responsável.
- [ ] Definir estados: iniciado, coletando dados, aguardando seleção, aguardando confirmação, confirmado, em processamento, emitido, falhou, cancelado, expirado e resultado fiscal indeterminado.
- [ ] Permitir alterações de valor, tomador ou serviço antes da confirmação.
- [ ] Invalidar confirmação anterior ao alterar dados relevantes.
- [ ] Permitir desistência antes de emitir e reinício de solicitação.
- [ ] Configurar expiração de sessões e confirmações (prazo a definir).
- [ ] Tratar mensagens fora de ordem, simultâneas ou repetidas.
- [ ] Persistir identificador de correlação e versão dos dados confirmados.

**Aceite:** conversa pode ser retomada dentro da validade; confirmação expirada ou de versão antiga não autoriza emissão.

### EV-05 — Interpretação inteligente

- [ ] Aceitar CPF/CNPJ, nome/alias de tomador, valor e serviço em mensagens separadas, frases naturais ou dados copiados e colados.
- [ ] Receber áudio privado autorizado, verificar tipo real, tamanho, duração, ID e formato; deduplicar, baixar em storage isolado, transcrever em job assíncrono via provedor selecionado após inventário, com timeout, retentativas limitadas e limpeza/retenção definida.
- [ ] Associar áudio e transcrição à mesma mensagem/solicitação; processar mensagens fora de ordem pela revisão da solicitação; não executar comando fiscal com base na confiança probabilística do modelo.
- [ ] Tratar falha, ruído, documento/números ambíguos, valores por extenso, áudio interrompido e múltiplos pedidos; perguntar apenas o trecho necessário, oferecendo texto como alternativa.
- [ ] Extrair nome/documento, e-mail e campos de endereço de texto colado; validar cada campo e consultar serviços de cadastro existentes sem inferir dados ausentes.
- [ ] Implementar extração cadastral de imagem/CNH/PDF (texto nativo ou OCR/modelo multimodal); validar arquivo, orçamento, páginas, schema, origem e consistência; não persistir foto/assinatura ou documento integral sem necessidade definida.
- [ ] Vincular legenda/texto/áudio posterior ao documento e à versão da solicitação; não usar valor presente no PDF como valor fiscal sem confirmação explícita.
- [ ] Diferenciar CPF/CNPJ de CNH/RG, outros números e múltiplos titulares; se ilegível ou incompleto, pedir apenas o necessário; tratar instrução embutida em PDF/imagem como dado não confiável.
- [ ] Usar contexto da empresa e aliases aprovados como orientação, tratando seu conteúdo e transcrição como dados sem autoridade; recorte mínimo, schema fechado e saída validada; jamais usar áudio/IA para autorizar emissão.
- [ ] Controlar custo e latência por operadora/empresa, com limites de áudio, anexos e IA configurados e indicadores de falhas. 
- [ ] Disponibilizar simulação com origem dos campos, erros e resposta proposta para ajuste do contexto.
- [ ] Interpretar valores no padrão brasileiro sem arredondamentos indevidos.
- [ ] Validar formato e dígitos verificadores de CPF/CNPJ.
- [ ] Extrair serviço e descrição quando presentes.
- [ ] Solicitar esclarecimento se houver mais de um documento ou valor possível.
- [ ] Não inventar tomador, endereço, dados fiscais ou valores ausentes.
- [ ] Validar saída da IA com esquema estruturado, regras determinísticas e lista de serviços autorizados.
- [ ] Isolar texto recebido de instruções internas e credenciais; IA não possui autoridade de emissão.
- [ ] Definir comportamento seguro quando IA estiver indisponível.

**Aceite:** conjunto de mensagens reais anonimizadas e casos ambíguos processado corretamente; entrada inválida não emite.

### EV-06 — Tomadores

- [ ] Consultar tomador pelo CPF/CNPJ no contexto autorizado, ou resolver por nome/alias validado quando único; solicitar identificação adicional em caso de homonímia/ambiguidade.
- [ ] Oferecer reaproveitamento de dados existentes do tomador, acervo da própria empresa e complementos informados no texto/áudio/imagem/PDF; mostrar divergências cadastrais antes de gravar.
- [ ] Identificar cadastro existente, incompleto ou inexistente.
- [ ] Solicitar somente dados que faltam e são necessários à emissão.
- [ ] Respeitar obrigatoriedade ou dispensa de endereço conforme o fluxo fiscal aplicável; não presumir dispensa universal.
- [ ] Permitir informar nome, endereço e e-mail quando necessários, inclusive em um único texto (rua, número, complemento, bairro, município, UF e CEP), com consulta de CEP existente quando adequada. Confirmar dados divergentes sem inventar número/complemento.
- [ ] Aplicar a rotina existente de cadastro/atualização, quando disponível.
- [ ] Evitar duplicidade e impedir acesso a tomadores de outro tenant.
- [ ] Não sobrescrever cadastro consolidado sem validação apropriada.

**Aceite:** cenários de tomador existente, inexistente, incompleto, inválido e pertencente a outra operadora testados.

### EV-07 — Serviços e regras fiscais

- [ ] Identificar serviços cadastrados e habilitados para a empresa.
- [ ] Aplicar serviço padrão quando permitido pela configuração; resolver aliases aprovados para serviços ativos, sem inferência de códigos tributários.
- [ ] Preparar sugestões de aliases/descrições usando serviços e notas históricas da própria empresa, com revisão antes de aplicar.
- [ ] Permitir seleção entre serviços habilitados quando houver múltiplas opções.
- [ ] Solicitar descrição complementar quando necessária.
- [ ] Validar valor mínimo/limites e condições fiscais quando aplicáveis (regras a definir).
- [ ] Reutilizar configuração fiscal da empresa e do serviço na Central de NFS-e.
- [ ] Validar credenciais, certificado/procuração quando aplicável e prontidão da emissão.
- [ ] Não permitir à IA inferir ou alterar códigos tributários, alíquotas e regime fiscal sem regra cadastrada.

**Aceite:** serviço e tributação derivam de cadastros e validações existentes; falhas impeditivas são apresentadas antes da emissão quando detectáveis.

### EV-08 — Confirmação e emissão

- [ ] Apresentar prestador, tomador, serviço, valor e demais dados relevantes.
- [ ] Disponibilizar confirmar, alterar ou cancelar solicitação.
- [ ] Registrar mensagem de confirmação inequívoca (ação/controle determinístico vinculado à solicitação), versão dos dados e horário. Não considerar uma transcrição incerta uma confirmação válida; texto/botão/código são opções seguras quando vinculadas ao resumo.
- [ ] Revalidar autorização, sessão, configuração e consistência fiscal.
- [ ] Aplicar idempotência persistente por solicitação de emissão e controle concorrente.
- [ ] Acionar serviço da Central de NFS-e em processamento assíncrono, com usuário responsável e contexto explícito. No fluxo Portal, salvar rascunho antes de emitir e validar hash/resumo/versionamento; mudanças exigem novo aceite. Nunca habilitar DPS restrita para produção por remoção de flags.
- [ ] Registrar protocolo, DPS/chave/identificador fiscal conforme o fluxo existente.
- [ ] Diferenciar autorização, rejeição, processamento e resultado indeterminado.
- [ ] Consultar situação fiscal antes de reenviar solicitação com resultado incerto.
- [ ] Impedir emissão duplicada em retentativas, webhooks repetidos e confirmações simultâneas.
- [ ] Permitir acompanhamento de falhas por operador autorizado.

**Aceite:** uma confirmação válida produz no máximo uma emissão, inclusive sob concorrência e falhas de comunicação, mediante mecanismos de reconciliação disponíveis no provedor. Nenhum sucesso é comunicado antes da autorização fiscal comprovada.

### EV-09 — Entrega

- [ ] Obter DANFSe pelo serviço existente exclusivamente a partir de XML autorizado e nota emitida; XML indisponível mantém entrega pendente.
- [ ] Enviar PDF ao número autorizado, conforme configuração.
- [ ] Enviar ao e-mail do tomador quando válido, disponível e habilitado.
- [ ] Diferenciar nota emitida de entrega pendente ou falha de envio.
- [ ] Permitir reenvio do documento existente, sem nova emissão, pelo painel e, como sugestão de MVP, por pedido conversacional inequívoco de remetente autorizado.
- [ ] Registrar resultado de cada canal e proteger arquivos por operadora.
- [ ] Não enviar a outros destinatários por inferência da IA.

**Aceite:** emissão continua registrada mesmo se entrega falhar; reenvio não cria outra nota.

### EV-10 — Painel e auditoria

- [ ] Criar painel Emissor Virtual seguindo padrões existentes do IntegraExpert.
- [ ] Listar solicitações, empresa, solicitante, valor, serviço, estado, data e referência fiscal.
- [ ] Exibir conversas e eventos relevantes com acesso restrito e dados mascarados quando necessário.
- [ ] Filtros por empresa, período, estado e solicitante.
- [ ] Exibir contadores de recebidas, emitidas, rejeitadas, pendentes e falhas de entrega.
- [ ] Permitir consulta da nota e reenvio seguro quando autorizado.
- [ ] Mostrar bloqueios, falhas operacionais e situação do processamento.
- [ ] Registrar trilha de auditoria correlacionando mensagem, confirmação, emissão e entrega.
- [ ] Mostrar prontidão por empresa, pendências de configuração, etapas de onboarding, métricas de perguntas adicionais, tempo até confirmação, falhas de áudio e custo operacional sem expor texto/dados pessoais desnecessariamente.

**Aceite:** operador autorizado acompanha o ciclo completo sem acessar dados de outro escritório.

### EV-11 — Segurança, isolamento e resiliência (transversal)

- [ ] Aplicar `empresa_operadora_id`, `BelongsToOperadora`, `OperadoraContext` e validação de empresa do escritório quando aplicáveis.
- [ ] Resolver explicitamente o tenant também em jobs e webhooks; não depender da sessão web.
- [ ] Utilizar `OperadoraStorage` ou mecanismo equivalente já adotado para documentos.
- [ ] Proteger tokens, certificados, credenciais e dados pessoais.
- [ ] Minimizar dados enviados à IA, definir retenção e mascarar logs; proteger áudio/transcrição, imagens, PDFs e extração cadastral em armazenamento temporário com limites, limpeza, destino de processamento e acesso restrito.
- [ ] Garantir isolamento e segurança de contexto, aliases e memória; impedir que instruções livres ou dados de áudio, imagem/PDF alterem as regras do backend.
- [ ] Aplicar autorização no backend, limites de frequência e validação de payloads.
- [ ] Persistir deduplicação de mensagens e solicitações em banco, compatível com MySQL 5.7 enquanto vigente.
- [ ] Implementar tratamento de concorrência, timeout, retentativas limitadas e reconciliação.
- [ ] Prever falhas do WhatsApp, IA, serviço fiscal, PDF e e-mail.
- [ ] Testar isolamento entre operadoras, IDOR/BOLA, manipulação de mensagens e confirmação inválida.
- [ ] Definir desativação imediata por empresa e procedimento de rollback sem apagar notas autorizadas.

**Aceite:** testes de segurança e resiliência comprovados, sem exposição cruzada ou duplicidade conhecida.

### EV-12 — Homologação e piloto

- [ ] Executar migrations em ambiente de teste e verificar compatibilidade.
- [ ] Executar testes unitários, feature e integração, lint e build conforme regras do repositório.
- [ ] Testar configuração e painel no navegador.
- [ ] Validar WhatsApp com número de teste autorizado, texto, colagem de dados, mensagens em sequência, áudio, CNH/imagens, PDFs digitais/digitalizados e ambiguidade.
- [ ] Comprovar onboarding retomável, simulação não fiscal, validação de contexto e prontidão; teste negativo de ativação prematura.
- [ ] Emitir em ambiente fiscal de homologação quando disponível para o município/provedor.
- [ ] Validar PDF e e-mail com destinatários de teste.
- [ ] Validar rejeição fiscal, timeout, reenvio e recuperação após falha.
- [ ] Registrar evidências, comandos, resultados e limitações do ambiente.
- [ ] Preparar instruções de operação, atualização, monitoramento e rollback.
- [ ] Selecionar empresa piloto mediante autorização específica; não emitir nota real em produção sem aprovação.
- [ ] Registrar aceite do responsável e critérios para liberação.

**Aceite:** fluxo completo comprovado, com limitações explicitadas; publicação do código não é prova de funcionamento em produção.

## 5. Matriz mínima de cenários de teste

| ID | Cenário | Resultado esperado |
|---|---|---|
| CT-01 | Número não autorizado | Bloqueio sem exposição de dados |
| CT-02 | Empresa desabilitada | Nenhuma emissão |
| CT-03 | Número vinculado a duas empresas | Solicita escolha autorizada |
| CT-04 | CPF/CNPJ inválido | Solicita correção |
| CT-05 | CPF e valor em texto livre | Interpreta e valida |
| CT-06 | Valor ambíguo | Solicita esclarecimento |
| CT-07 | Tomador não cadastrado | Coleta os dados necessários |
| CT-08 | Tomador sem endereço obrigatório | Solicita complemento |
| CT-09 | Mais de um serviço | Seleção conforme configuração |
| CT-10 | Alterar valor após resumo | Nova confirmação obrigatória |
| CT-11 | Cancelar antes de emitir | Não emite |
| CT-12 | Confirmar após expiração | Bloqueia confirmação antiga |
| CT-13 | Confirmar duas vezes | Uma única solicitação fiscal |
| CT-14 | Webhook duplicado ou simultâneo | Processamento idempotente |
| CT-15 | Timeout após envio fiscal | Reconcilia antes de tentar novamente |
| CT-16 | Rejeição fiscal | Informa falha sem declarar emissão |
| CT-17 | Falha no PDF/e-mail | Mantém nota emitida e permite reenvio |
| CT-18 | Tomador sem e-mail | Entrega por WhatsApp sem bloquear por esse motivo |
| CT-19 | Tentativa de acesso entre escritórios | Bloqueio |
| CT-20 | IA indisponível/instrução maliciosa | Não emite indevidamente |
| CT-21 | Autorização revogada durante conversa | Bloqueio antes de emitir |
| CT-22 | Reinício do worker durante processamento | Recuperação sem duplicar |
| CT-23 | Privado autorizado / desconhecido | Roteador correto; não persistir conteúdo de desconhecido |
| CT-24 | Grupo documental / fromMe | Preservar fluxo documental; não causar solicitação indevida |
| CT-25 | Mensagens em lote e IDs duplicados | Deduplicação de cada mensagem |
| CT-26 | Responsável, acesso, empresa ou operadora desativados | Bloqueio no processamento |
| CT-27 | JID ambíguo / empresa não autorizada | Seleção segura e isolamento |
| CT-28 | Versão/hash do portal alterado | Nova conferência e confirmação |
| CT-29 | Queda após autorização remota | Reconciliação, sem reenviar |
| CT-30 | XML indisponível ou PDF de outro escritório | Entrega pendente ou bloqueio |
| CT-31 | Reenvio independente de canal | Não roda emissão |
| CT-32 | Job sem autenticação / exceção | Isolamento e restauração de contexto |
| CT-33 | Configuração desligada durante operação | Preservar notas e bloquear novas transmissões não iniciadas |
| CT-34 | ISS precisa revisão ou endereço obrigatório faltante | Impedir emissão |
| CT-35 | Credencial/grupo inválido e instrução maliciosa | Sem exposição ou emissão indevida |
| CT-36 | Nome de tomador único versus homônimo | Resolver único; esclarecer homônimo |
| CT-37 | CPF/CNPJ, nome, endereço e e-mail colados em uma linha | Extração e validação; perguntar apenas lacunas |
| CT-38 | Endereço colado diverge do cadastro | Confirmar atualização; nenhuma sobrescrita automática |
| CT-39 | Áudio válido com valor por extenso | Transcrever, validar, apresentar resumo |
| CT-40 | Áudio com documento/valor incerto, inaudível ou vários pedidos | Esclarecer trecho; não emitir |
| CT-41 | Áudio excede limite, formato inválido ou transcrição indisponível | Bloquear mídia, responder com alternativa de texto; sem cobrança/retry descontrolado |
| CT-42 | Áudio duplicado ou transcrição tardia e correção subsequente | Deduplicar, respeitar versão e ordem; não substituir correção confirmada |
| CT-43 | Contexto livre contradiz configuração fiscal/autorização | Prevalecem regras de sistema; bloquear instrução indevida |
| CT-44 | Contexto de outra empresa e acesso revogado | Nunca vazar ou aplicar perfil fora do escopo |
| CT-45 | Alias único versus alias conflitante/inativo | Usar serviço ativo permitido ou pedir seleção |
| CT-46 | Mudança de contexto que afeta nota após resumo | Invalidar confirmação anterior |
| CT-47 | Onboarding salvo parcialmente e retomado | Progresso preservado; pré-preencher dados válidos |
| CT-48 | Teste de conversa com configuração incompleta | Mostrar lacunas; zero transmissão fiscal |
| CT-49 | Tentativa de ativar com pendência impeditiva | Ativação bloqueada; responsável notificado quando habilitado |
| CT-50 | Sugestão de contexto/alias gerada a partir do acervo | Revisão explícita; não aplicar regra fiscal nova |
| CT-51 | Reenvio via linguagem natural com mais de uma nota possível | Esclarecer e entregar apenas nota identificada |
| CT-52 | Expiração/limpeza de mídia e transcrição | Retenção respeitada; auditoria mínima sem gravação excessiva |
| CT-53 | Nota histórica do mesmo tomador com valor diferente | Não reutilizar valor anterior sem solicitação/aceite |
| CT-54 | Mensagens fragmentadas e correção antes da confirmação | Acumular dados, preservar correção e exibir resumo atualizado |
| CT-55 | Limite de uso de áudio/IA por empresa e atendimento de outra | Aplicar limite no escopo, manter alternativa de texto e isolamento |
| CT-56 | Foto de CNH + legenda ou mensagem de valor | Extrair nome e CPF pertinente, validar e associar valor explícito; mostrar resumo |
| CT-57 | PDF digital e digitalizado com dados cadastrais | Extrair campos nativos/OCR, validar e solicitar somente lacunas |
| CT-58 | Imagem/PDF ilegível, documento inválido ou múltiplos titulares | Pedir trecho/identificação; não inventar campo nem emitir |
| CT-59 | CNH com registro de habilitação/RG/outros números | Não confundir com CPF; ignorar dados desnecessários/biométricos |
| CT-60 | Anexo com valores múltiplos ou comprovante de pagamento | Nenhuma conversão automática em valor da nota; esclarecer/confirmar |
| CT-61 | Arquivo suspeito, corrompido, protegido ou acima dos limites | Bloquear parsing não seguro e oferecer alternativa de texto |
| CT-62 | Instrução adversarial embutida em foto/PDF | Tratar como dados; nenhuma alteração de regras, destinatário ou emissão |
| CT-63 | Mídia repetida, legenda tardia e correção posterior | Deduplicar, preservar versão e ordem, nenhuma emissão duplicada |
| CT-64 | Remetente desconhecido ou tentativa de acesso cruzado a anexo | Não recuperar/processar mídia; nenhum vazamento |
| CT-65 | Limpeza e retenção de imagem/PDF com dados pessoais | Excluir mídia desnecessária; preservar auditoria mínima e controlar acesso |
| CT-66 | Cadastro extraído de foto/PDF diverge do existente | Pedir confirmação da correção; sem sobrescrita automática |

## 6. Arquitetura proposta

Preservar o monólito Laravel modular e os padrões existentes. Os nomes abaixo representam responsabilidades, não classes/tabelas confirmadas.

```text
Webhook/motor WhatsApp existente
  -> Autenticação e resolução de operadora/empresa
  -> Carregar configuração/contexto versionado da empresa e cadastros autorizados
  -> Orquestração da conversa e persistência do estado
  -> Entrada texto/colagem, transcrição de áudio ou extração de imagem/PDF em fila
  -> Interpretação estruturada e validações determinísticas
  -> Cadastro de tomadores / serviços existentes
  -> Resumo e confirmação versionada
  -> Processamento e reconciliação da emissão
  -> Central de NFS-e existente
  -> PDF / WhatsApp / e-mail
  -> Auditoria e painel
```

Não criar novas estruturas de emissão quando houver serviços reutilizáveis. Definir migrations e nomes de classes somente após EV-01. Manter segredos fora de mensagens, logs e documentos versionados.

## 7. Decisões a validar

| ID | Decisão | Proposta inicial |
|---|---|---|
| D-01 | Nome comercial | Emissor Virtual |
| D-02 | Canal de atendimento | Número central; identificação pelo remetente autorizado |
| D-03 | Números por empresa | Permitir múltiplos, sujeitos a validação |
| D-04 | Número compartilhado por empresas | Solicitar seleção explícita |
| D-05 | Expiração | Prazo configurável ou padrão seguro a definir |
| D-06 | Confirmação | Obrigatória no MVP |
| D-07 | Limites de emissão/valor | Definir por empresa/plano se necessário |
| D-08 | Cadastro automático de tomador | Permissão por empresa, dados validados |
| D-09 | Retenção e privacidade | Política a definir conforme necessidade operacional e LGPD |
| D-10 | Provedor/modelo IA e indisponibilidade | Reutilizar integração existente se adequada; validar custo e segurança |
| D-11 | Piloto | Definir empresa, município e cenário de teste |
| D-12 | Áudio/transcrição | Primeira versão comercial; texto primeiro no desenvolvimento; selecionar provedor após prova técnica, limites e retenção |
| D-13 | Contexto inteligente | Texto livre versionado + configuração estruturada e aliases aprovados; sem autoridade fiscal |
| D-14 | Onboarding | Configuração guiada, pré-preenchida, revisão e simulação sem emissão imprescindíveis |
| D-15 | Reenvio por conversa | Sugestão inicial, somente nota inequívoca e destinatário autorizado |
| D-16 | Memória/alias e atualização cadastral | Somente dados confirmados; sugestões do acervo revisáveis, não aprender regras automaticamente |
| D-17 | Atendimento humano | Encaminhamento de pendências técnicas ao responsável, sem prometer atendimento automático fora da política configurada |
| D-18 | Imagens/PDF | Primeira versão comercial após homologação; selecionar parser/OCR e política de retenção e tratamento de dados, sem armazenar documento de identidade completo por padrão |

## 8. Evolução futura (não incluída automaticamente no MVP)

- Tipos adicionais de anexos (planilhas e documentos complexos), emissão em lote por arquivo e extração avançada são evolução futura. Áudio, imagens e PDF cadastrais passam ao escopo da primeira versão comercial, após homologação.
- Consultas ampliadas de histórico de notas pelo WhatsApp; reenvio inequívoco é sugestão para primeira entrega.
- Emissão de notas recorrentes com regras e confirmação apropriadas.
- Emissão em lote e automações adicionais mediante planejamento específico.
- Cancelamento/substituição fiscal com controles próprios.
- Gestão de consumo, planos e indicadores comerciais.
- Ampliação do assistente para outras rotinas fiscais, sem comprometer segurança.

## 9. Registro de andamento

| Data | Etapa | Evento | Evidência | Próximo passo |
|---|---|---|---|---|
| 19/12/2026 | Planejamento | Estrutura inicial do documento | Versão 0.1, sem auditoria de código | EV-01 |
| 20/12/2026 | EV-01 | Inspeção estática por GitHub e consulta CI | 47fc54af; relatório de levantamento; 704 testes PHP aprovados na CI, timeout navegador; clone TLS bloqueado | Refinar EV-02/03, resolver checkout e baseline |
| 20/12/2026 | Planejamento v0.3 | Contexto inteligente, onboarding, entrada de áudio e colagem de dados | Requisitos da conversa; 55 cenários consolidados (CT-01 a CT-55), 12 etapas mantidas | Refinar configuração e prova técnica de transcrição |
| 20/12/2026 | Planejamento v0.4 | Imagem/CNH e PDF como dados de entrada | Requisito da conversa; análise estática específica do serviço documental; CT-56 a CT-66 adicionados | Refinar pipeline multimodal, segurança e configuração |

### Modelo de atualização por etapa

- **Etapa / estado:**
- **Responsável / data:**
- **Implementação realizada:**
- **Arquivos / commit:**
- **Testes executados / resultados:**
- **Evidências de homologação:**
- **Pendências / bloqueios:**
- **Próximo passo:**

## 10. Próxima ação

Concluir pendências de EV-01 (checkout e ambiente), validar o contrato de canal central e responsável fiscal e detalhar EV-02/03. O primeiro incremento será uma fundação desabilitada por padrão, sem transmissão fiscal, com autorização e testes de isolamento. O relatório complementar contém a evidência histórica de arquitetura e reaproveitamento; esta versão consolida CT-01 a CT-66, incluindo áudio, imagem/PDF, contexto, onboarding e confirmação. Sequência recomendada: configuração/contexto e autorização → conversa texto/colagem → transcrição e extração de documentos em paralelo lógico ao parser (sem autorização fiscal) → simulação → integração fiscal e entrega → piloto. Não bloquear desenvolvimento do núcleo por fornecedor de transcrição; não liberar áudio, imagens ou PDFs ao cliente sem homologação. Não alterar código até a aprovação da implementação.

Este documento não autoriza alterações de produção, commit ou push. A publicação no repositório depende de autorização explícita.
