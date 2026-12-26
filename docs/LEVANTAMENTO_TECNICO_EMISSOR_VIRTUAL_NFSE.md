# Emissor Virtual de NFS-e | EV-01: levantamento técnico

**Data:** 20/12/2026 · **Revisão:** 1.5 (24/12/2026: estado real dos contratos, seção 15, conferida na base `7cb3175`)  
**Repositório:** fabiano-silva-dev/integrar · **Branch:** master  
**Base auditada:** [47fc54af31e16605ec0d8bc8964b998fe70f57f9](https://github.com/fabiano-silva-dev/integrar/commit/47fc54af31e16605ec0d8bc8964b998fe70f57f9)  
**Base complementar de acesso:** [bc0856d228c3023613d1c88f824413037a2881cb](https://github.com/fabiano-silva-dev/integrar/commit/bc0856d228c3023613d1c88f824413037a2881cb)  
**Status:** levantamento estático substancial concluído; inventário integral e ambiente pendentes. Não equivale a homologação.

## 1. Resumo executivo

O Emissor Virtual deve ser uma camada de atendimento da Central de Emissão de NFS-e. O projeto já disponibiliza infraestrutura Evolution/WhatsApp, cadastros de tomadores e serviços, preparação fiscal versionada, emissão pelo Portal Nacional, processamento assíncrono de lotes, enriquecimento do acervo e geração de DANFSe por XML autorizado. Essas capacidades existem no código consultado; sua disponibilidade e operação na produção não foram verificadas.

As principais lacunas identificadas são o atendimento privado de texto, o envio de mensagens e arquivos pelo adaptador consultado, a autorização delegada ao remetente, a orquestração persistente da conversa e a entrega com controle independente por canal. A arquitetura atual do WhatsApp pressupõe uma conexão por operadora; um número central compartilhado entre escritórios demanda desenho explícito de roteamento, não apenas uma flag no cadastro da empresa.

A emissão normal examinada usa o Portal Nacional, com rascunho confirmado no portal e hash de resumo antes de emitir. Existe também uma implementação de DPS via SEFIN em ambiente restrito; ela não deve ser transformada em emissão de produção simplesmente removendo travas. A evolução da API deve ser integrada por contrato quando homologada.

Recomendação: começar com configuração e autorização desabilitadas por padrão, recepção privada somente para remetente autorizado, simulação completa com transportes falsos e, depois, integração à emissão e entrega. Não começar pela IA nem por um motor fiscal separado.

## 2. Método e limitações

- Escopo-base do projeto e plano original v0.1 foram usados como requisitos, não como prova de código.
- Identificado o SHA atual da master pelo conector GitHub. Arquivos consultados por conteúdo, fixados nesse SHA. Referências nas próximas seções são caminhos relativos a esse commit.
- Tentativa de clone Git HTTPS falhou por validação da cadeia TLS; não foi desabilitada. O conector GitHub permitiu inspeção estática dirigida. Não houve checkout completo, execução local, acesso a credenciais, configuração real do servidor ou envio de mensagem/nota.
- AGENTS.md na raiz e docs/PLANO_EMISSOR_VIRTUAL_NFSE.md retornaram 404 no SHA consultado. Isso não comprova ausência de instruções em subdiretórios. Foram consultadas as regras .cursor/rules/integrar.mdc, multi-tenant.mdc, qualidade-mudancas.mdc, ambiente-dev-producao.mdc, escopo-repositorio.mdc, frontend-vite-livewire.mdc, ux-fluxos-guiados.mdc, assets-build-vite.mdc e deploy-producao.mdc. Inventário exaustivo de regras permanece pendente.
- A busca de código retornou resultados incompletos/erros para alguns termos. Ausência de resultado não prova ausência no repositório; escopo de cada lacuna indicado abaixo.
- CI existente consultada separadamente (seção 10). Nenhum teste novo executado por esta análise.

## 3. Matriz de reaproveitamento

Classificação: **C** = capacidade confirmada estaticamente; **A** = exige adaptação; **N** = capacidade requerida não encontrada nos arquivos auditados; **V** = ainda requer investigação/validação.

| Componente | Estado | Evidência e destino |
|---|---|---|
| Conexão Evolution/QR/status | C | app/Services/Documentos/EvolutionAdaptador.php; EvolutionConexaoService.php; app/Models/Documentos/ConexaoWhatsapp.php |
| Recepção autenticada | C/A | routes/web.php, app/Http/Controllers/Webhooks/WebhookEvolutionController.php; validar instância e endurecer segregação do novo canal |
| Ingestão de privados de texto | A | WebhookEvolutionService::receber/processar e ReceberMidiaWhatsappService::avaliarMensagem rejeitam privados; novo despacho seletivo |
| Texto e PDF de saída | N/V | EvolutionAdaptador.php inspecionado não oferece método específico de envio; requisicao() é infraestrutura HTTP; validar contrato do provedor instalado |
| Vínculo central remetente → empresa | A/N | conexoes_whatsapp pertence à operadora (uma por operadora na migration original); registros de autorização dedicados |
| Contexto/estado da conversa | N/V | não identificado no fluxo de Documentos; projetar persistência própria |
| Credenciais e interpretação IA | C/A | CredenciaisIaDocumentoService e CadastroInteligenteService; extração de intenção fiscal ainda requer contrato |
| Cadastros | C/A | Models Nfse/Tomador e Servico; PreparacaoNfse; consultas e acervo; acesso de job necessita adaptação segura |
| Tributação e ISS retido | C | PerfisTributariosNfse, RetencaoAcervoNfse e PreparacaoNfse; reutilizar vigência e revisão |
| Rascunho e emissão Portal | C/A | PreparacaoNfse::salvarRascunho; NotaPortalNfse::executar; ValidacaoPortalNfse |
| Emissão API/DPS produção | V | EmissaoRestrita e FilaEmissaoRestrita comprovam base restrita; plano API SEFIN não comprova produção |
| Processamento em fila | C/A | EmitirNotaLoteJob; EmissaoLoteNfse; config/queue.php; criar fluxo individual apropriado |
| DANFSe autorizado | C/A | DanfseNotaNfse::gerar; DocumentosAutorizadosNfse; reaproveitar XML autorizado e permissões |
| E-mail com nota | V/N | config/mail.php tem infraestrutura Laravel; fluxo transacional específico de envio ao tomador não confirmado |
| Auditoria e painel | C/A | CentralEmissao, Histórico/diagnóstico NFS-e, FilaProcessamento e painel de onboarding; nova correlação conversacional |
| Homologação | V | testes existentes e CI; novo fluxo de ponta a ponta não existe como evidência |

## 4. WhatsApp: diagnóstico e proposta

### 4.1 Código identificado
- routes/web.php:232, POST /webhooks/evolution.
- WebhookEvolutionController::apikeyValida verifica chave configurada com hash_equals; sem chave aceita fora de production e recusa em production. Aceita também chave por query string. Para o novo canal fiscal, exigir autenticação em qualquer ambiente integrado, segredo via header e verificação de instância/canal; não registrar segredo ou colocar em URL. Manter comportamento legado isolado até decisão específica.
- WebhookEvolutionService::receber resolve nome_instancia sem global scope. MESSAGES_UPSERT é descartado antes de persistir se ReceberMidiaWhatsappService::payloadRelevante for falso. ::processar encaminha mensagens ao mesmo serviço de mídias.
- ReceberMidiaWhatsappService::avaliarMensagem exige remoteJid + id, grupo @g.us, mídia, grupo cadastrado/monitorado e empresas vinculadas. Não processa texto particular. A regressão deve ser evitada: tests/Feature/DocumentosWebhookTest.php testa que conversa particular/grupo não monitorado não enfileira e que texto particular não é registrado em debug.
- EvolutionAdaptador configura QR, conexão, MESSAGES_UPSERT, baixa mídia e lista chats/grupos. Há requisicao() genérica; não foram encontrados métodos dedicados de sendText/sendMedia no arquivo. Não pressupor endpoints da versão instalada. telefoneDeJid extrai dígitos antes de @, insuficiente como única prova de identidade (ex.: JIDs não telefônicos).
- Migration 2026_08_25_151000_create_documentos_whatsapp_drive_tables.php cria conexoes_whatsapp com índice único por empresa_operadora_id e por nome_instancia, eventos_webhook_whatsapp com payload JSON e chave_idempotencia única. ConexaoWhatsapp cifra credenciais. A chave de evento atual considera primeiro ID do lote e header eventid; não garante deduplicação por mensagem em todos os formatos. Job ProcessarWebhookEvolutionJob tem 5 tentativas, fila documentos, timeout 120 s; desabilita scope e restaura no finally. Não reutilizar política de retentativa em emissão fiscal.

### 4.2 Topologia de número único (proposta)

Manter o número único do Emissor Virtual separado da conexão documental de cada escritório. Um canal de plataforma, administrado e autenticado internamente, recebe mensagens privadas; o vínculo de remetente autorizado resolve especificamente operadora + empresa. Alternativamente, canal dedicado por operadora pode ser usado no piloto se aprovado, sem fingir que isso já atende o número único de produção. A decisão deve verificar configuração/versão Evolution, política de compartilhamento e como a instância será isolada de Documentos.

Chave de identidade do remetente: instância/canal confiável + identificador canônico do provedor. Se houver múltiplas empresas autorizadas, oferecer seleção explícita somente dessas empresas. Bloquear IDs ambíguos sem associação verificável; não confiar em nome de contato, CNPJ digitado, conteúdo da mensagem ou número extraído de JID não confirmado. Autorizações devem ser revogáveis e auditadas com responsável cadastrado. Ignorar grupos, broadcasts/status e mensagens do próprio bot nesse canal. Preservar tratamento legado dos grupos monitorados.

## 5. Central fiscal: contrato a reaproveitar

### 5.1 Cadastros, acervo e retenção

- app/Models/Nfse/RegistroNfse.php::scopeDaEmpresa filtra explicitamente empresa_operadora_id e empresa_id. Tomador possui documento/nome/email/endereço/ativo; Servico possui código, descrição, tributação nacional/municipal, NBS, valor padrão e ativo.
- PreparacaoNfse::salvarTomador delega a gravarTomador; valida CPF/CNPJ, nome, unicidade por empresa, e-mail e campos de endereço. Campos de endereço no cadastro podem ser nulos; isso não garante que sejam dispensáveis na emissão. Tomador::enderecoIncompleto e EmissaoLoteNfse::camposEnderecoFaltantes são evidência de controles adicionais. Reusar validação real conforme canal, prestador e operação; se exigido, solicitar complemento, sem inventar endereço.
- ConsultaDocumentoNfse::consultar valida documento; consulta CNPJ em fontes existentes e CNC, com cache por documento. Rever autorização, escopo/privacidade do cache e identidade dos dados antes de reutilizar para conversas, especialmente CPF. CompletarEnderecoTomadorNfse dispõe de busca no acervo/XML. Preferir cadastro da empresa antes de consulta externa.
- CargaInicialNfse, OnboardingAutomacaoNfse, EnriquecimentoAcervoNfse, CadastrosAcervoNfse e AcompanhamentoOnboardingNfse são recursos reais. Enriquecem o histórico e cadastros; acervo incompleto não é impeditivo universal, mas configuração fiscal indefinida impede emissão.
- PreparacaoNfse::salvarRascunho usa PerfisTributariosNfse para perfil vigente e RetencaoAcervoNfse::resolver. Ao resultado revisar, levanta pendência. Nenhuma IA pode escolher retenção, código, alíquota ou regime para suprir configuração desconhecida.

### 5.2 Emissão individual e controle de versão

- app/Livewire/Nfse/CentralEmissao.php::persistirNota / ::emitirNota são interfaces, não chamar componente Livewire no webhook.
- PreparacaoNfse::salvarRascunho exige intenção UUID, tomador_id, servico_id, competencia Y-m-d, descricao, valor positivo em decimal de até duas casas e, quando indicado, tributacao. Usa bloqueio transacional, valida empresa ativa e habilitado_preparo, versão e unicidade da intenção dentro da empresa. Gera snapshot fiscal de prestador/tomador/serviço/perfis e associa usuário.
- NotaPortalNfse::executar (linhas 76–313) exige permissão, valida serviço, cadastro, perfil, versão e acesso; usa locks. Etapa salvar no portal precede emitir; emissão depende de portal.estado=salva, mesma versão, idr e hash. Mudança de cadastros, perfil, tributação ou acesso exige conferência nova. Se houver tentativa de emissão sem confirmação, marca incerta; autorização exige chave e status emitida. Não segurar transação de banco enquanto chama portal.
- ValidacaoPortalNfse::pendenciasPreparacao analisa configuração local, canal portal, teste confirmado e hash; canal API não está disponível nesse fluxo. AcessoEmissaoNfse reconhece certificado/senha próprio/representante; confirmação de acesso real continua necessária.
- EmissaoLoteNfse::processarNota demonstra execução em background com usuário responsável, guarda/restaura autenticação e sessão e verifica empresa/tenant e token; chama salvar e emitir. É referência de segurança e recuperação, não obrigação de criar lote fictício para cada WhatsApp.
- EmissaoRestrita / FilaEmissaoRestrita e TransmitirDpsRestritaJob têm flags e separação de homologação, idempotência e reconciliação de teste. O documento docs/PLANO_EMISSAO_NFSE_API_SEFIN.md é planejamento de produção. Não remover flags nem reenviar automaticamente por outro canal. Revisar o estado da API antes de EV-08 e usar apenas canal comprovadamente habilitado.

### 5.3 Autorização fora da sessão

PreparacaoNfse::empresa e ::podeEmitir dependem de auth; OperadoraContext::id retorna null sem usuário e trait BelongsToOperadora não aplica filtro quando id é nulo. Logo, chamar serviços de emissão diretamente num job anônimo falha ou cria risco de consulta sem escopo. O autorizador do Emissor Virtual deverá:
1. Resolver vínculo explícito, ativo, a partir do remetente verificado e canal.
2. Validar operadora e prestador ativos, vínculo serviço/tomador dentro da empresa, acesso fiscal e usuário responsável com permissões atuais.
3. Usar identidade de execução vinculada e auditável, sem conceder acesso de super_admin ao remetente; preferir contrato de serviço com contexto explícito. Se usar compatibilidade com guard/sessão conforme lote existente, fazê-lo somente em escopo controlado e restaurar ambos no finally inclusive em exceção.
4. Revalidar revogação, versão/expiração e autorização antes de qualquer transmissão; não passar uma confirmação antiga a outra empresa.
5. Identificar ator humano autorizado (remetente mascarado), responsável interno, origem WhatsApp, tenant, empresa e correlação. O nome do responsável interno não representa autoria humana do pedido.

## 6. Fluxo de conversação e contratos propostos (implementados com ajustes: ver seção 15)

| Estado | Gatilho / requisito | Próximo |
|---|---|---|
| coletando | remetente autorizado e empresa identificada | esclarecer dados, resolver tomador e serviço |
| selecionando_empresa | mais de um vínculo válido | coletando após seleção explícita |
| aguardando_confirmacao | dados e pendências locais resolvidos; resumo com versão, código curto/token vinculado | confirmado, alteração com nova versão, cancelado, expirado |
| confirmado | confirmação inequívoca e válida, vínculo vigente; gravar token/snapshot em transação | preparar_rascunho |
| preparando_portal | intenção UUID estável e rascunho fiscal associado; salvar no portal | pronto_para_emitir, pendente/rejeitado |
| pronto_para_emitir | resumo fiscal do portal corresponde estritamente ao confirmado; se mudou, pedir novo aceite | emitindo |
| emitindo | claim atômico, autorização e versões revalidadas | emitido, rejeitado ou incerto |
| incerto | timeout/queda/ausência de prova | somente consulta e revisão, nunca novo POST automático |
| emitido | status fiscal e chave persistidos | gerar documento e enviar em jobs separados |
| cancelado / expirado | ação anterior à transmissão ou fim de validade | encerrar sem emitir |

Regras: resumo inclui prestador, tomador (documento mascarado), serviço, descrição, competência/data, valor e dados relevantes. Não pedir confirmação antes do contexto válido; mudanças fiscais no portal exigem novo resumo e confirmação, mesmo se valor não mudou. Associe mensagem de confirmação a versão/ID de solicitação; código em texto ou botão do provedor são opções, não aprovar apenas por mensagem ambígua de IA. Estado da entrega não altera a emissão. Uma solicitação ativa por contexto, com controle transacional e sequência; confirmação não pode ser reutilizada em outra solicitação.

### Dados persistentes sugeridos

Nomes abaixo são propostas de tabelas, não convenção definitiva. Confirmar schema/migrations e padrões antes de gerar código.

| Entidade candidata | Dados/índices essenciais |
|---|---|
| emissor_virtual_canais | identificação única da instância, tipo de escopo, estado, referência segura da conexão; segredo fora do payload |
| emissor_virtual_configuracoes | operadora, empresa, canal, ativo=false, serviço padrão, descrição, flags de entrega/cadastro, responsável e revisão; único por empresa dentro do tenant |
| emissor_virtual_remetentes | operadora, empresa, canal, identidade canônica, estado, responsável e vigência; único por canal+identidade+empresa |
| emissor_virtual_solicitacoes | UUID/intenção, tenant/empresa/canal/remetente, versão, estado, expiração, dados normalizados e resumo, nota_id único quando preenchido, confirmação e tentativas; índice para pendências |
| emissor_virtual_mensagens | ID idempotente por canal+identidade+ID do provedor, direção, status, referência de solicitação; sem armazenar texto privado desnecessário |
| emissor_virtual_entregas | solicitação, nota, canal, destinatário protegido, referência de envio, tentativas, status/erro, idempotência por documento+canal+destinatário |
| emissor_virtual_eventos | correlação, autor/origem, transição e horário, erro sanitizado; retenção definida |

Serviços permitidos podem ser vínculo com nfse_servicos (sem copiar cadastro fiscal). Para uma solicitação em andamento, locks/índice compatíveis com MySQL 5.7 (sem depender de índice parcial ou recurso PostgreSQL). Transação persiste estado e tarefa/outbox; despacho após commit, reconciliação de pendente que não foi despachado. Restrição única de mensagem não substitui chave da intenção fiscal. Proteger dados sensíveis e limitar retenção.

## 7. IA e comunicação

CadastroInteligenteService::interpretar utiliza CredenciaisIaDocumentoService com Claude, Gemini e Groq, JSON e validação. Reaproveitar credenciais e padrão de sugestão; não reutilizar o prompt cadastral para emitir. Primeiro parser determinístico de CPF/CNPJ e valor local em centavos/string decimal. IA somente fallback para linguagem livre e complemento. Contrato estruturado: intenção proposta, documento, valor_decimal, serviço_referência, descrição_complementar, ambiguidades. Não aceitar instruções arbitrárias do texto, código fiscal, chamadas de ferramentas, credenciais, empresa/usuário sugerido pelo modelo ou aceite de emissão interpretado pela IA. Em baixa confiança, perguntar; se indisponível, fluxo estruturado ou pendência. Minimizar PII enviada; nenhum PDF fiscal/credencial/log de conversa integral ao modelo.

Envio texto/PDF: validar recursos e limites reais da Evolution, usar chave idempotente de entrega, não publicar arquivo por URL pública. DanfseNotaNfse::gerar(Empresa, Nota, usuarioId) exige nota emitida, chave válida e XML autorizado por DocumentosAutorizadosNfse; se XML indisponível não gera PDF alternativo. Controller DANFSe tem sessão/login, portanto job usa serviço, não link público. Envio de e-mail usa e-mail válido cadastrado no tomador e configuração MAIL efetivamente funcional. config/mail.php usa log como padrão; log de teste não prova entrega. Separar nota emitida, PDF pendente, WhatsApp pendente/enviado/falhou e e-mail pendente/enviado/falhou/não aplicável. Não confiar em destinatário inventado pela IA. Reenvio da mesma nota, sem tocar no motor fiscal.

## 8. Plano de entregas incrementais

| Incremento | Etapas | Entrega verificável | Condição de saída |
|---|---|---|---|
| I0 | EV-01 | Inventário, SHA, regras e limitações | completar checkout, regras e baseline; validar topologia e autorização |
| I1 | EV-02, EV-03, EV-11 | Configuração/ACL; roteador privado em modo dry-run | desabilitado por padrão, teste web de isolamento e não regressão Documentos; nenhum envio fiscal |
| I2 | EV-04, EV-05, EV-06, EV-07 | Estado, parser, tomador/serviço e resumo | duplicidade de mensagens, ambiguidades, alterações, expiração, dados fiscais ausentes; transportes falsos |
| I3 | EV-08, EV-11 | adaptador fiscal + execução autorizada em fila | integração com simulador; salvar antes de emitir; concorrência e incerteza sem reenvio |
| I4 | EV-09, EV-10 | geração/entrega e painel operacional | enviar PDF autorizado de teste, e-mail de teste, auditoria e reenvio independente |
| I5 | EV-12 | homologação completa e piloto | CI + navegador, ambiente fiscal de teste compatível, autorização específica de ativação |

Interface: a seção Emissor Virtual pertence à Central, com configuração em empresa emissora e painel de solicitações do escritório. Utilizar Livewire/Blade/Tailwind, componentes, listagens, filtros e botões ie-list-action existentes; não criar novo design system. Indicadores calculados a partir dos registros, sem números fictícios. Ações de reenvio e revisão por permissões, não botão de nova emissão para incerta.

Proposta de monitoramento: volume por estado, latência fila, confirmação→autorização, autorização→entrega, deduplicações, rejeições, incertas e fila envelhecida; alertas operacionais para resultado fiscal incerto e credencial revogada. Números-alvo e retenção a definir após piloto. Filas fiscais separadas da recepção; config/queue.php usa database com retry_after padrão 960 s, EmitirNotaLoteJob tries=1 e timeout ajustado. Verificar queues realmente consumidas por systemd antes do deploy; nenhum job fiscal será habilitado se worker ausente. Mantenha rollback que desativa novas solicitações e preserva notas/pedidos incertos para consulta.

## 9. Riscos e decisões

| ID | Risco / decisão | Tratamento antes da implementação |
|---|---|---|
| R1 | Número central versus conexão única por escritório | Validar topologia da Evolution e registrar dono do canal; sem fallback entre tenants |
| R2 | WhatsApp não possui usuário web autenticado | Selecionar responsável interno autorizado por empresa; validar revogação a cada emissão |
| R3 | Mensagem privada descartada hoje | Roteamento seletivo antes do filtro de mídia, preservando testes atuais |
| R4 | Resultado fiscal incerto | Preservar UUID, nota e protocolo; investigar consulta/reconciliação Portal; bloquear nova transmissão |
| R5 | API SEFIN restrita versus produção | Não habilitar transporte de teste para produção; validar capacidade conforme evolução da Central |
| R6 | Endereço obrigatório/situação tributária | Reutilizar regras existentes; encaminhar pendências ao usuário/operador |
| R7 | Dados privados no payload, logs, IA | Minimização, acesso, retenção, mascaramento e auditoria; não copiar payload integral de privados desconhecidos |
| R8 | Envio real de WhatsApp/e-mail ainda não provado | Simuladores, sandbox e teste com destinatários autorizados; registrar aceites por canal |
| R9 | Timeout do navegador na master | Reproduzir e classificar causa; não assumir que é defeito do Emissor Virtual |
| R10 | Onboarding e cadastros alterados após confirmação | versionar snapshot e cobrar nova confirmação se dados relevantes mudarem |

Decisões sugeridas, ainda não aprovadas: número único central como alvo; múltiplos remetentes por empresa; responsável interno configurável; prazo de confirmação e limites por empresa; competência no dia da prestação informada/confirmada (não presumir regra fiscal); entrega por e-mail habilitada por empresa e destinatário existente; piloto com uma empresa, acesso comprovado e mensagens/nota de teste. Confirmação expressa, isolamento e ausência de duplicidade são requisitos do escopo, não opções.

## 10. Evidência de testes existentes e baseline

CI [run 50525325984](https://github.com/fabiano-silva-dev/integrar/actions/runs/50525325984), associada ao SHA auditado: conclusão geral failure. Jobs runner, php, frontend e scripts success. Job nfse-docker (155899574723) failure no passo de homologação Docker com MySQL 5.7/Chromium. Log: **704 testes PHP aprovados, 5.814 assertions**; houve timeout de locator.click de 15.000 ms no navegador posteriormente. Causa raiz não investigada nesta etapa; não afirmar suíte de homologação aprovada.

Testes existentes a preservar e ampliar:
- tests/Feature/DocumentosWebhookTest.php: autenticação, instâncias, filtragem de privados, grupos, mídia duplicada e logs.
- tests/Feature/NfseNotaAvulsaPortalTenantTest.php: emissão individual/portal, perfis e erros.
- tests/Feature/NfseOnboardingAutomacaoTenantTest.php: automação e acervo.
- tests/Feature/NfseDocumentosAutorizadosTenantTest.php e tests/Unit/DanfseNotaNfseTest.php: documentos autorizados, XML indisponível e isolamento.
- tests/Feature/NfseEmissaoRestritaTenantTest.php: timeout, reconciliação e restrição de ambiente.

Acrescentar aos CT-01 a CT-22 do plano:
- CT-23: mensagem particular de remetente autorizado segue exclusivamente novo roteador; privada não autorizada não persiste conteúdo.
- CT-24: grupos monitorados continuam recebendo arquivos; texto privado e fromMe não criam solicitação documental ou fiscal indevida.
- CT-25: lote de mensagens, eventid variado e webhook simultâneo não duplicam cada mensagem.
- CT-26: usuário interno desativado/trocado, tenant ou empresa desativado, acesso fiscal alterado bloqueiam processamento.
- CT-27: JID ambíguo, número compartilhado entre empresas e tentativa de selecionar empresa de outro tenant não permitem emissão.
- CT-28: versão/hash do portal muda após confirmação; bloquear e pedir reconfirmação.
- CT-29: queda após autorização remota e antes de persistir status; reconciliar, não reenviar.
- CT-30: XML indisponível mantém nota emitida e entrega pendente; PDF de outra empresa é bloqueado.
- CT-31: reenvio de WhatsApp/e-mail independente não roda emissão; entrega incerta exige política própria.
- CT-32: worker sem auth não consulta tenant global por acidente; guard/sessão/scope restaurados após exceção.
- CT-33: configuração desligada ou revogada encerra novo processamento, mas preserva registros emitidos/incertos.
- CT-34: tributação/ISS precisa revisão ou endereço obrigatório faltante impede emissão.
- CT-35: credencial/grupo inválido, prompt malicioso, logs e payloads não expõem dados de outro escritório.

Testes futuros no checkout limpo: docker compose exec app php artisan test; suites específicas com --filter=NomeDaClasse (classes Tenant quando dependem de MySQL); docker compose exec app npm run build após assets novos. Validar migrations, navegador, sandbox do WhatsApp, e-mail e ambiente fiscal de teste. Registrar comandos, contagens, evidências e resultados. Nenhum teste local foi executado, código modificado, commit/push ou operação fiscal realizada.

## 11. Checklist EV-01 e próximo passo

- [x] Identificar SHA atual da master na consulta.
- [x] Consultar escopo-base e regras principais identificadas.
- [x] Mapear recepção Evolution, conexão, filtros, autenticação e job.
- [x] Mapear preparação fiscal, cadastros, retenção, portal, fila, PDF e configuração de mail.
- [x] Registrar lacunas, riscos, testes existentes, CI e arquitetura incremental.
- [ ] Checkout completo com TLS confiável e inventário exaustivo de regras, migrations e testes.
- [ ] Confirmar configuração/versão Evolution, instância de plataforma e métodos de envio em ambiente de desenvolvimento.
- [ ] Reproduzir falha do navegador; registrar baseline local e limitações.
- [ ] Validar desenho de autorização e topologia central com equipe.
- [ ] Refinar EV-02/03 em nomes definitivos de migrations, models, telas e testes após validação dos itens acima.

**Recomendação executiva:** iniciar refinamento EV-02/03 com feature flag desabilitada, autorização explícita por empresa e testes negativos, antes de conectar o webhook à emissão. A publicação da documentação e a alteração de código dependem da autorização específica do usuário. Não realizar deploy ou emissão real nesta fase.


## 12. Adendo de escopo v0.3 (20/12/2026)

O usuário explicitou contexto livre cadastrado por empresa, dados copiados e colados (inclusive endereço), entrada por áudio e redução da interação. Este adendo complementa o levantamento estático anterior; não altera a classificação de código confirmado no SHA original.

- **Contexto:** acrescentar configuração versionada de nome de atendimento, orientações livres, defaults estruturados, serviços/aliases permitidos e preferências. Configuração fiscal e autorização continuam nos serviços de domínio; conteúdo livre é dado não confiável. A sugestão de memória operacional deve ser baseada em cadastro/associações confirmadas, não em aprendizado autônomo de regras. Diferenciar contexto da empresa, memória estruturada e estado temporário.
- **Áudio privado:** as buscas dirigidas no GitHub por transcrever, transcricao, whisper, audioMessage e transcrição não encontraram implementação específica de transcrição (apenas ocorrência textual de transcrição em XSD). Busca não é prova de inexistência. A recepção de mídia da Evolution foi confirmada no levantamento anterior, mas orientada a grupos; revisar payload particular, formatos, validação de assinatura/origem, recuperação de mídia, storage e contrato de transcrição em ambiente de teste. Nenhum provedor foi escolhido ou homologado.
- **Pipeline áudio:** roteador dedicado autoriza e deduplica antes de baixar; job temporário protegido e limitado, transcreve e associa à mensagem/versão da solicitação; transforma em entrada textual para o mesmo parser. Não confundir áudio transcrito com autorização; confirmação determinística vinculada ao resumo. Se transcrição falhar, solicitar texto ou trecho faltante. Garantir ordenação e não reaplicar transcrição tardia sobre correção.
- **Texto e identificação:** reaproveitar padrão de CadastroInteligenteService, ConsultaDocumentoNfse, consulta CEP e enriquecimento de acervo; adaptar ao contrato de intenção e validações da Central. Nome/alias só pode selecionar tomador no escopo em caso inequívoco. Não preencher informação fiscal ausente nem sobrescrever cadastro divergente sem revisão.
- **Onboarding:** aproveitar prontidão do acesso, cadastro de serviços/tomadores e indicadores de acervo. Propor configuração assistida em sete passos (empresa/acesso; remetentes; serviços; contexto; entrega/mídia; simulação; ativação), retomável e sem emissão real. Exibir progresso/pendências por evidência, responsáveis e sugestões do acervo revisáveis. Configuração de áudio/entrega deve ter flags independentes da prontidão fiscal.
- **Estrutura candidata:** ampliar emissor_virtual_configuracoes com contexto versionado, defaults/políticas de mídia; associações de aliases ao serviço/tomador no escopo, se necessárias; tipo de entrada, estado da transcrição e origem dos campos em mensagens/solicitações. Controles de tamanho, duração, frequência, custo e retenção a dimensionar; nunca registrar áudio integral de remetente desconhecido.
- **Roadmap revisado:** I1 incorpora wizard de configuração e contexto; I2 inclui parser textual/colagem, simulação e módulo de áudio incremental antes da primeira liberação comercial; I3 permanece bloqueado para emissão real até autorização/validação de canal e ambiente; I4 entrega e monitoramento, inclusive reenvio inequívoco proposto; I5 valida experiência e ativação piloto. Fotos, OCR e anexos documentais ficam para evolução. Não alterar código nesta etapa.
- **Testes:** o plano v0.3 consolida CT-01 a CT-55 (inclui CT-23 a CT-35 desta inspeção e novos CT-36 a CT-55 para contexto, áudio, colagem, aliases, onboarding, retenção e experiência). Nenhum cenário novo executado; não confundir planejamento com homologação.

Fonte de requisitos e critérios atualizados: PLANO_EMISSOR_VIRTUAL_NFSE.md v0.3. A inspeção anterior continua sendo referência para reaproveitamento; novas capacidades são propostas ou dependem de validação.


## 13. Adendo de escopo v0.4: imagens e PDF (20/12/2026)

O usuário incluiu foto/CNH, imagens e PDF com dados do tomador, acompanhados de ordem de emissão e valor em texto/áudio/legenda. Fotos/imagens e PDFs cadastrais deixam de ser evolução futura e passam à primeira versão comercial após homologação. O requisito posterior prevalece sobre a sugestão de roadmap v0.3.

Verificação dirigida no SHA 47fc54af:
- app/Services/Documentos/EvolutionAdaptador.php::baixarMidia (linha 354), ::metadadosMidiaDaMensagem (429) e ::mensagemTemMidia (473) demonstram infraestrutura de recuperação de base64, MIME, arquivo e legenda. O filtro da automação de Documentos continua restrito a grupos cadastrados; não comprova ingestão privada de anexos. Roteador fiscal deve aceitar somente remetentes autorizados e tipos homologados antes de baixar.
- app/Services/Documentos/AnalisadorDocumentoIaService.php::analisar (linha 21) identifica imagem/PDF, aceita texto extraído e integra Claude/Gemini e fluxos Groq para análise de documentos; o prompt atual é específico da classificação documental. A estrutura tem potencial de reaproveitamento, mas não comprova OCR cadastral de CNH, validação de dados de identidade ou processamento nesse contexto.
- Preparar contrato de extração cadastral próprio (campos estritamente necessários + origem/confiança/ambiguidades) e reutilizar CadastroInteligenteService, validações CPF/CNPJ e cadastro Central. PDF digital: extração textual; escaneado/foto: OCR ou multimodal, conforme prova técnica. Identificar CNH/RG e distinguir número de registro de CPF; nunca extrair dados biométricos. Proteger PDFs contra parsing não seguro e limites de páginas/tamanho, proteger anexos e resultados em armazenamento temporário isolado, não reter identificação integral por padrão, não enviar documentos completos a provedor externo sem análise de necessidade/política.
- Legenda, mensagem de texto ou áudio de valor deve ser vinculada à solicitação; números do documento não equivalem a valor da NFS-e. Se o anexo trouxer vários titulares ou cadastro divergente, solicitar esclarecimento. Nenhuma mídia é confirmação fiscal.
- Revisar configuração, onboarding e simulação com flags por mídia; reunir métricas de extração, falhas, custo e limpeza. Não reaproveitar pipeline de grupos com arquivamento permanente para imagens de identidade.
- Planos de entrega I1/I2 incluem configuração de mídias e extração documental; I5 valida OCR, PDF digital/digitalizado, foto ilegível, conflito cadastral e privacidade antes de habilitar. Plano v0.4 consolida CT-01 a CT-66. Nenhuma integração externa, mensagem ou emissão real foi testada nesta etapa.

Fonte histórica deste adendo: PLANO_EMISSOR_VIRTUAL_NFSE.md v0.4. A versão 0.5 acrescenta os requisitos da seção 14.

## 14. Adendo v0.5: acesso individual, consumo, produtividade e modelos por segmento (20/12/2026)

### 14.1 Evidências de reaproveitamento e lacunas de acesso

Revisão dirigida da master no SHA `bc0856d228c3023613d1c88f824413037a2881cb` (Adiciona acesso individual às empresas e protege operações por usuário). O código consultado adiciona uma camada de autorização por empresa dentro da operadora. Não foi executado neste levantamento.

| Arquivo / evidência | Aplicação no Emissor Virtual |
|---|---|
| `database/migrations/2026_12_20_212000_add_acesso_empresas_to_users.php` | Modos todas, exceto, somente; tabela `usuario_empresa_acessos`, campos `modo_acesso_empresas`, `gerencia_acesso_empresas`, `versao_acesso_empresas`. Reutilizar em vez de criar política paralela de acesso web. |
| `app/Services/AcessoEmpresas.php` | `idsPermitidos(User)`, `acesso(User, int)`, autorização e alteração de política com versão; validar usuário/tenant explícitos em jobs. Mudança de política é motivo de revalidação, não justificativa para ampliar autorização. |
| `app/Models/User.php` | Métodos `modoAcessoEmpresas`, `temAcessoIntegralEmpresas`, `podeGerenciarAcessosEmpresas`; administração de vínculos não é permissão fiscal. |
| `app/Models/Concerns/RestringeAcessoEmpresa.php` | Escopo `acesso_empresa` e guardas de gravação/exclusão aplicáveis aos modelos conhecidos. Sem usuário autenticado restrito o escopo pode não filtrar; novas tabelas, joins, agregações, Query Builder, downloads e workers exigem proteção explícita. |
| `app/Rules/EmpresaDoEscritorio.php`, `app/Services/Nfse/PreparacaoNfse.php` e `app/Services/Nfse/AcessoEmissaoNfse.php` | A regra de empresa e a autorização fiscal existentes devem ser reaproveitadas; revisar contrato sem sessão conforme seção 5.3. |
| `tests/Feature/TenantAcessoEmpresasTest.php` | Testes existentes para administrador restrito, acesso somente/sem empresas, alteração de política, painel fiscal e revogação de download; base para novas regressões, não prova de cobertura do emissor nem de execução neste levantamento. |

As duas camadas são complementares: isolamento por operadora e acesso individual por empresa. O serviço de autorização proposto deve resolver o vínculo WhatsApp/empresa/usuário responsável, verificar usuário ativo, operadora, empresa, política atual, permissão específica do módulo/ação e estado de ativação. A seleção de empresa por remetente consulta apenas vínculos efetivamente autorizados; desconhecidos não recebem dados nem disparam processamento de mídia/IA. Vínculo por telefone não concede papel de usuário web. Não usar uma identidade global com acesso irrestrito para emissão.

Registrar, nas solicitações e confirmações, IDs de operadora, empresa, vínculo, usuário e versão de acesso/configuração, hash fiscal e correlação. Revalidar autorização no ingresso, confirmação, despacho e worker imediatamente antes da transmissão, retentativas, reenvio e download. Em alteração relevante, invalidar confirmação pendente e solicitar novo aceite; em caso de perda de autorização, cancelar/bloquear emissão não iniciada. Para transmissão já tentada com situação desconhecida, preservar o estado e permitir conciliação interna auditada com identidade técnica de escopo mínimo, sem repetir a emissão nem divulgar ao revogado. A operação externa não é atômica com a revogação; tratar essa janela como estado indeterminado. Isolar o guard/contexto sempre que necessário e restaurá-lo no finally.

Revisar explicitamente proteção de todos os modelos/rotas do emissor, inclusive contexto, modelos privados, dados de arquivo, consulta por ID, exportação e totais. Uma listagem filtrada não garante proteção de APIs, endpoints de documento ou painel agregado. Para super_admin de plataforma, manter o mecanismo de seleção de operadora nas rotinas que exigem tenant; não delegar ao WhatsApp o papel global. Criar capacidades do Emissor Virtual alinhadas ao mecanismo de permissões do sistema após inventário, sem presumir nomes de permissões já existentes.

### 14.2 Contratos candidatos de controle de consumo IA (a implementar)

| Componente lógico (nome sugerido, não código existente) | Responsabilidade |
|---|---|
| Medidor de uso e orçamento IA | Registrar solicitação/tentativa/provedor/modelo/modalidade/unidades, moeda, fonte e versão de preço; custo observado ou estimado explicitamente, estado e latência. Sem payload pessoal. |
| Reserva de orçamento | Reserva transacional única por tentativa antes de chamadas externas; validar limites configurados da empresa e, opcionalmente, operadora; proteger corridas entre workers com bloqueios transacionais em ordem estável; liberar/liquidar reservas com estados rastreáveis. |
| Adaptadores de IA | Contrato estruturado de resultado, unidades e identificadores do provedor; distinguir falha anterior à chamada, chamada faturável, retry, custo desconhecido e confirmação de cobrança. Priorizar parser determinístico e cache isolado. |
| Conciliação de consumo | Deduplicar eventos do provedor quando disponíveis; reconciliar lançamentos e reservas com dados de cobrança; preservar diferença entre custo estimado, observado e desconhecido; sinalizar divergências/excedentes para correção. |
| Configuração/alertas | Limites por período e modalidade, orçamento diário/mensal por empresa, teto opcional por operadora, alertas e permissões de alteração; auditar mudanças. Valores iniciais a definir em piloto com base em consumo real. |

Estruturas candidatas: `emissor_virtual_limites_ia`, `emissor_virtual_consumos_ia` (tentativas e correlação), reserva/contabilização por janela com índices únicos e referência ao ID externo quando disponível. Definir migrações definitivas apenas após revisão da stack, dos serviços de IA existentes e dos contratos do provedor. Ações de entrada, parsing e retry passam por autorização e reserva prévias, sem manter lock de banco durante chamada externa. Se orçamento não permitir nova chamada de IA, usar entrada textual determinística ou encaminhar ao fluxo manual. Conciliação fiscal, consulta, DANFSe e entrega previamente autorizada não dependem do teto de IA. Gestão comercial de faturamento ao cliente permanece fora desta entrega.

### 14.3 Modelos de onboarding e contexto (a implementar)

Proposta de catálogo versionado com modelos públicos curados e privados de cada operadora, e snapshots de versão selecionada por empresa. Exemplos iniciais: clínica/consultório, agência/consultoria, oficina/manutenção e serviços gerais. Templates só sugerem linguagem, exemplos fictícios, aliases e preferências não fiscais. Não atribuir Códigos Tributários, alíquotas, retenções, credenciais ou serviços de outra empresa por segmentação.

O wizard permite selecionar modelo, pré-visualizar/copiar campos permitidos de empresa autorizada na mesma operadora, remapear IDs para serviços ativos da empresa destino, revisar contexto, testar e ativar expressamente. Não copiar usuários/números, credenciais, dados de tomadores, notas, dados pessoais, parâmetros fiscais ou limites comerciais. Nenhuma atualização de template propaga automaticamente para configuração ativa. Validar permissões de criação/publicação/adoção; suporte a revisão com origem/versão/responsável; reaproveitar padrões Livewire/Blade e componentes atuais. Cadastro/edição/detalhes a partir de listagem preferencialmente em modal (página própria quando a complexidade justificar), nunca abaixo da listagem; preservar filtros, paginação, foco e responsividade conforme AGENTS e regras UI.

### 14.4 Instrumentação de produtividade (a implementar)

Definir eventos versionados idempotentes por solicitação, com IDs de escopo, modalidade, tipo, timestamp e metadados mínimos: ingresso elegível, pergunta de esclarecimento, resumo válido, confirmação válida, início/transmissão, autorização fiscal comprovada, rejeição, falha, resultado indeterminado, cancelamento/expiração e resultados de entrega. Identificar simulação/teste e deduplicar nota por chave fiscal. Métricas devem usar eventos e estados consistentes, período/fuso explícito, coorte pelo momento de início para taxas e custo unitário, período de autorização para total de notas; indicar maturidade e pendências da coorte. Não confundir entrega com autorização.

Painel EV-10: volume, conversão, resolução sem esclarecimentos (confirmação final não conta como pergunta), mediana/p90 dos intervalos, falhas por tipo, custo IA de todas as tentativas (inclusive sem autorização), custo por solicitação/nota e produtividade. Fórmulas e denominadores constam na seção 3.7 do plano. Sem denominador, baseline manual comparável ou dados suficientes, mostrar "não disponível". Medir tempo humano ativo em amostras manuais e do emissor durante piloto, incluindo retrabalho/pendências; estimativa da economia não usa tempo de espera assíncrona. Guardar amostra, versão do método e complexidade; não inventar metas ou benefício monetário. Métricas agregadas, listagens e exportações compartilham filtro de autorização; não expor dados pessoais nos agregados.

### 14.5 Sequência incremental e evidências requeridas

| Incremento | Reforço necessário |
|---|---|
| I1 / EV-02 a EV-03 | Fundar escopo e capacidades do módulo, autorização individual, vínculos, templates versionados e configuração guiada, sem emissão habilitada. |
| I2 / EV-04 a EV-07 | Parser determinístico, texto/áudio/imagem/PDF, reservas de uso e eventos; instrumentar esclarecimento e resumo. |
| I3 / EV-08 | Fiscal bloqueado até homologar identidade/contexto explícitos, revogação, atualização de versão, confirmação e conciliação. |
| I4 / EV-09 a EV-11 | Entrega, auditoria, indicadores e controle de consumo; downloads e agregados autorizados. |
| I5 / EV-12 | Piloto com templates de segmentos e onboarding guiado, baseline manual, limites e parâmetros revisados com evidências. |

Executar futuramente `docker compose exec app php artisan test --filter=TenantAcessoEmpresasTest` e novos testes unitários/Feature do emissor, com cobertura de workers sem sessão, política alterada após confirmação, concorrência e reenvio; homologar integração real de WhatsApp, IA, fiscal e navegador em ambiente apropriado, inclusive telas responsivas. A matriz do plano v0.5 mantém os 66 cenários anteriores e adiciona CT-67 a CT-90 (total 90). Nenhum dos 24 novos cenários foi executado. O acesso individual existe no código inspecionado; a integração com Emissor Virtual e os contratos aqui descritos são especificação, não implementação. Não alterar produção, fiscal ou dados reais nesta revisão.

Fonte vigente: `PLANO_EMISSOR_VIRTUAL_NFSE.md` v0.5. As revisões anteriores permanecem como histórico de evidência; os requisitos mais recentes prevalecem.

## 15. Adendo: contratos propostos x implementação (24/12/2026)

Conferência na base `12af103` (v1.4) e atualizada na base `7cb3175` (v1.5), depois das etapas 0 a 4 do plano de evolução do atendimento. As seções 6 e 7 eram proposta; o quadro abaixo registra o que foi implementado e onde. O detalhamento da camada de conversa e as próximas etapas estão em `PLANO_EVOLUCAO_ATENDIMENTO_EMISSOR_VIRTUAL.md`.

### 15.1 Estados da solicitação

| Proposto (seção 6) | Implementado (`Solicitacao::ROTULOS`) | Observação |
|---|---|---|
| coletando, selecionando_empresa, aguardando_confirmacao | iguais | `ATIVOS`; o campo pendente fica em `dados.aguardando` e as opções em `dados.opcoes` |
| confirmado | `confirmada` | Confirmação vinculada a `resumo_hash` e `versao`; SIM só depois do resumo entregue |
| preparando_portal, pronto_para_emitir | `rascunho_criado` (modo rascunhos) e `emitindo` | O portal salva e emite no mesmo processamento; pela API nacional, a nota segue o lote da Central |
| emitindo, incerto, emitido | `emitindo`, `incerta`, `emitida` | Incerta nunca é repetida automaticamente; API acompanhada por `AcompanharEmissaoApiEmissorVirtualJob` |
| cancelado, expirado | `cancelada`, `expirada` | Mais `rejeitada`, `pendente` (escritório trata: teto, duplicidade, cadastro) e `falha` |
| — | `emissor_virtual_cancelamentos` | Pedido de cancelamento fiscal com estados próprios: aguardando_motivo, aguardando_escritorio, em_confirmacao, cancelada, recusado, desistiu, expirado |

### 15.2 Dados persistentes

| Entidade candidata (seção 6) | Situação |
|---|---|
| canais, configuracoes, remetentes, solicitacoes, mensagens, eventos | Tabelas `emissor_virtual_*` com esses nomes |
| entregas | Não virou tabela: estado da entrega em `emissor_virtual_solicitacoes.entrega` (JSON) e mensagens de saída em `emissor_virtual_mensagens`; PDF avulso registrado como evento `pdf_consultado` |
| — (novas) | `emissor_virtual_liberacoes` (módulo por escritório, limite de IA do escritório e `ia_caminho`: desligada, sombra ou ligada), `emissor_virtual_escritorios`, `emissor_virtual_consumos_ia`, `emissor_virtual_cancelamentos`, `emissor_virtual_conversas` (detalhes abaixo) |
| Estado de conversa separado da solicitação | `emissor_virtual_conversas` (D-28): uma linha por escritório + número + simulação, só com referências: `ultima_intencao`, `ultima_solicitacao_id`, `ultima_nota_id` (nota citada, vale enquanto a conversa estiver vigente), `expira_em` (2 h, renovada a cada mensagem) e o atendimento humano (D-23): `humano_desde`, `humano_ate` (pausa das respostas automáticas, 4 h, prorrogada por resposta do escritório), `humano_empresa_id`, `humano_mensagem`. Retenção: 90 dias (simulação, 1 dia) |
| Atendimento como unidade | `emissor_virtual_atendimentos` (etapa 6a): escritório, número, simulação, empresa, `inicio`, `ultima_mensagem_em`, `fim`, `motivo_fim` (`despedida`, `inatividade`, `humano_devolvido`), `mensagens`, `chamadas_ia`, `historico` (etapa 6b: até 8 trocas com CPF/CNPJ mascarados e a resposta como rótulo; apagado no fim do atendimento); `emissor_virtual_mensagens.atendimento_id` liga as mensagens recebidas. Retenção igual à das conversas |
| Preferências do escritório | `emissor_virtual_escritorios`: `nome_atendimento`, `telefone_contato` (vazio usa o telefone do cadastro do escritório), `mensagem_saudacao` (frase de apresentação), `mensagem_humano`, `mensagem_nao_entendi`, `mensagem_encerramento`; vazio ou igual ao padrão não é guardado. Variáveis `{escritorio}`, `{nome}`, `{telefone}` e `{cumprimento}` (o cumprimento recebido ou o do horário); sem telefone, a frase que o cita sai. A apresentação é a resposta inteira ao "oi" (o padrão traz o convite na segunda linha, omitida quando o pedido chega na primeira mensagem); `CONVITE` sozinho responde a "oi" ou "sim" sem pedido no meio da conversa; o sistema acrescenta `DICA_AJUDA` à mensagem não entendida; a lista de funções (`textoAjuda()`) só responde a pedido de ajuda. `mensagem_abertura` não é mais usada (limpa ao salvar; remover numa limpeza) |

### 15.3 IA (seção 7)

- Implementada em `ClienteIaEmissorVirtual`, com chaves nas configurações da plataforma (`CredenciaisPlataforma`), e não em `CredenciaisIaDocumentoService`. Claude preferencial, Gemini e Groq como alternativas, limite diário por empresa e por escritório com reserva e registro de consumo.
- O contrato estruturado previsto está no prompt de `interpretar()`: `intencao`, `documento`, `nome_tomador`, `valor`, `servico`, `complemento`, `email`, `endereco`, `ambiguidades`. A conversa usa só os campos de dados e ancora documento e e-mail no texto da mensagem. **`intencao` e `ambiguidades` são ignorados**; usá-los com lista fechada é a etapa 6 do plano de evolução.
- A IA só é chamada depois de criada a solicitação e quando falta valor ou tomador. Desde a etapa 1 do plano de evolução, a intenção é reconhecida por regras antes de abrir pedido (seção 15.4), e mensagens que não são pedido não chegam à IA.
- **Decisão do caminho (etapa 6, parte 6c):** com `emissor_virtual_liberacoes.ia_caminho = ligada`, as mensagens de texto que os atalhos não resolvem vão para `ClienteIaEmissorVirtual::decidir()` (modelo `emissor_virtual.ia.claude_modelo_decisao`, saída estruturada com a lista fechada `CAMINHOS`, consumo com o tipo `decisao`), junto com o estado do pedido e o histórico do atendimento. A IA não escreve resposta, não cria etapa e não confirma, cancela nem escolhe empresa; os dados passam pelas mesmas travas de antes. Limites: 8 s (`timeout_decisao`), 40 por atendimento (`decisoes_por_atendimento`), 1.500 caracteres (`tamanho_mensagem_decisao`) e o limite diário (padrão por empresa: 300). Em falha ou limite, as regras respondem. O padrão é `desligada`; a opção na tela da plataforma e o modo sombra são a parte 6e. Detalhes em `PROPOSTA_ETAPA6_IA_FLUXO_EMISSOR_VIRTUAL.md`, seção 10.3.

### 15.4 Intenções e eventos da conversa

Intenções reconhecidas por regras (`InterpretadorMensagem::intencao()`), em ordem de verificação: `confirmar`, `cancelar` (desistir do pedido), `confirmacao_informal`, `cancelar_nota` (cancelamento fiscal com número ou cliente), `pdf`, `consulta_notas` (período, total ou última nota, até 12 meses, D-27), `reenviar`, `saudacao`, `trocar_empresa`, `continuar`, `humano`, `cancelar_ambiguo`, `consulta_periodo` (período não entendido), `despedida` (agradecimento e "seria isso"; encerra o atendimento), `situacao`, `ajuda`. Sem intenção: abre pedido só com termo de emissão ou dado fiscal (`pareceEmissao()`); senão, responde a mensagem não entendida.

Eventos acrescentados às etapas do MVP: `empresa_trocada`, `atendimento_humano_pedido`, `atendimento_humano_devolvido` `endereco_exigencia_indeterminada` (o endereço foi pedido por falta de base fiscal segura; dados: `servico_id`, `motivos`) e `intencao_reconhecida` (etapa 5, uma por mensagem real, só com códigos: intenção pelas regras e aplicada, estado, pendência, modo e decisão da IA, caminho e confiança, `resposta`, `endereco` com `endereco_motivos`, contagem `chamadas_ia` e `mensagem_id`). O detalhe de cada chamada e o uso do dia aparecem só no simulador.

**Endereço do cliente (24/12/2026):** decidido depois do serviço, pela regra central `ExigenciaEnderecoTomadorNfse` (ver `INVESTIGACAO_ENDERECO_TOMADOR_NFSE.md`), e guardado em `solicitacao.dados.endereco_exigencia` (`exigencia`, `motivos`). CEP e número só são pedidos quando o endereço é obrigatório ou indeterminado; dispensável, o cliente novo é cadastrado sem endereço e o cadastro incompleto não vira pendência. O pedido de atendimento envia o e-mail `AtendimentoHumanoEmissorVirtual` (em fila) ao responsável da empresa.

