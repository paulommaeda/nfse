# Manutenção do Portal NFS-e Curitiba

Este arquivo registra decisões técnicas por versão. Para retomar o trabalho, identifique a versão instalada no WordPress, leia a entrada correspondente e execute o teste indicado. O manual de operação e o contrato do ERP acompanham o histórico. [Manual do operador](LEIA-ME.md) · [API do ERP](API-ERP.md) · [Instruções para futuras alterações](AGENTS.md)

## 1.2.5 · 28 de dezembro de 2026 · Margem de reenvio para E0008

A base é a [1.2.4](https://github.com/paulommaeda/nfse/commit/89a7b4e1e918c171d257b49fb6a10d5aa84c1562). Em produção, numa emissão de 28/12 com competência de dezembro, a DPS registrou 10h05min51s e a SEFIN retornou processamento às 10h05min42,7848102s, ambos em UTC−03:00. A diferença observada foi de aproximadamente 8,22 segundos, superior à espera de cinco segundos da versão anterior. Os horários mostram a diferença no momento da rejeição. A origem da divergência depende da conferência dos relógios. O Anexo I do [Portal Nacional da NFS-e](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual) descreve a regra E0008.

`Emissao::emitir()` aumenta para até 20 segundos a espera no reenvio manual de movimentos rejeitados por E0008. Perto da meia-noite, a espera é limitada a um segundo antes da virada. Depois da consulta da DPS existente, a geração usa o horário atual em `America/Sao_Paulo`. A espera ocorre após gravar o XML assinado e antes da transmissão. O mesmo número, série, identificador e competência são usados. O leiaute de produção empregado pelo plugin segue o XSD `20260209` no endpoint 1.01. Homologação usa `20261124`.

**Verificação.** Em PHP 8.4.14, passaram a inspeção de sintaxe e os testes `reenvio-e0008.php`, `validacao-dps.php`, `filtro-competencia.php` e `acesso-site.php`. O fluxo simulado verifica a espera de 20 segundos, a redução até a virada de dia, a consulta anterior à transmissão, a consulta inconclusiva e os casos de outras rejeições. O teste fiscal usa certificado temporário, XSDs locais e a adaptação descartável de leitura registrada na 1.2.0. A validação da nova tentativa depende da SEFIN em produção.

**Atualização e reversão.** Instale a 1.2.5 pelo atualizador do WordPress e valide o reenvio de um movimento E0008 na fila. Uma fila em lote pode levar até 20 segundos adicionais por movimento com E0008 anterior. Em caso de persistência, use os horários exibidos no detalhe para pedir à hospedagem que verifique a sincronização do relógio do servidor. O código pode ser revertido pelo pacote 1.2.4 e dispensa migração de dados.

## 1.2.4 · 28 de dezembro de 2026 · Marcação para emissão por planilha

A base é a [versão 1.2.3](https://github.com/paulommaeda/nfse/commit/afa098f407bc66fadc016053fb98ae8b88d24dd2). A fila permitia marcar manualmente os movimentos da página. A nova tela **Marcar para emissão** recebe a coluna **Referência** da planilha de conciliação e vincula os registros existentes à seleção de trabalho.

`Planilha::carregar()` ganha o modo de marcação, que usa Referência e Competência na primeira aba e reconhece cabeçalhos acentuados e a data do Excel. O leitor XLSX usa os namespaces de Open XML explicitamente, inclusive em arquivos que identificam seus elementos com prefixo. `Marcacao::importar()` confere competência, emissor, ambiente, referências repetidas e status. `Banco::atualizarMarcacao()` grava somente a marca e condiciona a gravação à revisão e ao estado consultados. A opção **A emitir** em `Admin::fila()` filtra por marca e inclui movimentos em revisão ou rejeitados. A importação permite até 500 linhas de dados por arquivo e soma as marcas válidas às já existentes. A confirmação de transmissão segue pelo comando da fila.

**Para reproduzir.** Em homologação, importe uma lista com uma referência em revisão, outra emitida, uma ausente e uma de outro mês. Confira a tela de resultado, abra **Ver movimentos a emitir** e valide a combinação com busca, status e competência. Importe o mesmo arquivo novamente e confira a indicação de que a referência já estava marcada. Use **Retirar marcação** no detalhe para removê-la. A edição da competência do movimento também remove a marcação.

**Verificação.** Com PHP 8.4.14, passaram a inspeção de sintaxe e os testes `filtro-competencia.php`, `validacao-dps.php`, `reenvio-e0008.php` e `acesso-site.php`. Em WordPress 7.1.5 local com SQLite, foi verificada a migração da tabela v1 para v2 e, com dados fictícios, o fluxo HTTP de login, upload, filtro, paginação, retirada de marca e rejeição de nonce inválido. A planilha de conciliação foi lida localmente e retornou as 274 referências únicas da primeira aba. A verificação fiscal usou os XSDs distribuídos e as simulações dos testes existentes, sem transmissão.

**Impacto, atualização e reversão.** A instalação da 1.2.4 acrescenta `marcado_para_emissao` na tabela de movimentos, com padrão desligado, usando o mecanismo de migração do WordPress. A marca é administrativa. O contrato do ERP, o processamento da DPS e a validação fiscal permanecem como definidos na 1.2.3. Em caso de reversão, reinstale o ZIP 1.2.3 sobre a mesma pasta. A versão anterior ignora a coluna adicional.

## 1.2.3 · 15 de dezembro de 2026 · Filtro mensal da fila

A base é a [versão 1.2.2](https://github.com/paulommaeda/nfse/commit/0173bf5a22a9068a994a6f37e9f4a90e4abc9b96). Em **Movimentos**, o campo **Competência** permite selecionar um mês e ano. `Admin::fila()` associa o mês à paginação e aos atalhos de status. `Banco::fila()` consulta desde o primeiro dia do mês até a véspera do mês seguinte, pela data de competência gravada no movimento. Esse intervalo também vale para os contadores de status. O campo em branco permite consultar todos os meses.

**Para reproduzir.** Em uma instalação de teste, abra **Movimentos** com registros de meses distintos. Selecione dezembro, aplique filtros de status e referência, abra a próxima página e confira que a competência selecionada acompanha os resultados. Verifique também um mês sem resultados e o retorno à lista com o campo em branco. Em CI, `tests/filtro-competencia.php` conferiu o intervalo, a virada do ano, os contadores, a paginação e os filtros combinados com SQLite em memória. Também passaram a inspeção de sintaxe e os testes de emissão e de acesso já presentes no repositório. A verificação visual em WordPress ficou pendente.

**Impacto e reversão.** A mudança é de consulta e inclui os registros já cadastrados. O banco dispensa migração. Para reverter, restaure o código da 1.2.2.

## 1.2.2 · 6 de dezembro de 2026 · Leiaute do endereço atual da SEFIN

Base: [1.2.1 (6e2c883)](https://github.com/paulommaeda/nfse/commit/6e2c883cdc46ac92443f3f9874af3efb5f8f8bc8). O [comunicado oficial de 04/12](https://www.gov.br/nfse/pt-br/noticias/releases-1-2-e-3-da-nota-tecnica-009-entram-em-producao-em-07-de-dezembro) esclareceu que a NT009 v1.02 entraria em produção em novos endereços em 07/12. Durante a convivência, o endereço v1.01 existente segue com a NT004 e o XSD de 09/02/2026. A 1.2.1 trocava a estrutura da DPS pela data de emissão em Brasília, mas mantinha o mesmo endereço de produção. Assim, o teste local poderia aprovar um XML que não correspondia ao XSD do endereço de destino. A data de retirada do endpoint antigo ainda não foi anunciada no comunicado.

**Decisão.** `Sefin::perfil()` agrupa o endereço HTTPS, o XSD, o leiaute da DPS e o código de ambiente. Produção continua em `sefin.nfse.gov.br/SefinNacional` e usa o pacote `20260209`, inclusive a partir de 07/12. O endpoint e o perfil `20261124` de homologação foram mantidos. O cancelamento é validado com o XSD do mesmo ambiente. O relógio de emissão continua no XML e não altera a competência. A adoção integral da NT009 v1.02, incluindo os novos endpoints e XSD oficiais, fica para uma versão homologada separadamente. Não há fallback que tente transmitir a mesma DPS em dois endereços.

**Impacto.** Não há migração de banco ou mudanças no contrato da API do ERP. Mantida a lógica de consulta e reenvio da mesma DPS, inclusive a correção E0008 e a exceção nos segundos finais do dia. Antes de reenviar qualquer movimento cuja transmissão anterior esteja incerta, consulte a SEFIN no próprio registro. Se a nota já tiver sido emitida no emissor web, confira a autorização antes de qualquer reenvio pelo plugin. Não recrie o movimento para contornar uma rejeição.

**Verificação.** Em PHP 8.4.28, passaram `php tests/validacao-dps.php`, `php tests/reenvio-e0008.php` e `php tests/acesso-site.php`. Os testes locais usam dados fictícios e certificado temporário: DPS com e sem NBS antes e depois da virada, alinhamento endereço/XSD, cancelamento, conservação de competência, assinatura, consulta inconclusiva, reenvio E0008 e regras de acesso. A validação rodou contra os XSDs do plugin, sem requisições à SEFIN, sem emissão real e sem instalar em produção.

**Instalação e reversão.** Em ambiente de testes com backup, substitua a instalação pelo ZIP 1.2.2 em **Plugins → Adicionar plugin → Enviar plugin**, sem desinstalar a versão existente. Comece em **Movimentos → Validar XML sem emitir** para um movimento em revisão com NBS e depois confira a homologação conforme seu processo. A validação local não garante autorização. Pode-se substituir o código pelo ZIP anterior sem migração, mas a 1.2.1 volta a gerar o leiaute incompatível para o endpoint atual depois da virada. Se for necessário reverter, suspenda envios enquanto valida a alternativa.

## 1.2.1 · 2 de dezembro de 2026 · Rejeição E0008 da SEFIN

A base é a [1.2.0](https://github.com/paulommaeda/nfse/commit/4d2d64e531f9dcaa8fdf3740c787da3ae1b8c0ab). Em produção, a SEFIN devolveu HTTP 400 com E0008 em uma DPS de dezembro com competência de novembro. O erro compara o horário enviado em `dhEmi` com o processamento da SEFIN. O relato não traz os dois horários para identificar a origem e a magnitude da diferença. A regra foi confirmada no [Anexo I oficial de 09/02/2026](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/anexo-i-sefin-adn-dps-nfse-snnfse-v1.01-20260209.xlsx).

Em `Emissao::emitir()`, uma nova tentativa de um movimento rejeitado por E0008 aguarda cinco segundos entre a montagem da DPS e a transmissão, exceto nos segundos finais do dia para evitar acrescentar uma espera na transição do leiaute. A consulta prévia usa o identificador existente. Quando a consulta confirma a ausência da nota, a nova tentativa usa a série e o número existentes, o horário atual e a competência salva. A espera serve para diferenças de poucos segundos. Em nova rejeição E0008, o horário de processamento integra a mensagem quando a SEFIN o informa. `Sefin::horarioDps()` e `Admin::detalhe()` mostram o horário da DPS salva, inclusive para rejeições da 1.2.0. A escolha dos XSDs de produção `20260209` e homologação `20261124`, com adoção deste último em produção na data programada da NT 009, segue o relógio de emissão em Brasília.

**Para reproduzir.** Execute `php tests/reenvio-e0008.php` para simular E0008 em movimento rejeitado em produção, a consulta inconclusiva, outra rejeição e a virada do dia. O teste confere as chamadas na ordem esperada, o identificador, o número e a competência no reenvio e a presença da hora de processamento no retorno.

**Verificação.** Em PHP 8.4.14, passaram os testes `reenvio-e0008.php`, `validacao-dps.php` e `acesso-site.php` e a inspeção de sintaxe dos arquivos PHP alterados. O teste fiscal assinou XML fictício com certificado temporário. O ambiente Windows usou a mesma adaptação descartável de leitura dos XSDs registrada na 1.2.0. A SEFIN foi simulada no teste do reenvio. A diferença entre relógios e o resultado de uma nova tentativa do contribuinte dependem de verificação em produção.

**Impacto, atualização e reversão.** Registros existentes são compatíveis com a versão. Instale a 1.2.1 pelo painel de atualizações do WordPress ou pelo ZIP versionado. A reinstalação do ZIP 1.2.0 reverte o código sem migração de dados. Se a SEFIN continuar rejeitando a DPS por horário, use o detalhe do movimento para conferir os horários e verificar a sincronização do servidor com a hospedagem.

## 1.2.0 · 2 de dezembro de 2026 · Site restrito e login personalizável

A base é a [1.1.1 validada](https://github.com/paulommaeda/nfse/commit/d12cb7c1ebfdcc39343c928310f4d9b588abf6b3). Naquela versão, o perfil de contabilidade exigia autenticação ao abrir seu portal. O administrador agora pode exigir autenticação também das demais páginas do site e aplicar a identidade visual do colégio ao login.

| Arquivo e ponto de entrada | Comportamento |
| --- | --- |
| `includes/AcessoSite.php` · `protegerPagina()`, `protegerRest()` | O site fica público por padrão. Quando a restrição está ativa, visitantes são encaminhados ao login e as rotas de conteúdo do WordPress exigem autenticação. As exceções usam caminhos exatos e as APIs dos outros plugins conservam seus próprios controles. |
| `includes/Admin.php` · `acessoSite()`, `salvarAcesso()` | O painel salva a restrição, a logo, as cores e os caminhos públicos em uma opção própria. Exige a mesma permissão administrativa e o nonce do painel fiscal. |
| `includes/views/`, `assets/acesso-site.css`, `assets/acesso-admin.js` | O formulário reaproveita o login nativo, fica ao lado da marca no desktop e abaixo dela no celular. O rodapé mostra “Desenvolvido por Paulo Maeda” e a versão ativa. |
| `includes/Contabilidade.php`, `includes/ContabilidadeVista.php` | O portal de contabilidade usa a mesma identidade de login e a mesma assinatura. |

**Para reproduzir.** Abra **Portal NFS-e → Acesso do site**, selecione a logo e as cores e salve. Ative a restrição e abra uma página em janela anônima. Após o login, confira o retorno ao endereço original. Repita com um caminho público cadastrado e teste a API do ERP com sua credencial.

**Verificação automatizada.** Rode `php tests/acesso-site.php` para conferir a opção desligada, retornos de login, exceções, acesso autenticado e escopo REST. Rode `php tests/validacao-dps.php` para repetir a regressão de NBS e XSD da base fiscal.

Na revisão de 02/12, o teste de acesso e a inspeção de sintaxe PHP e JavaScript passaram. Em WordPress 7.1.5 local com SQLite e PHP 8.4.14, os testes HTTP aprovaram gravação no painel, redirecionamento, login nativo, prévia, logo, cores, assinatura, exceções exatas, feeds, sitemaps, REST de conteúdo e a API do ERP com credencial fictícia. O ambiente isolado do Windows retornava falso em `is_readable()` para arquivos que podiam ser abertos. A cópia descartável do WordPress e a execução local do teste fiscal usaram uma adaptação de leitura. O gerador fiscal e os XSDs da 1.1.1 são os mesmos. A verificação não transmitiu notas à SEFIN nem executou plugins de acesso da instalação do colégio.

**Impacto e reversão.** A opção fica desligada na instalação. Não há migração da tabela fiscal ou mudança no contrato da planilha ou do ERP. Para desativar a restrição, desmarque a opção e salve. Para voltar ao código anterior, reinstale o ZIP 1.1.1. Ao ativar a restrição, exclua o portal e as páginas protegidas do cache público e verifique arquivos estáticos que precisem de acesso privado.

## 1.1.1 · 1 de dezembro de 2026 · DPS rejeitada em produção quando há NBS

### Incidente e reprodução na 1.1.0

O operador confirmou a versão 1.1.0 e o preenchimento do Código NBS no movimento rejeitado. A emissão em homologação havia funcionado. Produção mostrou “O XML gerado não atende ao leiaute nacional. Confira os dados fiscais e a versão do plugin.” O ponto de partida foi o commit [1fc6339](https://github.com/paulommaeda/nfse/commit/1fc6339fc372bd02113be5f4ea3ac7b8fc5851dd).

A mensagem vinha de `Sefin::validar()`. A assinatura da DPS já havia sido calculada. A chamada `DOMDocument::schemaValidate()` falhava antes de `Emissao::emitir()` gravar o novo XML de envio e chamar `Sefin::enviar()`. Na primeira tentativa, o movimento podia ficar **Rejeitado** com número e identificador da DPS já atribuídos, mesmo com `xml_dps` vazio. Se havia uma tentativa anterior, o fluxo de emissão pode ter consultado a SEFIN antes de reconstruir o XML.

Reproduzimos a mensagem na 1.1.0 com um movimento fictício em 01/12, variando somente o ambiente e a presença do NBS. Produção com NBS retornou o erro libxml **1871** em `cNBS`. O esquema aguardava a descrição do serviço ou, naquela posição, o código municipal opcional. Os outros três casos passaram. O movimento do contribuinte deve ser conferido no próprio WordPress com **Validar XML sem emitir**. A reprodução usou dados de teste.

### O que muda entre os XSDs

Os dois esquemas declaram a versão XML `1.01`, mas a sequência de elementos do tipo `TCCServ` é diferente. A tabela inclui somente os campos usados pelo plugin. O código nacional e a descrição são obrigatórios no XSD. O código municipal e o NBS são opcionais na sequência.

| Perfil da DPS | Como o plugin o seleciona | Ordem dentro de `infDPS/serv/cServ` |
| --- | --- | --- |
| `20260209` | Produção com data de emissão até 06/12/2026 | `cTribNac` → `cTribMun` → `xDescServ` → `cNBS` |
| `20261124` | Homologação e produção a partir de 07/12/2026 no calendário do plugin | `cTribNac` → `cTribMun` → `cNBS` → `xDescServ` |

A seleção considera o ambiente **do movimento** e o relógio de emissão em `America/Sao_Paulo`. Uma competência de novembro pode ser emitida em dezembro. A data de transição já existia na 1.1.0 e corresponde ao cronograma publicado em 27/11. Antes de alterar essa data em uma versão futura, confira o cronograma e os arquivos vigentes nos dois ambientes. [Cronograma oficial da NT 009](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/atualizacoes-e-implantacoes/cronograma-das-releases-da-nota-tecnica-009)

Em 01/12/2026, comparamos os seis XSDs distribuídos por perfil com os arquivos oficiais correspondentes. Após normalizar BOM e finais de linha, o conjunto de novembro coincidiu integralmente. O de fevereiro apresentou a diferença já documentada na 1.1.0, nas âncoras da expressão da série em `tiposSimples_v1.01.xsd`. A sequência em `tiposComplexos_v1.01.xsd` coincidiu com o original nos dois perfis. A correção foi feita no gerador PHP.

| Fonte consultada | Arquivo comparado | SHA-256 do ZIP baixado |
| --- | --- | --- |
| [Documentação de produção](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual) | [Pacote de 09/02, diretório interno Schemas/1.01](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/documentacao-atual/esquemas-xsd-v1.01-20260209.zip) | `e7935cbd9470527c6cc32984c1b2263e614183bf0139ce2733eaaed2de9a8072` |
| [Documentação de homologação](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita) | [Pacote de 24/11, arquivos na raiz](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/producao-restrita/esquemas-xsd-producao-restrita-20261124.zip) | `1ca83c1a7929f6d5684c9a17700fe3d3a375e4ea12b7ccb832bfc369768902c0` |

### Mapa da alteração

| Arquivo e ponto de entrada | Decisão e efeito |
| --- | --- |
| `includes/Sefin.php` · `dps()`, `ibscbs()` | A mesma escolha de perfil controla a ordem de `cNBS` e `xDescServ`, o restante da estrutura da DPS e o XSD usado para validá-la. A data da NT 009 ganhou um nome no código. O NBS continua texto, inclusive com zero inicial. Um campo opcional vazio é omitido por `campos()`. O XML é assinado após a montagem. |
| `includes/Sefin.php` · `validar()`, `erroXsd()` | Em uma falha, identifica ambiente, pacote e arquivo XSD. Quando o libxml identifica um elemento da NFS-e ou da assinatura, inclui o primeiro campo identificável e o código numérico. Mensagens de arquivo ausente ou de validação inconclusiva apontam para a instalação. O validador também atende ao pedido de cancelamento. |
| `includes/Emissao.php` · `validarXml()`, `novaIdentificacaoDps()`, `emitir()` | O teste local e a emissão usam o mesmo cálculo de número e série. Uma DPS existente conserva sua identificação. Em revisão, uma identificação ainda pendente é calculada em memória para o teste. Somente a ação de emitir faz a transição de estado e persiste os dados do envio. |
| `includes/Admin.php` · `detalhe()`, `acaoMovimento()` | O botão **Validar XML sem emitir** está no detalhe dos movimentos em revisão e rejeitados. O POST usa a permissão administrativa e o nonce da ação. O servidor lê o ambiente, o CNPJ e os dados salvos da própria linha. O resultado usa o aviso temporário do operador. |
| `portal-nfse-curitiba.php`, `update.json`, `dist/` | Cabeçalho e constante de versão passam a 1.1.1. O manifesto e o ZIP instalável são gerados juntos. |
| `tools/build-release.py`, `README.md`, `LEIA-ME.md`, `AGENTS.md`, `MANUTENCAO.md` | O pacote inclui este histórico e as instruções de continuidade. O manual explica a recuperação do movimento. O README aponta para o ZIP da própria revisão e para os documentos. |
| `API-ERP.md` · Resultado e reenvio | Explica quando o diagnóstico chega em `mensagem` e como o ERP deve interpretar `estado`. |
| `tests/validacao-dps.php` | Regressão executável a partir do repositório. Fixa o relógio, usa certificado efêmero, monta a DPS real e verifica assinatura, XSD e diagnóstico. |

A alteração é compatível com a tabela de movimentos existente e com os contratos de planilha e REST. A consulta do ERP pode receber o novo texto em `mensagem` após uma tentativa real rejeitada. Para automação, use `estado` como já previsto no contrato. Um teste pelo botão só exibe o aviso ao operador. Registros anteriores à inclusão do destinatário continuam sendo lidos por `Banco::dados()`.

### Diagnosticar no WordPress

Na fila de produção, abra o movimento original e salve quaisquer edições. Clique em **Validar XML sem emitir**. Essa ação usa o certificado cadastrado para assinar em memória, descarta o XML após o teste e não faz requisição à SEFIN. É possível testar o ambiente de um movimento mesmo que outro esteja ativo para transmissão. O CNPJ cadastrado e o do movimento precisam coincidir.

| Resultado | Como interpretar e prosseguir |
| --- | --- |
| Aviso de aprovação no topo | O XML produzido com os dados salvos passou no XSD daquele ambiente. Para autorizar uma nota de fato, use **Emitir NFS-e** no mesmo movimento quando essa for a operação desejada. |
| Falha local com `Campo … (libxml …)` | Guarde a versão instalada, o ambiente, o nome do XSD, o campo e o código. O erro 1871 aponta a posição de um elemento inesperado ou uma sequência incompleta. Outros códigos podem indicar formato ou limite. Para `cNBS`, confira **Código NBS**. Para `xDescServ`, confira **Descrição do serviço**. |
| Esquema indisponível ou falha de carregamento de XSD | Confira se o ZIP foi extraído integralmente e se o PHP pode ler o arquivo indicado e suas dependências na mesma pasta. Reinstalar o pacote íntegro recupera esses arquivos. |
| Mensagem iniciada por `SEFIN HTTP` numa emissão | É um retorno remoto. Interprete o código e a descrição devolvidos. Quando o estado for **Consultar SEFIN**, use a consulta da DPS existente antes de decidir sobre reenvio. |

O libxml pode inserir no erro bruto o próprio valor fiscal que falhou. O diagnóstico exibe apenas elementos dos namespaces da NFS-e e XMLDSig, identificados pelo nome, e o código da biblioteca. Caminhos absolutos, XML, dados do tomador e conteúdo do certificado ficam fora do aviso. A rotina restaura o modo de erros anterior e considera apenas os erros gerados nesta chamada. Se já houver erros acumulados por outro componente PHP, o buffer preexistente é preservado.

### Como reproduzir e verificar

A partir da raiz do repositório, execute com PHP 8.1 ou superior, DOM e OpenSSL. O teste gera sua própria chave RSA. Ele roda sem WordPress, banco, credenciais de contribuinte ou conexão fiscal.

```sh
php tests/validacao-dps.php
```

| Cobertura executada | Resultado esperado na 1.1.1 |
| --- | --- |
| Produção e homologação em 01/12, cada uma com e sem NBS | Quatro combinações aprovadas. Quando informado, `012345678` conserva as nove posições. |
| Produção às 23h59min59s de 06/12 e à meia-noite de 07/12, com e sem NBS | O primeiro instante usa fevereiro. O segundo usa novembro. A competência continua em novembro nos dois casos. |
| XML serializado em cada combinação | A sequência, a descrição, o `tpAmb`, o digest e a assinatura RSA são conferidos, além da validação independente com o XSD esperado. |
| Código municipal, IBS/CBS e destinatário distinto | Os dois XSDs aceitam o XML. O CPF do destinatário e o código municipal ocupam as posições previstas em cada leiaute. |
| Teste local de movimento rejeitado, em revisão com dados antigos e em estado de consulta | Rejeitado utiliza a série salva. Em revisão o cálculo ocorre em memória. O estado reservado à consulta é recusado pelo teste local. |
| Valor propositalmente inválido e erro anterior do libxml | O diagnóstico nomeia o campo, o ambiente, o XSD e o código. O valor inválido fica fora da mensagem. O modo de erros do chamador é restaurado. |

Para observar o defeito original usando o mesmo teste, crie uma cópia de trabalho do commit anterior. A execução na cópia para na primeira DPS de produção com NBS e apresenta a mensagem genérica. Execute o teste na versão corrigida para ver os casos restantes.

```sh
git worktree add --detach ../nfse-1.1.0 1fc6339fc372bd02113be5f4ea3ac7b8fc5851dd
mkdir -p ../nfse-1.1.0/tests
cp tests/validacao-dps.php ../nfse-1.1.0/tests/
php ../nfse-1.1.0/tests/validacao-dps.php
```

**Verificação no painel.** Em WordPress 7.1.5 local, PHP 8.4.28 e banco SQLite de teste, a 1.1.0 deixou um movimento fictício rejeitado, com DPS atribuída e XML de envio vazio. Com a 1.1.1, o POST autenticado do novo botão aprovou o mesmo registro. A comparação de todas as colunas da linha antes e depois foi idêntica. Em uma cópia descartável, a retirada temporária do XSD principal e depois de uma dependência produziu os diagnósticos de instalação previstos. A validade fiscal da nota real depende da autorização da SEFIN na instalação do contribuinte.

### Empacotamento, publicação e reversão

1. Verifique os arquivos PHP com `php -l` e execute o teste acima. Atualize a versão no cabeçalho e na constante do arquivo principal.
2. Rode `python3 tools/build-release.py`. Para 1.1.1, o resultado é `dist/portal-nfse-curitiba-1.1.1.zip`. Confira o hash com `sha256sum dist/portal-nfse-curitiba-1.1.1.zip` e compare com `sha256` em `update.json`. Repetir a construção com os mesmos arquivos produz o mesmo pacote.
3. O ZIP contém a pasta `portal-nfse-curitiba/`, os dois conjuntos de XSDs, as classes e os manuais. O teste executável e o script de construção ficam na raiz do repositório, nas pastas `tests/` e `tools/`. Para continuar em outra IA, forneça o repositório e a revisão em uso junto deste histórico.
4. Para validar uma versão em revisão, instale o ZIP em **Plugins → Adicionar plugin → Enviar plugin** e escolha substituir a versão instalada. A atualização automática do WordPress consulta o manifesto da branch `main`. Integrar o novo manifesto e o ZIP nessa branch disponibiliza o pacote aos sites que usam o atualizador.
5. Se for preciso reverter o código, reinstale o ZIP versionado anterior sobre a mesma pasta. A 1.1.1 dispensa migração do banco. A versão 1.1.0 volta a apresentar o erro com NBS no perfil de fevereiro. Preserve o histórico fiscal e consulte qualquer DPS com transmissão pendente antes de retomar as emissões.
