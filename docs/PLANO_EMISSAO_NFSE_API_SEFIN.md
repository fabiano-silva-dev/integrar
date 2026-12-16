# IntegraExpert — Plano técnico de emissão NFS-e pela API SEFIN

**Data:** 16/12/2026 | **Revisão:** 0.1 | **Estado:** especificação inicial, não implementada nem homologada.

Repositório: `fabiano-silva-dev/integrar`, branch `master`. Referência do armazenamento de XML: `59227fe6daafcb8512d02a2cde455deebd76f554`. A busca de código retornou referências em `7177df85cb3e42500e9915a75ef11b2c2aaf981b`; os arquivos abaixo foram consultados também em master. Destino sugerido no repositório: `docs/PLANO_EMISSAO_NFSE_API_SEFIN.md`.

## 1. Objetivo e escopo

Implementar emissão fiscal pela API oficial nacional, com A1 do prestador ou A1 e-CPF/e-CNPJ do representante autorizado (contador/escritório), sem automação do navegador para o canal API. Preservar o canal Portal Web, os rascunhos, lotes, recorrências, cadastros, perfis tributários, permissões e histórico existentes. Não executar emissões reais sem autorização específica. Não transformar falha ou incerteza da API em emissão automática pelo portal.

Escopo: habilitação, parametrização, numeração, geração e assinatura DPS, transmissão individual, processamento de lotes e recorrências, consulta, reconciliação, cancelamento, solicitação de cancelamento quando aplicável, substituição, manifestação conforme papel, captura do XML, DANFSe, distribuição ADN e auditoria. Não pressupor que todo município, regime ou evento tenha as mesmas regras.

## 2. Evidências oficiais e versões

A representação por procuração eletrônica da Receita Federal foi estendida às APIs de emissão e distribuição. Tanto o certificado da conexão mTLS como o da assinatura podem ser do procurador autorizado; o prestador real permanece no XML. O serviço nacional verifica a autorização vigente. A FAQ oficial, itens 17.2, 17.7 e 28.2/28.6, confirma representação, eventos e testes no ambiente restrito. Um certificado pode representar múltiplas empresas, com autorizações individuais. Certificado válido não equivale a procuração válida.

Em 08/12/2026 foram implantadas as releases 1–3 da NT 009 em produção. Em 16/12 a página de documentação ainda informa coexistência dos layouts 1.01 e 1.02. Novo desenvolvimento deve priorizar 1.02, mantendo suporte explícito a 1.01 onde necessário. Não confundir versão da API, versão do XML e versão dos anexos. Não trocar de endpoint automaticamente após rejeição ou timeout.

| Ambiente | Referência oficial |
|---|---|
| Produção 1.01 | https://sefin.nfse.gov.br/SefinNacional/docs/index |
| Produção 1.02 | https://sefin.nfse.gov.br/v2/docs/index |
| Produção restrita | https://sefin.producaorestrita.nfse.gov.br/API/SefinNacional/docs/index |
| ADN contribuinte | https://adn.nfse.gov.br/contribuintes/docs/index.html |
| ADN v2 | https://adn.nfse.gov.br/v2/docs/index.html |
| Parametrização municipal | https://adn.nfse.gov.br/parametrizacao/docs/index.html |

A base 1.01 utilizada no código atual é `https://sefin.nfse.gov.br/SefinNacional`; base restrita existente: `https://sefin.producaorestrita.nfse.gov.br/API/SefinNacional`. Confirmar os servidores, paths, contratos JSON, limites e versões efetivamente aceitos por cada Swagger, especialmente o v2 e a produção restrita. Os Swaggers não abriram nesta consulta. Não inferir a base REST v2 apenas a partir do endereço da interface Swagger.

### Pacote de documentação a versionar antes de programar a transmissão

- OpenAPI originais de SEFIN e ADN, por ambiente/versão, e parametrização municipal.
- Manual atual do contribuinte SEFIN e manual ADN v1.1 (03/11/2026 ou mais recente).
- XSD, Anexo I (DPS/NFS-e e regras), Anexo II (pedido de evento/evento), NT 009 e releases, Anexos VI/VII, Anexo C e tabelas CST/cClassTrib e indicadores de operação, conforme publicação e aplicabilidade.
- Manifesto com URL oficial, data de obtenção, data/versão publicada, SHA-256 e ambiente. Não substituir silenciosamente schemas de produção pelos de homologação. Não incluir documentos fiscais reais, chaves privadas ou senhas nos fixtures.
- Preservar os arquivos oficiais já existentes; inventariar versões e diferenças antes de acrescentar ou atualizar. Nesta etapa não foram baixados os binários nem confirmados todos os arquivos existentes no Git.

## 3. Inventário técnico inicial

| Código existente | Estado observado / ação proposta |
|---|---|
| `app/Models/Nfse/AcessoEmissao.php`, `app/Services/Nfse/AcessoEmissaoNfse.php` | Já existe canal `api`/`portal`, modo `certificado_proprio`/`certificado_representante` e vigência `procuracao_ate`. Reusar vínculo por empresa; representante usa certificado sem empresa específica, limitado ao escritório. |
| `app/Services/Nfse/ValidacaoPortalNfse.php` | Validação/credenciais do portal; separar resolução API de validação Web, sem exigir login Web para mTLS. |
| `app/Services/AutomacaoFiscal/CertificadoDigitalService.php` | Serviço já usado para extrair PEM e materializar mTLS; reaproveitar sem expor segredos. |
| `app/Services/Nfse/Dps/GeradorDps.php` | Constante `VERSAO = '1.01'`; mapear campos e validar schema 1.02, sem quebrar 1.01. |
| `app/Services/Nfse/Dps/AssinadorDps.php`, `ValidadorDps.php` | Estruturas de assinatura e XSD existentes; conferir algoritmos, identificadores e schemas de cada versão. |
| `app/Services/Nfse/Dps/PrepararDpsHomologacao.php`, `EmissaoRestrita.php`, `TransporteSefinRestrita`, `RetornoSefinRestrita`, `FilaEmissaoRestrita.php` | Base restrita para preparação, autorização, envio e reconciliação; não simplesmente remover trava de ambiente. Extrair componentes comuns mantendo restrição e separando produção. |
| `database/migrations/2026_11_27_180000_create_nfse_dps_locais_tables.php` | Estruturas locais de DPS e sequências; revisar unicidade, ambiente e evolução de schema. |
| `app/Services/Nfse/EmissaoLoteNfse.php` | Fluxo operacional observado chama portal para salvar/emitir; introduzir estratégia por canal, mantendo UI e segurança existentes. |
| `app/Services/AutomacaoFiscal/Sefaz/NfseSefinNacionalClient.php` | GET por chave, cURL mTLS, decodificação GZIP/Base64. Corrigir checagem alfanumérica e limites de descompressão; ampliar transporte com POST sob contratos confirmados. |
| `app/Services/Nfse/DocumentosAutorizadosNfse.php`, `DanfseNotaNfse.php` | Commit 59227fe: armazenamento original e PDF local se XML existir. Integrar captura na autorização; permitir recuperação via API também pelo botão PDF. |
| `app/Livewire/Nfse/Acessos.php`, `CentralEmissao.php`, `Homologacao.php`, `FilaHomologacao.php` | Reusar telas e permissões; separar prontidão Web/API e produção/restrita. |

Inventário não exaustivo. Conferir regras `.cursor/rules/`, todos os serviços de eventos, migrations e testes antes de editar. AGENTS.md não localizado na raiz pela consulta (404).

## 4. Certificados, procuração e prontidão

### 4.1 Configuração por empresa emissora

Campos existentes a reaproveitar: operadora, empresa, canal, modo, certificado vinculado, documento do prestador, vigência local, usuário. Proposta de extensões após revisar migrations: versão de layout, ambiente autorizado, série API, estado de prontidão por ambiente, última verificação, identidade do titular, tipo de vínculo (próprio/procuração/representação legal), evidência e estado da autorização. Não duplicar certificado A1 do escritório a cada cliente. Segredos criptografados, acesso mínimo, fingerprint, validade, chave privada compatível, cadeia de confiança, rotação, revogação quando verificável, arquivos temporários privados e limpeza garantida.

### 4.2 Como conceder procuração

Cliente acessa https://servicos.receitafederal.gov.br/, escolhe Nova Autorização, informa CPF/CNPJ do contador/escritório, seleciona serviço específico NFS-e, define vigência e assina eletronicamente. Escritório vincula seu certificado ao cliente no IntegraExpert. A data cadastrada localmente é controle operacional, não comprova outorga ou ausência de revogação. Erros de autorização devem bloquear a empresa e orientar correção no portal oficial. Não armazenar senha gov.br ou chave de cliente para agir por procuração.

### 4.3 Validação de prontidão

Verificar acesso do operador, tenant, identidade do prestador, certificado, vigência local, ambiente, série, município, regime tributário, credenciamento/inscrição municipal se exigido, perfil tributário e serviço, regras fiscais vigentes. Consultar parametrização e CNC quando disponíveis e autorizados. Considerar exceções MEI, Simples Nacional e fatos geradores específicos conforme regras atuais; não assumir adesão municipal universal. Um GET bem-sucedido não comprova autorização de emitir; não inventar endpoint de validação de procuração. Prova de emissão por procuração: DPS realista em produção restrita autorizada, com assinatura e mTLS do titular outorgado, e testes negativos sem procuração.

## 5. Contratos e operações

Métodos documentados no manual SEFIN (referência histórica de março/2025, reconfirmar no OpenAPI atual por versão):

| Operação | Método e caminho | Regra |
|---|---|---|
| Emissão individual | POST `/nfse` | DPS assinada; resposta autorizada ou rejeição |
| Consultar NFS-e | GET `/nfse/{chaveAcesso}` | recuperar XML e reconciliar |
| Consultar DPS | GET `/dps/{id}` | recuperar chave mediante autorização |
| Existência de DPS | HEAD `/dps/{id}` | existência; não substitui prova da nota |
| Registrar evento | POST `/nfse/{chaveAcesso}/eventos` | pedido XML assinado e tipo conforme Anexo II |
| Consultar eventos | GET `/nfse/{chaveAcesso}/eventos` | reconciliar situação |
| Evento por tipo | GET `/nfse/{chaveAcesso}/eventos/{tipoEvento}` | filtrar tipo |
| Evento específico | GET `/nfse/{chaveAcesso}/eventos/{tipoEvento}/{numSeqEvento}` | reconciliar registro específico |
| Substituição | POST `/nfse` | nova DPS referencia chave anterior, autorização gera substituta e evento de cancelamento por substituição |
| Distribuição | GET `/DFe/{NSU}` (ADN) | sincronização recorrente por interessado; validar parâmetros de representação e escopo de cursor no manual atual |
| Parâmetros municipais | API própria de parametrização | consultar convênio, alíquotas, retenções, benefícios, regras e prazos; confirmar rotas atuais |

JSON e XML: enviar DPS assinada e compactada GZIP/Base64 conforme contrato; validar nome do campo `dpsXmlGZipB64` e equivalente de evento no OpenAPI de cada versão antes de fechar implementação. O cliente GET existente lê `nfseXmlGZipB64`. Não assumir que POST e lote têm o mesmo envelope. FAQ oficial relata lotes de até 50, mas o endpoint e a semântica atuais de lote não foram verificados: primeira entrega deve usar fila de emissões individuais, sem simular suporte nativo a lote.

## 6. Fluxo de autorização e numeração

1. Operador prepara e confere a nota existente; preservar snapshot imutável de tomador, serviço, prestador, regime, regras e versão.
2. Resolver canal e ambiente explicitamente. Validar permissão e empresa no backend, inclusive worker, e registrar quem aprovou.
3. Reservar série/número DPS em transação, com unicidade adequada por prestador, município quando aplicável, ambiente e série; evitar colisão inclusive quando o mesmo CNPJ é atendido por escritórios distintos. Conferir ID fiscal conforme schema. Faixa API informada na FAQ: 00001–49999; não reutilizar série do Portal Web. Número oficial da nota é `nNFSe`, não `nDPS`.
4. Gerar XML conforme Anexo I, incluindo dados ISS, retenções, Simples/MEI/regime normal, PIS/COFINS e grupos IBS/CBS quando exigíveis, inclusive ajustes, classificação, indicadores, destinatário, exterior e fatos geradores quando aplicáveis. Não preencher impostos ou códigos por suposição.
5. Validar XSD local, regras fiscais e consistência de valores com precisão decimal. Assinar XMLDSig conforme versão/algoritmos autorizados usando A1 selecionado. Validar assinatura e schema final; armazenar DPS assinada e hash antes de enviar.
6. Transmitir por mTLS com validação TLS do servidor. Usar mesmo titular para transporte e assinatura como padrão. Não trocar o CNPJ prestador pelo do contador. Registrar tentativa e correlação sem incluir segredos.
7. Em sucesso, validar resposta e XML autorizado: ambiente, chave, prestador, DPS/ID, tomador (quando aplicável), valores, competência, assinatura e confiança do assinante. Preservar bytes originais, chave, número, data, tributos, hash e códigos. Tratar status oficiais autorizados de acordo com o layout/evento; não aceitar qualquer HTTP 200 como autorização.
8. Atualizar nota e histórico em transação, com recuperação consistente caso arquivo e DB não possam ser confirmados juntos. Gerar DANFSe sob demanda pelo XML, oferecer downloads imediatos. Falha de PDF não torna a nota não emitida.

### Estados propostos (mapear para enums/estados existentes)

`rascunho → conferida → preparada → transmitindo → autorizada` ou `rejeitada` / `resultado_incerto`. Estados complementares: `cancelamento_pendente`, `cancelada`, `substituida`; manter eventos separados e estado de documento fiscal distinto da disponibilidade do arquivo. Usar nomenclatura já adotada (`emitida` etc.) para evitar regressões. Rejeições definitivas permitem correção e nova transmissão conforme regras oficiais. Não editar XML autorizado.

## 7. Confiabilidade e prevenção de duplicidade

- ID da DPS, hash, chave local de idempotência, trava por nota e tentativa, restrição única e outbox/job após commit. Não abrir transação de DB durante chamada HTTP longa.
- Timeout, conexão interrompida, 5xx ou resposta incompleta: marcar resultado incerto. Consultar GET/HEAD DPS e chave, validar XML; não emitir outra DPS, não mudar número, não migrar para portal. Retentativa de transmissão somente após regra de reconciliação segura comprovada para a API.
- HTTP 401/403: credencial/representação; 404: interpretar pelo endpoint e contexto (não prova isolada de inexistência definitiva); 429: respeitar retry-after; 5xx: backoff e reconciliação. Rejeição fiscal: mostrar código, descrição e campo possível. E0718: verificar autorização e identidade do certificado.
- Limites de concorrência por operadora/empresa/certificado; fila de lotes com progresso, pausa, retomada e resultados individuais. Um erro em uma nota não autoriza reenviar as autorizadas. Agendamento de recorrência prepara/confere e respeita autorização explícita e regras existentes.

## 8. Cancelamento, substituição e manifestação

Cancelamento: confirmar situação e evento elegível, prazo e motivo municipal, permissão específica e confirmação do usuário; gerar pedido de registro assinado, transmitir, guardar XML do evento e resposta, consultar para confirmar efetivação. Se requer análise administrativa, distinguir pedido registrado, deferido, indeferido e cancelamento efetivo. Nunca apagar XML original ou marcar cancelada só pelo HTTP.

Substituição: partir de uma nota autorizada; preparar nova DPS com chave de origem e motivo quando exigido; transmitir pelo POST normal; confirmar substituta e evento oficial relacionado à anterior. Vincular ambas, preservar trilha. Não cancelar previamente a original em chamada independente como simulação de substituição.

Manifestação: implementar tipos oficiais admitidos pelo Anexo II conforme papel e permissões (prestador, tomador, intermediário). Eventos automáticos/governamentais não são ações do operador. Consultar e reconciliar efeitos, inclusive indeferimentos e reversões permitidas. Não oferecer carta de correção genérica sem previsão oficial.

## 9. Acervo fiscal, distribuição e DANFSe

- Capturar XML autorizado diretamente na resposta da emissão e recuperar via GET se necessário. Corrigir caminho de PDF para tentar recuperar por API quando ainda não possui XML. Manter importação manual de XML e portal como alternativas deliberadas.
- Guardar XML autorizado e eventos originais em storage privado com segregação operadora/empresa/ambiente/nota, controle de acesso, hash, backup e teste de restauração; reusar `OperadoraStorage` ou adequar o serviço existente ao padrão. Sem sobrescrita silenciosa; tratar concorrência e falha parcial.
- Validar assinatura e cadeia de confiança oficial, não apenas certificado embutido. Ajustar comparação decimal e alfanumérica, CPF/CNPJ e casos de tomador não identificado ou exterior de acordo com schemas. Verificar chave exata via XPath (cliente atual contém normalização exclusivamente numérica em uma checagem de retorno). Limitar tamanho antes e depois do GZIP; bloquear DTD/XXE.
- DANFSe gerado a partir do XML sem alterá-lo; conferir fidelidade, QR/link oficial conforme regras, identificação e tributos. PDF de homologação segregado e identificado. A FAQ informa que a geração governamental automática de PDF foi suspensa em agosto/2026; não depender dela.
- Distribuição ADN em etapa própria: cursor NSU por ambiente e interessado conforme contrato, paginação, deduplicação por chave/evento, persistência atômica com avanço do cursor, sincronização de emitidas/recebidas e eventos, respeito a limites de consulta e representação. Não misturar coleta global do certificado do escritório com documentos de empresas não autorizadas no IntegraExpert.

## 10. Interface e permissões

Configurações > Certificados e acessos: canal API/Portal, próprio/representante, certificado e documento do titular, CNPJ prestador, vigência, ambiente, prontidão e diagnóstico. Exibir vínculo com o escritório e lista de clientes representados somente para usuários autorizados. Alertas de expiração de A1 e procurações, sem expor segredos.

Emissão: canal ativo, versão e ambiente visíveis; validação e prévia; botão de emissão explícito; andamento e códigos de rejeição, ações consultar/reconciliar, baixar XML/PDF, cancelar/substituir quando elegível. Resultado incerto tem ação de consulta, não botão de nova emissão. Gestão de lotes e recorrências reusa central atual. Permissões de configurar certificado não implicam permissão de emitir/cancelar/ativar produção. Jobs revalidam tenant/empresa/autorizações sem depender de sessão. Toda ação sensível deve ser auditada com usuário, operadora, empresa, canal, ambiente, DPS/chave, operação, resultado, hash e horários.

## 11. Etapas e critérios de aceite

| Etapa | Entrega | Estado |
|---|---|---|
| 0 | Inventário completo, arquivos oficiais e OpenAPI versionados, matriz de divergência 1.01/1.02, contratos de teste | Iniciada nesta especificação; downloads pendentes |
| 1 | Resolvedor API, gestão de A1 e procurações, segregação, prontidão e feature flags | Base existente; adaptação pendente |
| 2 | Geração DPS fiscal 1.02, XSD, assinatura, sequências, fixtures e comparação 1.01 | Base 1.01 existente; evolução pendente |
| 3 | Emissão individual em produção restrita com A1 próprio, consulta/reconciliação e armazenamento | Infra restrita existente; homologação real pendente |
| 4 | Emissão e consultas por e-CPF/e-CNPJ procurador, testes negativos e múltiplos clientes | Modos existentes; comprovação oficial real pendente |
| 5 | Eventos, cancelamento, substituição e manifestação elegível em restrita | Inventário de eventos existentes e adaptação pendentes |
| 6 | DANFSe, downloads, lotes internos, recorrências e recuperação de falhas | Parcial no código; integrar |
| 7 | Distribuição ADN e conciliação periódica | Revisar estruturas existentes; implementação/validação pendentes |
| 8 | Homologação completa, deploy controlado e piloto autorizado em produção | Pendente |

Critérios mínimos: testes unitários de XML/assinatura/contratos por versão; integração HTTP simulada para sucesso, rejeição, 401/403/404/429/5xx, timeout com autorização remota, resposta incompleta e descompressão inválida; isolamento entre operadoras, usuários e empresas; concorrência e queda entre resposta e persistência; procuração ausente/expirada/revogada e certificado inválido; cancelamento/substituição com e sem autorização e eventos pendentes; PDF e XML válidos, originais preservados; fluxo Web não regrediu. Homologar ao menos A1 próprio, e-CPF contador e e-CNPJ escritório com procurações válidas em restrita, sem notas reais. Regime, município e casos IBS/CBS representativos definidos pelo responsável fiscal. Usar fixtures sintéticas em CI e nunca segredos reais.

Executar suíte Laravel no Docker/MySQL 5.7 (`docker compose exec app php artisan test`), testes específicos de integração, build Vite se necessário (`docker compose exec app npm run build`), homologação navegador e logs sanitizados. Registrar comandos, contagens, falhas e evidências. Nenhum teste foi executado nesta etapa.

## 12. Implantação e operação

Feature flags separadas por ambiente, versão, operadora e empresa; produção desabilitada por padrão; ativação manual autorizada. Revisar migrations compatíveis MySQL 5.7, backups e rollback. Deploy conforme fluxo `atualizar-producao.sh` somente com autorização. Rollback desabilita novos envios e preserva documentos, tentativas e reconciliação; não apaga notas ou eventos fiscais. Piloto com empresas expressamente autorizadas, validação dos XML e PDF e monitoramento de rejeições, tempo de resposta, incertezas e fila. Não reenviar notas automaticamente por outro canal.

## 13. Referências e limitações desta revisão

- Documentação atual (produção, atualizada 16/12/2026): https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual
- Homologação: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita
- Lista oficial de APIs: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/apis-prod-restrita-e-producao
- Comunicado NT009 de 08/12/2026: https://www.gov.br/nfse/pt-br/noticias/releases-1-2-e-3-em-producao/
- Representação em APIs: https://www.gov.br/nfse/pt-br/noticias/nova-funcionalidade-possibilita-representacao-e-alternancia-de-perfis-na-nfs-e
- FAQ (itens 17, 18, 19, 26, 28): https://www.gov.br/nfse/pt-br/perguntas-frequentes
- Manual SEFIN: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/manual-contribuintes-emissor-publico-api-snnfse-v1.0-20250317.pdf/view
- Manual ADN: https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/manual-contribuintes-api-adn-snnfse-v1-1-20261103.pdf/view
- Serviço de emissão e credenciamento: https://www.gov.br/pt-br/servicos/emitir-nota-fiscal-de-servico-eletronica

O manual SEFIN textual acessado é uma referência de 2025; capturas de suas páginas e acesso direto aos Swaggers falharam. O comunicado de dezembro confirma os endpoints de documentação e versões, mas não todos os contratos específicos. FAQ confirma procuração, não uma transmissão bem-sucedida pelo IntegraExpert. A documentação deve ser completada com OpenAPI/XSD originais e testes em ambiente restrito. Nenhuma mudança de código, commit, push ou operação fiscal foi realizada.
