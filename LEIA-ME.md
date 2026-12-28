# Portal NFS-e Curitiba 1.2.5

Plugin independente para receber movimentos de serviços prestados em Curitiba, conferi-los e emitir NFS-e pelo Emissor Nacional. Cada instalação cadastra um CNPJ. As filas de homologação e produção mantêm referências e documentos separados.

## Instalação

1. No WordPress, abra **Plugins → Adicionar plugin → Enviar plugin** e instale o ZIP. Ative o plugin.
2. Em **Portal NFS-e → Configurações**, cadastre o CNPJ do prestador, a inscrição municipal quando aplicável, o regime tributário e uma série exclusiva para este emissor. O número da DPS é o ID do movimento na fila somado ao número inicial de referência menos um. Pode haver saltos na sequência.
3. Mantenha **Homologação** selecionada. No próprio painel em HTTPS, importe o certificado A1 em `.pfx` ou `.p12` e teste a conexão. O conteúdo do A1 é armazenado criptografado no banco com uma chave derivada do salt de autenticação do WordPress. Após alteração do salt, carregue o certificado novamente.
4. Em **Importar planilha**, baixe o modelo XLSX ou CSV, preencha os movimentos e envie o arquivo. Confira o resultado de cada linha. Em **Movimentos**, abra um registro, confira os dados fiscais e use **Emitir NFS-e**. A opção **Emitir selecionados** permite transmitir os movimentos marcados na página.
5. Após homologar a emissão com os dados do contribuinte, valide os códigos do serviço, retenções e enquadramento com a contabilidade. A ativação de **Produção** fica nas configurações. Importe os movimentos para a fila de produção e confira o ambiente antes de emitir.
6. Em **API do ERP**, gere a chave e copie-a para a configuração do ERP. O arquivo [API-ERP.md](API-ERP.md) descreve a integração. O ERP pode enviar e consultar movimentos. A transmissão fiscal é acionada no painel do plugin.

Requisitos do servidor: WordPress 6.2+, PHP 8.1+ em 64 bits, HTTPS e extensões DOM, OpenSSL, Sodium, cURL e zlib. Para XLSX, são necessárias também Zip e SimpleXML. A comunicação de saída em HTTPS precisa alcançar a SEFIN Nacional; o transporte do certificado usa cURL com suporte a certificado de cliente em PEM. Se o WordPress usa um proxy reverso, configure-o para reconhecer HTTPS. Em multisite, configure cada site individualmente.

## Atualização do plugin

O WordPress verifica as versões no repositório público [paulommaeda/nfse](https://github.com/paulommaeda/nfse). Em **Plugins → Plugins instalados → Portal NFS-e Curitiba**, use **Ativar atualizações automáticas** para permitir que o WordPress instale as próximas versões. O botão de verificar em **Painel → Atualizações** permite consultar atualizações disponíveis. O site precisa alcançar `raw.githubusercontent.com` por HTTPS. Para validar um ZIP ainda não publicado, faça um backup e, em uma cópia de testes, acesse **Plugins → Adicionar plugin → Enviar plugin**. Envie o arquivo e confirme a substituição da versão existente. Não desinstale a versão anterior antes de substituir.

## Portal da Contabilidade

1. Em **Usuários → Adicionar novo**, crie uma conta individual para cada pessoa do escritório e selecione o perfil **Contabilidade NFS-e**. Para revogar a consulta, altere o perfil ou remova a conta.
2. Em **Portal NFS-e**, abra **Portal da Contabilidade** e compartilhe o endereço. Com links permanentes, o caminho é `/contabilidade-nfse/`. Mesmo com o ambiente de emissão em homologação, o portal consulta somente as notas autorizadas em produção do CNPJ configurado neste site.
3. A contabilidade entra pelo formulário do portal e filtra por **Competência**, **Data de emissão** ou **Data de cancelamento**. As datas de emissão e cancelamento correspondem ao registro da confirmação pelo plugin, no horário de Brasília. O CSV e o ZIP usam os filtros selecionados. O filtro por data de cancelamento permite localizar eventos registrados após a competência original.
4. O ZIP reúne os XMLs de autorização e os eventos disponíveis. Para baixar o PDF, use **DANFSe** na linha da nota. O link abre a consulta oficial. O ZIP requer a extensão Zip do PHP. Ao abrir o relatório no Excel, importe a chave de acesso e os demais identificadores como texto para preservar todos os dígitos.

O perfil dá acesso à consulta e aos arquivos das notas deste plugin. A emissão, o cancelamento, o certificado e a chave do ERP são gerenciados pelo perfil administrativo. Se o site usa cache de página ou CDN, exclua a rota do portal e a URL alternativa com o parâmetro `portal_nfse_contabilidade` do cache.

## Acesso do site e tela de login

1. Abra **Portal NFS-e → Acesso do site**, selecione uma logo da biblioteca de mídia e defina as cores do painel, fundo e botão. Salve e use **Prévia do login** para conferir a página.
2. Para exigir login, marque **Restringir o site a usuários conectados** e salve. A opção vem desligada. O login está em `/entrar-nfse/` ou `/?portal_nfse_login=1` com links permanentes simples. Ele usa a autenticação e a recuperação de senha do WordPress.
3. Se outro plugin precisa de um endereço público para autenticação ou retorno de SSO, cadastre o caminho exato em **Exceções para integrações de acesso**. Se ele também controla a página de login, libere o endereço `/entrar-nfse/` nas regras desse plugin. A restrição abrange as páginas do WordPress e suas rotas REST de conteúdo. Cada plugin continua responsável por autorizar suas rotas REST. A integração com o ERP usa sua própria chave.

Para integrar por código, o filtro `portal_nfse_restringir_pagina` recebe a decisão inicial e o caminho relativo ao site. O filtro `portal_nfse_restringir_rota_rest` recebe a decisão inicial e um `WP_REST_Request`.

Ao ativar a restrição, limpe o cache público de páginas do WordPress e do CDN. URLs de arquivos estáticos podem ser atendidas diretamente pelo servidor. Guarde documentos privados em um armazenamento que exija autorização no download.

## Planilhas e revisão

Em **Portal NFS-e → Movimentos**, escolha o mês e ano em **Competência** e clique em **Filtrar**. A lista e os contadores de status consideram o mês no ambiente selecionado. Combine a competência com o status e a busca por referência ou chave de acesso. Para listar todos os meses, deixe **Competência** em branco e filtre novamente.

Use a primeira aba **Movimentos** no XLSX. A primeira linha preenchida contém os nomes das colunas do modelo. Colunas opcionais podem ser omitidas. Os limites são 500 movimentos e 5 MB por arquivo. O CSV aceita `;` ou `,`, com aspas em valores que contêm o próprio separador. Use UTF-8. Cole valores nas células com fórmulas antes de importar.

Use uma referência estável para a mesma operação fiscal, como `ERP-RECEBIMENTO-1532`. Se o movimento puder chegar pelo ERP e pela planilha, mantenha a mesma referência nos dois canais. Uma repetição com os mesmos dados retorna o registro existente. Uma referência repetida com dados diferentes resulta em conflito. Para corrigir a fila, edite o movimento existente em **Movimentos** enquanto estiver em revisão ou rejeitado. Documentos e códigos devem estar em formato texto na planilha para preservar zeros à esquerda. Não envie planilhas que já tenham sido emitidas por outro sistema como se fossem movimentos novos.

Para mensalidades com responsável e aluno distintos, informe o responsável em `tomador_documento` e `tomador_nome`. Informe o CPF e o nome do aluno em `destinatario_documento` e `destinatario_nome`. Endereço, telefone e e-mail podem ser informados com o prefixo `destinatario_`. Se informar endereço, preencha município IBGE, CEP, logradouro, número e bairro. Quando o próprio tomador for o destinatário, deixe as colunas de destinatário em branco. O leiaute usado no endereço atual de produção exige o grupo IBS/CBS para identificar o destinatário separado.

### Marcar movimentos para emissão por planilha

1. Em **Portal NFS-e → Marcar para emissão**, escolha o ambiente e a competência. Envie a planilha de conciliação XLSX ou um CSV com a coluna **Referência**. A primeira aba do XLSX deve trazer esse cabeçalho na primeira linha preenchida. Se houver uma coluna **Competência**, os valores devem coincidir com o mês escolhido. Use as referências já cadastradas no portal.
2. Clique em **Importar e marcar** e confira o resultado por linha. A importação apenas marca movimentos existentes, em revisão ou rejeitados, do emissor selecionado. Referências ausentes ou de outro mês aparecem como pendências. Movimentos emitidos, em consulta ou em outros estados aparecem como ignorados. Uma importação adicional acrescenta marcações à fila.
3. Abra **Ver movimentos a emitir**. O filtro **A emitir** combina com ambiente, competência, status e busca. Confira os movimentos e marque as caixas da página antes de clicar em **Emitir selecionados**. Após a autorização, o movimento sai do filtro. Para retirar uma marca manualmente, abra o movimento e clique em **Retirar marcação**.

### Conferir um movimento que falhou na validação do XML

1. Abra **Portal NFS-e → Movimentos** e selecione o movimento original, em revisão ou rejeitado. A versão 1.1.1 corrige a posição do **Código NBS** na DPS de produção do leiaute de fevereiro de 2026. Preserve o código fiscal do serviço.
2. Se editou algum campo, clique em **Salvar dados do movimento**. Depois clique em **Validar XML sem emitir**. O plugin assina uma DPS temporária com o A1 cadastrado e verifica o XSD do ambiente indicado no movimento. O aviso no topo mostra o resultado deste teste. A mensagem junto ao estado registra a tentativa de emissão anterior.
3. Se a validação apontar um campo, confira o nome XML e o código libxml na seção de diagnóstico do guia técnico. Se o XML passar e você quiser efetivamente emitir a nota, use **Emitir NFS-e** no mesmo movimento. A identificação da DPS já atribuída será reutilizada.

O histórico do incidente, os campos por leiaute, os testes e as instruções para manutenção estão em [MANUTENCAO.md](MANUTENCAO.md).

Em caso de resposta inconclusiva, abra o movimento e escolha **Consultar SEFIN**. O portal consulta o identificador da DPS e confere o XML retornado. Se for necessário reenviar, **Reconsultar e reenviar mesma DPS** preserva a identificação fiscal. Se a nota localizada for de outro movimento, confira a numeração e o documento no Emissor Nacional.

### SEFIN E0008 na emissão

A SEFIN rejeita a DPS quando seu horário de emissão é posterior ao horário de processamento. O horário de emissão vem do relógio do servidor, no fuso de Brasília. A competência da planilha continua sendo a do serviço.

Se o movimento estiver **Rejeitado** com E0008, abra o registro existente e clique em **Emitir NFS-e**. O portal consulta a mesma DPS antes de transmiti-la. Se precisar enviar, gera e assina o XML com o horário atual e espera até 20 segundos antes da transmissão. Junto à meia-noite, a espera é limitada ao tempo restante do dia. Isso dá margem a pequenas diferenças de relógio.

Se o erro persistir, o detalhe do movimento mostra a hora enviada e, quando a SEFIN a informar, a hora de processamento. Com esses horários, peça à hospedagem para verificar a sincronização do relógio do servidor. O botão **Validar XML sem emitir** confere o XML localmente. Essa validação independe do relógio da SEFIN.

Na emissão de ME/EPP, preencha **Total aproximado do Simples (%)** para a competência do movimento. Se os totais foram apurados por esfera, preencha juntos os três campos de total aproximado federal, estadual e municipal. Movimentos rejeitados podem ser corrigidos na fila e enviados novamente com a mesma DPS.

Após a autorização, baixe o XML da NFS-e pelo painel. A consulta oficial de produção dá acesso ao documento emitido pelo contribuinte e ao DANFSe, conforme a disponibilidade do portal. O cancelamento com evento direto `101101` está disponível para notas emitidas por esta instalação, sujeito às regras municipais e ao retorno da SEFIN. O pedido administrativo, a substituição e a impressão local do DANFSe ficam fora desta versão.

## Escopo fiscal

O plugin prepara DPS do prestador com município de prestação em Curitiba, tomador identificado no Brasil e opção de identificar um destinatário distinto. Dá suporte à tributação do ISS, imunidade e não incidência, retenção pelo tomador, grupos de totais de tributos e classificação básica de IBS/CBS. Operações que exigem deduções, construção civil, intermediário, comércio exterior, benefícios específicos ou outros grupos fiscais devem ser tratadas pelo Emissor Nacional ou por uma integração que cubra o cenário. O plugin leva os parâmetros preenchidos à SEFIN, que valida as regras fiscais do contribuinte e da competência.

A partir da versão 1.2.2, o leiaute acompanha o endereço utilizado: o endpoint atual de produção conserva a NT004 com o XSD `20260209`; a homologação mantém o perfil `20261124`. A virada de 7/12 não altera o XML enviado ao endereço atual. A migração para os novos endpoints da NT009 v1.02 é uma etapa futura, após homologação. Veja o [comunicado oficial de coexistência](https://www.gov.br/nfse/pt-br/noticias/releases-1-2-e-3-da-nota-tecnica-009-entram-em-producao-em-07-de-dezembro). **Validar XML sem emitir** só verifica o formato local: não consulta nem obtém autorização da SEFIN. Os XSDs inclusos usam como referência o [Portal Nacional da NFS-e](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica) e a cópia versionada em [nfse-nacional/nfse-php](https://github.com/nfse-nacional/nfse-php/tree/03781dd3d1f1314f41f5a36bc43bb8d4093e9d7e/references/schemas). Na cópia local de 09/02/2026, a expressão da série foi adaptada à sintaxe XSD. Consulte também o [cronograma da Nota Técnica 009](https://www.gov.br/nfse/pt-br/biblioteca/documentacao-tecnica/atualizacoes-e-implantacoes/cronograma-das-releases-da-nota-tecnica-009).
