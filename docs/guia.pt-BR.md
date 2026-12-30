# Guia completo do plugin

[Español](guia.es.md) · [English](guide.en.md) · **Português**

Versão documentada: 0.1.1. Última atualização: 30 de dezembro de 2026.

## 1. Resumo

Este plugin conecta uma loja WooCommerce à ClearSale. Ele envia cada pedido pago para análise de fraude, retém o pedido enquanto não há decisão e aplica o resultado na loja.

**Status:** pronto para validação por uma equipe técnica. **Ainda não deve ser usado em produção**, porque faltam os testes da [seção 9](#9-o-que-foi-testado-e-o-que-falta).

É um projeto independente. Não é um produto oficial da ClearSale nem da Payway.

## 2. Por que foi criado

A qualidade da análise depende dos dados que a ClearSale recebe. O objetivo principal é enviá-los completos e corretos:

- O fingerprint do dispositivo, com o mesmo identificador de sessão do pedido.
- Os dados disponíveis do cartão: BIN, últimos 4 dígitos, titular, validade, bandeira e parcelas.
- Totais que respeitam quantidades, descontos e impostos.
- Dados reais do comprador. Se falta um dado opcional, ele é omitido, não inventado.

O plugin foi escrito do zero, sem reutilizar código de outros plugins da ClearSale. O primeiro caso de uso é a Argentina com o gateway Payway (antes Decidir).

## 3. Como funciona

1. **O cliente navega.** O plugin carrega os scripts da ClearSale e cria um identificador de sessão no cookie `csfw_sid`.
2. **O cliente paga.** O plugin salva a sessão no pedido e, se o pagamento é com Payway, os dados permitidos do cartão.
3. **O pagamento é confirmado.** O pedido passa para "Processando" ou "Concluído" e o envio é agendado para 30 segundos depois. Essa pausa permite que o gateway termine de salvar os dados.
4. **O pedido é enviado.** Fora do modo passivo, ele fica no status "En análisis de fraude" (Em análise de fraude).
5. **A ClearSale decide.** A resposta chega por webhook. Como reserva, o plugin consulta após 5, 10, 15 e 30 minutos e, depois, a cada hora por cerca de sete dias.
6. **O plugin aplica a decisão.** Ele muda o status do pedido e adiciona uma nota.

A análise ocorre **depois da cobrança**, porque a Payway cobra e confirma em uma única etapa.

### Resultado conforme a resposta da ClearSale

| Códigos | Significado | O que acontece com o pedido |
|---|---|---|
| `NVO`, `AMA`, `APG` | Em análise ou aguardando pagamento | Continua retido |
| `APA`, `APM` | Aprovado | Volta ao status anterior ou ao configurado |
| `RPM`, `RPA`, `RPP`, `SUS`, `FRD` | Reprovado | Passa para "Rechazado por fraude" (Reprovado por fraude) ou para o status configurado |
| `CAN` | O cliente pediu o cancelamento | Igual a uma reprovação |
| `ERR` | Erro de integração | Continua retido e exige revisão |

### Regras de segurança operacional

- **Modo passivo:** vem ativado. Registra as decisões sem alterar nenhum pedido.
- **Alterações manuais:** se uma pessoa muda o status de um pedido retido, o plugin não o sobrescreve.
- **Reembolsos:** o plugin nunca reembolsa. A decisão é da loja.
- **A ClearSale não responde:** o plugin tenta de novo após 1, 5, 15, 60, 180, 360 e 720 minutos, cerca de 22 horas no total. Se tudo falhar, o pedido continua retido e recebe uma nota.
- **Pedidos repetidos:** se a ClearSale já tinha o pedido, o plugin consulta o status em vez de falhar.

## 4. Requisitos

- WordPress 6.5, WooCommerce 8.2 e PHP 7.4, ou versões posteriores.
- `ApiKey`, `ClientID` e `ClientSecret` da ClearSale.
- Um site público com HTTPS, para receber o webhook.
- WP-Cron em funcionamento. Em produção, convém executá-lo com um cron do servidor.
- Para os dados de cartão da Payway, a página de pagamento clássica com `[woocommerce_checkout]`.

## 5. Instalação

1. Se houver outro plugin da ClearSale, desative-o para não enviar os pedidos duas vezes.
2. Envie o ZIP em **Plugins > Adicionar novo > Enviar plugin** e ative-o.
3. Abra **WooCommerce > Configurações > Integração > ClearSale**.
4. Escolha o ambiente de testes e informe as credenciais. Ao salvar, a conexão é verificada.
5. Copie a URL do webhook exibida na tela e entregue-a à ClearSale.
6. Mantenha o modo passivo durante os primeiros testes.

Para gerar o ZIP a partir do repositório, execute `bin/build.sh`. O arquivo fica em `dist/`.

### Configurações

A tela do plugin está apenas em espanhol. Por isso, a tabela mostra cada rótulo com sua tradução.

| Configuração | Uso | Valor inicial |
|---|---|---|
| Activar (Ativar) | Liga o envio de pedidos | Não |
| Ambiente (Ambiente) | Testes ou produção | Testes |
| ApiKey, ClientID, ClientSecret | Credenciais da ClearSale | Vazio |
| APP_ID del fingerprint (APP_ID do fingerprint) | Identificador usado pelos scripts | Primeiros 10 caracteres do ClientID |
| Región de análisis (Região de análise) | `USA` ou `BRA`. A conta usada nos testes da Argentina funciona com `USA` | `USA` |
| Medios de pago a analizar (Meios de pagamento a analisar) | Gateways cujos pedidos são enviados | Payway |
| Medios que cobran con tarjeta (Meios que cobram com cartão) | Gateways informados como cartão mesmo que não salvem os dados | Nenhum |
| Estados que inician el análisis (Status que iniciam a análise) | Quando o pedido é enviado | Processando e Concluído |
| Modo pasivo (Modo passivo) | Registra sem alterar pedidos | Sim |
| Estado: en análisis, aprobado, rechazado (Status: em análise, aprovado, reprovado) | Status aplicados pelo plugin | Próprios; ao aprovar, o anterior |
| Campo del documento (Campo do documento) | Metadado com o documento do comprador | Vazio; com Payway, usa-se o DNI do titular |
| Prefijo del pedido (Prefixo do pedido) | Diferencia lojas que compartilham a conta | Vazio |

As credenciais também podem ser definidas no `wp-config.php` com `CSFW_API_KEY`, `CSFW_CLIENT_ID` e `CSFW_CLIENT_SECRET`.

## 6. Webhook

A ClearSale deve enviar as decisões para:

```
POST https://SEU-DOMINIO/wp-json/csfw/v1/status
```

Exemplo de requisição:

```http
Content-Type: application/json
clearsale-apikey: A_API_KEY_DA_CONTA

{"ID": "1234", "Status": "APA", "Score": "12.5"}
```

| Resposta | Motivo |
|---|---|
| 200 | Decisão recebida |
| 400 | Falta o `ID` ou o status não é válido |
| 401 | A chave está ausente ou incorreta |
| 404 | O pedido não existe ou não foi analisado |
| 409 | O pedido ainda está sendo enviado |

Se o site tiver senha de servidor ou firewall, é preciso liberar o caminho `/wp-json/csfw/`.

## 7. Dados enviados

| Grupo | Dados |
|---|---|
| Pedido | ID, data, e-mail, totais, frete, moeda, IP e número visível |
| Comprador | Nome, e-mail, documento, endereço e telefone de cobrança e de entrega |
| Produtos | ID, nome, preço cobrado, quantidade e categoria |
| Pagamento | Tipo, data, valor, gateway e número da transação |
| Cartão (Payway) | BIN, últimos 4 dígitos, titular, validade, bandeira, parcelas e ticket, conforme o que o gateway fornecer |
| Dispositivo | Identificador de sessão do fingerprint |

Detalhes importantes:

- **Telefones argentinos:** os prefixos 54, 9, 0 e 15 são removidos e o código de área é separado. Os códigos de quatro dígitos vão junto com o número, porque a ClearSale aceita três.
- **Estado e código postal:** são obrigatórios para a ClearSale. Se faltarem, são enviados `XX` e `00000000`.
- **Parcelas:** é enviada a quantidade real do plano, não o código interno da Payway.
- **Bandeira do cartão:** se a Payway não a informar, ela é deduzida do BIN.

### Privacidade e segurança

- O plugin nunca lê nem salva o número completo do cartão ou o CVV.
- Os dados obtidos do formulário da Payway são salvos temporariamente no pedido. São apagados quando a ClearSale o recebe, ou se o pagamento falha ou é cancelado.
- A tela de configurações não mostra os segredos salvos.
- Os registros ocultam credenciais e e-mails.
- A loja deve informar em sua política de privacidade que compartilha dados com a ClearSale.
- O fingerprint pode aguardar o consentimento de cookies com o filtro `csfw_load_fingerprint`.

## 8. Uso diário e problemas frequentes

Cada pedido analisado mostra a decisão e, se a ClearSale a informar, a pontuação. O menu de ações inclui **"Enviar a ClearSale o actualizar"** (Enviar à ClearSale ou atualizar). Os erros ficam em **WooCommerce > Status > Logs**, com a origem `clearsale`.

| Situação | O que verificar |
|---|---|
| O pedido não é enviado | Se o plugin está ativado, o gateway selecionado e o WP-Cron funcionando. Pedidos criados no painel não são enviados automaticamente |
| Aparece "Sin fingerprint" (Sem fingerprint) | Bloqueadores, consentimento de cookies ou otimizadores de JavaScript |
| Aparece "No se pudo analizar" (Não foi possível analisar) | A nota do pedido indica o erro. Corrija-o e use a ação manual |
| A decisão não chega | A URL e a chave do webhook. A consulta periódica deve trazê-la mesmo assim |
| Faltam dados do cartão | Se a página de pagamento clássica e o plugin da Payway estão em uso |

**Antes de desativar o plugin**, resolva os pedidos em "En análisis de fraude". A desativação cancela os envios e as consultas pendentes, e os status próprios deixam de estar disponíveis.

## 9. O que foi testado e o que falta

Testes realizados em 30 de dezembro de 2026 com WordPress 7.2 e WooCommerce 11.4.2.

| Área | Status |
|---|---|
| Login, envio e consulta | Testado com o sandbox real da ClearSale |
| Pedidos sem estado, código postal, telefone ou rua | Aceitos pelo sandbox |
| Fingerprint | Testado no navegador com os scripts reais |
| Aprovação e reprovação | Testado com o sandbox, forçando a decisão pela API |
| Novas tentativas, duplicados e alterações manuais | Testado com respostas simuladas |
| Armazenamento de pedidos clássico e HPOS | Testado |
| Webhook | Testado apenas com chamadas próprias |
| Payway | Testado apenas com um gateway que a imita |
| Produção | Não testado |
| Versões mínimas de PHP, WordPress e WooCommerce | Não testado |

O sandbox revelou um erro da versão 0.1.0, já corrigido: a ClearSale rejeita campos personalizados que não conhece. **A versão 0.1.0 não deve ser usada.**

### Lista de validação

- [ ] A ClearSale envia o webhook a um site público e o pedido muda de status.
- [ ] Compra com o plugin real da Payway, sem 3DS.
- [ ] Compra com o plugin real da Payway, com 3DS.
- [ ] Compra parcelada: a ClearSale recebe a quantidade correta.
- [ ] Pagamento recusado: não é enviado e os dados do cartão são apagados.
- [ ] A ClearSale confirma o servidor de produção: `integration.clear.sale` ou `integration.clearsale.com.br`.
- [ ] A ClearSale confirma o `APP_ID` e que os scripts do fingerprint são os atuais.
- [ ] A ClearSale confirma se reenvia o webhook e como tratar cartões de débito.
- [ ] Teste com as versões mínimas declaradas.
- [ ] Revisão de código e de segurança por outra pessoa.

## 10. Se for substituir outro plugin da ClearSale

- **Gateways:** só a Payway tem um adaptador completo. Os demais podem enviar menos dados de cartão até que o seu seja adicionado.
- **Migração:** a configuração e as análises em andamento não são importadas. Convém resolver as pendências antes da troca.
- **Página de pagamento em blocos:** os pedidos são enviados, mas sem os dados obtidos do formulário da Payway.
- **Idioma:** a tela e as notas estão apenas em espanhol. Os textos estão preparados para tradução.
- **Titularidade:** é preciso definir nome, marca, suporte e manutenção.

Ordem recomendada: validar em um site de testes, ativar em modo passivo em uma loja real, comparar as decisões e, por último, desativar o modo passivo.

## 11. Para desenvolvedores

| Arquivo | Responsabilidade |
|---|---|
| `src/Analysis.php` | Ciclo da análise: envio, novas tentativas, consultas e decisão |
| `src/OrderMapper.php` | Converte o pedido para o formato da ClearSale |
| `src/PaymentData.php` | Dados de pagamento permitidos |
| `src/Gateways/Payway.php` | Adaptador da Payway |
| `src/Client.php` | Comunicação com a API |
| `src/Webhook.php` | Recebimento de decisões |
| `src/Fingerprint.php`, `assets/fingerprint.js` | Scripts e sessão do dispositivo |
| `src/Settings.php`, `src/OrderAdmin.php` | Telas do painel |

| Filtro | Uso |
|---|---|
| `csfw_payment_data` | Adicionar os dados de cartão de outro gateway |
| `csfw_order_data` | Ajustar o pedido antes do envio |
| `csfw_legal_document` | Informar o documento do comprador |
| `csfw_should_analyze_order` | Decidir quais pedidos são analisados |
| `csfw_load_fingerprint` | Condicionar o carregamento do fingerprint |
| `csfw_api_base_url` | Mudar o servidor da ClearSale |

Ações disponíveis: `csfw_session_captured`, `csfw_order_submitted` e `csfw_status_received`.

Execute os testes em um site descartável, porque eles criam pedidos e mudam configurações:

```bash
WP_PATH=/caminho/para/um/wordpress/de/teste php tests/integration.php
```

Mais detalhes, em espanhol: [API da ClearSale](api-clearsale.md) e [requisitos e pendências](requisitos.md).
