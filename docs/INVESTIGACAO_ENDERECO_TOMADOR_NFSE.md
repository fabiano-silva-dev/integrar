# Endereço do tomador na NFS-e Nacional: quando é obrigatório

**Versão:** 0.4 | 24/12/2026
**Situação:** decisões E-1 a E-5 aprovadas pelo escritório conforme as sugestões (24/12/2026); regra implementada (seção 6). Não equivale a parecer fiscal.
**Pedido:** melhorias do Emissor Virtual, item 2 (24/12/2026). Ver `PLANO_EVOLUCAO_ATENDIMENTO_EMISSOR_VIRTUAL.md`.
**Base de código:** commit `11b53b1`.

## 1. Conclusão

Na NFS-e Nacional (DPS leiaute 1.01, emitente prestador), o endereço do tomador **não é obrigatório por padrão**. Ele passa a ser obrigatório em quatro situações, todas definidas por regras de rejeição do Anexo I:

| # | Situação | Regra (código de rejeição) |
|---|---|---|
| 1 | ISS retido pelo tomador (`tpRetISSQN = 2`) | E0237 e E0241 |
| 2 | ISS devido no município do tomador pelo código de tributação nacional. Na tabela oficial, só o subitem 17.05.01 (fornecimento de mão de obra) | E0241 e E1321 |
| 3 | IBS/CBS informado como devido e o cIndOp indica como local da operação o **endereço do tomador/adquirente** (ex.: 100301, "demais serviços, em operações onerosas") | E0239 |
| 4 | IBS/CBS informado como devido, destinatário igual ao tomador (`indDest = 0`) e o cIndOp indica como local o **endereço do destinatário** | E0243 |

Fora dessas situações o endereço é **facultativo**. Para tomador estrangeiro (NIF), o endereço no exterior é sempre obrigatório (E0242), mas o sistema hoje só emite com CPF ou CNPJ.

**Os serviços do pedido se enquadram como dispensáveis, desde que o perfil tributário esteja coerente.** Consulta médica e odontológica, fisioterapia, estética, salão e barbearia têm o ISS no estabelecimento do prestador (LC 116). No IBS/CBS, são "serviço prestado fisicamente sobre a pessoa" (cIndOp 030101, local do prestador). Oficina é "serviço sobre bem móvel" (050101, local do prestador). Sem retenção de ISS, o endereço é dispensável.

O que decide não é o tipo de negócio, e sim **o que está no perfil tributário da nota**: retenção, código de tributação e cIndOp. Por exemplo, uma clínica com perfil em 100301 (demais serviços) passa a exigir endereço quando informa IBS/CBS.

**Quando o endereço vai na DPS, ele precisa ser completo e coerente.**
- O schema exige logradouro, número, bairro, município e CEP.
- O CEP precisa pertencer ao município (E0653).
- O município precisa ser o do cadastro CPF/CNPJ na Receita na data da competência (E0244/E0245). Essa conferência está em produção na Sefin Nacional desde 08/12/2026 (NT 009, item 2.10).

Um endereço digitado errado pode, portanto, rejeitar uma nota que nem precisava dele.

## 2. Fontes

| Fonte | Versão | Onde |
|---|---|---|
| Schema da DPS (`DPS_v1.01.xsd`, `tiposComplexos_v1.01.xsd`) | 1.01 (produção e produção restrita) | `resources/nfse/xsd/` |
| Anexo I: leiaute e regras de negócio da DPS/NFS-e, abas "RN DPS_NFS-e", "MUN.INCID_INFO.SERV_ISSQN" e "CÓDIGO_INDICADOR_OPERAÇÃO_IBS" | v1.01, 24/11/2026 (sha256 `cf4d1d36daae5600…`), no repositório | `resources/nfse/oficiais/anexo_i-sefin_adn-dps_nfse-snnfse_prodrest-v1-01-20261124.xlsx` |
| Anexo I em produção | v1.02, 10/12/2026 (alterado em 16/12/2026). Comparado com o v1.01: as regras E0235 a E0245, E0653 e E1321, a tabela de incidência do ISS e a aba de cIndOp são **idênticas** | gov.br/nfse, documentação técnica (não está no repositório) |
| NT 009 v1.01, item 2.10: validação dos endereços do tomador e do destinatário contra o cadastro CNPJ/CPF | 11/09/2026, publicada em 01/10/2026; em produção desde 08/12/2026 (cronograma da NT 009) | https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/rtc/nota-tecnica-009-se-cgnfs-e-v-1-01.pdf |
| Perguntas frequentes da NFS-e (itens 4.5, 4.7 e 7.1) | v1.5, 23/11/2026. A própria página avisa que foi elaborada com auxílio de IA: usada só como apoio | https://www.gov.br/nfse/pt-br/perguntas-frequentes |
| Anexo VII: cIndOp do IBS/CBS (NT 009) | v1.03.00 (sha256 `95f30a44ee94adee…`) | `resources/nfse/oficiais/anexovii-indop_ibscbs_v1-03-00-nt009.xlsx` |
| Anexo C: cIndOp, catálogo usado pelos perfis | v1.01, 22/01/2026 (sha256 `44fb74bb56708f8d…`) | `resources/nfse/catalogos/indop-anexo-c-v1.01-20260122.csv` |
| LC 116/2003, art. 3º e 6º (texto compilado) | Lido em 24/12/2026 | https://www.planalto.gov.br/ccivil_03/leis/lcp/lcp116.htm |
| LC 214/2025, art. 11 (texto compilado, com a LC 227/2026) | Lido em 24/12/2026 | https://www.planalto.gov.br/ccivil_03/leis/lcp/lcp214.htm |

Os anexos e XSDs do repositório foram baixados antes desta investigação. O que foi conferido na web está nas linhas acima; o que ficou sem confirmação está na seção 8.

## 3. Regras oficiais

### 3.1 Schema (estrutura)

- `infDPS/toma` (tomador) é opcional (`minOccurs="0"`).
- `toma/end` (endereço) é opcional.
- Se `end` for enviado, `endNac/cMun`, `endNac/CEP`, `xLgr`, `nro` e `xBairro` são obrigatórios; só `xCpl` (complemento) é opcional. Endereço parcial não passa no schema.

### 3.2 Regras de negócio do Anexo I sobre o endereço do tomador (emitente prestador, `tpEmit = 1`)

| Código | Regra | Executada nos emissores nacionais (API Sefin, Web, App) |
|---|---|---|
| E0237 | ISS retido pelo tomador (`tpRetISSQN = 2`): endereço nacional obrigatório | Sim |
| E0241 | Endereço obrigatório se o código de tributação indicar incidência no município do tomador **ou** houver retenção do ISS | Sim |
| E0239 | IBS/CBS obrigatório (`ind_IBSCBS = 1`, pela calculadora) **e** cIndOp com local no endereço do tomador/adquirente: endereço obrigatório | Sim |
| E0243 | Mesmo caso, com `indDest = 0` e cIndOp com local no endereço do destinatário | Sim |
| E0235 | Tomador com CNPJ: endereço obrigatório | **Não**: só na recepção de notas compartilhadas por municípios com emissor próprio (ADN) |
| E0238 / E0653 | Município do IBGE válido; CEP existente e do mesmo município | Sim |
| E0244 / E0245 | Município do endereço igual ao do cadastro CNPJ/CPF na competência | Sim. A planilha não marca onde a regra é executada, mas a NT 009 (item 2.10) diz que a Sefin Nacional rejeita, para todos os subitens, a DPS cujo município diverge do cadastro. Em produção desde 08/12/2026 |
| E0242 | Tomador com NIF (exterior): endereço no exterior obrigatório | Sim |
| E0236 | Emitente tomador (`tpEmit = 2`): o endereço do tomador não deve ser enviado | Sim (não se aplica: o sistema emite como prestador) |

### 3.3 Incidência do ISS por código de tributação (aba "MUN.INCID_INFO.SERV_ISSQN")

- 276 códigos: estabelecimento do prestador (EP).
- 57 códigos: local da prestação (LP), por exemplo construção civil (07.02 a 07.19), vigilância (11.xx), eventos (12.xx), 14.14, transporte municipal (16.xx), 17.10, 20.02, 20.03 e 22.01. Nesses, o que conta é o município da prestação (`cLocPrestacao`), não o endereço do tomador.
- Nenhum código marcado como estabelecimento do tomador (ET), exceto o 17.05.01. A regra própria dele (E1321) usa o município do endereço do tomador.
- Saúde (04.xx), estética e beleza (06.xx), veterinária (05.xx) e conserto de veículos (14.01) estão em EP.

### 3.4 Local da operação no IBS/CBS (cIndOp)

| cIndOp | Operação | Local (NT 009, Anexo VII v1.03.00) | Exige endereço do tomador quando o IBS/CBS é devido? |
|---|---|---|---|
| 030101 | Serviço prestado fisicamente sobre a pessoa ou fruído presencialmente por pessoa física (LC 214, art. 11, III) | Estabelecimento do fornecedor | Não |
| 030102 | Idem, prestado fora do estabelecimento | Local da prestação | Não (usa `cLocPrestacao`) |
| 050101 | Serviço prestado fisicamente sobre bem móvel material (art. 11, V) | Estabelecimento do fornecedor | Não |
| 050102 | Idem, fora do estabelecimento | Local da prestação | Não |
| 020101 a 020401 | Bem imóvel e serviços sobre imóvel | Localidade do imóvel | Não |
| 100101, 100301, 100501 | Demais serviços/bens em operações onerosas (art. 11, X, "a", 1) | Domicílio principal do adquirente | **Sim** (E0239) |
| 100102, 100302, 100502, 100201, 100401, 100601 | Destinatário diferente do adquirente ou operação não onerosa | Domicílio do destinatário | **Sim** quando `indDest = 0` (E0243). O sistema sempre envia `indDest = 0` |

**Atenção: o mesmo código muda de sentido entre versões da tabela.**

| cIndOp | Anexo C v1.01 (22/01/2026, catálogo dos perfis) e aba do Anexo I | NT 009, Anexo VII v1.03.00 |
|---|---|---|
| 030102 | Endereço do tomador/adquirente | Local da prestação |
| 030103, 030104 | Destinatário e local da prestação, válidos só em 2026 ("01/01/2026 até…" marcado, "a partir de…" não) | Não existem |
| 050102 a 050104 | Mesma divisão (adquirente, destinatário, local diverso) | Só 050101 e 050102 |

Por isso a regra do sistema **não pode fixar a lista de códigos**: precisa ler o local na versão do catálogo vinculada ao perfil tributário da nota (`indop_catalogo_id`) e valer para a competência da nota.

### 3.5 Legislação

**LC 116/2003, art. 3º (ISS).** A regra geral é o estabelecimento (ou o domicílio) do prestador. As exceções estão nos incisos I a XXV:
- Local da prestação: construção civil, vigilância, eventos, transporte municipal, portos e outros. Correspondem aos 57 códigos LP da tabela oficial.
- Estabelecimento do tomador da mão de obra: 17.05 (inciso XX).
- Domicílio do tomador: 4.22 e 4.23 (planos de saúde), 5.09, 15.01 e 15.09 (incisos XXIII a XXV, incluídos pela LC 157/2016 e LC 175/2020).

**Divergência a registrar:** a tabela oficial do Anexo I (v1.01 e v1.02) classifica 4.22, 4.23, 5.09, 15.01 e 15.09 no estabelecimento do prestador, não no do tomador.
- O validador da NFS-e segue a tabela, então o sistema também deve seguir a tabela.
- Provavelmente a razão é a discussão desses incisos no STF (ADI 5835), mas isso **não foi conferido** nesta investigação.
- Os clientes do pedido (saúde presencial, beleza, oficina) não usam esses subitens.

**LC 116/2003, art. 6º (responsabilidade).** A lei municipal pode atribuir ao tomador a responsabilidade pelo ISS. O § 2º lista os subitens em que a pessoa jurídica tomadora é responsável (3.05, 7.02, 7.04, 7.05, 7.09, 7.10, 7.12, 7.16, 7.17, 7.19, 11.02, 17.05 e 17.10). Na nota, isso aparece como ISS retido (`tpRetISSQN = 2`), que torna o endereço obrigatório.

**LC 214/2025, art. 11 (IBS/CBS).** A regra residual dos serviços (inciso X) é o domicílio principal do adquirente, em operação onerosa, ou do destinatário, em não onerosa. As exceções com local físico incluem:
- inciso III: serviço "prestado fisicamente sobre a pessoa física ou fruído presencialmente por pessoa física", tributado no local da prestação;
- inciso V: serviço sobre bem móvel material, também no local da prestação.

O § 3º define domicílio principal: cadastro, habitação permanente da pessoa física e estabelecimento da pessoa jurídica. O § 5º diz que o serviço do inciso III prestado à distância, ainda que em parte, segue o inciso X.

Por isso, **telemedicina e atendimento parcialmente remoto saem do 030101** e passam a exigir o endereço do tomador quando o IBS/CBS é informado.

**NT 009, item 2.10.** Com base no art. 11 da LC 214 e nos regulamentos do IBS e da CBS (Resolução CGIBS nº 6/2026 e Decreto nº 12.955/2026), a Sefin Nacional rejeita a DPS cujo município do tomador ou do destinatário diverge do cadastro CNPJ/CPF. Isso vale para todos os subitens.

## 4. Tabela de decisão

Entradas, todas da nota (perfil tributário vigente na competência, serviço e tomador):

| Entrada | Origem no sistema |
|---|---|
| Retenção do ISS | Perfil tributário (`iss_retido`) |
| Código de tributação nacional | Serviço (`codigo_tributacao_nacional`) |
| IBS/CBS informado | Perfil (`ibscbs`) |
| cIndOp e versão do catálogo | Perfil (`ind_op`, `indop_catalogo_id`) |
| Destinatário igual ao tomador | Sempre sim (`indDest = 0` no gerador e no portal) |
| Identificação do tomador | Cadastro do tomador (CPF/CNPJ) |

Resultado:

| Condição (avaliadas em ordem) | Resultado |
|---|---|
| Sem perfil tributário vigente para a competência, código de tributação ausente, ou IBS/CBS informado com cIndOp ausente ou fora do catálogo | **Indeterminado**: tratar como obrigatório e pedir o endereço; o motivo aparece para o escritório |
| ISS retido | **Obrigatório** (E0237/E0241) |
| Código de tributação 17.05.01 | **Obrigatório** (E0241/E1321) |
| IBS/CBS informado e local do cIndOp = endereço do tomador/adquirente ou do destinatário | **Obrigatório** (E0239/E0243) |
| Tomador sem CPF/CNPJ (NIF) | Fora do escopo: o sistema não emite |
| Demais casos | **Dispensável** |

Quando é **dispensável**:
- Endereço completo no cadastro: enviar como hoje (decisão em aberto, seção 7).
- Endereço incompleto ou ausente: não enviar o grupo `end` e não perguntar nada.

Quando é **obrigatório**: o endereço precisa estar completo. O CEP é conferido no município. Falta resolvida pelo Emissor Virtual (CEP e número) ou pelo escritório.

### 4.1 Os exemplos do pedido

Supondo perfil sem retenção de ISS e cIndOp de acordo com a NT 009:

| Serviço | Código (LC 116) | ISS | IBS/CBS (cIndOp esperado) | Endereço |
|---|---|---|---|---|
| Consulta médica, clínica | 04.01 | Prestador | 030101 | Dispensável |
| Consulta odontológica | 04.12 | Prestador | 030101 | Dispensável |
| Fisioterapia | 04.08 | Prestador | 030101 | Dispensável |
| Exames laboratoriais | 04.02 | Prestador | 030101 se a coleta e o atendimento são presenciais; **a confirmar pelo escritório** (análise de amostra enviada pode não ser "fruída presencialmente") | Dispensável se 030101 |
| Procedimentos estéticos | 06.02/06.03 ou 04.xx | Prestador | 030101 | Dispensável |
| Salão de beleza, barbearia | 06.01 | Prestador | 030101 | Dispensável |
| Oficina mecânica | 14.01 | Prestador | 050101 | Dispensável |
| Contabilidade, consultoria (contraexemplo) | 17.xx | Prestador | 100301 | **Obrigatório** quando o IBS/CBS é informado |
| Atendimento domiciliar (contraexemplo) | 04.xx | Prestador | 030102 na NT 009 (local da prestação) | Dispensável para o tomador, mas exige o município da prestação. No Anexo C v1.01, o 030102 é "endereço do adquirente" e exige endereço |
| Teleconsulta, atendimento parcialmente remoto (contraexemplo) | 04.01 | Prestador | 100301 (LC 214, art. 11, § 5º) | **Obrigatório** quando o IBS/CBS é informado |

Em empresas do Simples Nacional cujo perfil não informa IBS/CBS, só valem as regras do ISS (situações 1 e 2).

## 5. O que o sistema fazia antes da regra

| Rotina | Comportamento | Onde |
|---|---|---|
| Cadastro de tomadores | Endereço opcional (todos os campos `nullable`). Completar pelo CEP confere logradouro, bairro e município | `PreparacaoNfse::salvarTomador()`, `completarLocalizacaoTomador()` |
| "Endereço incompleto" | Faltar CEP, logradouro, número, bairro, município ou UF | `Tomador::enderecoIncompleto()` (`CAMPOS_ENDERECO`) |
| Central de emissão | Filtro "só endereço incompleto" e busca de endereços no acervo de XML. Não bloqueia sozinha | `CentralEmissao` |
| Importação de planilha | Marca a situação do endereço (completo, incompleto, divergente, sem cadastro) e propõe completar. Não bloqueia sozinha | `ImportarPlanilha` |
| **Emissão (lote e nota individual)** | **Bloqueia toda nota sem endereço completo** (`ENDERECO_INCOMPLETO`), na preparação e de novo antes de transmitir, pela API e pelo portal | `EmissaoLoteNfse::camposEnderecoFaltantes()` |
| Emissor Virtual | Exige endereço completo de todo tomador: pergunta CEP e número, ou manda para o escritório (`endereco_tomador_incompleto`, `endereco_incompleto`). Cliente novo também precisa de CEP | `ConversaEmissorVirtual::enderecoNecessario()` |
| XML da DPS (API) | Sem endereço, omite `end` (correto). Endereço **parcial** gera exceção no gerador | `GeradorDps`, `EmissaoApiNfse::fiscal()` |
| Retenção na API | A API recusa ISS retido ("emita pelo Emissor Web") e envia sempre `tpRetISSQN = 1` | `EmissaoApiNfse::fiscal()`, `GeradorDps` |
| Transmissão pelo portal | Marca "Informar endereço" só com endereço completo; sem ele, desmarca e segue | `NotaPortal.ts` |
| IBS/CBS | Enviado quando o perfil informa `ibscbs = 1`, com o cIndOp do perfil e `indDest = 0` | `GeradorDps`, `EmissaoApiNfse::fiscal()`, `NotaPortal.ts` |

**Validações que exigem endereço sem necessidade:**
1. `EmissaoLoteNfse::camposEnderecoFaltantes()` barra qualquer nota sem endereço completo. É o bloqueio central e vale para a central, a importação e o Emissor Virtual (que emite por lote).
2. O Emissor Virtual pergunta CEP e número, ou manda a nota para o escritório, em todo caso.

Os demais pontos (cadastro, filtros e indicadores) só informam. A API e o portal já sabem emitir sem endereço.

## 6. Implementação

**Regra central:** `App\Services\Nfse\ExigenciaEnderecoTomadorNfse`. Devolve `exigencia` (`obrigatorio`, `dispensavel` ou `indeterminado`) e `motivos`:

| Motivo | Resultado | Regra |
|---|---|---|
| `iss_retido` (retenção `2` ou `3`) | obrigatório | E0237/E0241 |
| `incidencia_tomador` (código 17.05.01) | obrigatório | E0241/E1321 |
| `ibscbs_local_adquirente` | obrigatório | E0239 |
| `ibscbs_local_destinatario` (indDest sempre 0: o destinatário é o tomador) | obrigatório | E0243 |
| `sem_perfil` (retenção ou IBS/CBS não resolvidos para a competência) | indeterminado | E-2 |
| `sem_codigo_tributacao` | indeterminado | E-2 |
| `cindop_desconhecido` (IBS/CBS informado, cIndOp vazio ou fora do catálogo) | indeterminado | E-2 |

- Motivo obrigatório prevalece sobre indeterminado. Sem nenhum motivo, o endereço é dispensável.
- O local do IBS/CBS vem do 3º trecho da descrição do catálogo de cIndOp, não de lista fixa de códigos. Vale a linha vinculada ao perfil (`indop_catalogo_id`) quando o código bate; senão, a versão liberada para a competência (E-4). As 30 linhas do Anexo C v1.01 têm classificação.
- Entradas: `daNota(Nota)` lê o snapshot (tributação e `servico.codigo_tributacao_nacional`); `doServico(Empresa, servico, competência)` lê o perfil vigente por `PerfisTributariosNfse::parametrosEnderecoTomador()`, que não depende de sessão (o Emissor Virtual roda sem usuário logado).
- Sem configuração por empresa; a IA não participa.

**Quem usa a regra:**

| Rotina | Comportamento |
|---|---|
| `EmissaoLoteNfse` (preparação e antes de transmitir) | Bloqueia endereço incompleto só quando obrigatório ou indeterminado. A mensagem diz o que falta e o motivo ("Exigido por: ISS retido pelo tomador") |
| `EmissaoEmissorVirtual::processar` (após o SIM) | Mesma regra; a verificação duplicada foi removida |
| `EmissaoApiNfse::fiscal` | Envia o endereço só completo; parcial é omitido (E-1). Endereço completo vai mesmo quando dispensável |
| Emissor Virtual (`avaliar`) | O endereço é decidido depois do serviço e reavaliado a cada mensagem (troca de serviço ou de empresa). Dispensável: não pergunta CEP nem número; cliente novo é cadastrado sem endereço; cadastro existente incompleto não vai para o escritório. Obrigatório ou indeterminado: usa o cadastro e pergunta só o que falta, ou manda para o escritório quando não pode completar cadastro. Indeterminado registra o evento `endereco_exigencia_indeterminada` com os motivos (E-2). O resumo só mostra a linha de endereço quando há endereço |
| Portal | Sem mudança: já omite o endereço incompleto |
| Central (aba Tomadores) | Tomador com endereço incompleto mostra "não impede a emissão" quando nenhum serviço ativo exige endereço, ou "impede notas de …" com os serviços (até três nomes) e o motivo de cada um, avaliados na data de hoje (`servicosQueExigem`, `avisoCadastro`) |
| Central (nota) | Com endereço do tomador incompleto, o resumo da nota (não emitida) avisa "Endereço exigido: motivo. Complete o endereço do tomador antes de emitir." ou "Endereço não exigido para este serviço; a nota sai sem ele.", pelo snapshot que o lote confere. No formulário, o aviso acompanha o serviço e a tributação em edição; sem serviço escolhido, pede que se escolha o serviço. Campo de tributação vazio conta como não informado (indeterminado), nunca como retenção |
| Importação de planilha | Cada linha é avaliada pelo serviço na competência. Com endereço incompleto, a prévia e a revisão de endereços dizem "Endereço exigido: motivo" ou "Endereço não exigido para este serviço; a nota sai sem ele"; campo vazio só fica em vermelho quando o endereço é exigido. Serviço não identificado conta como exigido |

**Testes:** `NfseExigenciaEnderecoTomadorTenantTest` (tabela de decisão, versões do catálogo, perfil sem misturar empresas, lote, DPS sem endereço parcial) os avisos da central (tomadores e nota) e da importação, e quatro cenários em `EmissorVirtualConversaTenantTest` (dispensável, obrigatório pedindo só o que falta, troca de serviço com perfil ausente, troca de empresa). A DPS sem `end` já é validada contra o XSD oficial em `NfseRecursosOficiaisTest`.

## 7. Decisões do escritório (aprovadas em 24/12/2026, conforme a sugestão)

| # | Pergunta | Decisão |
|---|---|---|
| E-1 | Endereço dispensável, mas completo no cadastro: enviar ou omitir? | Enviar (comportamento de hoje, aparece no DANFSe). Endereço incompleto nunca vai |
| E-2 | Situação indeterminada (sem perfil, cIndOp fora do catálogo): pedir endereço ou mandar para o escritório? | Pedir endereço e registrar o motivo para o escritório revisar o perfil |
| E-3 | Exames laboratoriais: o cIndOp dos laboratórios atendidos é 030101? | Confirmar caso a caso no perfil do serviço |
| E-4 | Divergência entre Anexo C v1.01 e NT 009 (030102, 030103, 030104, 0501xx): qual tabela vale para as competências de 2026 e 2027? | Seguir o catálogo vinculado ao perfil e conferir quando o catálogo da NT 009 for importado |
| E-5 | Todo endereço enviado (obrigatório ou não) precisa ter o município do cadastro da Receita (E0244/E0245, em produção desde 08/12/2026). O Emissor Virtual não consegue conferir isso para CPF | Aceitar o risco e tratar a rejeição como pendência para o escritório. Esse risco também pesa na E-1: omitir o endereço dispensável evita essa rejeição, mas tira o endereço do DANFSe |

## 8. Limitações

- Conclusões tiradas dos arquivos oficiais do repositório. Não houve transmissão de teste nem consulta à calculadora do IBS/CBS.
- A regra foi testada só com testes automatizados; não houve teste no navegador, no WhatsApp real nem transmissão.
- O `ind_IBSCBS` das regras E0239/E0243 vem da calculadora oficial, pelo CST/cClassTrib. A regra usa o campo `ibscbs` do perfil como aproximação conservadora: informou IBS/CBS, a regra vale.
- A divergência entre a LC 116 (incisos XXIII a XXV) e a tabela do Anexo I não foi investigada a fundo. A situação dessas regras no STF não foi conferida.
- Os manuais do contribuinte (v1.2, 09/12/2026) e o guia do Emissor Web não foram lidos.
- **Achado fora do escopo:** a NT 009 (item 2.11) e o leiaute 1.02, em produção desde dezembro/2026, mudam `indDest` e o grupo `dest` de lugar, para a raiz de `infDPS`. O gerador da API usa o leiaute 1.01, com `indDest` dentro do grupo IBS/CBS. É preciso conferir se o 1.01 continua aceito em produção e até quando (regra E1260).
- A validação final é do escritório, que responde pela parte fiscal.
