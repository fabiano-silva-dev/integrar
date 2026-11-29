# Cadastro de empresas — consultas e upload

- Consulta pública BrasilAPI por CNPJ numérico; preenche campos vazios e exige conferência antes de salvar.
- Consulta estadual somente leitura via certificado A1 do escritório ou da própria empresa, inicialmente RS (CadConsultaCadastro4); não inferir isenção de IE em caso de erro ou ausência de resultado inequívoco.
- Cadastro por certificado conserva o vínculo existente e abre a ficha para complementar/conferir.
- A aba Nota de Serviço (NFS-e) reaproveita os dados da empresa e direciona para as rotinas existentes de acesso e perfis tributários da empresa selecionada.
- Planilha: o importador existente, com mapeamento e prévia, é acessível dentro do modal; utiliza x-zona-upload. Após confirmação, jobs por empresa complementam campos públicos vazios, sem sobrescrever informações preenchidas.
- Regra geral: .cursor/rules/padrao-upload.mdc.

## Referências
- https://brasilapi.com.br/docs
- https://atendimento.receita.rs.gov.br/ws-verificacao-da-habilitacao-dfe
- https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/apis-prod-restrita-e-producao

## Pendências antes de considerar completo
- Homologar a consulta estadual real com certificado A1 e contribuinte RS; expandir roteamento para outras UFs somente após validar contratos dos serviços.
- Consulta de inscrição municipal/parametrização do contribuinte por procuração: não implementada nesta entrega; o cadastro mantém preenchimento manual e acesso às rotinas existentes de validação.
- Importação de planilhas contendo apenas CNPJ sem nome na prévia, enriquecimento estadual/municipal em lote, origem persistida por campo, resolução de divergências e adequação transversal ao CNPJ alfanumérico: pendentes.
- Executar migrations, testes automatizados e build do Vite em ambiente de homologação. Nenhuma emissão fiscal necessária.
