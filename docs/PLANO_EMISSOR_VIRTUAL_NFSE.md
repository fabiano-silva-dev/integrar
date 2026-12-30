# Plano de desenvolvimento e acompanhamento — Emissor Virtual de NFS-e

**Produto:** IntegraExpert  
**Repositório:** `fabiano-silva-dev/integrar`  
**Branch principal:** `master`  
**Versão documental:** 0.16 | 24/12/2026  
**Situação:** núcleo, indicadores e revisão de segurança implementados na master (commits 803e7e6, 773f1ba, fbcce6b, 5b3e5a8, ed0404f, 90cb2ef, 001ba53 e o da liberação por escritório). Nada se configura pelo `.env`: em **Administração › Configurações da plataforma** o superadministrador libera cada escritório (desligado, somente rascunhos ou emissão real), define o limite diário de IA do escritório, cadastra as chaves de IA e gerencia o segredo e o endereço do webhook. Todo escritório começa desligado. Sem homologação com WhatsApp real nem com o portal. Decisões D-01 a D-22 fechadas em 21/12/2026 (seção 7). Roteiro de testes na seção 10. A evolução da conversa (intenções, contexto, consultas ampliadas, atendimento humano) está em [PLANO_EVOLUCAO_ATENDIMENTO_EMISSOR_VIRTUAL.md](PLANO_EVOLUCAO_ATENDIMENTO_EMISSOR_VIRTUAL.md), com decisões D-23 a D-28 pendentes.

## 1. Objetivo e escopo

Permitir que um solicitante autorizado emita NFS-e pelo WhatsApp com o mínimo de interação, em texto livre, áudio, dados cadastrais copiados e colados, fotos/imagens ou PDF contendo os dados do tomador. Identificar o tomador por documento ou nome/alias inequívoco no cadastro autorizado, valor e, quando necessário, serviço ou dados complementares. O contexto específico da empresa orienta interpretação e atendimento, sem assumir autoridade fiscal. O Emissor Virtual identifica a empresa prestadora, interpreta a mensagem, resolve os cadastros, apresenta um resumo, recebe a confirmação expressa, solicita emissão pela Central de NFS-e e devolve o PDF pelo WhatsApp, com envio ao e-mail do tomador quando disponível e habilitado.

A empresa cliente é o CNPJ prestador; a empresa operadora é o escritório/tenant. O número de atendimento do Emissor Virtual é um número dedicado por escritório (D-02), distinto do número do módulo Documentos e dos números dos solicitantes autorizados.

Papéis: o **escritório** (organização cliente da plataforma, por exemplo Dal Ongaro Contabilidade) é dono do número de atendimento e cadastra as empresas clientes, os números autorizados e os serviços. A **empresa cliente** do escritório (a emissora) é quem pede as notas: o sócio ou funcionário autorizado escreve ao número do escritório. O **tomador** é o cliente da empresa emissora; ele não conversa com o atendimento. A conexão do número, o nome que assina as mensagens e a visão de todas as empresas e números ficam em **Configurações › Emissor Virtual (WhatsApp)**; o que é de cada empresa fica na configuração da empresa cliente.

Nome comercial: **Emissor Virtual** (D-01).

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

A versão 0.5 mantém contexto por empresa, áudio, colagem de dados, imagens e PDFs e incorpora acesso individual, consumo IA, produtividade e modelos por segmento no escopo proposto. As decisões de implementação ainda são sujeitas a validação. O EV-01 está em análise avançada; os demais itens permanecem pendentes de implementação do Emissor Virtual. Recursos existentes comprovados no código não equivalem a etapas completas do módulo.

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
| EV-01 | Inventário técnico | Implementado (ambiente real de WhatsApp pendente) | — |
| EV-02 | Configuração, contexto e onboarding por empresa | Implementado, sem homologação: passo a passo com estado por evidência, sugestão de texto e apelidos por IA (ou pelo cadastro), cópia de preferências de outra empresa com prévia, prévia do entendimento e mensagem de teste ao número autorizado | EV-01 |
| EV-03 | Identificação e autorização | Implementado, sem homologação | EV-01, EV-02 |
| EV-04 | Gerenciamento de conversas | Implementado, sem homologação | EV-03 |
| EV-05 | Interpretação multimodal (texto, áudio, imagem e PDF) | Implementado; mídias só com chave de IA e opção da empresa, sem homologação | EV-04 |
| EV-06 | Cadastro e identificação de tomadores | Implementado, sem homologação | EV-04 |
| EV-07 | Serviços e regras fiscais | Implementado (reaproveita a tributação da Central), sem homologação | EV-02, EV-05 |
| EV-08 | Confirmação e emissão | Implementado; emissão real desligada (cria rascunho na Central) | EV-04 a EV-07 |
| EV-09 | Entrega da nota | Implementado, sem homologação (e-mail depende do MAIL_* do ambiente) | EV-08 |
| EV-10 | Painel e auditoria | Implementado, sem homologação: painel, detalhe, eventos, filtro por solicitante e indicadores (conversão, perguntas, tempos com mediana/p90, falhas de entrega, uso de IA); custo em reais e economia de trabalho dependem do piloto | EV-02 a EV-09 |
| EV-11 | Segurança transversal e resiliência | Implementado: revisão de segurança feita em 22/12/2026 e achados corrigidos com testes; comportamento da Evolution diante de 429 e número de workers a conferir na homologação | Iniciar junto com EV-01 |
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

Complementar o wizard com teste de conversa, visualização dos campos extraídos e prévia do contexto efetivo sem expor prompt interno ou segredos; alertar pendências ao responsável, sem transformar atendimento em suporte técnico. Modelos, acesso, consumo e indicadores seguem as regras detalhadas a seguir. Manter os componentes e padrões de navegação do projeto: formulários e detalhes abertos a partir de listagens preferencialmente em modal, página própria quando a complexidade justificar, nunca abaixo da listagem; preservar filtros, paginação, foco e responsividade.

### 3.4 Modelos de configuração por segmento (MVP)

A configuração inicial deve ser rápida, mas não genérica demais. Disponibilizar modelos opcionais, versionados e revisáveis, por exemplo:

| Segmento | Sugestões de linguagem e interação | O que o responsável deve validar |
|---|---|---|
| Clínica/consultório | "consulta", "sessão", pedir documento e valor; evitar descrever informações clínicas desnecessárias | Serviço cadastrado, requisitos fiscais, descrição permitida e privacidade |
| Agência/consultoria | "mensalidade", "consultoria", "projeto", complementos de descrição | Serviço ativo, descrição, competência e regras da empresa |
| Oficina/prestador de manutenção | "mão de obra", "revisão", "serviço"; distinguir serviço de venda de mercadoria | Somente serviços permitidos na NFS-e; não converter venda de produto em serviço |
| Serviços gerais | "emita nota para", "cliente", "valor"; exemplos simples | Mapeamento de aliases, contexto e comportamento diante de ambiguidades |

Modelos da plataforma são curados e publicados por perfil autorizado; modelos particulares pertencem à operadora que os criou. Permitir usar um modelo ou copiar a configuração não fiscal de outra empresa à qual o usuário tenha acesso na mesma operadora, com prévia das diferenças, revisão e validação dos IDs de serviços no destino. Copiar apenas campos expressamente permitidos (estilo de resposta, exemplos sem dados reais, aliases a remapear e preferências de interação). Nunca copiar números autorizados, usuários, credenciais, certificados, procurações, notas, tomadores, dados pessoais, limites comerciais ou parâmetros fiscais. Não ativar automaticamente o emissor nem propagar mudanças posteriores de versão para empresas configuradas. Salvar versão de origem, alterações locais e responsável pela adoção; exigir simulação e aceite antes da ativação. Sugestões do acervo da própria empresa podem complementar o modelo, mas não são regras aprendidas automaticamente.

### 3.5 Autorização individual por empresa e operação (MVP)

Reutilizar a política existente de acesso a empresas (`AcessoEmpresas`, `modo_acesso_empresas`: todas, exceto, somente; `usuario_empresa_acessos`; `versao_acesso_empresas`). A autorização efetiva é a interseção de operadora, empresa permitida, usuário ativo, permissões da operação e configuração do Emissor Virtual. Ser administrador não concede acesso a empresa excluída da sua política. Lista vazia no modo somente não concede acesso. A permissão de administrar acessos não equivale a emitir, visualizar ou gerenciar custos.

| Ação | Requisitos adicionais ao acesso à empresa |
|---|---|
| Configurar contexto, serviço, remetente e ativação | Permissão administrativa do módulo; responsabilidade e prontidão fiscal validadas |
| Solicitar/confirmar pelo WhatsApp | Número ativo e vinculado à empresa; autorização delegada explícita a usuário responsável ativo, da mesma operadora, com permissão fiscal adequada |
| Consultar/reemitir entrega, baixar PDF, exportar | Permissão correspondente; consulta e destinatários autorizados no momento da operação; reenvio não é nova emissão |
| Administrar orçamento IA e modelos | Permissões específicas, separadas das fiscais; publicar modelos da plataforma exige autorização própria |
| Consultar indicadores e auditoria | Escopo autorizado de empresas, inclusive contagens, agregações, filtros, exportações e URLs diretas |

O vínculo WhatsApp não é login web e não substitui a política do usuário interno responsável. Selecionar empresa apenas entre vínculos válidos e atuais. Não usar superadministrador global ou sessão implícita como identidade de execução. Persistir operadora, empresa, solicitante, responsável, versão de autorização e configuração fiscal. Resolver o contexto e revalidar autorização no recebimento, confirmação, despacho, início do job, antes da transmissão irreversível, em retentativas e na entrega/consulta. Se mudar o vínculo, a configuração relevante ou a política de acesso, reavaliar; se a autorização ou o resumo confirmado perder validade, bloquear emissão não iniciada e exigir novo aceite autorizado. A suspensão ou revogação impede novos envios e divulgação de dados. Se já houve tentativa de transmissão com situação indeterminada, conciliar internamente sob identidade técnica controlada, sem nova emissão automática e sem expor a nota ao solicitante revogado. Proteger também anexos temporários e links de download.

### 3.6 Economia e controle do consumo de IA (MVP)

- Preferir validação determinística, cadastro/cache isolado e regras cadastradas quando suficientes; invocar IA apenas quando agrega valor. Transcrever cada áudio autorizado uma vez e reutilizar seu resultado no mesmo contexto; extração de mídia e reprocessamento seguem deduplicação e retenção.
- Registrar eventos de uso por operadora, empresa, solicitação e tentativa real, com modalidade (texto, transcrição, imagem, PDF), modelo/provedor, unidades consumidas (tokens entrada/saída, duração, páginas ou unidade contratual), latência, status, moeda, tabela de preços/versionamento e origem do custo. Distinguir medição efetiva do provedor de estimativa; conversões de moeda devem informar taxa/data. Não gravar documentos, prompts integrais ou dados pessoais no registro financeiro.
- Usar identificador único da operação/tentativa e da cobrança do provedor quando disponível; não multiplicar consumo por evento repetido. Uma retentativa que realmente incorre em cobrança deve ser registrada separadamente. Não lançar custo de chamada não realizada como custo real.
- Configurar orçamento e limites por empresa (diário/mensal, frequência e modalidade), alertas de aproximação e, se habilitado, teto agregado por operadora. Antes de chamar serviço externo, reservar estimativa atomicamente nos escopos aplicáveis, inclusive jobs concorrentes e retries; liquidar a reserva com custo observado ou estimativa identificada, liberar saldo não usado e reconciliar com dados disponíveis do provedor. Falhas e custos desconhecidos ficam marcados, não convertidos silenciosamente em zero. Definir períodos e fuso horário consistentes; limites, percentuais de alerta e preços serão parametrizados no piloto, sem escolher valores arbitrários.
- Ao atingir limite ou indisponibilidade, não executar nova chamada onerosa; informar alternativa de texto estruturado ou fluxo manual da Central. Não bloquear consulta/reconciliação de emissão já iniciada nem entrega de nota autorizada por falta de orçamento IA; essas rotinas não dependem de interpretação inteligente. Controle de consumo não implementa cobrança comercial automática.

### 3.7 Indicadores de produtividade e qualidade (MVP)

Painel por operadora, empresa autorizada, período e modalidade. Deduplicar por ID de solicitação e chave fiscal; eventos de entrega, retries e simulações não geram novas emissões na métrica. Excluir testes, simulações e spam não elegível, reportando-os separadamente quando útil. Usar fuso da operadora, janela e coorte explícitas. Diferenciar solicitações em andamento, expiração/desistência, bloqueio de acesso/orçamento, rejeição fiscal, falha técnica, situação indeterminada e entrega pendente.

| Indicador | Definição mínima |
|---|---|
| Solicitações elegíveis | Pedidos de emissão únicos, válidos para atendimento, no período de início |
| Notas autorizadas | Notas fiscais únicas com autorização comprovada; informar data da autorização |
| Conversão | Solicitações da coorte com nota autorizada / solicitações elegíveis da mesma coorte; indicar pendentes e maturidade da coorte |
| Resolução sem perguntas adicionais | Solicitações da coorte que alcançam resumo válido sem perguntas de esclarecimento / solicitações que alcançaram resumo válido; confirmação obrigatória não é esclarecimento |
| Interações | Quantidade de perguntas de esclarecimento por solicitação, distribuição por modalidade/motivo |
| Tempo do fluxo | Mediana e p90 de recebimento até resumo, confirmação até autorização e autorização até entrega; medir apenas pares válidos de eventos e informar n |
| Consumo IA | Uso e custo por modalidade, empresa, provedor e período; separar estimado, observado e desconhecido |
| Custo unitário | Custo atribuível de IA de todas as tentativas da coorte, inclusive falhas, / solicitações elegíveis ou notas autorizadas da coorte; incluir valores não reconciliados como pendentes |
| Economia de trabalho | Estimativa = tempo humano ativo de referência para tarefas comparáveis menos tempo humano ativo observado com Emissor Virtual, incluindo tratamento de pendências; agregar apenas amostras comparáveis, com n, método e versão da referência |

Sem denominador ou baseline válido, apresentar "não disponível", não zero nem economia fictícia. A economia de trabalho não é diferença entre tempo manual e tempo de fila/espera do sistema. Medir referência manual com amostras cronometradas no piloto, segmentando complexidade quando necessário e registrando revisões; estimativa não equivale a benefício financeiro comprovado. Exportações, métricas e filtros devem aplicar as mesmas permissões da listagem; usuários restritos não recebem totais globais ocultos na interface ou via API. Manter informações pessoais fora dos agregados.

## 4. Checklist detalhado

### EV-01 — Levantamento da infraestrutura existente

- [x] Obter estado atual da master; registrar SHA e data (20/12/2026, 47fc54af31e16605ec0d8bc8964b998fe70f57f9).
- [x] Ler AGENTS.md, `.cursor/rules/` e documentação da Central NFS-e (21/12/2026, checkout local).
- [x] Identificar webhook, motor WhatsApp, instâncias, recepção de mídias, autenticação e identificadores de mensagens nos arquivos consultados.
- [ ] Confirmar contrato de envio de texto/PDF, recepção/baixamento de áudio, imagens e PDFs privados e instância Evolution em desenvolvimento (Evolution v2.3.7 no `docker-compose.yml`; envio real não testado). Canal por escritório separado da automação documental definido em D-02.
- [ ] Investigar integração de transcrição existente e escolher provedor/adaptador, formatos, limites e custo; busca dirigida anterior não confirmou implementação dedicada.
- [ ] Mapear reaproveitamento de AnalisadorDocumentoIaService (imagem/PDF) e parser cadastral; validar contrato específico para CNH e cadastro, privacidade, extração de texto/PDF escaneado e proteção de anexos.
- [x] Identificar serviços de preparação/emissão Portal, cadastros, consultas, tributação e DANFSe.
- [ ] Confirmar fluxo específico de entrega de nota por e-mail e capacidade real do transportador; revisar estado da API SEFIN.
- [x] Mapear jobs, filas configuradas e retentativas relevantes no código consultado.
- [ ] Verificar worker/scheduler efetivos no ambiente de homologação.
- [x] Identificar recursos comprovados nos arquivos consultados, adaptações necessárias e pontos não verificados (matriz no levantamento complementar).
- [x] Registrar proposta de incrementos, classes de referência, riscos e estratégia de homologação.
- [x] Completar checkout, inventário de regras/migrations e baseline antes da implementação (21/12/2026: master local, `docker compose exec app php artisan test`: 762 testes aprovados, 6.341 asserções).

- [ ] Mapear e reaproveitar a política individual de acesso existente; confirmar regressões de administradores restritos, autorização em jobs sem sessão e novos modelos do emissor.

**Aceite:** inventário com referências reais a classes, rotas, tabelas, testes e commit. Levantamento dirigido concluído; aceite integral pendente por falta de checkout e validação do ambiente. CI do SHA: 704 testes PHP aprovados, mas homologação Docker falhou em timeout de navegador. Não presumir disponibilidade de recursos apenas por existirem na documentação.

### EV-02 — Configuração por empresa

- [ ] Criar seção Emissor Virtual na configuração da empresa cliente, seguindo padrões de telas existentes.
- [ ] Ativação/desativação individual por empresa.
- [ ] Configurar o número de atendimento dedicado do escritório (D-02), em instância separada da conexão documental, e um ou mais números de solicitantes autorizados.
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

- [ ] Aplicar autorização individual por empresa também a administradores, com capacidades separadas de configuração, operação fiscal, auditoria, consumo e gestão de modelos.
- [ ] Implementar seleção/prévia de modelos versionados por segmento e cópia restrita na mesma operadora, com remapeamento de serviços, simulação e aceite local.
- [ ] Definir orçamento/limites/alertas IA por empresa e teto opcional da operadora, com permissões de alteração e auditoria.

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

- [ ] Vincular cada autorização de número e empresa a usuário responsável ativo da mesma operadora, validar acesso e permissões atuais e registrar versão; seleção de empresa filtra a autorização efetiva.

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

- [ ] Invalidar autorização/confirmação pendente quando revogada ou desatualizada de modo relevante, sem apagar histórico nem permitir repetição fiscal.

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

- [ ] Implementar medição por tentativa, deduplicação, reserva atômica de orçamento, conciliação e fallback econômico; distinguir custo real, estimado e desconhecido.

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

- [ ] Revalidar autorização individual do responsável e vínculo no job imediatamente antes da transmissão; conciliar situação já iniciada sem reenviar após revogação, usando identidade técnica controlada.

**Aceite:** uma confirmação válida produz no máximo uma emissão, inclusive sob concorrência e falhas de comunicação, mediante mecanismos de reconciliação disponíveis no provedor. Nenhum sucesso é comunicado antes da autorização fiscal comprovada.

### EV-09 — Entrega

- [ ] Obter DANFSe pelo serviço existente exclusivamente a partir de XML autorizado e nota emitida; XML indisponível mantém entrega pendente.
- [ ] Enviar PDF ao número autorizado, conforme configuração.
- [ ] Enviar ao e-mail do tomador quando válido, disponível e habilitado.
- [ ] Diferenciar nota emitida de entrega pendente ou falha de envio.
- [ ] Permitir reenvio do documento existente, sem nova emissão, pelo painel e, como sugestão de MVP, por pedido conversacional inequívoco de remetente autorizado.
- [ ] Registrar resultado de cada canal e proteger arquivos por operadora.
- [ ] Não enviar a outros destinatários por inferência da IA.

- [ ] Revalidar permissões antes de consulta, download e reenvio; orçamento IA não impede entrega já autorizada nem reconciliação fiscal.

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

- [ ] Implementar métricas com definições, coortes, denominadores, referência manual de produtividade e custos observados/estimados; filtros, agregados e exportações aplicam acesso individual.
- [ ] Separar painel de consumo e alertas por escopo autorizado, sem dados pessoais no registro de custos.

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

- [ ] Aplicar explicitamente política de empresa em tabelas, storage, consultas, PDFs, métricas e jobs do emissor; não confiar apenas no escopo dependente de Auth; impedir elevação de privilégio, IDOR e vazamento por agregações.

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

- [ ] Homologar CT-67 a CT-90, incluindo revogação concorrente, usuários restritos, medição de consumo, modelos de segmentação e indicadores; calibrar limites e baseline manual no piloto.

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
| CT-67 | Administrador com empresa excluída em exceto | Ocultar registros e totais; impedir configuração, emissão, download e exportação |
| CT-68 | Modo somente vazio / somente empresa A | Nenhum acesso no vazio; somente A nos demais casos, inclusive por URL direta |
| CT-69 | Usuário ativo com empresa permitida, sem permissão fiscal ou de configuração | Negar a ação sem elevar privilégios; capacidades independentes |
| CT-70 | Número autorizado ligado a responsável desativado ou de outra operadora | Bloquear atendimento fiscal sem expor dados |
| CT-71 | Número associado a múltiplas empresas, uma delas revogada | Oferecer apenas as efetivamente autorizadas |
| CT-72 | Revogação após resumo e antes de confirmação | Recusar confirmação anterior; revalidar e exigir novo aceite autorizado |
| CT-73 | Revogação entre confirmação e execução da fila | Job sem sessão bloqueia a transmissão não iniciada |
| CT-74 | Revogação durante resultado fiscal indeterminado | Conciliação interna controlada; sem replay ou entrega ao revogado |
| CT-75 | Alteração de versão de acesso sem perda efetiva de permissão | Reavaliar política; confirmação só permanece válida se escopo e resumo relevantes continuam válidos |
| CT-76 | Download, reenvio ou exportação após revogação | Negar acesso mesmo por link/ID conhecido; não gerar nova nota |
| CT-77 | Operador restrito tenta consultar agregados ou dados de outra empresa | Todas as consultas, contagens e exportações respeitam o mesmo escopo |
| CT-78 | Mensagem simples resolvida por cadastro/regra determinística | Nenhuma chamada IA desnecessária; nenhum custo artificial |
| CT-79 | Áudio duplicado, webhook repetido, reprocessamento | Reutilizar resultado no escopo; não duplicar consumo nem nota |
| CT-80 | Retry com cobrança real e evento de cobrança repetido | Registrar tentativas faturáveis distintas uma vez cada |
| CT-81 | Chamadas concorrentes próximas do limite | Reserva atômica impede ultrapassagem do orçamento estimado; reconciliar custo efetivo e sinalizar eventual excedente |
| CT-82 | Limite de empresa / teto opcional da operadora / alerta | Aplicar ambos escopos e janelas; não afetar empresa fora do limite aplicável |
| CT-83 | Orçamento esgotado e nota autorizada com entrega pendente | Bloquear nova IA, oferecer texto estruturado/manual e manter entrega/conciliação |
| CT-84 | Dados de custo ausentes ou em moeda diferente | Identificar estimativa/desconhecido; conversão com taxa/data e reconciliação rastreável |
| CT-85 | Aplicação de modelo de clínica/oficina | Prévia, aliases remapeados, ausência de regra fiscal predefinida e simulação antes de ativar |
| CT-86 | Cópia de configuração contendo dados proibidos ou empresa sem acesso | Bloquear cópia não autorizada; lista permitida exclui dados pessoais, usuários, credenciais e tributos |
| CT-87 | Atualização do modelo após adoção | Empresa mantém versão e ajustes locais até nova revisão expressa |
| CT-88 | Métricas com retries, simulações, notas pendentes e denominador zero | Deduplicar, separar coorte/estado, mostrar não disponível quando necessário |
| CT-89 | Estimativa de produtividade sem baseline ou com fila longa | Sem estimativa sem amostra; não usar espera como tempo humano ativo |
| CT-90 | Usuário com permissão parcial de empresas e orçamento/modelos | Gerir somente escopo permitido; impedir alterações por ID, agregados e exportações cruzadas |

## 6. Arquitetura proposta

Preservar o monólito Laravel modular e os padrões existentes. Os nomes abaixo representam responsabilidades, não classes/tabelas confirmadas.

```text
Webhook/motor WhatsApp existente
  -> Autenticação, vínculo WhatsApp/usuário e autorização individual por operadora/empresa
  -> Carregar configuração/contexto versionado, modelo adotado e cadastros autorizados
  -> Orquestração da conversa e persistência do estado
  -> Entrada texto/colagem; transcrição de áudio ou extração de imagem/PDF em fila
     (quando houver chamada IA: autorização + reserva, medição e conciliação de consumo)
  -> Interpretação estruturada e validações determinísticas
  -> Cadastro de tomadores / serviços existentes
  -> Resumo e confirmação versionada
  -> Revalidação de acesso e processamento/reconciliação da emissão
  -> Central de NFS-e existente
  -> PDF / WhatsApp / e-mail
  -> Auditoria, consumo e indicadores filtrados por autorização individual
```

Não criar novas estruturas de emissão quando houver serviços reutilizáveis. Definir migrations e nomes de classes somente após EV-01. Manter segredos fora de mensagens, logs e documentos versionados.

## 7. Decisões

Decisões D-01 a D-22 fechadas pelo responsável do produto em 21/12/2026. "Aprovada" indica que a proposta da v0.5 foi mantida; "Definida" indica escolha diferente ou detalhamento da proposta; "Adiada" indica prazo definido para decidir.

| ID | Decisão | Resolução | Situação |
|---|---|---|---|
| D-01 | Nome comercial | **Emissor Virtual** | Definida |
| D-02 | Canal de atendimento | **Um número de WhatsApp dedicado por escritório (operadora)**, separado da conexão do módulo Documentos. Empresa resolvida pelo remetente autorizado dentro do escritório. O modelo de canal deve prever escopo de plataforma para um número central futuro, sem implementá-lo no MVP | Definida (substitui "número central") |
| D-03 | Números por empresa | Múltiplos números autorizados por empresa | Aprovada |
| D-04 | Número compartilhado por empresas | Seleção explícita, somente entre empresas autorizadas | Aprovada |
| D-05 | Expiração | **Solicitação em coleta expira em 2 horas sem interação; resumo vale 10 minutos para confirmação**, depois exige novo resumo | Definida |
| D-06 | Confirmação | Obrigatória no MVP, sem opção de desativar | Aprovada |
| D-07 | Limites de emissão/valor | **Teto opcional por empresa** (vazio = sem teto). Pedido acima do teto não é emitido pelo WhatsApp e vira pendência para emissão pela Central | Definida |
| D-08 | Cadastro de tomador pela conversa | **Permitido somente se a empresa habilitar** (desligado por padrão); dados validados e exibidos no resumo antes de gravar | Definida |
| D-09 | Retenção e privacidade | **Áudio, imagem e PDF apagados 7 dias após o encerramento da solicitação; texto e transcrições mascarados retidos por 90 dias**; eventos de auditoria sem conteúdo mantidos enquanto a nota existir | Definida |
| D-10 | Provedor/modelo IA | **Claude como provedor preferencial** para texto livre, imagem e PDF; Gemini e Groq como alternativas, nessa ordem, em indisponibilidade ou esgotamento | Definida |
| D-11 | Piloto | Empresa, município e cenário definidos ao fim do I2, priorizando empresa com acesso ao Portal Nacional comprovado e poucos serviços | Adiada (fim do I2) |
| D-12 | Áudio/transcrição | Primeira versão comercial; texto primeiro no desenvolvimento. Como o Claude não transcreve áudio, a transcrição usa a primeira alternativa disponível de D-10 (Groq Whisper, depois Gemini), a confirmar na prova técnica | Definida |
| D-13 | Contexto inteligente | Texto livre versionado + configuração estruturada e aliases aprovados; sem autoridade fiscal | Aprovada |
| D-14 | Onboarding | Configuração guiada, pré-preenchida, retomável, com revisão e simulação sem emissão | Aprovada |
| D-15 | Reenvio por conversa | Incluído no MVP, somente nota inequívoca e destinatário autorizado | Aprovada |
| D-16 | Memória/alias e atualização cadastral | Somente dados confirmados; sugestões do acervo revisáveis, sem aprender regras automaticamente | Aprovada |
| D-17 | Atendimento humano | Pendências técnicas encaminhadas ao responsável interno, sem prometer atendimento automático fora da política configurada. Pedido explícito de falar com alguém: proposta D-23 no plano de evolução do atendimento | Aprovada |
| D-18 | Imagens/PDF | Primeira versão comercial após homologação; extração pelo provedor de D-10 (Claude preferencial); sem armazenar documento de identidade completo além da retenção de D-09 | Definida |
| D-19 | Acesso individual | Reutilizar os três modos existentes; capacidades do módulo separadas, número vinculado a responsável ativo e revalidação em cada ação, inclusive jobs | Aprovada |
| D-20 | Orçamento e consumo IA | **Custo de IA pago pela plataforma (chaves da IntegraExpert)**, não pelas credenciais do escritório. Medição, reserva e limites por empresa e por operadora; valores, unidades, moeda e alertas calibrados no piloto. Repasse/cobrança ao escritório continua fora do MVP | Definida |
| D-21 | Produtividade | Instrumentar eventos e medir baseline humano no piloto; metas somente com dados | Aprovada |
| D-22 | Modelos por segmento | Biblioteca versionada com 4 modelos iniciais (clínica/consultório, agência/consultoria, oficina/manutenção, serviços gerais), curados pela plataforma; sem parâmetros fiscais | Aprovada |

### 7.1 Consequências das decisões para a implementação

- **D-02:** a tabela `conexoes_whatsapp` tem unicidade por operadora e atende o módulo Documentos. O canal do Emissor Virtual precisa de registro próprio (proposta `emissor_virtual_canais`, com tipo de escopo `operadora` no MVP) e de uma instância Evolution separada por escritório. O onboarding (passo 2) inclui conectar esse número por QR. A topologia de número central (seção 4.2 do levantamento) fica como evolução.
- **D-10, D-12, D-18 e D-20:** hoje as chaves de IA ficam em `ConfiguracaoIaDocumento`, por operadora; só Gemini, Groq e LlamaCloud têm alternativa em `config('documentos.ia.*')`, e a chave do Claude existe apenas por operadora. O emissor precisa de uma configuração de credenciais da plataforma (Claude, Gemini e Groq), cifrada e fora do cadastro do escritório, e não deve usar as chaves que o escritório cadastrou para Documentos.
- **D-20:** como a plataforma paga, os limites deixam de proteger só o escritório e passam a proteger o custo da IntegraExpert. A obrigatoriedade de teto por operadora (hoje "opcional" na seção 3.6) e os valores iniciais ficam a validar no piloto.
- **D-05:** o resumo de 10 minutos precisa ser exibido ao cliente com o horário-limite; a expiração de 2 horas vale a partir da última interação.
- **D-07:** o teto entra no resumo e nas validações de EV-07; acima dele a solicitação vai para o estado de pendência, sem transmissão.
- **D-09:** a limpeza roda em job agendado, com teste de retenção (CT-52 e CT-65).

## 8. Evolução futura (não incluída automaticamente no MVP)

- Tipos adicionais de anexos (planilhas e documentos complexos), emissão em lote por arquivo e extração avançada são evolução futura. Áudio, imagens e PDF cadastrais passam ao escopo da primeira versão comercial, após homologação.
- Consultas ampliadas de histórico de notas pelo WhatsApp (ontem, semana, mês, período, totais, última nota): etapa 3 do plano de evolução do atendimento. Já implementados: notas de hoje, PDF pelo número ou pelo cliente e reenvio da última nota.
- Emissão de notas recorrentes com regras e confirmação apropriadas.
- Emissão em lote e automações adicionais mediante planejamento específico.
- Substituição fiscal com controles próprios. O solicitante pode pedir cancelamento pelo WhatsApp. Em **Configurar empresa cliente → Números autorizados**, o administrador ou gerente pode liberar cada número para cancelar as notas elegíveis emitidas pela API nacional. A liberação exige um responsável interno administrador ou gerente com acesso à empresa e o escritório em modo de emissão real. O funcionário confirma a nota e o motivo com o código enviado pelo Emissor, válido por dez minutos. Os demais pedidos vão para análise do escritório. Se a SEFIN não confirmar o envio, o escritório consulta o resultado no painel.
- Cobrança comercial de consumo, planos tarifários e indicadores comerciais avançados. Controle operacional de consumo IA e indicadores básicos de produtividade estão no MVP.
- Ampliação do assistente para outras rotinas fiscais, sem comprometer segurança.

## 9. Registro de andamento

| Data | Etapa | Evento | Evidência | Próximo passo |
|---|---|---|---|---|
| 19/12/2026 | Planejamento | Estrutura inicial do documento | Versão 0.1, sem auditoria de código | EV-01 |
| 20/12/2026 | EV-01 | Inspeção estática por GitHub e consulta CI | 47fc54af; relatório de levantamento; 704 testes PHP aprovados na CI, timeout navegador; clone TLS bloqueado | Refinar EV-02/03, resolver checkout e baseline |
| 20/12/2026 | Planejamento v0.3 | Contexto inteligente, onboarding, entrada de áudio e colagem de dados | Requisitos da conversa; 55 cenários consolidados (CT-01 a CT-55), 12 etapas mantidas | Refinar configuração e prova técnica de transcrição |
| 20/12/2026 | Planejamento v0.4 | Imagem/CNH e PDF como dados de entrada | Requisito da conversa; análise estática específica do serviço documental; CT-56 a CT-66 adicionados | Refinar pipeline multimodal, segurança e configuração |

| 20/12/2026 | Planejamento v0.5 | Acesso individual por empresa, controle de IA, produtividade e modelos por segmento | Código de acesso revisado na base bc0856d; CT-67 a CT-90 acrescentados, 90 cenários e 12 etapas | Refinar capacidades, vínculo do responsável, contratos de consumo e configuração; homologar no piloto |
| 21/12/2026 | Planejamento v0.6 | Decisões D-01 a D-22 fechadas: número por escritório, Claude preferencial, IA paga pela plataforma, expiração 2h/10min, teto opcional por empresa, tomador novo sob flag, retenção 7/90 dias; piloto adiado para o fim do I2 | Seção 7 e 7.1; conferência local na master 8cb1a1e (Evolution v2.3.7; chaves de IA por operadora em ConfiguracaoIaDocumento) | Concluir EV-01 localmente e refinar EV-02/03 com as decisões |
| 21/12/2026 | I1–I4 | Implementação do núcleo, desligada por padrão: configuração por empresa, remetentes, canal por escritório, webhook próprio, conversa com resumo e confirmação expressa, IA com limite diário, simulação, emissão em fila (rascunho na Central com a emissão real desligada), entrega do PDF por WhatsApp/e-mail, reenvio, painel e retenção | Commits 803e7e6, 773f1ba, fbcce6b, 5b3e5a8; suíte local 791 testes aprovados (6489 asserções); 29 testes do Emissor Virtual | Testes manuais (seção 10); definir a empresa piloto (D-11); homologar emissão real |
| 22/12/2026 | Chaves, EV-10, EV-11 | Chaves de IA e segredo do webhook saem do `.env` para as configurações da plataforma (troca, teste, revogação, novo segredo com tolerância ou invalidação imediata); indicadores no painel; revisão de segurança: SIM só vale após o resumo entregue e em ordem de chegada, confirmação apenas expressa, número de JID sem DDI presumido, token de webhook próprio por número e limite por número, reenvio bloqueado para número revogado, e-mail da IA ancorado no texto, lista de empresas fora do detalhe, permissões checadas a cada ação, busca pelos 4 últimos dígitos e CPF mascarado na conversa, mídia sem tamanho recusada, tomador alterado vira pendência | ed0404f, 90cb2ef e commit da revisão; suíte local 798 testes aprovados (6569 asserções); 37 testes do Emissor Virtual e da plataforma | Testes manuais (seção 10); piloto (D-11) |
| 23/12/2026 | Liberação por escritório | Módulo, emissão real, limite de IA do escritório e endereço do webhook saem do `.env` para a tela da plataforma, por escritório; nenhuma variável `EMISSOR_VIRTUAL_*` resta | Commit da liberação; 40 testes do Emissor Virtual e da plataforma | Testes manuais (seção 10); piloto (D-11) |
| 23/12/2026 | EV-02 assistido | Passo a passo com estados (não configurado, em configuração, pronto para simular, pendências, pronto para ativar, ativo, suspenso), sugestão por IA com dados minimizados (serviços e descrições sem números) e validação dos apelidos, cópia de preferências não fiscais com remapeamento de apelidos e registro da origem (tipo, empresa, versão, quem adotou), prévia do entendimento e mensagem de teste com limite de 1 por minuto | Commit do assistente; 13 testes da configuração | Testes manuais (seção 10); piloto (D-11) |
| 23/12/2026 | Papéis e tela do escritório | Número de atendimento, nome nas mensagens (tabela `emissor_virtual_escritorios`, padrão = nome do escritório), liberação e uso de IA, lista de empresas clientes com o passo a passo e números autorizados de todas as empresas (agrupados por celular, com revogação em todas) passam para Configurações › Emissor Virtual; o acompanhamento só mostra a situação do número; textos e instruções da IA deixam claro que quem pede é a empresa emissora e o tomador é o cliente dela; correção do erro 500 ao salvar com campo inválido | Commit da tela do escritório; 50 testes do módulo | Testes manuais (seção 10, item 11) |
| 23/12/2026 | Emissão pela API nacional e mensagens | Empresa com acesso pela API emite pelo lote da Central (mesmo caminho da emissão individual), acompanhado por job até a SEFIN responder (≈50 min; depois, incerta); possível duplicidade na competência vira pendência; Prontidão confere o acesso da API; `{mes}`/`{ano}` da descrição preenchidos pela competência; textos de saudação e abertura editáveis pelo escritório | Commit da emissão pela API; testes do módulo | Testes manuais (seção 10, itens 12 e 13) |
| 23/12/2026 | Mês de referência da descrição | `{mes}`/`{ano}` deixam de seguir a competência no Emissor Virtual: dia 20 ao fim = mês do pedido; 1 a 15 = mês anterior; 16 a 19 = pergunta ao solicitante (só quando a descrição tem as variáveis). Competência = data do pedido (decisão do usuário) | Commit do mês de referência; teste das faixas de dias | Testes manuais (seção 10, item 12) |
| 24/12/2026 | Consultas pelo WhatsApp | Lista das notas emitidas hoje e PDF pelo número da NFS-e ou pelo cliente (CPF/CNPJ ou nome; últimos 180 dias), restritos às empresas do número autorizado; PDF gerado em nome do responsável e enviado por job; saudação padrão anuncia as consultas | Commit das consultas; testes do módulo | Testes manuais (seção 10, item 14) |
| 24/12/2026 | Cancelamento pelo WhatsApp | O solicitante pede o cancelamento de nota emitida (número ou cliente, com motivo); pedido fica com o escritório (tabela `emissor_virtual_cancelamentos`), que cancela pela API nacional com o evento oficial, registra cancelamento feito no Emissor Nacional ou recusa; solicitante avisado do resultado; nada é cancelado sem aprovação | Commit do cancelamento; testes do módulo | Testes manuais (seção 10, item 15) |
| 24/12/2026 | Auditoria do atendimento | Motor de conversa auditado na base 12af103 contra o pedido de evolução do atendimento: 20 cenários executados pelo webhook (sem IA). Confirmados: escolha numérica do cliente altera o valor da nota ("2" vira R$ 2,00); agradecimento, ajuda, pedido de atendimento humano, situação, consultas por período e cancelamento ambíguo abrem um pedido de nota; escolha por ordinal ("a segunda") não é entendida; a intenção devolvida pela IA é ignorada. Correção após resumo, consulta durante pedido, SIM fora de contexto e instrução maliciosa se comportam bem | Documento `PLANO_EVOLUCAO_ATENDIMENTO_EMISSOR_VIRTUAL.md` v0.1; nenhum código alterado | Autorizar a etapa 0 (correção da escolha numérica) e decidir D-23 a D-28 |
| 24/12/2026 | Etapa 0 do atendimento | A escolha do cliente ou do serviço pelo número deixa de alterar o valor da nota; escolha por ordinal ("a segunda", "a última"), pelo nome ou por palavra exclusiva da opção, com correção na mesma mensagem; empresa escolhida pelo nome | `InterpretadorMensagem::escolhaOpcao()`, `ConversaEmissorVirtual::incorporar()`; 3 testes novos; suíte 850 aprovados | Testes manuais (seção 10, item 16); etapa 1 do plano de evolução |
| 24/12/2026 | Etapa 1 do atendimento | Intenção reconhecida antes de abrir pedido: agradecimento, ajuda, atendimento humano (orientação e evento, sem encaminhamento), situação do pedido, cancelamento ambíguo e consulta por período não abrem mais pedido; pedido só com termo de emissão, dado fiscal, serviço citado ou cliente cadastrado; lembrete do que falta quando há pedido em andamento | `InterpretadorMensagem::intencao()`/`pareceEmissao()`, `ConversaEmissorVirtual::responderConversa()`; 3 testes novos; suíte 853 aprovados | Testes manuais (seção 10, item 17); etapa 2 (decisão D-28) |
| 24/12/2026 | Etapa 2 do atendimento | Contexto da conversa (D-28 aprovada): nota citada por último resolve "aquela nota" e "o PDF dela" por 2 h; retomada com "vamos continuar"; lembrete do pedido depois de consultas; troca de empresa no meio do pedido mantendo os dados e anulando o resumo | Tabela `emissor_virtual_conversas` (migration nova), model `Conversa`, `ConversaEmissorVirtual`, limpeza; 2 testes novos; suíte 855 aprovados | Testes manuais (seção 10, item 18); etapa 3 (decisão D-27) |
| 24/12/2026 | Apresentação do atendimento | O campo "abertura" saiu da tela: repetia o cumprimento logo depois da saudação e não tinha função clara para outros escritórios. O escritório edita só a frase de apresentação (opcional); a resposta a "oi" acrescenta sempre as instruções de uso; o pedido que chega sem cumprimento recebe a apresentação antes da primeira resposta, só quando o número não conversou nas últimas 2 horas | `EscritorioEmissorVirtual::apresentacao()`/`saudacao()`, `EmissorVirtualEscritorio`, conversa; coluna `mensagem_abertura` deixa de ser usada e é limpa ao salvar; suíte 855 aprovados | Remover a coluna numa limpeza futura |
| 24/12/2026 | Etapa 3 do atendimento | Consultas pelo WhatsApp (D-27 aprovada: até 12 meses): ontem, semana, mês, mês pelo nome, últimos N dias, dia e intervalo; total ("quanto faturei"), com canceladas fora; última nota, geral ou do cliente, com PDF | `InterpretadorMensagem::consultaNotas()`, `ConsultaNotasEmissorVirtual::periodo()`/`ultima()`, `ConversaEmissorVirtual::consultarNotas()`; 1 teste novo; suíte 856 aprovados | Testes manuais (seção 10, item 19); etapa 4 (decisão D-23) |
| 24/12/2026 | Etapa 4 do atendimento | Atendimento humano (D-23 aprovada): pedido registrado no painel, e-mail ao responsável, pausa de até 4 h das respostas automáticas do número (prorrogada quando o escritório responde pelo WhatsApp) e devolução pelo painel ou automática no fim do prazo | Migration nova (colunas `humano_*` em `emissor_virtual_conversas`), `AtendimentoHumanoEmissorVirtual`, e-mail `AtendimentoHumanoEmissorVirtual`, painel, receptor; 1 teste novo; suíte 857 aprovados | Testes manuais (seção 10, item 20); etapa 5 |
| 24/12/2026 | Mensagens de atendimento humano e não entendida | Textos editáveis pelo escritório, já preenchidos, para "quero falar com alguém" e para mensagem fora do assunto, com o telefone de contato (`{telefone}`); o sistema acrescenta o prazo da pausa e a lista do que o atendimento faz | Migration nova (colunas em `emissor_virtual_escritorios`), `EscritorioEmissorVirtual::texto()`, tela do escritório; 1 teste novo | Testes manuais (seção 10, item 13); redesenho da etapa 6 a propor |

### Modelo de atualização por etapa

- **Etapa / estado:**
- **Responsável / data:**
- **Implementação realizada:**
- **Arquivos / commit:**
- **Testes executados / resultados:**
- **Evidências de homologação:**
- **Pendências / bloqueios:**
- **Próximo passo:**

## 10. Próxima ação — roteiro de testes

Testes manuais no ambiente de desenvolvimento, sem emissão real:

1. Como superadministrador, em **Administração › Configurações da plataforma**: em **Escritórios**, abrir **Alterar** no escritório e escolher **Somente rascunhos na Central**; em **Leitura por IA**, cadastrar ao menos a chave do Claude (D-20; áudio exige Groq ou Gemini) e usar **Testar**. O segredo do webhook é criado sozinho na primeira conexão; o endereço de recebimento usa o deste servidor e só precisa ser alterado se a Evolution o alcançar por outro caminho. Manter o worker das filas `documentos,default`.
2. Em **Configurações › Emissor Virtual (WhatsApp)** (tela do escritório), conectar o número de atendimento pelo QR Code e, se quiser, definir o nome que assina as mensagens (a Evolution precisa alcançar o endereço de recebimento exibido nas configurações da plataforma, padrão `APP_URL/webhooks/emissor-virtual`).
3. Na mesma tela, em **Empresas clientes no Emissor Virtual**, escolher a empresa e clicar em **Configurar**: aplicar um modelo, escolher serviços, responsável e entrega; salvar.
4. Usar a **Simulação** até aparecer o resumo (isso registra a simulação da versão atual da configuração); cadastrar o número do solicitante; **Ativar**.
5. Do celular cadastrado, enviar por exemplo `CPF 529.982.247-25, 350` (com um tomador existente) e responder `SIM`: deve surgir um rascunho na Central e a solicitação como "Rascunho na Central" no painel.
6. Conferir: número não cadastrado não recebe resposta; `cancelar`; correção de valor após o resumo; resumo vencido (10 min); valor acima do teto vira pendência no painel; empresa sem permissão de cadastro com CPF novo vira pendência.
7. Emissão real (mudar o escritório para **Emissão real no portal** na mesma tela) somente após validar 1 a 6, com apenas a empresa piloto ativa no Emissor Virtual e o acesso ao portal pronto: a nota é salva e emitida, o PDF chega pelo WhatsApp, e `reenvia a última nota` repete só o PDF.

8. Conferir a segurança: responder `ok` ao resumo pede o `SIM`; um `SIM` enviado antes de o resumo chegar não confirma; depois de revogar o número no cadastro, `reenvia a última nota` e o botão de reenvio do painel não enviam o PDF; em **Configurações da plataforma**, **Gerar novo segredo** continua recebendo mensagens e **Revogar** uma chave de IA faz a leitura por IA parar.
9. Em **Emissor Virtual**, usar **Ver indicadores** e conferir os números com a lista (mesmos filtros de empresa, período e solicitante).
10. Na configuração da empresa: acompanhar o **Passo a passo** (o estado muda conforme as evidências); usar **Sugerir texto e apelidos** (com chave de IA) ou **Sugerir apelidos pelo cadastro** e conferir que nada é salvo até **Salvar configuração**; em **Copiar de outra empresa**, conferir a prévia (só preferências de linguagem e atendimento, apelidos ligados aos serviços desta empresa) e que teto, responsável, serviços e números não vêm junto; em **Números autorizados**, usar **Enviar teste** e conferir a mensagem no celular.
11. Na tela do escritório: conferir a liberação e o uso de IA do dia (só leitura), a lista de empresas com a situação e o próximo passo, e em **Números autorizados de todas as empresas** buscar um celular autorizado em duas empresas e usar **Revogar em todas**. No acompanhamento (**NFS-e › Emissor Virtual**) deve aparecer só a situação do número, sem QR Code.
12. Empresa que emite pela **API nacional** (acesso com canal API), escritório em **Emissão real**: confirmar um pedido; a nota segue o mesmo lote da emissão individual da Central, o solicitante recebe "Nota emitida" e o PDF quando a SEFIN autoriza, ou o aviso de falha/incerteza sem nova tentativa; uma nota igual já existente na competência vira pendência para o escritório. Conferir também o mês de `{mes}/{ano}` na descrição: pedido do dia 20 ao fim do mês usa o próprio mês, do dia 1 ao 15 o mês anterior, e do 16 ao 19 o atendimento pergunta (responder `1`, `2` ou o nome do mês); a competência continua sendo a data do pedido; serviço sem as variáveis não pergunta.
13. Em **Mensagens do atendimento** (tela do escritório): informar o telefone de contato e conferir, nas prévias, a apresentação (com as instruções de uso embaixo), o texto do pedido para falar com uma pessoa (com o prazo da pausa) e o da mensagem não entendida (com a lista do que o atendimento faz). No WhatsApp: `oi` traz a apresentação; um pedido logo depois não repete o cumprimento; `qual a previsão do tempo?` recebe a mensagem não entendida com o telefone; `quero falar com alguém` recebe o texto configurado.
14. Consultas pelo WhatsApp (sem abrir pedido nem emitir): enviar `notas de hoje` (lista número, cliente e valor das notas emitidas hoje pelas empresas do número, com o total); `PDF 123` (PDF pelo número da NFS-e); `PDF da Maria` ou `PDF CPF …` (uma nota recente do cliente: envia; várias: lista para escolher pelo número). Conferir que notas de outra empresa nunca aparecem e que um pedido em andamento continua depois da consulta.
15. Cancelamento pelo WhatsApp: enviar `cancelar nota 123` (o atendimento pergunta o motivo; `não` desiste) ou `cancelar nota 123 porque …`; no painel do Emissor Virtual aparece **Pedidos de cancelamento**. Em **Analisar**: nota emitida pela API → escolher o motivo oficial, conferir a justificativa e **Cancelar a NFS-e** (evento na SEFIN; rejeição mantém o pedido aberto; resultado incerto → **Consultar na SEFIN**); nota do Emissor Web → cancelar no Emissor Nacional e **Já cancelei no Emissor Nacional**; ou **Recusar pedido** com resposta opcional. O solicitante recebe o resultado no WhatsApp; só administradores e gerentes decidem.

16. Escolha entre opções (etapa 0 do plano de evolução do atendimento): com duas clientes de nome Maria e o pedido `350 para a Maria`, responder `2`, `a segunda`, `a Oliveira` ou `a segunda, o valor é 380`; o resumo deve trazer a cliente escolhida e o valor certo (R$ 350,00 ou R$ 380,00), nunca R$ 2,00. Com número compartilhado por duas empresas, responder com o nome da empresa.
17. Conversa que não é pedido de nota (etapa 1 do plano de evolução do atendimento): enviar `obrigado`, `como funciona?`, `quero falar com alguém do escritório`, `previsão do tempo`, `notas de ontem` e `quero cancelar aquela nota`; nenhuma pode abrir pedido no painel. Com um pedido em andamento, as mesmas mensagens respondem e lembram o que falta, sem mudar o pedido; depois do SIM, `a nota saiu?` informa a situação.
18. Contexto da conversa (etapa 2): pedir `PDF 16` e depois `manda o PDF dela` (vem a nota 16); `quero cancelar aquela nota` aponta a nota 16 e não cancela nada. Com um pedido aberto, `notas de hoje` lembra o que falta e `vamos continuar` repete a pergunta pendente. Com número ligado a duas empresas, depois do resumo, `é pela outra empresa` volta à escolha da empresa mantendo valor e cliente; o SIM antigo não vale.
19. Consultas (etapa 3): `notas de ontem`, `notas da semana`, `quanto faturei este mês?`, `notas de novembro`, `notas de 01/12 a 15/12`, `qual foi a última nota?` seguido de `PDF`, e `me manda a última nota da Maria`. Conferir que só aparecem notas das empresas do número, que canceladas vêm marcadas e fora do total e que `notas de` um mês de mais de 12 meses atrás orienta procurar o escritório.
20. Atendimento humano (etapa 4): enviar `quero falar com alguém`; conferir a resposta, o e-mail do responsável e o pedido em **Pediram atendimento** no painel. Mensagens seguintes não recebem resposta automática; responder pelo WhatsApp do escritório prorroga a pausa. Usar **Devolver ao automático** e conferir que `oi` volta a ser respondido.

Pendências: tabela de preços de IA e tempo de referência manual (custo e economia de trabalho, no piloto), homologação de áudio/imagem/PDF e piloto (EV-12, D-11). Salvar rascunho parcial sem serviços e responsável segue fora do MVP: o progresso é retomado pelo estado calculado.

Este documento não autoriza alterações de produção. Commit e push seguem a autorização explícita dada na conversa.
