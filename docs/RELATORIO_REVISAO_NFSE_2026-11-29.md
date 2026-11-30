# Revisão e homologação de NFS-e — 29/11/2026

Base: `master`, commit `fd75ab1903afbfd125b33a34d1f66e82b96a8875`.

## Resultado e alcance

Correções implementadas com testes PHP, frontend, Python e navegação Chromium autenticada sobre dados fictícios. Nenhuma operação de produção, emissão fiscal externa, cancelamento ou deploy foi realizada. Os resultados de portal abaixo são de simulador; não constituem homologação com credenciais reais.

A cópia local foi obtida da `master` atual. Não existe `AGENTS.md` no repositório. Foram consultadas as regras `.cursor/rules/`, a especificação do módulo, a documentação de acessos/catálogos, os recursos oficiais versionados e as páginas oficiais de documentação restrita e RTC.

## Falhas iniciais e comparação de CI

A execução [46337337757](https://github.com/fabiano-silva-dev/integrar/actions/runs/46337337757) teve 430 aprovados e 31 reprovados. A anterior [46334496281](https://github.com/fabiano-silva-dev/integrar/actions/runs/46334496281) já tinha 28 reprovações.

Regressões do último commit:

- Sintaxe Blade: mistura de `@php(...)` e blocos `@php/@endphp` deixava a parcial avulsa com PHP inválido.
- Dois testes dos seletores tributários não abriam a seção de regras de serviço, agora opcional no perfil exclusivo da empresa. O fluxo foi atualizado preservando as verificações de código, descrição, seleção, vigência e ausência de enquadramento automático.

Falhas preexistentes e de infraestrutura:

- O upload do teste usava `UploadedFile` comum onde o simulador de upload do Livewire exige seu arquivo de teste. Corrigida a fixture, preservada a importação XLSX real.
- O job PHP não compilava Vite nem instalava pandas/openpyxl/xlrd/pdfplumber/PyPDF2 e poppler. A preparação agora ocorre dentro do próprio job.
- Conversão de planilhas tinha caminho fixo `/var/www/html`. Passou a resolver o script do repositório.
- Dois testes dependiam de PDF local ausente. Incluída fixture sintética com mais de 600 contas e classificações repetidas, preservando a finalidade das verificações.
- Um teste de exportação fiscal precisava de MySQL, mas não tinha `Tenant` no nome. Foi renomeado conforme a convenção do projeto.

Nenhum teste foi desabilitado nesta revisão. O filtro preexistente do job PHP para os testes de autenticação/perfil do esqueleto Laravel foi mantido; contagens da suíte geral referem-se à suíte de CI com esse filtro.

## Novos problemas corrigidos

- Usabilidade: confirmação fiscal era apagada pela sincronização dos campos diferidos no mesmo envio. A confirmação agora é uma ação após a sincronização, sendo invalidada quando o formulário muda.
- Usabilidade: percentuais zero apareciam vazios. Zero permanece `0,00`, distinto de configuração ausente. Máscaras disponíveis também no acesso direto à tela de perfis.
- Usabilidade: pesquisa de município por IBGE falhava por comparar chave inteira com código string.
- Tributário: a correlação orientativa do Anexo VIII era tratada como proibição de outras NBS. Pesquisa permite todo o catálogo oficial; código inexistente continua bloqueado.
- Tributário: troca de serviço/competência na conferência podia reaproveitar tributos antigos. Agora recupera a regra aplicável ao novo contexto.
- Histórico: notas registram referências às versões de empresa e serviço; configurações posteriores não alteram snapshots históricos.
- Segurança: mudança da empresa em outra aba bloqueia gravação no contexto anterior.
- Segurança: mudança de acesso, versão tributária ou cadastro após a preparação exige nova conferência. Comparação de snapshots considera a reordenação de chaves JSON pelo MySQL, mantendo tipos e códigos.
- Segurança: reserva da operação no portal usa também o lock do prestador. Resultados incertos continuam sem reenvio automático.
- Funcional: tributação automática compatível deixou de ser recusada indiscriminadamente na preparação de DPS simplificada; campos não suportados ou divergentes são bloqueados, sem omissão no XML.
- Usabilidade: estados locais, processamento, rejeição e emissão pendente de confirmação têm rótulos específicos; mensagens de sucesso são ocultadas quando há erros.
- Acessibilidade: seletores fiscais permitem setas, Enter e Escape. Carregamento de tabela municipal passou a usar a zona de upload padrão.
- Infraestrutura: testes MySQL não usam mais o banco comum encontrado no `.env`; exigem base de testes com sufixo apropriado.

## Arquitetura tributária

O perfil vigente da empresa determina regime, apuração no Simples e regime especial. O perfil do serviço determina suas regras; os códigos nacional/municipal e NBS permanecem no cadastro do serviço. A operação mantém tomador, competência, valor, descrição, bases e retenções efetivas. O regime do prestador também prevalece na preparação da DPS, sem regravar o perfil histórico do serviço.

A recuperação automática ocorre em avulsa, importação e recorrência. Edição de rascunho antigo completa campos ausentes a partir do perfil vigente sem apagar valores já informados. Mudança de contexto recalcula padrões; operação específica continua sujeita à conferência do contador. Não foi criado motor jurídico que determine enquadramento, alíquota, benefício ou dispensa.

O portal automatizado continua limitado ao fluxo representado nos seus formulários e nos testes. Imunidade, isenção, não incidência, exportação e deduções/benefícios não mapeados permanecem bloqueados conforme o perfil. Retenção por intermediário é bloqueada porque a automação ainda não identifica esse participante. O robô continua no recorte nacional sem compra governamental/intermediário; esses cenários precisam do portal manual e não devem ser tratados como homologados.

A DPS restrita permanece deliberadamente simplificada: não libera IBS/CBS, retenções, benefício, regime especial ou outros grupos ainda não gerados. Confirmações fiscais e flags continuam necessárias. A revisão não habilita nenhuma flag de transmissão.

## Verificações executadas

- Instalação das dependências PHP do lock com PHP 8.3.28; frontend e runner pelo lock; dependências Python disponíveis.
- Migrations em bancos MySQL 8.4.9 exclusivos de testes e navegação.
- Instalação dos recursos oficiais: 173 classificações e 26 indicadores; verificação de integridade, idempotência e XSD pelos testes do pacote.
- Compilação do frontend Vite aprovada.
- Runner: typecheck, lint e build aprovados; 39 testes unitários aprovados.
- Portal simulado em Chromium 149: 19 testes aprovados, sem falhas.
- Python: 5 testes aprovados.
- Máscara monetária: teste JavaScript aprovado, incluindo percentual zero e formato brasileiro.
- Scripts de atualização e instalação nativa: testes executados e aprovados.
- Sintaxe dos PHP alterados e compilação das telas/parciais Blade verificadas.
- Suíte PHP final local: **470 aprovados, 0 reprovados, 4.430 assertions**. CI do commit publicado acompanhado separadamente; esta contagem não é apresentada como resultado remoto.

Docker não está disponível no executor Work. A navegação local foi realizada com PHP/MySQL isolados. Foi acrescentada composição Docker própria de homologação com MySQL 5.7 e um job `nfse-docker`; sua execução no Actions é evidência separada, não é apresentada como execução Docker local.

## Navegação realmente executada

Login com usuário fictício; seleção do prestador; abertura da configuração NFS-e da empresa; salvamento de acesso por senha fictícia sem solicitar autenticação externa; cadastro e edição de tomador; cadastro de serviço; pesquisa de código nacional; seleção por teclado; pesquisa e seleção de NBS fora da correlação orientativa; criação de nova vigência tributária.

Na avulsa: seção tributária inicialmente recolhida, seleção de tomador/serviço, recuperação automática, percentuais zero, competência, valor brasileiro, salvar rascunho, reabrir, editar a mesma nota e preservar dados. Uma rodada adicional verificou a mensagem de acesso ausente na conferência sem apagar o preenchimento.

Na importação: upload XLSX, detecção e ajuste de colunas, identificação de tomador/serviço, conferência com uma linha válida e uma incompleta, geração parcial e pendência no histórico. Nos testes PHP: outros formatos suportados, arquivos alterados, duplicidade, edição de linhas e isolamento.

Nas recorrências: cadastro, previsão mensal, pausa, retomada, geração e bloqueio de nova geração do mesmo vínculo/competência. Reajustes e demais restrições de vigência também exercitados nos testes PHP.

No lote: seleção de rascunhos, preparação e desfazimento, com indicação explícita de que não foi transmitido. Processamento parcial, rejeição, timeout, resultado incerto e reconciliação foram testados com transportes/simuladores, sem comunicação fiscal real.

A última execução completa de interface terminou sem erros JavaScript. Inclui captura mobile; não equivale a teste de carga ou auditoria integral de acessibilidade. Consultas externas de CPF/CNPJ e CEP foram verificadas com respostas simuladas nos testes PHP; não foram apresentadas como consultas reais pelo navegador.

## Autenticações e emissões

- Senha do prestador e senha do representante: configuração e proteção de credenciais testadas; autenticação/representação validadas em portal simulado. Acesso oficial real pendente de credencial autorizada.
- A1 próprio e A1 do escritório por procuração: validações PHP, isolamento e fluxos do navegador simulado aprovados. Aceitação pelo portal/API oficial ainda depende de homologação autorizada.
- Avulsa: cadastro, recuperação tributária, rascunho e edição validados na aplicação; salvamento externo, resumo e emissão validados em simulador.
- Planilha e recorrência: rascunhos e conferência validados na aplicação. Não há declaração de emissão real em lote pelo Emissor Web.
- Lote: preparação/desfazimento no navegador; simulação de processamento e emissão restrita com transporte falso nos testes. Produção continua bloqueada.
- XML/DANFSe: geração/validação local e testes de artefatos aprovados; retorno de documento fiscal oficial real de teste ainda pendente.
- CAPTCHA/MFA: intervenção necessária mantém o acesso não confirmado; nenhum controle foi contornado.

## Repetir a homologação em Docker

Usar clone exclusivo de desenvolvimento, sem dados ou `.env` de produção:

```bash
docker compose -p integrar-nfse-homologacao -f docker-compose.homologacao.yml up --build --abort-on-container-exit --exit-code-from app
```

A composição usa banco efêmero próprio, não publica MySQL e não utiliza os volumes do ambiente habitual. O script instala dependências, executa migrations/recursos, testes e navegador autenticado com dados fictícios. Capturas ficam em `storage/framework/testing/nfse-browser/`. Nunca usar esse procedimento no diretório/banco de produção.

## Atualização do servidor

Após backup e no procedimento habitual de manutenção autorizado pelo responsável:

```bash
git pull --ff-only origin master
./atualizar-producao.sh
```

Produção é instalação nativa com Apache, PHP-FPM, MySQL e systemd. O atualizador recompila os assets, verifica/instala recursos oficiais e reinicia os workers instalados conforme o processo existente. Não executar com `--skip-npm` nesta atualização. Não houve deploy por esta revisão; nenhuma migration nova foi necessária para as correções.

Rascunhos preparados antes da revisão podem exigir edição, novo salvamento e nova conferência. Notas emitidas ou com resultado incerto não são liberadas para edição/reenvio.

## Evidências visuais

- [Tributação automática](homologacao-nfse/nota-tributacao-automatica.png).
- [Conferência da importação](homologacao-nfse/importacao-conferida.png).
- [Recorrência gerada](homologacao-nfse/recorrencia-gerada.png).
- [Interface mobile](homologacao-nfse/central-mobile.png).

O Actions também preserva capturas e JUnit no artefato `homologacao-nfse` quando o job Docker chega à execução dos testes.

## Limitações remanescentes

Dependem de autorização/ambiente fiscal real: titular e representado no DOM oficial autenticado; procuração real; elegibilidade municipal e tributária do piloto; respostas oficiais de emissão/rejeição/reconciliação; XML e DANFSe retornados pelo ambiente restrito. Nenhum desses itens é declarado homologado apenas por leitura de código ou por simulador.

Continuam fora do recorte implementado: automação de todos os tratamentos fiscais especiais, emissão Web coletiva de produção e carga de centenas de empresas com medição de desempenho. Não foram removidos bloqueios para fazer esses cenários aparentarem funcionar. O módulo revisado possui validação local/simulada; liberação fiscal real exige concluir os cenários autorizados correspondentes.

## Arquivos alterados nesta revisão

- `.github/workflows/ci.yml`
- `app/Livewire/Nfse/CentralEmissao.php`
- `app/Livewire/Nfse/PerfisTributarios.php`
- `app/Models/Nfse/Nota.php`
- `app/Services/ConversorExcelService.php`
- `app/Services/Nfse/ConferenciaNfse.php`
- `app/Services/Nfse/Dps/PrepararDpsHomologacao.php`
- `app/Services/Nfse/MunicipiosIbge.php`
- `app/Services/Nfse/NotaPortalNfse.php`
- `app/Services/Nfse/PerfisTributariosNfse.php`
- `app/Services/Nfse/PreparacaoNfse.php`
- `docker-compose.homologacao.yml`
- `docs/NFSE_CATALOGO_TRIBUTARIO.md`
- `docs/RELATORIO_REVISAO_NFSE_2026-11-29.md`
- `docs/homologacao-nfse/central-mobile.png`
- `docs/homologacao-nfse/importacao-conferida.png`
- `docs/homologacao-nfse/nota-tributacao-automatica.png`
- `docs/homologacao-nfse/recorrencia-gerada.png`
- `lang/pt_BR/validation.php`
- `resources/js/app.js`
- `resources/js/nfse-moeda.js`
- `resources/views/components/nfse/combobox.blade.php`
- `resources/views/components/nfse/input-moeda.blade.php`
- `resources/views/livewire/nfse/acessos.blade.php`
- `resources/views/livewire/nfse/central-emissao.blade.php`
- `resources/views/livewire/nfse/conferencia.blade.php`
- `resources/views/livewire/nfse/fila-homologacao.blade.php`
- `resources/views/livewire/nfse/homologacao.blade.php`
- `resources/views/livewire/nfse/importar-planilha.blade.php`
- `resources/views/livewire/nfse/partials/nota-avulsa.blade.php`
- `resources/views/livewire/nfse/partials/seletor-codigo-servico.blade.php`
- `resources/views/livewire/nfse/perfis-tributarios.blade.php`
- `resources/views/livewire/nfse/recorrencias.blade.php`
- `resources/views/livewire/nfse/simulacoes.blade.php`
- `script-manutencao/homologar-nfse.sh`
- `tests/Feature/ExportacaoListagemFiscalTenantTest.php`
- `tests/Feature/ExportacaoListagemFiscalTest.php` (removido; substituído pelo teste com sufixo Tenant)
- `tests/Feature/NfseEmissaoRestritaTenantTest.php`
- `tests/Feature/NfseImportacaoTenantTest.php`
- `tests/Feature/NfseNotaAvulsaPortalTenantTest.php`
- `tests/Feature/NfsePreparacaoTenantTest.php`
- `tests/Feature/TenantPlanoContasTest.php`
- `tests/TestCase.php`
- `tests/Unit/ExtratorPlanoContasPdfServiceTest.php`
- `tests/Unit/MunicipiosIbgeTest.php`
- `tests/Unit/NfseTributacaoDpsTest.php`
- `tests/Unit/NfseViewsTest.php`
- `tests/browser/nfse-moeda.test.cjs`
- `tests/browser/nfse.mjs`
- `tests/browser/preparar-nfse.php`
- `tests/fixtures/pdf/plano-contas-dominio-sintetico.pdf`
