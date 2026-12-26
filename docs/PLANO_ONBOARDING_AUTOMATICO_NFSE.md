# IntegraExpert | Onboarding automático da Central de NFS-e

**Versão:** 1.5

**Data:** 26/12/2026
**Repositório:** `fabiano-silva-dev/integrar`  
**Branch de referência:** `master`  
**Base desta etapa** `master` em `5b0e9bf`. O provisionamento, a carga de seis meses e o acervo já estavam publicados. Esta etapa acrescenta o acompanhamento, os cadastros derivados de XML e a revisão de retenção. Homologação real pendente.

### Evolução de 26/12/2026 — serviços operacionais sugeridos pela IA

A família de códigos nacional, municipal e NBS é uma unidade de análise fiscal, não necessariamente um único cadastro comercial. O assistente de preparação usa a IA já configurada para propor serviços operacionais diferentes, com nomes e descrições padrão, e mantém os índices das descrições originais para vincular somente as notas correspondentes. Na revisão, é possível editar, distribuir ou deixar pendentes as descrições, adicionar/descartar sugestões, unir ou separar cadastros e escolher um serviço ativo existente com os mesmos códigos. O lote é confirmado explicitamente e gravado em transação; se o acervo mudou, solicita-se nova revisão. A IA não determina os códigos, preços, retenções ou alíquotas. O perfil tributário de cada serviço continua sendo revisado separadamente.

A IA recebe as até 40 descrições mais frequentes por família, com minimização de contatos e documentos e nome identificado do tomador, e pode propor até 12 cadastros por lote. Todas as descrições pendentes aparecem para distribuição manual; as não atribuídas permanecem pendentes. A ausência de IA permite revisão manual. Cadastros e vínculos anteriores são preservados. Roteiro específico: usar notas fictícias de quatro procedimentos sob os mesmos códigos, revisar sugestões distintas e variantes equivalentes, reaproveitar um serviço existente e verificar os vínculos; testar descarte, lote parcial e isolamento entre empresas.

### Roteiro de validação local

1. Aplique as migrations, gere os assets com `npm run build` e reinicie o consumidor da fila `automacoes`. Mantenha o agendador ativo. Utilize uma base de teste, sem enviar notas.
2. Selecione a empresa e abra **Central de NFS-e > Acervo**. Confira os períodos consultados, inclusive os vazios. O segundo indicador conta XMLs de todo o acervo da empresa. As duas contagens têm denominadores diferentes.
3. Para XMLs confirmados antes da atualização, use **Analisar XMLs anteriores** com a automação ativa. Novas notas entram pelo fluxo de enriquecimento. Só XML conferido de saída com situação `P100_GERADA` e sem cancelamento alimenta os cadastros. A visualização parcial do portal serve para consulta.
4. Confira CPF/CNPJ, nome, campos preenchidos e origem. Compare notas repetidas e divergentes. Corrija o tomador manualmente, se necessário, e use **Reanalisar XML**. Um cadastro inativo deve permanecer inativo. O responsável pelo acesso precisa permanecer autorizado no escritório. Se o usuário não tiver vínculo direto com o escritório, o cadastro automático fica para revisão.
5. Em **Serviços identificados**, confira a descrição, códigos e faixa de valores. Edite os campos desejados e selecione até dez sugestões. A confirmação reutiliza os validadores do cadastro. Um erro invalida todo o lote selecionado. O preço padrão não é inferido.
6. Em **Detalhes**, compare o ISS observado para o mesmo tomador, serviço e contexto. Um administrador pode confirmar escopo, retenção e início de vigência. O município da prestação limita a regra. Confira a aplicação em um rascunho, a exceção por combinação, a herança, o conflito entre serviço e tomador e a preservação de ajuste explícito. A alíquota histórica é informativa. As restrições do canal de emissão permanecem em vigor.
7. Teste a troca de empresa e a retomada de falhas após corrigir o acesso. Verifique cancelamentos e substituições em nova consulta. A atualização do acervo não desfaz cadastros já criados.

**Validação em 18/12/2026**. PHP 8.4, MariaDB 11.8 em banco isolado, migrations, build Vite e PHPUnit com filtro `Nfse|NFSe`. Foram aprovados 393 testes com 4.763 asserções. O ambiente bloqueou HTTP externo, com proteção temporária contra chamadas sem simulação. Os testes de cadastro usaram XML sintético com verificação simulada. O consumidor de teste da fila foi reiniciado com a fila vazia. Não houve transmissão fiscal, teste em navegador ou implantação em produção nesta etapa.

**Pontos em aberto** incluem validar senha, certificado e representação no portal, compatibilidade em telas menores, concorrência em escala e agenda recorrente. O histórico de ISS aparece nos detalhes da nota. A edição direta das regras em cada cadastro, a revisão conjunta de todo o escritório e a sugestão de recorrências ficam fora desta entrega.

## 1. Objetivo

Reduzir o tempo necessário para colocar uma empresa em operação na Central de NFS-e. Assim que o operador concluir o cadastro do acesso para emissão de notas de serviço, o IntegraExpert deve configurar automaticamente a automação correspondente, iniciar a busca de pelo menos seis meses de NFS-e emitidas e utilizar o histórico recuperado como base para reconstruir os cadastros de tomadores, serviços e padrões operacionais de tributação observados nas notas.

O usuário deve informar o acesso uma única vez, na Central de NFS-e. Não deve precisar abrir a rotina de automações fiscais para repetir o cadastro, selecionar novamente o certificado, criar uma agenda ou solicitar manualmente a primeira consulta.

O processamento ocorre em segundo plano. O usuário continua utilizando a Central enquanto o acervo é formado.

**Resultado esperado:** empresa cadastrada, automação configurada, documentos sendo recuperados tomadores cadastrados quando elegíveis, serviços e padrões tributários históricos disponíveis para conferência.

## 2. Escopo e prioridades

| Prioridade | Entrega |
|---|---|
| P0 | Sincronizar acesso da Central com a estrutura existente de automações fiscais. |
| P0 | Criar automaticamente a execução histórica de NFS-e emitidas, cobrindo no mínimo seis meses. |
| P0 | Garantir processamento assíncrono, rastreabilidade, segurança e ausência de duplicidades. |
| P1 | Deixar a automação de consulta das emitidas regularmente ativa, usando a agenda e configuração existentes. |
| P1 | Recuperar XML/detalhes suficientes para gerar sugestões confiáveis de serviços. |
| P1 | Cadastrar automaticamente tomadores com identidade válida e dados suficientes, sem duplicação; revisar casos incompletos ou divergentes. |
| P1 | Apresentar sugestões de serviços e padrões de retenção por operação na própria Central, com revisão e aprovação pelo usuário. |
| P1 | Exibir o progresso da busca inicial, as pendências e a possibilidade de reprocessamento. |
| P2 | Identificar padrões recorrentes de tomador, serviço e valores e sugerir recorrências, sem ativar emissão automática. |

Não estão no escopo inicial a emissão automática de novas notas, alterações em documentos fiscais históricos, criação automática de recorrências, parametrização tributária definitiva sem revisão, importação indiscriminada de NFS-e recebidas ou criação de um novo mecanismo independente de automação. Notas recebidas poderão seguir a configuração já existente.

## 3. Fluxo esperado

1. Usuário seleciona ou cadastra a empresa cliente dentro da Central de NFS-e.
2. Informa configurações fiscais e configura o acesso para emissão (portal/canal, modalidade, certificado A1 ou credenciais e procuração, conforme aplicável).
3. Ao salvar o acesso completo, o sistema verifica a empresa, as permissões, a validade local dos dados e a disponibilidade do coletor.
4. O sistema cria ou atualiza a integração da empresa nas automações fiscais e garante que o recurso `nfse_emitidas` esteja configurado, incluindo a agenda periódica adequada quando não existir uma.
5. É registrada uma carga inicial dos últimos seis meses, com período fixado nesse momento e dividido em intervalos suportados pelo portal.
6. Após o commit da transação, as consultas são encaminhadas à fila `automacoes`. Não ocorre uma requisição externa síncrona na gravação do formulário.
7. O worker confirma a identidade do prestador e a representação, quando necessária, consulta os períodos e importa os resultados na estrutura fiscal já existente.
8. Os documentos elegíveis têm XML ou detalhes fiscais recuperados usando os recursos já existentes e as permissões do acesso.
9. O sistema identifica e cadastra tomadores elegíveis, agrupa serviços e detecta padrões tributários observados por tomador, serviço e contexto da operação, inclusive retenção do ISS. Os resultados parciais ficam disponíveis assim que houver dados suficientes.
10. O usuário revisa divergências de tomadores, confirma os serviços sugeridos e os padrões tributários aplicáveis e continua a preparação para emissão.
11. A agenda mantém o acervo atualizado; a conclusão da carga inicial não substitui os requisitos já existentes de prontidão e autorização de emissão.

```mermaid
flowchart TD
    A[Cadastro da empresa] --> B[Salvar acesso para emissão]
    B --> C{Configuração local válida?}
    C -->|Não| D[Exibir pendência sem consultar portal]
    C -->|Sim| E[Sincronizar integração e recurso fiscal]
    E --> F[Registrar carga histórica e agenda]
    F --> G[Fila automacoes após commit]
    G --> H[Consultar NFS-e emitidas por intervalo]
    H --> I[Importar e deduplicar documentos]
    I --> J[Recuperar XML ou detalhes disponíveis]
    J --> K[Cadastrar tomadores e sugerir serviços e tributação]
    K --> L[Usuário revisa pendências e confirma parâmetros fiscais]
    H --> M[Atualizar situação e progresso]
    F --> N[Agenda periódica]
```

## 4. Diagnóstico técnico confirmado no código

| Componente atual | Comportamento confirmado e implicação para a mudança |
|---|---|
| `app/Livewire/Nfse/Acessos.php` | A ação `salvar()` grava o acesso e orienta o teste; é o ponto de entrada visual. A orquestração deve ficar em service, não restrita à tela. |
| `app/Services/Nfse/AcessoEmissaoNfse.php` | `salvar()` valida e persiste `AcessoEmissao` em transação e registra histórico. É o ponto apropriado para acionar a nova integração. |
| `app/Models/Nfse/AcessoEmissao.php` | Mantém modo, canal, certificado, credenciais criptografadas, documento, vigência da procuração e usuário responsável. Deve ser a fonte de verdade de acesso para NFS-e. |
| `app/Services/Nfse/ValidacaoPortalNfse.php` | `entradaParaConsulta()` já resolve usuário autorizado, empresa, certificado ou senha e vigência. Reutilizar as validações existentes também no worker. |
| `app/Services/AutomacaoFiscal/EmpresaIntegracaoService.php` | `sincronizar()` cria vínculo entre empresa, portal e recursos, mas grava genericamente `modo_autenticacao = certificado_a1` e desativa recursos omitidos. Adaptar de forma granular para NFS-e, sem desativar recursos existentes nem declarar certificado quando o acesso é por senha. |
| `EmpresaIntegracao`, `EmpresaIntegracaoRecurso`, `AgendaAutomacao` | Já oferecem integração, recurso, parâmetros, agenda e próximas execuções. Reutilizar os registros da rotina de automações, evitando uma configuração paralela. |
| `app/Services/AutomacaoFiscal/AutomacaoExecucaoService.php` | `enfileirarManual()` cria execuções e usa UUID aleatório na chave de idempotência. Não serve inalterado para deduplicação da carga inicial. `despacharJob()` usa a fila automacoes; em fake mode executa sincronamente. Criar um caminho compartilhado apropriado para o onboarding assíncrono. |
| `app/Services/AutomacaoFiscal/Portais/NfseNacionalPortal.php` | Driver do recurso `nfse_emitidas` já utiliza o acesso de emissão e confirma empresa/representação. O método `montarParams()` restringe o intervalo de consulta, truncando períodos cujo diff em dias excede 30. Enviar seis meses em uma só execução perderia parte do histórico. |
| `app/Console/Commands/AutomacoesDespacharCommand.php` | Já despacha automações agendadas usando parâmetros do recurso e modos de consulta. |
| `app/Services/AutomacaoFiscal/AgendaAutomacaoProximaExecucaoService.php` | Calcula próxima execução e períodos `mes_atual` e `mes_anterior`. Reutilizar na agenda regular. |
| `app/Jobs/AutomacaoFiscal/ExecutarAutomacaoPortalJob.php` | Job existente, com controle de concorrência por escritório. Preservar infraestrutura e limites existentes. |
| `app/Services/AutomacaoFiscal/ImportadorExtratoNfseService.php` | Persiste documentos fiscais por empresa e chave, registra coletas e identifica documentos pendentes de XML. Reaproveitar; reforçar deduplicação e escopo em novas operações. |
| `app/Models/DocumentoFiscal.php` | Acervo fiscal `documentos_fiscais` já possui chave, emissão, competência, partes, situação, valor, dados complementares e referência ao XML. |
| `app/Services/AutomacaoFiscal/NfseXmlDownloadService.php` | Recupera XML já existente na Central ou pelas APIs nacionais quando há certificado elegível. O download de XML pelo navegador está desativado devido ao CAPTCHA. Senha do portal isoladamente não autentica nas APIs. |
| `app/Services/Nfse/PreparacaoNfse.php` | `salvarServico()` aplica validações e persistência do serviço. Deve ser usado após a aprovação de uma sugestão. |
| `app/Models/Nfse/Tomador.php` e `PreparacaoNfse::salvarTomador()` | Cadastro existente com documento, nome e dados de contato/endereço; o service valida CPF/CNPJ e unicidade por empresa. Reaproveitar a validação e a persistência segura no fluxo de onboarding, adaptando a autorização para execução assíncrona. |
| `app/Models/Nfse/PerfilTributario.php` e `app/Services/Nfse/PerfisTributariosNfse.php` | Perfil contém dados tributários por escopo/serviço e vigência; já representa ISS, responsável pela retenção (não, tomador, intermediário, indefinido), alíquota e outras retenções. Avaliar extensão granular para tomador + serviço + contexto sem conflitar com a precedência existente. |
| `app/Services/Nfse/NotaPortalNfse.php` | Já valida o campo de retenção de ISS e alíquota da nota. Respeitar as validações e limitações dos canais de emissão; histórico não libera operações não suportadas. |
| `app/Models/Nfse/Servico.php` | Campos atuais: código, nome, descrição, código de tributação nacional e municipal, NBS, valor padrão e situação ativa. |
| `app/Services/Nfse/ChecklistPreparacaoNfse.php` | Já verifica requisitos de preparação e serviços. A carga histórica deve ser um auxílio visual, não uma autorização de emissão nem bloqueio indevido de cadastro manual. |

O repositório confirma o coletor do Portal Nacional (`nfse_nacional`) e os quatro modos de acesso. Outros portais devem seguir seus próprios drivers somente quando houver suporte confirmado. A documentação não pressupõe que todos os municípios, tipos de acesso ou notas antigas tenham recuperação completa garantida.

## 5. Regras de negócio

### RN01. Disparo do onboarding

O cadastro básico da empresa, sem acesso configurado, não dispara uma consulta externa. O disparo ocorre no primeiro salvamento de uma configuração de acesso válida localmente e disponível para consulta, independentemente de qual tela executou o service oficial de salvamento. O teste/autenticação remota ocorre no background, sem exigir outro clique do usuário. Se a empresa precisar ajustar o acesso, mostrar a pendência e retomar após a correção.

O salvamento do acesso e o provisionamento devem ser coerentes. Não exibir sucesso de provisionamento se a integração/carga não foi persistida; caso o dispatcher fique indisponível, preservar solicitação durável e permitir recuperação automática.

### RN02. Modalidade de acesso e credenciais

| Acesso configurado | Comportamento esperado |
|---|---|
| Certificado próprio | Reutilizar referência ao A1 vigente da empresa e conferir titular/documento. |
| Certificado representante | Reutilizar referência ao A1 autorizado do escritório; confirmar representação e vigência da procuração. |
| Senha própria | Consultar pelo portal suportado, com credenciais criptografadas da própria empresa. |
| Senha do representante | Consultar pelo portal suportado e confirmar representação do cliente. |
| Canal de emissão API com certificado | Usar o coletor de consulta suportado e a mesma identidade autorizada; canal de emissão e canal de consulta não precisam ser idênticos. |
| Acesso incompleto, inválido ou portal não suportado | Registrar pendência objetiva, sem criar resultado fictício ou tentar outro titular. |

Não duplicar senha, arquivo PFX ou chave privada nas tabelas de automação. Configuração de automação deve refletir ou referenciar o acesso oficial existente. A renovação/alteração feita na Central deve repercutir na automação, preservando preferências independentes da agenda.

Não contornar CAPTCHA, MFA ou controles do portal. Quando houver confirmação manual legítima, indicar a ação necessária ao usuário e permitir retomada.

### RN03. Automatização do vínculo e agenda

A empresa deve aparecer na área de Automação Fiscal com o portal correto e NFS-e emitidas configuradas automaticamente. O processo deve usar a estrutura `empresa_integracoes` + `empresa_integracao_recursos` + `agendas_automacao`, e não criar outra área de configuração.

- Se não existir integração ou recurso, criar com escopo do escritório e da empresa.
- Se existir, reaproveitar. Não duplicar cadastro nem reconfigurar NFS-e recebidas ou outros portais.
- Se existir uma agenda válida já escolhida pelo escritório, preservá-la.
- **Padrão proposto, sujeito à validação de produto:** na ausência de agenda, usar/criar uma agenda padrão compartilhável por escritório, ativa, diária, no horário de menor movimento (sugestão: 06h00, horário local do escritório). Utilizar as consultas de mês atual e anterior para atualizar cancelamentos e eventuais atrasos.
- Preservar uma pausa/desativação manual explícita. Não reativar agenda desabilitada só porque a senha foi editada.
- A primeira carga de seis meses é independente da recorrência: não esperar pela próxima execução diária.

### RN04. Intervalo inicial mínimo de seis meses

Proposta de definição: período contínuo, inclusivo, desde a data de configuração menos seis meses civis (sem overflow de mês), até a própria data de configuração. Usar o fuso do escritório e persistir a data de referência e as datas inicial/final, sem recalculá-las a cada retry.

Exemplo: cadastro em 18/12/2026 implica consulta de 18/06/2026 a 18/12/2026, inclusive. Mais que seis meses pode ser solicitado em funcionalidade futura, mas seis meses é o mínimo do onboarding padrão.

Dividir em subintervalos consecutivos de até 30 dias de calendário inclusivos (limite conservador compatível com o driver existente, verificar o contrato real durante implementação). Quando o portal exigir limites mensais, respeitar também essa fronteira. Não cortar silenciosamente o começo do período.

Exemplo de divisão em intervalos de até 30 dias, priorizando os mais recentes:

| Ordem | Início | Fim |
|---:|---|---|
| 1 | 19/11/2026 | 18/12/2026 |
| 2 | 20/10/2026 | 18/11/2026 |
| 3 | 20/09/2026 | 19/10/2026 |
| 4 | 21/08/2026 | 19/09/2026 |
| 5 | 22/07/2026 | 20/08/2026 |
| 6 | 22/06/2026 | 21/07/2026 |
| 7 | 18/06/2026 | 21/06/2026 |

Conferir fronteiras com algoritmo/testes de datas; intervalos acima são ilustrativos. A quantidade depende da data e das restrições do coletor. Nunca considerar somente seis requisições como prova de cobertura de seis meses.

### RN05. Carga histórica independente e idempotente

- Identificar uma carga inicial por operadora, empresa, portal e recurso emitidas.
- Gerar uma execução por intervalo via `AutomacaoExecucao`, com chave determinística e única por carga/intervalo. Não usar UUID aleatório de uma consulta manual para cada novo salvamento.
- Salvar novamente um acesso idêntico não cria outra carga, agenda ou execução equivalente.
- Alteração de credencial, renovação ou troca de modalidade retoma períodos ainda não concluídos; períodos válidos já importados não precisam ser refeitos, salvo ação explícita de atualização.
- Antes de rodar, revalidar o acesso atual, empresa, identidade e permissões. Jobs obsoletos não podem operar com a identidade de uma configuração substituída.
- Empresas com dados anteriores reaproveitam o acervo; só dispensar uma janela quando houver evidência confiável de consulta completa no período, não porque existe alguma nota naquele mês.
- Permitir reprocessar somente os intervalos com erro e, sob comando autorizado, atualizar um período novamente.
- Concorrência entre dois usuários ou cliques repetidos deve resultar em uma única carga inicial e uma única execução ativa por intervalo.

### RN06. Resultado e cobertura da consulta

Distinguir:
- sucesso com documentos;
- sucesso com zero documentos confirmado pelo coletor;
- dados parciais/incompletos;
- falha recuperável (indisponibilidade, timeout, limite temporário);
- pendência de credencial, procuração ou confirmação manual;
- falha técnica que exige investigação.

Somente considerar uma janela efetivamente coberta quando todas as páginas/partes foram coletadas e a identidade correta foi confirmada. Um retorno vazio ambíguo ou falha de layout não equivale a zero notas. A carga termina como completa apenas quando toda a cobertura obrigatória foi confirmada. Ausência de XML não apaga a evidência de que a listagem foi concluída; reportar a fase de enriquecimento separadamente.

### RN07. Armazenamento dos documentos

Utilizar a estrutura fiscal existente, preservando a origem, chave de acesso e situação oficial da NFS-e. Não criar uma nota nova de emissão a partir do documento histórico.

A Central deve consultar o acervo existente (ou uma projeção devidamente vinculada à chave) para apresentar o histórico e alimentar as sugestões. Se a listagem da Central for hoje baseada em `nfse_notas`, estender a leitura de forma controlada, distinguindo as notas recuperadas das notas originadas na Central. Não duplicar registros fiscais ou gerar rascunhos de emissão a partir da importação histórica.

Notas canceladas, substituídas ou inconsistentes devem ser preservadas para rastreabilidade, mas não ser base padrão para sugestão de serviço ativo. NFS-e recebidas não entram na inferência de serviços prestados.

### RN08. Recuperação dos XML e detalhes

O histórico básico pode trazer chave, número, data, valor, contraparte e situação, sem necessariamente trazer os códigos de serviço e a discriminação. Não inferir esses campos a partir de um valor financeiro isolado.

Após a importação de cada janela:
1. Reaproveitar o XML válido existente na Central/acervo.
2. Para documentos elegíveis, utilizar o pipeline existente de download por chave e APIs nacionais e armazenar o XML original em storage protegido.
3. Extrair somente os campos fiscais realmente disponíveis e validados.
4. Se o acesso for somente por senha, o XML pode não estar disponível pela API; aproveitar detalhes estruturados do coletor se forem confiáveis e oferecer orientação de certificado ou importação de XML para completar. Não declarar sucesso de enriquecimento onde há apenas listagem.
5. Controlar volume de downloads, concorrência e retries de maneira independente da consulta de listagens. Não refazer download já persistido, salvo solicitação/correção justificada.

A origem e qualidade do dado devem ficar visíveis na sugestão. Confirmar titular, chave e empresa antes do uso. Parsing XML seguro, sem entidades externas nem carregamento de DTD.

### RN09. Sugestões de serviços com base no histórico

Depois que houver documentos emitidos e detalhes utilizáveis, o sistema deve gerar sugestões de cadastros com:
- descrição original e descrição normalizada apenas para agrupamento;
- código de tributação nacional;
- código municipal quando informado e compatível;
- NBS quando presente;
- quantidade de notas únicas relacionadas;
- período observado e última emissão;
- valor mais frequente ou faixa observada, distinguindo preço eventual de valor padrão;
- exemplos de notas de origem e indicação de campos incompletos.

Agrupar prioritariamente por códigos fiscais, município e descrição de serviço normalizada. Não mesclar automaticamente serviços com códigos divergentes ou descrições materialmente diferentes. Descrições que variam por tomador, competência ou referência devem ser tratadas com cuidado, preservando a descrição original para conferência.

Comparar sugestões com `nfse_servicos` da empresa. Indicar «já cadastrado», «candidato a novo serviço» ou «revisão necessária». Não criar duplicidades por mudança superficial de descrição ou reaparecimento da nota.

O usuário poderá selecionar uma ou várias sugestões, abrir a prévia, ajustar os campos e confirmar. Utilizar `PreparacaoNfse::salvarServico()` e as validações do catálogo. Não definir automaticamente perfil tributário, alíquotas, NBS ausente, retenções ou valores padrão futuros como se fossem certos. Histórico é evidência para preparação, não regra fiscal definitiva.

### RN09A. Cadastro automático e enriquecimento de tomadores

Fazer parte da primeira versão do onboarding, aproveitando o acervo de NFS-e efetivamente emitidas pela empresa. Identificar a contraparte pelo CPF/CNPJ informado como tomador no documento, nunca pelo prestador ou intermediário.

- Extrair documento, nome/razão social, inscrição municipal, CEP, município/UF, logradouro, número, complemento, bairro, e-mail e telefone quando efetivamente disponíveis.
- Validar documento e campos obrigatórios. Criar automaticamente somente quando identidade e dados mínimos exigidos pelo cadastro existente forem inequívocos; dados opcionais ausentes não justificam inventar preenchimento.
- Comparar CPF/CNPJ normalizado no escopo da empresa e do escritório. Reutilizar o cadastro existente, inclusive quando estiver inativo, sem reativá-lo silenciosamente.
- Complementar apenas campos vazios com evidência confiável e consistente. Se houver divergência, preservar o cadastro atual e apresentar a informação histórica, a fonte e a data para revisão. Nunca sobrescrever endereço, nome, contato ou inscrição divergentes só porque a nota é mais recente.
- Vincular cada tomador às notas de origem. Para CPF/CNPJ ausente/inválido, identidade ambígua ou campos obrigatórios faltantes, gerar pendência e prévia para cadastro manual assistido.
- Reaproveitar as validações de `PreparacaoNfse::salvarTomador()`. Se esse método depender da sessão web, extrair a lógica comum de validação e persistência para serviço com contexto explícito e usuário autorizado revalidado no worker. Não simular sessão nem contornar permissões.
- Garantir idempotência e unicidade na criação concorrente, auditoria de origem automática e possibilidade de revisão. Não compartilhar dados entre empresas diferentes sem ação própria autorizada.

### RN09B. Perfil de retenção de ISS baseado no histórico

A análise deve ir além do cadastro isolado de tomadores e serviços. Identificar o **comportamento histórico da operação**, em especial as notas cujo ISS foi retido pelo tomador, utilizando campos estruturados do XML ou detalhes autorizados. Registrar, quando existentes, o responsável pela retenção, município de incidência/prestação, código de tributação nacional e municipal, tratamento do ISS, alíquota, base e valor do ISS, regime e período de vigência informado. Se o XML distinguir valores devido, retido e líquido, preservar a semântica original; não deduzir retenção exclusivamente pela diferença entre valores.

**Regra essencial:** admitir marcação padrão de retenção na empresa prestadora, no serviço e no tomador, além da exceção por combinação. Essas marcações são parâmetros operacionais de preenchimento, não afirmações de que todas as operações estão sujeitas à mesma condição fiscal. A evidência deve ser analisada na combinação empresa prestadora + tomador + serviço/código fiscal + município/contexto tributário + período, e pode recomendar um padrão mais amplo quando os casos comparáveis forem consistentes.

#### RN09B.1. Níveis de configuração e precedência

O escritório deve conseguir parametrizar a retenção no cadastro correspondente, sem repetir a configuração em todas as combinações. A principal rotina operacional é definir o padrão diretamente no tomador, quando esse padrão for aplicável às suas operações.

| Nível | Onde configurar | Aplicação |
|---|---|---|
| Empresa prestadora | Configuração fiscal/perfil geral da empresa | Valor padrão inicial quando não há regra mais específica. |
| Serviço | Cadastro/perfil do serviço | Tratamento padrão específico para o serviço. |
| Tomador | Cadastro/configuração fiscal do tomador dentro da empresa prestadora | Padrão de retenção daquele cliente, principal ponto de configuração operacional para o escritório. |
| Tomador + serviço | Exceção fiscal vinculada aos dois cadastros | Situação específica que prevalece sobre os padrões dos dois cadastros. |
| Nota fiscal | Preparação da nota | Ajuste pontual explícito, respeitando validações fiscais e autorização. |

**Precedência funcional proposta para a sugestão de preenchimento:** nota com ajuste explícito > regra tomador + serviço > padrão do tomador > padrão do serviço > padrão da prestadora. Se uma configuração estiver em «Herdar», continuar para o próximo nível. Distinguir «Não retido» explícito de «Herdar» e de «Indefinido/revisar». Usar as opções de responsável pela retenção já suportadas pelo perfil tributário (não, tomador, intermediário e indefinido), adaptando o estado de herança sem confundi-lo com ausência de retenção. No nível prestadora, sem regra aplicável, indicar configuração pendente ao invés de presumir ausência de retenção.

A precedência acima organiza os padrões de preenchimento; não substitui as regras fiscais aplicáveis nem permite ignorar conflito entre regras explícitas, mudança de contexto, vigência ou operação não suportada. Quando padrões divergirem, mostrar origem de ambos e exigir conferência ou configuração de exceção antes de assumir a retenção na emissão. Não alterar automaticamente o padrão da prestadora quando um tomador específico apresentar retenção, nem o padrão do tomador quando somente um serviço tiver condição diferente.

#### RN09B.2. Inferência e confirmação

1. Agrupar notas autorizadas com identidade e códigos compatíveis; excluir canceladas, substituídas e documentos inconsistentes da sugestão padrão.
2. Contabilizar notas com retenção pelo tomador, pelo intermediário, sem retenção explícita e sem informação suficiente. Ausência de dado não significa sem retenção.
3. Mostrar frequência, período, alíquotas efetivamente observadas e notas de origem. Se houver divergência, separar grupos por contexto justificável ou sinalizar revisão obrigatória, sem usar maioria simples como decisão fiscal.
4. Apresentar sugestão no nível mais abrangente comprovado pelas evidências comparáveis: padrão geral de prestadora, por serviço, por tomador (preferência operacional) ou exceção tomador + serviço. Uma ocorrência isolada ou histórico restrito a uma combinação não prova um padrão mais amplo. Vincular ao contexto e mostrar a abrangência proposta antes da confirmação. Exemplo: «8 de 8 notas comparáveis registraram retenção de ISS pelo tomador; alíquota histórica informada de 2%». O percentual é exemplo fictício, não recomendação tributária.
5. Após confirmação explícita por usuário autorizado, persistir a regra em estrutura compatível com os perfis tributários existentes, com escopo, vigência, origem, revisão, trilha de auditoria e precedência conforme RN09B.1. Avaliar suporte atual de escopo geral e por serviço; estender para tomador e combinação somente se necessário, evitando configurações fiscais concorrentes.
6. Na preparação de uma nova nota, resolver a regra confirmada e vigente aplicável ao contexto pelos níveis de RN09B.1, sugerir/preencher a retenção e informar de qual cadastro decorreu. Exibir a origem e permitir revisão antes da emissão. Não sobrescrever escolha explícita do operador. Se houver conflito, mudança de município, regime, código, vigência ou regra, exigir nova conferência.
7. Não alterar automaticamente perfil tributário já confirmado, não emitir notas e não afirmar que a retenção fosse devida legalmente com base no histórico. A aplicabilidade atual deve ser validada conforme a operação e as regras fiscais vigentes. Preservar bloqueios existentes para tratamentos ou canais não suportados.
8. Estender futuramente a mesma engenharia para IRRF, INSS, PIS, COFINS e CSLL quando houver evidência confiável, políticas de revisão e suporte do canal de emissão; não inferir obrigação a partir do histórico.

### RN09C. Sugestão de recorrências (evolução posterior)

Identificar combinações repetidas de tomador + serviço, frequência mensal, faixa de valor e data usual de emissão; apresentar ao usuário candidatos à recorrência, com notas de origem e variações. Se aprovado, permitir configurar a recorrência na rotina existente. Nunca ativar emissão automática ou registrar a obrigação tributária por mera repetição histórica.

### RN10. Onboarding progressivo

O usuário não fica impedido de cadastrar tomadores e serviços manualmente enquanto a carga está em execução. As primeiras sugestões podem aparecer assim que um período e seus detalhes estiverem disponíveis. Não exigir que todos os XML tenham sido obtidos para mostrar sugestões válidas derivadas de outros documentos.

### RN11. Empresas já cadastradas

A primeira ativação deve funcionar para novos cadastros e empresas existentes sem carga inicial registrada, quando salvarem um acesso válido na Central.

Para retroativar em massa, prever uma ação administrativa separada, com prévia da quantidade de empresas elegíveis, limite de concorrência e execução assíncrona. Não ativar automaticamente todas as empresas durante migration ou deploy. Preservar opt-outs e agendas existentes.

## 6. Arquitetura proposta

Manter o monólito Laravel/Livewire e a mesma infraestrutura de fila. Nomes abaixo são propostas, não classes já existentes.

### 6.1 Serviço de orquestração

`App\Services\Nfse\OnboardingAutomacaoNfse` (nome sugerido)

Responsabilidades:
- receber empresa e acesso persistido;
- garantir autorização e escopo;
- provisionar/atualizar integração e recurso emitidas de forma granular;
- resolver agenda padrão sem alterar preferências existentes;
- criar ou reutilizar carga histórica em transação;
- determinar intervalos compatíveis com o portal e registrar execuções idempotentes;
- solicitar despacho após commit ou registrar pendência para reconciliador;
- não autenticar diretamente no portal nem montar credenciais fora dos serviços especializados.

Ponto principal: `AcessoEmissaoNfse::salvar()`. Avaliar a composição da transação existente e tratar a diferença entre falha local e falha assíncrona. Não colocar efeitos externos dentro de listener de Eloquent sem controle de transação.

### 6.2 Estado persistente do onboarding

Avaliar a melhor representação com as tabelas existentes. Caso não exista hoje um agrupador durável suficiente, adicionar uma tabela pequena, por exemplo `nfse_cargas_historicas`, exclusivamente para acompanhar a carga e relacionar execuções já existentes. Não replicar documentos e logs.

Campos essenciais recomendados:
- ID, `empresa_operadora_id`, `empresa_id`, integração/recurso;
- data de referência, início e fim obrigatórios;
- origem do disparo e usuário responsável;
- estado agregado da coleta e do enriquecimento;
- referência de configuração vigente sem segredos;
- datas de início, conclusão e última atualização;
- contadores de janelas, documentos únicos e erros, derivados das execuções quando possível;
- chave única de negócio para a primeira carga.

Relacionar cada `AutomacaoExecucao` com o agrupador (FK opcional ou metadado controlado, conforme análise das consultas e migrations). Se criar FK, manter compatibilidade com execuções antigas e índices por tenant/empresa/carga. Usar `idempotency_key` já existente, com unicidade por operadora comprovada na migration. Evitar nova tabela de execução por intervalo se `automacao_execucoes` já cumprir essa função.

### 6.3 Despacho e processamento

Usar `AutomacaoExecucaoService` e `ExecutarAutomacaoPortalJob` no fluxo planejado. Estender de maneira compatível a criação de execução para identificar origem «onboarding NFS-e» (`gatilho` ou metadado explícito, conforme compatibilidade de filtros e autenticação). Se for criado novo gatilho, revisar todos os pontos que tratam `manual` e `agendado`, inclusive `NfseNacionalPortal::montarParams()` e `entradaParaConsulta()`.

Configurar execução realmente assíncrona na conexão suportada. O fake mode poderá simular o driver em testes, mas não deve descaracterizar a garantia de que a gravação do cadastro não espera a consulta. Jobs devem carregar IDs, jamais credenciais.

Reconciliar execuções persistidas sem job efetivamente despachado (falha entre commit e envio para fila). Usar reprocessamento controlado/reconciliador periódico com atomicidade, sem criar jobs duplicados. Não mudar a política global de retries sem avaliar impactos nas outras automações.

Executar janelas mais recentes primeiro, com ritmo compatível com o lock por escritório, timeouts e limites do portal. Limitar quantidade de execuções em paralelo. Nunca deixar uma grande carga monopolizar a fila indefinidamente. Isolar falha de uma janela para que outras possam progredir, salvo pendência de acesso comum a todas. Preservar capacidade para execução agendada e jobs normais de emissão.

### 6.4 Serviços de cadastro assistido e evidências tributárias

`App\Services\Nfse\SugestoesServicosHistoricosNfse` (nome sugerido)

Orquestra a leitura do acervo autorizado, extração e normalização dos dados disponíveis, agrupamento, detecção de correspondência com serviços existentes e construção da prévia. Deve aceitar somente empresa resolvida em tenant autorizado. A persistência de um serviço confirmado continua nas rotinas oficiais.

Adicionar também serviços de identificação/enriquecimento de tomadores e análise de padrões tributários, usando o mesmo acervo autorizado. Persistir o estado do cadastro automático e as pendências por identidade; registrar sugestões tributárias como evidências não confirmadas, separadas da configuração fiscal operacional. Avaliar o armazenamento mínimo para rastrear origem, combinações e vigência. O mecanismo de resolução dos perfis deve reconhecer apenas regras confirmadas e compatíveis com a operação atual.

Recomenda-se iniciar com geração determinística, sem IA obrigatória. Caso IA seja introduzida depois, usar somente os dados minimizados necessários, preservar o texto fiscal original, impedir que instruções presentes em descrições sejam executadas e nunca inventar códigos tributários. IA pode auxiliar a organização das descrições, não substituir validação fiscal.

## 7. Experiência do usuário

### 7.1 Certificados e acessos

Após salvar:
> Acesso salvo. A busca automática dos últimos seis meses de NFS-e foi solicitada. Você já pode continuar cadastrando os serviços.

Quando houver problema:
> A configuração foi salva, mas a consulta está aguardando a regularização do acesso. Revise a pendência e retome o processamento.

A Central deve confirmar somente o que ocorreu de fato. Se nem o provisionamento foi registrado, não apresentar uma mensagem de fila criada.

### 7.2 Visão geral / preparação da empresa

Incluir um bloco discreto «Histórico de NFS-e» com:
- situação: aguardando, consultando, parcial, concluído ou pendente;
- período obrigatório e intervalos concluídos/total;
- número de documentos únicos localizados;
- quantidade com detalhes/XML disponíveis;
- número de tomadores novos, complementados e que exigem revisão;
- número de sugestões de serviço e de parâmetros tributários disponíveis;
- último processamento e próxima consulta regular;
- ações «Acompanhar busca», «Retomar pendências» e «Ver serviços sugeridos», conforme permissões e estados.

Exemplo fictício:
> **Histórico de NFS-e** | 18/06/2026 a 18/12/2026  
> Consultando: 4 de 7 intervalos concluídos.  
> 124 notas localizadas, 91 com detalhes disponíveis, 3 serviços sugeridos.

A tela deve usar polling moderado ou estrutura de progresso já existente. Atualizar sem redirecionar nem interromper a edição atual. Evitar mensagens repetidas ou notificações por cada nota; se disponível, notificar uma vez quando concluída ou quando houver intervenção necessária.

### 7.3 Cadastro de serviços

Adicionar ação «Cadastrar a partir das notas emitidas» na aba Serviços da Central.

| Serviço identificado (exemplo fictício) | Código nacional | Notas únicas | Valor observado | Ação |
|---|---|---:|---|---|
| Consultoria administrativa | Conforme XML | 18 | R$ 2.500,00 a R$ 3.000,00 | Revisar e cadastrar |
| Manutenção de sistemas | Conforme XML | 9 | R$ 850,00 | Revisar e cadastrar |
| Serviço com dados incompletos | Não disponível | 4 | Variável | Completar dados |

A seleção abre os campos do cadastro atual, pré-preenchidos somente quando amparados no histórico. Mostrar exemplos de origem e divergências; permitir editar e cancelar antes de gravar. Mostrar sugestões não importáveis como pendência de informação, não habilitar confirmação com dados obrigatórios inválidos.

### 7.4 Tomadores e condições tributárias por operação

Na aba Tomadores, incluir acompanhamento dos cadastros automáticos e das divergências pendentes, com possibilidade de conferir notas de origem. Oferecer um campo de retenção padrão (com herança e possibilidade de exceção) nos cadastros de tomador e serviço e no perfil geral da prestadora. Exibir a relação observada e permitir confirmar a configuração no nível recomendado sem exigir que o usuário redigite a retenção de cada operação.

Exemplo ilustrativo (dados fictícios):

| Tomador | Serviço | Notas comparáveis | Retenção de ISS observada | Ação |
|---|---|---:|---|---|
| Empresa A | Serviço 01 | 8 | 8 retidas pelo tomador | Revisar regra |
| Empresa A | Serviço 02 | 4 | 4 sem retenção explícita, confirmada pelos dados | Revisar regra |
| Empresa B | Serviço 01 | 6 | 3 retidas e 3 não retidas | Conferir divergências |

Na confirmação, mostrar códigos, município, período, ocorrências e alíquota disponível; indicar «padrão histórico sugerido», «regra confirmada» ou «divergência». A regra aprovada deve aparecer na preparação da nota correspondente com aviso de origem. Permitir padrão no tomador para operações aplicáveis, com exceções por serviço e sinalização de divergências; uma condição identificada apenas em um serviço não fundamenta automaticamente um padrão global.

### 7.5 Rotina de automações fiscais

A configuração provisionada pela Central deve ser a mesma que aparece nas telas de empresas/recursos e agenda da Automação Fiscal. Exibir NFS-e emitidas ativa ou pendente, acesso proveniente da Central, agenda, execuções da carga inicial e execuções futuras. Não expor senha, certificado privado ou usuário completo. Alterações permitidas devem respeitar a fonte de verdade de acesso e as preferências da agenda.

## 8. Estados e tratamento de erros

| Estado da carga (proposto) | Condição | Ação do sistema |
|---|---|---|
| Aguardando acesso | Cadastro de acesso incompleto, inativo ou coletor indisponível | Orientar correção; não acessar portal. |
| Na fila | Solicitação e períodos registrados | Worker/reconciliador executa sem nova ação do operador. |
| Consultando | Há pelo menos uma janela em processamento | Atualizar progresso. |
| Parcial | Algumas consultas concluídas, outras falharam/estão pendentes | Manter documentos existentes; mostrar sugestões válidas e retentar o necessário. |
| Aguardando intervenção | Senha recusada, certificado expirado, procuração não confirmada, confirmação manual | Pausar novas tentativas dependentes da mesma credencial; solicitar ajuste. |
| Histórico concluído | Cobertura integral confirmada, inclusive meses sem notas | Manter registros de sucesso e agenda regular. |
| Enriquecimento parcial ou pendente | Listagem completa ou parcial, mas XML/detalhes ainda indisponíveis | Preservar o acervo e mostrar pendências separadas. |
| Interrompida | Empresa/integração desativada ou acesso revogado | Impedir novas consultas; preservar acervo e trilha. |

Para falhas transitórias, adotar retentativas limitadas e espaçamento progressivo, respeitando política do portal e worker. Para falha permanente de acesso, evitar novas chamadas repetidas sem mudança da condição. Identificar com código técnico e mensagem de usuário sanitizada.

## 9. Segurança, multi-tenancy e consistência

- Empresa operadora é o escritório (tenant); empresa é o CNPJ cliente. Toda operação deve carregar os dois identificadores e revalidar o vínculo.
- Reutilizar `OperadoraContext`, `BelongsToOperadora`, validações escopadas e autorização dos serviços existentes; não confiar apenas no seletor da sessão ou IDs recebidos pelo navegador.
- Worker deve revalidar operadora ativa, empresa ativa, usuário autorizado, vínculo, modalidade e titular. Revalidar também acessos revogados e procurações expiradas. Não usar um super_admin como identidade substituta para contornar uma permissão perdida.
- Acesso próprio nunca pode usar certificado de outro cliente. Representação exige escopo e confirmação legítimos.
- Não copiar credenciais em JSON de execução, logs, eventos, filas, cache ou telas. Preservar criptografia e storage privado; usar sanitização já existente.
- Manter trilha de quem configurou o acesso, criou a automação, solicitou reprocessamento e confirmou serviços.
- Locks e unicidade no banco devem proteger salvamentos simultâneos. Transações curtas; nenhuma autenticação remota sob lock de banco.
- Revisar unicidade de documentos e associação fiscal por empresa e chave; não somar a quantidade de todas as coletas se elas contêm a mesma nota.
- Remoção/inativação do acesso deve interromper consultas dependentes, sem apagar documentos ou serviços cadastrados previamente.
- Não iniciar emissão, cancelamento ou transmissão de DPS como parte do onboarding.
- Documentação contábil/fiscal original deve permanecer imutável; sugestões guardam apenas referências ou projeções autorizadas.

## 10. Plano incremental de implementação

Cada fase pode ser desenvolvida, revisada, testada e liberada separadamente, mas não deve ser considerada concluída se os critérios correspondentes estiverem apenas documentados.

### Fase 0 | Preparação técnica

**Registro de execução (18/12/2026):** base clonada `0ea58e143ee6e37beed63ed70649ee1e961666a5`, branch `feat/onboarding-automatico-nfse`. O acervo incremental do ADN incorporado em commit anterior foi identificado e será reaproveitado na etapa de enriquecimento. Ambiente local sem PHP, Composer, MySQL ou Docker; validação via GitHub Actions autorizada, sem deploy. Baseline do CI em https://github.com/fabiano-silva-dev/integrar/actions/runs/50342227434: 657 testes PHP aprovados, 15 falhas preexistentes. A homologação Docker já falhava. A confirmação do contrato no portal real permanece pendente.

- [x] Atualizar a branch `master` e registrar o SHA de início.
- [ ] Ler `AGENTS.md` se existir, todas as regras de `.cursor/rules/` relevantes, `docs/PLANO_CENTRAL_EMISSAO_NFSE.md` e documentação de automação fiscal.
- [ ] Conferir migrations, catálogo de portais/recursos, autorização de cada ação, contrato de períodos/paginação e políticas de fila.
- [ ] Mapear ambiente Docker e produção nativa, testes atuais e os coletores de detalhes/XML efetivamente disponíveis por modalidade.
- [x] Executar testes de referência antes das alterações.

**Entrega:** mapa técnico e baseline de testes, sem alterações de produção.

### Fase 1 | Provisionamento automático da automação

**Registro de execução (18/12/2026):** código inicial em `OnboardingAutomacaoNfse`, integrado ao salvamento do acesso; reusa integração/recurso, cria agenda compartilhada quando necessário, conserva pausas e sincroniza a modalidade sem copiar credenciais. As telas apresentam a origem do acesso e seu estado. Testes de regressão adicionados em `NfseOnboardingAutomacaoTenantTest`. Commit de provisionamento: `2c1b856287d65b4e9626637c034d4ec968e7a850`. CI https://github.com/fabiano-silva-dev/integrar/actions/runs/50343862223: sete testes novos aprovados; suíte PHP com 664 aprovados e as mesmas 15 falhas do baseline. Build frontend, runner e scripts aprovados. Docker/MySQL 5.7 bloqueado por default inválido na migration histórica `2026_12_01_104000_create_nfse_exportacoes`. Homologação visual e concorrência real ainda pendentes.

- [x] Implementar service de provisionamento granular integrado ao salvamento do acesso.
- [x] Garantir criação/reuso de integração do Portal Nacional e recurso emitidas.
- [x] Sincronizar a referência segura de acesso, modalidade e portal.
- [x] Vincular agenda válida existente ou padrão por escritório, preservando pausas explícitas.
- [x] Corrigir/adaptar o comportamento genérico que força certificado A1 ou desativa recursos omitidos.
- [ ] Exibir o provisionamento na rotina de automações e registrar auditoria.
- [ ] Validar salvamento repetido, mudança de modalidade e conflitos simultâneos.

**Critério de aceite:** salvar uma configuração válida na Central deixa NFS-e emitidas configurada na rotina de automações, sem novo cadastro manual nem efeito em outros recursos.

### Fase 2 | Primeira carga de seis meses em background

**Registro de execução (18/12/2026):** implementação inicial de `CargaInicialNfse` na mesma branch. Janela inicial fixa por integração, intervalos inclusivos de até 30 dias, execuções duráveis e chave idempotente. Usar a fila database já instalada, com gravação atômica do job e estado após a transação do acesso. O scheduler reconcilia períodos ainda pendentes a cada cinco minutos. A carga é sequencial por escritório e suspende as próximas janelas da empresa quando houver falha ou cobertura parcial; alteração do acesso permite retomar períodos não concluídos. A consulta real não é substituída por resultados do modo simulado. Coletor diferencia retorno vazio explícito, total confirmado e cobertura não comprovada. Testes específicos acrescentados para período, reenvio, pausa, falha de despacho, fila persistida e retorno vazio, além de fixtures de paginação no Chromium. **Evidência:** commit `1861b3176c481c548741d174dc6e64475e9e3dfb`; CI https://github.com/fabiano-silva-dev/integrar/actions/runs/50345729822. Todos os 14 testes de `NfseOnboardingAutomacaoTenantTest` e o teste unitário `CargaInicialNfseTest` passaram. Suíte PHP: 672 aprovados (5663 asserções) e as mesmas 15 falhas do baseline. O runner passou, inclusive quatro novos cenários reais no Chromium contra portal simulado: paginação completa, página repetida, total não informado e estado vazio não confirmado. O frontend e os scripts passaram. As caixas assinaladas abaixo correspondem ao código e aos testes específicos executados, não à homologação no portal real. A concorrência real, retomada manual independente da edição de acesso e a cobertura efetiva em portal real ainda precisam ser verificadas.

- [x] Implementar cálculo do período inclusivo e divisão por limites de cada coletor.
- [x] Persistir identificador da carga e execuções por intervalo usando estrutura existente.
- [x] Despachar após commit via fila `automacoes`, com recuperação de falha de despacho.
- [x] Priorizar períodos recentes e limitar concorrência.
- [x] Reutilizar o driver e importador de extrato fiscal atuais.
- [x] Registrar janela vazia confirmada, cobertura incompleta ou falha.
- [x] Implementar retomada de períodos pendentes e idempotência.

**Critério de aceite:** após salvar acesso válido, a consulta ocorre sem ação adicional. Todos os dias do intervalo obrigatório são cobertos sem truncamento, inclusive quando há zero notas, e não há duplicidade ao salvar novamente.

**Pendências da homologação:** executar com múltiplos workers/salvamentos simultâneos; verificar autenticação e cobertura de uma empresa autorizada no portal real; disponibilizar reprocessamento explícito de intervalos falhos sem exigir alteração do acesso (fase 5). O importador já enfileira o XML elegível; a fase 3 deve concluir a visibilidade do acervo da Central e o acompanhamento do enriquecimento, sem duplicar documentos.

### Fase 3 | XML e histórico disponível na Central

- [x] Reutilizar pipeline de XML da Central e Automação Fiscal.
- [ ] Confirmar possibilidade de obter detalhes por senha e por certificado, sem prometer cobertura não suportada.
- [x] Acionar enriquecimento assíncrono após cada importação.
- [x] Expor acervo histórico na Central com origem clara, sem converter em rascunho ou emitir nota.
- [ ] Consolidar notas únicas, quantidade de XML válidos e pendências por tipo.
- [ ] Garantir que cancelamentos/substituições posteriores atualizem a situação do acervo.

**Critério de aceite:** documentos importados são localizáveis via Central e acervo fiscal, com XML quando autorizado e disponível; limitações de detalhes ficam visíveis.

### Fase 4 | Tomadores, serviços e padrões tributários (primeira versão)

- [ ] Extrair campos fiscais e dados cadastrais dos detalhes/XML disponíveis.
- [x] Cadastrar automaticamente tomadores elegíveis e deduplicar pelo documento normalizado no escopo da empresa.
- [x] Complementar campos vazios com evidência consistente; criar pendência para dados divergentes ou incompletos.
- [ ] Identificar retenção do ISS, responsável, alíquota e demais elementos explícitos por combinação tomador, serviço e contexto.
- [ ] Implementar prévia e confirmação das regras tributárias da prestadora, serviço, tomador e combinação; reutilizar/estender perfis existentes com vigência, herança, precedência e tratamento de conflitos definidos.
- [ ] Pré-preencher a futura preparação de nota apenas com regra confirmada, compatível e vigente; não emitir automaticamente.
- [x] Agrupar serviços com critérios conservadores e rastreáveis.
- [x] Comparar com os serviços já cadastrados.
- [ ] Implementar ação e prévia no cadastro de serviços da Central.
- [x] Permitir selecionar, ajustar e confirmar sugestões individuais ou múltiplas.
- [x] Validar os campos usando a rotina de cadastro e catálogo existentes.
- [ ] Atualizar sugestões sem duplicação após novas consultas.

**Critério de aceite:** tomador elegível de uma nota importada é cadastrado automaticamente, sem duplicação; o usuário consegue cadastrar um serviço e revisar/confirmar a retenção no contexto previsto. Duas operações do mesmo tomador com retenções diferentes não são tratadas como uma única regra global.

### Fase 5 | Acompanhamento, recuperação e agenda definitiva

- [x] Exibir progresso e ações de retomada na Central.
- [ ] Unificar visão das execuções na rotina de automações fiscais.
- [x] Evidenciar diferenças entre listagem completa e enriquecimento parcial.
- [ ] Tratar credencial expirada, acesso revogado, falha temporária, timeout, portal que exige intervenção e fila indisponível.
- [ ] Confirmar manutenção regular do mês atual/anterior sem conflito com carga inicial.
- [ ] Homologar experiência desktop/mobile, troca de empresa e navegação durante execução.
- [ ] Avaliar ativação assistida para empresas anteriores e procedimento de rollout.

**Critério de aceite:** o usuário consegue acompanhar as pendências e corrigi-las na Central; o sistema mantém o histórico atualizado e não exige abrir a rotina de automações para operações normais de onboarding.

## 11. Matriz mínima de testes

| ID | Caso | Resultado esperado |
|---|---|---|
| T01 | Cadastrar empresa sem acesso | Nenhuma consulta externa iniciada. |
| T02 | Salvar certificado próprio válido | Integração e recurso emitidas criados/reusados; carga enfileirada. |
| T03 | Salvar certificado do representante | Empresa representada corretamente; sem uso de titular indevido. |
| T04 | Acesso por senha própria/representante | Consulta pelo portal suportado; credencial não duplicada; limitações de XML reportadas. |
| T05 | Canal API com A1 | Consulta utiliza acesso válido, sem confundir canal de emissão com coletor. |
| T06 | Salvar novamente configuração igual; teste concorrente | Mesma carga e integrações, sem duplicidade. |
| T07 | Cadastro em 31 de mês; fevereiro e ano bissexto | Seis meses civis completos, sem lacunas, sobreposição ou overflow. |
| T08 | Simular sete janelas ou número variável | Cada requisição respeita o limite; cobertura integral comprovada. |
| T09 | Portal retorna zero notas com confirmação | Janela concluída; não gerar sugestão vazia nem erro falso. |
| T10 | Portal retorna falha/resultado parcial/página não coletada | Não marcar cobertura completa; reprocessamento controlado. |
| T11 | Credencial rejeitada, vencida ou procuração sem permissão | Pendência explícita; sem repetição indiscriminada e sem acessar outra empresa. |
| T12 | Trocar credencial enquanto há jobs | Jobs revalidam configuração; retomam períodos faltantes apenas. |
| T13 | Empresa/operadora inativada ou autorização revogada | Worker não consulta; acervo não é apagado. |
| T14 | Falha após commit antes do despacho | Reconciliador recupera execução sem duplicidade. |
| T15 | Importar documento já existente/repetido | Uma única nota lógica; dados e XML anteriores preservados. |
| T16 | XML previamente armazenado e XML pendente | Reutilização do primeiro; encaminhamento só dos elegíveis pendentes. |
| T17 | XML com chave/empresa divergente ou malformado | Rejeitar uso; não gerar sugestão contaminada. |
| T18 | NFS-e recebida ou cancelada | Não utilizar como evidência padrão de serviço ativo prestado. |
| T19 | Agrupar casos semelhantes e códigos diferentes | Agrupar só equivalentes; preservar divergências e origem. |
| T20 | Aprovar sugestão, repetir consulta e aprovar novamente | Serviço validado e sem duplicidade. |
| T21 | Empresa com agenda e outros recursos preexistentes | Preservar agenda, parâmetros, pausas e demais recursos. |
| T22 | Operador, admin, gerente, super_admin e tenant adversário | Permissões atuais preservadas; nenhuma leitura/escrita cruzada. |
| T23 | Salvar acesso durante worker parado; retomar worker | Interface retorna sem travar; solicitações persistidas recuperadas. |
| T24 | Agenda consulta mês atual/anterior após carga | Atualização recorrente sem reexecutar histórico integral. |
| T25 | Verificação no navegador de cadastro, progresso e serviços | Sob dados simulados, tela responsiva e utilizável durante os jobs. |
| T26 | Ambiente com segredo/credencial de teste | Logs, payloads da fila e artefatos públicos não incluem segredos. |
| T27 | Tomador novo com documento válido e campos mínimos | Cadastro automático com origem auditável. |
| T28 | Tomador já cadastrado, repetição ou concorrência | Reutilização; nenhuma duplicação ou reativação silenciosa. |
| T29 | Tomador com campo vazio e dado histórico consistente; endereço divergente | Completar somente vazio; preservar divergência e solicitar revisão. |
| T30 | Documento de tomador ausente/inválido ou intermediário confundido com tomador | Não cadastrar automaticamente; pendência para revisão. |
| T31 | Mesmo tomador, serviços distintos, um com ISS retido e outro sem | Sugestões separadas por contexto, sem flag global. |
| T32 | Mesmo serviço para tomadores/municípios distintos | Não propagar a retenção de uma operação para outra. |
| T33 | Retenção ausente, pelo intermediário ou evidências divergentes | Distinguir ausência de informação de não retenção e exigir revisão quando necessário. |
| T34 | Alíquota ou retenção divergente em datas/regimes distintos | Preservar vigência e evidência; não inferir regra pela maioria. |
| T35 | Confirmar regra de retenção e preparar nota correspondente | Pré-preenchimento da regra vigente, origem e revisão; nenhuma emissão automática. |
| T36 | Perfil existente, regra confirmada concorrente ou contexto mudado | Não sobrescrever parâmetro confirmado; validar precedência e sinalizar conflito. |
| T37 | Recorrências sugeridas (fase futura) | Identificar padrão sem agendar emissão automaticamente. |
| T38 | Prestadora com padrão confirmado de retenção e cadastros específicos em herança | Sugerir padrão da prestadora para operação aplicável; apresentar origem. |
| T39 | Serviço com regra específica e tomador sem padrão explícito | Usar padrão do serviço aplicável; não confundir herança com ausência de retenção. |
| T40 | Tomador com padrão confirmado em operações aplicáveis | Sugerir padrão do tomador; divergência com serviço exige conferência. |
| T41 | Tomador com padrão retido, mas combinação específica confirmada não retida | Aplicar exceção contextual acima do padrão, validando vigência e condições. |
| T42 | Ajuste explícito no rascunho ou regra indefinida | Preservar ajuste autorizado; indefinido exige revisão. Não presumir não retenção. |
| T43 | Histórico retido exclusivamente para um serviço do tomador | Não promover automaticamente a evidência para todos os serviços nem para toda a prestadora. |

Adicionar testes novos (por exemplo, `NfseOnboardingAutomacaoTenantTest` e testes unitários de particionamento/agrupamento) e executar regressões nas suítes existentes:
- `NfseAcessoSimulacaoTenantTest`, `NfseValidacaoPortalTenantTest`, `NfseCentralTenantTest`, `NfsePreparacaoTenantTest`;
- `TenantAutomacaoFiscalDespachoTest`, `TenantAutomacaoFiscalFilaTest`, `TenantAutomacaoFiscalNfseXmlTest`, `TenantAutomacaoFiscalParametrosTest`, `TenantAutomacaoFiscalTest`;
- `NfseDocumentosAutorizadosTenantTest` e testes dos catálogos fiscais.

Executar suíte integral PHP, build Vite se houver mudança de interface, validação do runner se alterado e testes Chromium da Central. A homologação real do portal exige empresas e acessos autorizados em condições controladas; testes fake não são evidência de consulta fiscal real em produção.

## 12. Deploy e operação

1. Realizar migrations somente se necessárias e após validação em MySQL 5.7. Usar campos/índices compatíveis com dados legados.
2. Avaliar índices, locks e volume antes de liberar a carga em empresas numerosas.
3. Manter fila existente e rotina `automacoes:despachar`. Verificar timeout, retry_after, execução do scheduler, conectividade do runner e reconciliação.
4. Aplicar regras do repositório sobre reinício dos workers após mudanças em PHP/jobs/services ou runner da fila automacoes. Validar ambiente de desenvolvimento e comprovar que o worker novo está ativo. Em produção, seguir o procedimento nativo systemd e script oficial de atualização, com autorização de deploy.
5. Liberar inicialmente com empresas piloto e uma chave de configuração/controle de ativação de onboarding, se justificada. Não confundir desligar o onboarding com parar todas as automações.
6. Monitorar primeiros cadastros, histórico recuperado, erros de autenticação, latência da fila e quantidade de sugestões. Ajustar limites com evidência operacional.
7. Em caso de rollback, interromper novos onboardings e preservar histórico, documentos legítimos e serviços já confirmados; impedir execução de jobs incompatíveis com a versão restaurada.

**Indicadores recomendados:** tempo do salvamento do acesso até primeira janela consultada; proporção de empresas com cobertura inicial completa; proporção de documentos com dados suficientes; taxa de sugestões aprovadas; tempo até primeiro serviço cadastrado; falhas por modalidade/portal; fila e retries.

## 13. Decisões pendentes e premissas

| Item | Proposta inicial |
|---|---|
| Definição de seis meses | Seis meses civis retroativos, incluindo hoje, e não apenas os seis meses-calendário encerrados. |
| Prioridade de execução | Janelas mais recentes primeiro para liberar rapidamente sugestões. |
| Agenda padrão | Diária, sugestão 06h00 no fuso do escritório, reaproveitando agenda já configurada. |
| Manutenção de histórico | Mês atual e anterior, sem recarregar automaticamente os seis meses todos os dias. |
| Escopo dos documentos | NFS-e emitidas pelo cliente; não ativar recebidas por padrão. |
| Cadastro de tomadores | Automático com identidade válida e dados suficientes; complementação de vazios e revisão de divergências. |
| Criação de serviços | Assistida, com revisão e confirmação explícita, nunca cadastro fiscal definitivo silencioso. |
| Retenção de ISS | Padrões por prestadora, serviço e principalmente tomador, exceções por tomador + serviço e ajuste na nota. Evidência contextual, herança, precedência, vigência e confirmação explícita. |
| Recorrências | Sugestão futura, sem ativação automática da emissão. |
| Portais distintos | Portal Nacional como primeiro suporte confirmado; outros mediante driver homologado. |
| Empresas existentes | Ativação ao salvar acesso; expansão em lote apenas sob ação administrativa controlada. |

São decisões de projeto recomendadas, ainda não validações de produção. A periodicidade e o horário podem ser ajustados sem alterar o objetivo principal. A disponibilidade de XML, detalhes estruturados, períodos e autenticação deve ser confirmada em homologação por portal/modalidade.

## 14. Definição de pronto

Considerar a melhoria entregue somente quando:
- [ ] Configurar uma empresa na Central cria/reaproveita a automação correspondente sem cadastro repetido.
- [ ] A primeira carga é iniciada automaticamente e processada de forma assíncrona.
- [ ] A cobertura dos seis meses é verificável, sem truncamento e sem depender da quantidade de notas retornadas.
- [ ] O acervo fiscal está disponível para uso na Central, com rastreabilidade e sem duplicidade.
- [ ] Tomadores elegíveis são cadastrados automaticamente, sem duplicação; divergências permanecem para revisão.
- [ ] Sugestões de serviços podem ser revisadas e confirmadas segundo as validações atuais.
- [ ] Padrões históricos de retenção de ISS são identificados por operação e podem ser confirmados no nível prestadora, serviço, tomador ou combinação, com herança, vigência, origem e precedência; conflitos exigem revisão e não alteram automaticamente regras fiscais de outras operações.
- [ ] Há progresso, pendências e retomada controlada.
- [ ] A agenda mantém a consulta regular, respeitando configuração existente.
- [ ] Segurança, isolamento, idempotência, testes de regressão e homologação de navegação foram comprovados.
- [ ] Evidências de testes reais e limitações de portal foram registradas, sem afirmar homologação de casos não executados.

**Histórico de revisão:** v1.1 incorpora a aprovação do cadastro automático de tomadores, a identificação contextual de retenção do ISS e o cadastro assistido de padrões fiscais. v1.2 inclui padrões de retenção por prestadora, serviço e tomador, exceções por combinação, herança e precedência funcional proposta, preservando a revisão humana.

**Instrução para execução:** implementar em etapas, priorizando fases 1 e 2, entregando evidências e registrando as decisões tomadas. Não executar commit/push ou modificar produção sem autorização específica.


### Registro incremental | Acompanhamento do onboarding (19/12/2026)

- Estado compartilhado, somente leitura, derivado de acesso, automação e execuções persistidas; feedback após salvar, indicador Livewire independente na Central e link direto ao acervo.
- Exibição de cobertura real, datas de registro/início/atualização/conclusão da consulta e alertas de simulação, procuração/certificado, worker local e ausência de avanço. Ausência de atualização não é prova de interrupção. A conclusão da consulta não equivale à conclusão do enriquecimento.
- Regressão adicionada para distinguir fila, execução, simulação, cobertura parcial e sucesso. Validação de testes e build depende do CI e homologação local. Ainda pendentes: notificação de conclusão com deduplicação, métricas cadastrais/tributárias detalhadas, diagnóstico por heartbeat de scheduler/worker, e homologação desktop/mobile e portal real.


### Registro incremental | Notificações e preparação documental

- A campainha existente inclui a preparação histórica após cobertura integral e ausência de documentos em processamento, inclusive XML elegível ainda sem análise cadastral. Indicadores do intervalo histórico; documentos sem data impedem conclusão enquanto não preparados. Notificação destinada ao usuário atualmente responsável pelo acesso, leitura persistida por escritório, empresa, usuário e fim da carga. Não implica aprovação tributária ou emissão habilitada.
- Interface distingue consulta concluída de recuperação documental pendente. Corrigida a definição de `expira_em` na migration histórica de exportações para permitir criação em MySQL 5.7 (`DATETIME` sem default implícito inválido); instalações já migradas não são alteradas.
- CI anterior: 699 aprovados, duas falhas preexistentes em conferência/importação, frontend e runner aprovados; Docker bloqueado na migration de exportações. Nova regressão adicionada, ainda sem execução confirmada. Heartbeat operacional e homologação real permanecem pendentes.


### Registro incremental | Monitoramento e evidências tributárias

- Reutilizado o `MonitorFila` existente: sinal recente da conexão database e fila automacoes, preservando filas assinadas durante execução de jobs. O agendador registra o último despacho agendado bem-sucedido; alertas após 12 minutos sem confirmação. A falta de sinal não comprova parada; requer cache compartilhado entre processos. Exibe também alerta se `retry_after` não exceder timeout de 900 segundos.
- Resumo tributário sob demanda no acervo, sem análise repetida a cada polling: notas elegíveis, retenção explícita/indefinida, alíquota aplicada/declarada, contextos comparáveis e divergências; não confirma regras nem interpreta ausência como não retenção. As regras registradas não equivalem a regras vigentes. Mantida a revisão humana.
- CI do commit anterior: teste de notificação aprovado, frontend/runner/scripts aprovados, duas falhas antigas de ordem de chaves em JSON MySQL e regressão no texto vazio de exportações. Corrigidas comparações estritas após normalização de objetos (listas preservadas), e restaurada mensagem de exportações. Incluídos testes de sinais e evidências. Execução deste commit ainda depende de CI; homologação do portal real, worker/scheduler no ambiente local e navegador continuam dependentes de ambiente autorizado.

## Diagnóstico pela Fila de processamento

Em Administração, filtre por empresa. A contagem de XMLs na fila usa jobs database identificados pelo documento e escritório. Reserva indica que o worker recebeu a tarefa. O acervo pode divergir temporariamente durante mudanças de estado. A verificação de cinco em cinco minutos depende do agendador. A conclusão de um XML também pode disparar o próximo. O aviso de 15 minutos sem resultado é indicativo.

O monitor guarda os últimos 50 eventos de XML em cache por empresa e escritório, com expiração após sete dias sem gravação. O registro começa com os workers atualizados. A limpeza do cache remove esses eventos. As últimas sete janelas mostram a tentativa atual. A retomada exige a empresa selecionada e permissão de emissão. Ela recoloca falhas e pendências de acesso em espera e tenta despachar um XML da empresa, respeitando bloqueios. Não libera reservas nem repete consultas históricas.
