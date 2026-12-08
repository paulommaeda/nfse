# API do Portal NFS-e Curitiba

Use a URL base exibida em **Portal NFS-e → API do ERP** no WordPress. Com links permanentes ativos, o formato usual é `https://seu-site.example/wp-json/portal-nfse/v1/`. Envie `X-NFSE-Token` em todas as chamadas e `Content-Type: application/json` nos envios. A chave é de uso servidor a servidor. A rotação revoga imediatamente a chave anterior.

| Verbo e rota | Finalidade |
|---|---|
| `GET /conexao` | Confere a credencial e retorna o CNPJ e o ambiente ativo. |
| `POST /movimentos` | Envia de 1 a 500 movimentos para revisão. |
| `GET /movimentos/{referencia}?ambiente=homologacao` | Consulta um movimento pela referência. |
| `GET /movimentos/{referencia}/xml?ambiente=homologacao` | Lê o XML autorizado. |
| `GET /movimentos/{referencia}/xml?ambiente=homologacao&tipo=cancelamento` | Lê o XML do evento de cancelamento, quando houver. |

O ambiente deve ser explícito em todos os envios e consultas. Use `homologacao` ou `producao`. O envio aceita o ambiente ativo configurado no painel. A consulta pode buscar o ambiente escolhido mesmo que ele esteja inativo. Use HTTPS e o endereço base retornado pelo WordPress. Se o site usa a URL `?rest_route=`, acrescente a rota ao valor de `rest_route` e passe os outros parâmetros com `&`.

## Exemplo de envio

Este exemplo demonstra o formato da API com dados fictícios. O serviço e demais enquadramentos da emissão devem vir da configuração fiscal do contribuinte.

```http
POST /wp-json/portal-nfse/v1/movimentos HTTP/1.1
Content-Type: application/json
X-NFSE-Token: SUA_CHAVE
```

```json
{
  "ambiente": "homologacao",
  "movimentos": [
    {
      "referencia": "ERP-RECEBIMENTO-1532",
      "competencia": "2026-11-01",
      "tomador_documento": "52998224725",
      "tomador_nome": "Tomador de Exemplo",
      "valor": "245.00",
      "descricao": "Serviço prestado na competência informada",
      "codigo_servico": "080101",
      "iss_tributacao": "1",
      "iss_retencao": "1"
    }
  ]
}
```

### Campos de cada movimento

| Campo | Regra |
|---|---|
| `referencia` | Obrigatório. ID externo estável, até 100 caracteres com letras ASCII, números, ponto, sublinhado, dois-pontos ou hífen. Começa por letra ou número. Para a deduplicação, maiúsculas e minúsculas são equivalentes. |
| `competencia` | Obrigatório. `AAAA-MM-DD` ou `DD/MM/AAAA`, nunca posterior à data de envio. |
| `tomador_documento`, `tomador_nome` | Obrigatórios. CPF ou CNPJ válido como texto, com zeros à esquerda e nome de até 150 caracteres. |
| `valor`, `descricao` | Obrigatórios. Valor positivo como string decimal com até duas casas e descrição de até 2.000 caracteres. |
| `codigo_servico` | Obrigatório. Código nacional com seis dígitos. |
| `codigo_municipal`, `nbs`, `tomador_email` | Opcionais. Código tributário municipal com três dígitos, NBS com nove e e-mail válido. Preencha os códigos exigidos pelo serviço. |
| `tomador_municipio`, `tomador_cep`, `tomador_logradouro`, `tomador_numero`, `tomador_bairro`, `tomador_complemento` | Opcionais em conjunto. Ao informar endereço, preencha os cinco primeiros campos. Use o IBGE de sete dígitos e o CEP de oito. |
| `iss_tributacao`, `iss_imunidade`, `iss_retencao`, `iss_aliquota` | Tributação `1` tributável (padrão), `2` imunidade ou `4` não incidência. Tipo de imunidade de `0` a `5` quando aplicável. Retenção `1` sem retenção (padrão) ou `2` pelo tomador. A alíquota é um percentual e só deve ser enviada quando aplicável. |
| `retencao_inss`, `retencao_irrf`, `retencao_csll` | Valores monetários opcionais das retenções federais. |
| `tributos_simples` | Percentual total aproximado para ME/EPP optante. A emissão de ME/EPP exige este campo ou os três percentuais por esfera. |
| `tributos_federais`, `tributos_estaduais`, `tributos_municipais` | Percentuais aproximados por esfera. Envie os três juntos quando esta for a forma utilizada. |
| `ibscbs_operacao`, `ibscbs_cst`, `ibscbs_classificacao`, `ibscbs_consumo_pessoal` | Grupo opcional. Forneça os quatro campos quando aplicável, respectivamente `cIndOp` (seis dígitos), `CST` (três), `cClassTrib` (seis), e `0` ou `1` para uso ou consumo pessoal. |
| `destinatario_documento`, `destinatario_nome` | Preencha os dois quando o destinatário do serviço for uma pessoa distinta do tomador. Para mensalidades, use o CPF e o nome do aluno. No leiaute de produção anterior à NT 009, um destinatário distinto exige o grupo IBS/CBS. |
| `destinatario_municipio`, `destinatario_cep`, `destinatario_logradouro`, `destinatario_numero`, `destinatario_bairro`, `destinatario_complemento` | Endereço do destinatário. Ao informar endereço, preencha os cinco primeiros campos. Use o IBGE de sete dígitos e o CEP de oito. |
| `destinatario_telefone`, `destinatario_email` | Contato opcional do destinatário. Telefone com DDD e e-mail válido. |

### Resultado e reenvio

O lote pode ter sucesso parcial. HTTP `200` significa que o lote foi processado. Examine `resumo` e `resultados`, que seguem a ordem dos itens. Cada item retorna `resultado` com um dos valores `criado`, `ja_existia`, `conflito`, `invalido` ou `falha`. `criado` e `ja_existia` trazem `movimento`, inclusive `estado`. Uma repetição com referência e dados iguais é idempotente por CNPJ e ambiente. Uma repetição com dados diferentes retorna `conflito` e preserva o registro. Em caso de falha de transporte, repita o mesmo lote com as mesmas referências.

O status de um movimento retorna `id`, `referencia`, `cnpj_emissor`, `ambiente`, `estado`, `origem`, `competencia`, `valor`, `id_dps`, `numero_nfse`, `chave_acesso`, `mensagem`, `xml_disponivel`, `evento_cancelamento_disponivel` e `atualizado_em` (UTC). Estados previstos:

| Estado | Significado |
|---|---|
| `revisao` | Importado e disponível para revisão no painel. |
| `enviando` | Transmissão ou consulta em andamento. |
| `verificar` | A confirmação da emissão depende de consulta à SEFIN no painel. |
| `rejeitado` | A última tentativa foi rejeitada. A mensagem orienta a correção. |
| `emitido` | Autorizado. `chave_acesso` e XML estão disponíveis. |
| `cancelando` | Pedido ou consulta do cancelamento em andamento. |
| `verificar_cancelamento` | O cancelamento precisa de confirmação pela SEFIN. |
| `cancelado` | Cancelamento confirmado. O evento XML está disponível. |

Na 1.1.1, uma falha local de XSD durante a emissão pode trazer ambiente, esquema, campo XML e código libxml em `mensagem`. Use `estado` para decisões automáticas e apresente `mensagem` ao operador como texto de diagnóstico. A ação **Validar XML sem emitir** do painel exibe o resultado apenas ao usuário que a executou. As rotas e os campos do contrato mantêm o formato da 1.1.0.

A partir da 1.2.1, a mensagem do erro E0008 pode incluir o horário de processamento retornado pela SEFIN. Na nova tentativa pelo painel para um movimento rejeitado com E0008, a transmissão pode levar cinco segundos adicionais.

O endpoint do XML devolve `chave_acesso`, `tipo`, `nome` e `conteudo_base64`. Decodifique o último campo e grave os bytes com o nome informado. O endpoint devolve HTTP `404` se o XML ou o movimento não estiver disponível. Credencial inválida retorna `401`, a exigência de HTTPS retorna `403`, formato inválido retorna `400` e configuração incompatível com o ambiente do envio retorna `409`.

Na 1.2.2, o XML de produção continua no leiaute NT004 enquanto o plugin usar o endpoint existente da SEFIN. A data de emissão não troca mais o leiaute. O formato das rotas, o identificador da DPS e o fluxo de consulta/reenvio permanecem os mesmos. Um resultado positivo da validação local não comprova autorização da nota.
