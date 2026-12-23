# Esquemas oficiais — produção (leiaute 1.01)

Pacote oficial `esquemas-xsd-v1.01-20260209.zip`, pasta `Schemas/1.01`, publicado em
https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual
(o ZIP original está em `resources/nfse/oficiais/`; os hashes estão em `resources/nfse/pacote-oficial.json`).

É o leiaute que a API SEFIN Nacional de produção aplica às DPS com `versao="1.01"`:
`finNFSe` e `indDest` dentro do grupo `IBSCBS`, classificação em `valores/trib/gIBSCBS`
e `cNBS` depois de `xDescServ`. Em 23/12/2026 a API de produção recusava `versao="1.02"`
(E1235, padrão `1\.00|1\.01`), embora o Emissor Web 1.8 já use o leiaute 1.02.

Única alteração em relação ao pacote: em `tiposSimples_v1.01.xsd`, o padrão da série
`^0{0,4}\d{1,5}$` passou a `0{0,4}\d{1,5}`. Em XSD os padrões já são ancorados; o
validador da SEFIN trata `^` e `$` como âncoras, mas o libxml do PHP os lê como
caracteres literais e recusaria qualquer série. O significado do padrão não muda.

As 340 DPS 1.01 autorizadas da empresa piloto (até 27/11/2026) passam neste esquema.
