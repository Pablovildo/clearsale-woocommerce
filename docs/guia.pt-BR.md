# Guia completo do plugin

[Español](guia.es.md) · [English](guide.en.md) · **Português**

Versão documentada: 0.7.2. Última atualização: 31 de dezembro de 2026.

## 1. Resumo

Este plugin conecta uma loja WooCommerce à ClearSale. Ele envia cada pedido pago para análise de fraude, retém o pedido enquanto não há decisão e aplica o resultado na loja.

**Status:** pronto para validação por uma equipe técnica. **Ainda não deve ser usado em produção**, porque faltam os testes da [seção 9](#9-o-que-foi-testado-e-o-que-falta).

É um projeto independente. Não é um produto oficial da ClearSale, da Payway, da Fiserv nem da Mobbex.

## 2. Por que foi criado

A qualidade da análise depende dos dados que a ClearSale recebe. O objetivo principal é enviá-los completos e corretos:

- O fingerprint do dispositivo, com o mesmo identificador de sessão do pedido.
- Os dados disponíveis do cartão: BIN, últimos 4 dígitos, titular, validade, bandeira e parcelas.
- Totais que respeitam quantidades, descontos e impostos.
- Dados reais do comprador. Se falta um dado opcional, ele é omitido, não inventado.

O plugin foi escrito do zero, sem reutilizar código de outros plugins da ClearSale. Os casos de uso atuais são da Argentina: os gateways [Payway, Fiserv e Mobbex](#12-gateways-da-argentina). A Getnet está [excluída](#getnet-não-é-viável-para-a-clearsale).

## 3. Como funciona

1. **O cliente navega.** O plugin carrega os scripts da ClearSale e cria um identificador de sessão no cookie `csfw_sid`.
2. **O cliente paga.** O plugin salva a sessão no pedido e, se o pagamento é com Payway ou Fiserv, os dados permitidos do cartão. Com a Fiserv, a maioria chega na confirmação do pagamento. Com a Mobbex, todos.
3. **O pagamento é confirmado.** O pedido passa para "Processando" ou "Concluído" e fica retido imediatamente como "En análisis de fraude" (Em análise de fraude), exceto no modo passivo.
4. **O pedido é enviado** cerca de 30 segundos depois. Essa pausa permite que o gateway termine de salvar os dados. Se o processo de compra for interrompido, o envio é retomado após dois minutos.
5. **A ClearSale decide.** A resposta chega por webhook. Como reserva, o plugin consulta aos 5, 15, 30 e 60 minutos e, depois, a cada hora por cerca de sete dias.
6. **O plugin aplica a decisão.** Ele muda o status do pedido e adiciona uma nota.

A análise ocorre **depois da cobrança**, porque Payway, Fiserv e Mobbex, em sua configuração habitual, cobram e confirmam em uma única etapa. A exceção é o [Payway para WooCommerce](#payway-para-woocommerce) em uma loja de duas etapas: nesse caso a análise ocorre **antes** da cobrança.

### Resultado conforme a resposta da ClearSale

| Códigos | Significado | O que acontece com o pedido |
|---|---|---|
| `NVO`, `AMA`, `APG` | Em análise, ou aprovado na primeira etapa e aguardando o pagamento | Continua retido |
| `APA`, `APM` | Aprovado | Volta ao status anterior ou ao configurado |
| `RPM`, `RPA`, `RPP`, `SUS`, `FRD` | Reprovado | Passa para "Rechazado por fraude" (Reprovado por fraude) ou para o status configurado |
| `CAN` | O cliente pediu o cancelamento | Igual a uma reprovação |
| `ERR` | Erro de integração | Continua retido e exige revisão |

### Regras de segurança operacional

- **Modo passivo:** vem ativado. Registra as decisões sem alterar nenhum pedido.
- **Alterações manuais:** se uma pessoa muda o status de um pedido retido, o plugin não o sobrescreve. Só uma pessoa pode liberá-lo: se um gateway ou uma tarefa agendada tentar, o pedido volta à retenção ou à reprovação.
- **Outra tentativa de pagamento:** se o pagamento falha e o cliente paga de novo, o pedido é analisado outra vez com os dados novos.
- **Fiserv:** depois de uma reprovação, outro número de transação não basta para analisar de novo. Uma pessoa precisa revisar o pedido.
- **Aprovado depois de uma reprovação:** o pedido volta ao status que tinha antes da análise, mesmo que outro esteja configurado para os aprovados. Verifique se o pagamento continua válido, porque o gateway pode tê-lo anulado.
- **Decisão repetida:** uma segunda aprovação, ou uma segunda reprovação, só acrescenta uma nota.
- **Reprovação posterior à cobrança:** se a ClearSale reprova um pedido que já tinha aprovado, o pedido é retido, também quando o gateway cobrou em duas etapas.
- **Processos interrompidos:** se o servidor parar enquanto muda o status de um pedido, a tarefa seguinte conclui essa mudança.
- **Reembolsos:** o plugin nunca reembolsa. A decisão é da loja.
- **Estoque:** uma reprovação não devolve o estoque, porque o pedido continua aberto até você resolvê-lo. O WooCommerce o devolve quando o pedido passa a "Cancelado".
- **A ClearSale não responde:** o plugin tenta de novo após 1, 5, 15, 60, 180, 360 e 720 minutos, cerca de 22 horas no total. Se tudo falhar, o pedido continua retido e recebe uma nota.
- **Pedidos repetidos:** se a ClearSale já tinha o pedido porque um envio foi interrompido, o plugin consulta o status. Se for de outra loja, avisa que falta o prefixo e não aceita decisões sobre ele.
- **Tarefas perdidas:** uma vez por dia são retomados os envios e as consultas que ficaram sem agendamento.
- **Avisos do WooCommerce:** ao voltar da retenção, o e-mail ao cliente não se repete, mas as ações internas de "Processando" ou "Concluído" são executadas outra vez. Verifique se suas extensões de faturamento ou envio toleram isso.

## 4. Requisitos

- WordPress 6.5, WooCommerce 8.2 e PHP 7.4, ou versões posteriores.
- `ApiKey`, `ClientID` e `ClientSecret` da ClearSale.
- Um site público com HTTPS, para receber o webhook.
- WP-Cron em funcionamento. Em produção, convém executá-lo com um cron do servidor.
- Para os dados de cartão da Payway e da Fiserv, a página de pagamento clássica com `[woocommerce_checkout]`. A Mobbex e o Payway para WooCommerce funcionam com a clássica e com a de blocos.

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
| Activar (Ativar) | Liga o envio de pedidos. Ao desligar, os que já estavam em andamento terminam a análise | Não |
| Ambiente (Ambiente) | Testes ou produção | Testes |
| ApiKey, ClientID, ClientSecret | Credenciais da ClearSale | Vazio |
| APP_ID del fingerprint (APP_ID do fingerprint) | Identificador usado pelos scripts | Primeiros 10 caracteres do ClientID |
| Región de análisis (Região de análise) | `USA` ou `BRA`. A conta usada nos testes da Argentina funciona com `USA` | `USA` |
| Medios de pago a analizar (Meios de pagamento a analisar) | Gateways cujos pedidos são enviados | Payway para WooCommerce, Payway, Fiserv e Mobbex |
| Medios que cobran con tarjeta (Meios que cobram com cartão) | Gateways informados como cartão mesmo que não salvem os dados | Nenhum |
| Estados que inician el análisis (Status que iniciam a análise) | Quando o pedido é enviado | Processando e Concluído |
| Modo pasivo (Modo passivo) | Registra sem alterar pedidos. Os que já estavam retidos são liberados ou reprovados mesmo assim | Sim |
| Estado: en análisis, aprobado, rechazado (Status: em análise, aprovado, reprovado) | Status aplicados pelo plugin | Próprios; ao aprovar, o anterior |
| Campo del documento (Campo do documento) | Metadado com o documento do comprador | Vazio; com Payway e Mobbex, usa-se o DNI do titular. Convém preenchê-lo com a Fiserv |
| Prefijo del pedido (Prefixo do pedido) | Obrigatório se várias lojas, ou uma loja e sua cópia de testes, compartilham a conta | Vazio |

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
| 409 | O pedido ainda está sendo enviado, ou esta loja não o enviou |

Se o site tiver senha de servidor ou firewall, é preciso liberar o caminho `/wp-json/csfw/`.

## 7. Dados enviados

| Grupo | Dados |
|---|---|
| Pedido | ID, data, e-mail, totais, frete, moeda, IP e número visível |
| Comprador | Nome, e-mail, documento, endereço e telefone de cobrança e de entrega |
| Produtos | ID, nome, preço cobrado, quantidade e categoria |
| Pagamento | Tipo, data, valor, gateway e número da transação |
| Cartão (Payway, Fiserv e Mobbex) | BIN, últimos 4 dígitos, titular, validade, bandeira, parcelas e ticket, conforme o que o gateway fornecer |
| Dispositivo | Identificador de sessão do fingerprint |

Detalhes importantes:

- **Telefones argentinos:** os prefixos 54, 9, 0 e 15 são removidos e o código de área é separado. Os códigos de quatro dígitos vão junto com o número, porque a ClearSale aceita três.
- **Documento:** é enviado com os dados de cobrança. Nos de entrega, só se a mesma pessoa receber.
- **Estado e código postal:** são obrigatórios para a ClearSale. Se faltarem, são enviados `XX` e `00000000`.
- **IP:** é usado o endereço visto pelo servidor ou pelo último proxy, não o que o comprador pode escrever. A Cloudflare é reconhecida automaticamente. Com outra CDN, configure o servidor para receber o IP real ou use o filtro `csfw_customer_ip`.
- **Parcelas:** é enviada a quantidade real do plano, não o código interno do gateway.
- **Pagamentos com vários cartões:** com a Mobbex, cada cartão aprovado é informado com seu valor.
- **Bandeira do cartão:** se o gateway não a informar, ela é deduzida do BIN.

### Privacidade e segurança

- O plugin nunca lê nem salva o número completo do cartão ou o CVV.
- Os dados de cartão da Payway e da Fiserv são salvos temporariamente no pedido. São apagados quando a ClearSale o aceita, ou se o pagamento falha, é cancelado ou reembolsado. Se o pedido for abandonado, após sete dias. Também ao desinstalar o plugin.
- Com a Mobbex, este plugin não salva dados de cartão: lê os que o plugin da Mobbex deixa no pedido. Esses dados, com o número mascarado, permanecem ali porque são da Mobbex.
- A tela de configurações não mostra os segredos salvos.
- A API do WooCommerce e seus webhooks não incluem os dados de cartão salvos por este plugin.
- O cliente vê "En revisión" (Em revisão) ou "No aprobado" (Não aprovado) em sua conta e na página de rastreamento, não a palavra fraude.
- Os registros e as notas ocultam credenciais e e-mails.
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
| O pedido continua "Pendiente de envío" (Pendente de envio) | WP-Cron. O pedido fica retido até que as tarefas voltem a ser executadas |
| Faltam dados do cartão | Se a página de pagamento clássica (exceto com a Mobbex) e um dos plugins da [seção 12](#12-gateways-da-argentina) estão em uso |

**Antes de desativar o plugin**, resolva os pedidos em "En análisis de fraude". A desativação interrompe os envios e as consultas pendentes, e os status próprios deixam de estar disponíveis. Se você o ativar de novo, eles são retomados.

## 9. O que foi testado e o que falta

Testes realizados em 30 e 31 de dezembro de 2026 com WordPress 7.2 e WooCommerce 11.4.2.

| Área | Status |
|---|---|
| Login, envio e consulta | Testado com o sandbox real da ClearSale |
| Pedidos sem estado, código postal, telefone ou rua | Aceitos pelo sandbox |
| Fingerprint | Testado no navegador com os scripts reais |
| Aprovação e reprovação | Testado com o sandbox, forçando a decisão pela API |
| Novas tentativas, duplicados e alterações manuais | Testado com respostas simuladas |
| Armazenamento de pedidos clássico e HPOS | Testado |
| Webhook | Testado apenas com chamadas próprias |
| Payway para WooCommerce | Testado com os ambientes de teste reais da Payway e da ClearSale, em uma e duas etapas |
| Payway, plugin oficial | Testado apenas com um gateway que a imita |
| Fiserv | Testado com seu plugin real 2.1 e o sandbox da ClearSale. A página de pagamento e as respostas da Fiserv foram simuladas |
| Mobbex | Testado com seu plugin real 6.0.1 e o sandbox da ClearSale: página da Mobbex, dois cartões e formulário na loja. As respostas da Mobbex foram simuladas conforme sua documentação |
| Produção | Não testado |
| Versões mínimas | Testado com WordPress 6.5 e WooCommerce 8.2, em PHP 8.3. Falta PHP 7.4 |

O sandbox revelou um erro da versão 0.1.0, já corrigido: a ClearSale rejeita campos personalizados que não conhece. **A versão 0.1.0 não deve ser usada.**

### Lista de validação

- [ ] A ClearSale envia o webhook a um site público e o pedido muda de status.
- [ ] Compra com o plugin real da Payway, sem 3DS.
- [ ] Compra com o plugin real da Payway, com 3DS.
- [ ] Compra com o ambiente de testes da Fiserv, com e sem 3DS.
- [ ] A Fiserv informa BIN, validade, titular e parcelas em sua confirmação para a Argentina.
- [ ] Compra no modo de teste da Mobbex: a ClearSale recebe BIN, últimos 4 dígitos, titular, validade, parcelas e DNI.
- [ ] Compra com dois cartões na Mobbex, se a loja usa essa opção.
- [ ] Compra parcelada: a ClearSale recebe a quantidade correta.
- [ ] Pagamento recusado: não é enviado e os dados do cartão são apagados.
- [ ] A ClearSale confirma o servidor de produção: `integration.clear.sale` ou `integration.clearsale.com.br`.
- [ ] A ClearSale confirma o `APP_ID` e que os scripts do fingerprint são os atuais.
- [ ] A ClearSale confirma se reenvia o webhook e como tratar cartões de débito.
- [ ] A ClearSale confirma se é preciso informar o pagamento (`PGA`) quando responde `APG`, e como quer receber o acréscimo financeiro, que hoje vai só nos totais.
- [ ] Teste com PHP 7.4.
- [ ] Revisão de código e de segurança por outra pessoa.

## 10. Se for substituir outro plugin da ClearSale

- **Gateways:** só a Payway, a Fiserv e a Mobbex têm um adaptador próprio. Os demais podem enviar menos dados de cartão até que o seu seja adicionado. A Getnet está [excluída](#getnet-não-é-viável-para-a-clearsale).
- **Migração:** a configuração e as análises em andamento não são importadas. Convém resolver as pendências antes da troca.
- **Página de pagamento em blocos:** os pedidos são enviados, mas sem os dados de cartão do plugin oficial da Payway. O plugin da Fiserv usa a página clássica. Com a Mobbex e com o Payway para WooCommerce, chegam completos.
- **Idioma:** a tela e as notas estão apenas em espanhol. Os textos estão preparados para tradução.
- **Titularidade:** é preciso definir nome, marca, suporte e manutenção.

Ordem recomendada: validar em um site de testes, ativar em modo passivo em uma loja real, comparar as decisões e, por último, desativar o modo passivo.

## 11. Para desenvolvedores

| Arquivo | Responsabilidade |
|---|---|
| `src/Analysis.php` | Ciclo da análise: envio, novas tentativas, consultas e decisão |
| `src/OrderMapper.php` | Converte o pedido para o formato da ClearSale |
| `src/PaymentData.php` | Dados de pagamento permitidos |
| `src/CustomerIp.php` | IP do comprador |
| `src/Gateways/CardGateway.php` | Base comum para novos adaptadores |
| `src/Gateways/Payway.php`, `src/Gateways/Fiserv.php`, `src/Gateways/Mobbex.php` | Adaptadores da Payway, da Fiserv e da Mobbex |
| `src/Client.php` | Comunicação com a API |
| `src/Webhook.php` | Recebimento de decisões |
| `src/Fingerprint.php`, `assets/fingerprint.js` | Scripts e sessão do dispositivo |
| `src/Settings.php`, `src/OrderAdmin.php` | Telas do painel |

| Filtro | Uso |
|---|---|
| `csfw_payment_data` | Adicionar os dados de cartão de outro gateway |
| `csfw_payments` | Informar vários pagamentos em um pedido |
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

## 12. Gateways da Argentina

| | Payway | Fiserv | Mobbex |
|---|---|---|---|
| Plugin compatível | `payway-ar/plugin-woocommerce` e sua versão comunitária | [Fiserv - WooCommerce Gateway](https://www.fiserv.com.mx/plugins/) 2.1 | [Mobbex for WooCommerce](https://github.com/mobbexco/woocommerce) 6.0 |
| ID no WooCommerce | `payway_gateway` | `spyr_firstdata_gateway` | `mobbex` e `mobbex_transparent` |
| Onde o cliente paga | Na loja | Na página da Fiserv | Na página da Mobbex ou, com Transparent, na loja |
| BIN, últimos 4 dígitos, validade e bandeira | Sim | Sim, na confirmação do pagamento | Sim, na confirmação do pagamento |
| Titular | Sim | Só se a Fiserv informar um nome diferente do de cobrança | Sim |
| Documento | DNI do titular | Não é solicitado: é preciso configurar "Campo del documento" | DNI do titular |
| Parcelas | Sim | Sim | Sim |

### Payway para WooCommerce

[Payway para WooCommerce](https://github.com/Pablovildo/payway-woocommerce) é um plugin independente, feito para trabalhar com este. É a opção recomendada para cobrar com a Payway:

- Informa BIN, últimos 4 dígitos, titular, DNI, validade, bandeira, parcelas, cupom e ID do pagamento. Quase todos são confirmados com a Payway depois da cobrança.
- Funciona com a página de pagamento clássica, a de blocos e HPOS.
- Em lojas de duas etapas, cobra quando a ClearSale aprova e anula quando reprova.
- O número e o código do cartão não passam pela loja.

Configuração:

1. Em "Medios de pago a analizar" (Meios de pagamento a analisar), escolha **Payway (pwfw)**. **Ao atualizar de uma versão anterior, ele não é adicionado sozinho.**
2. Se a loja opera em duas etapas, adicione **En espera** (Aguardando) em "Estados que inician el análisis" (Status que iniciam a análise).
3. Desative o modo passivo quando quiser que a decisão cobre ou anule.

Não precisa de um adaptador neste plugin: usa os filtros públicos dele. A coluna "Payway" da tabela anterior se refere ao plugin oficial.

### Caso de uso: Fiserv

1. O cliente escolhe a Fiserv e, se a loja oferecer, as parcelas. O plugin salva a quantidade de parcelas.
2. O cliente paga na página da Fiserv. A loja não vê o número do cartão.
3. A Fiserv confirma o pagamento por duas vias: uma notificação direta ao servidor e o retorno do cliente à loja.
4. O plugin obtém dessa confirmação os dados permitidos do cartão. Se as duas chegarem, **prevalece a notificação direta**, porque ela não passa pelo navegador do cliente.
5. O pedido é enviado à ClearSale e os dados do cartão são apagados da loja.

### Configuração com a Fiserv

1. Instale o plugin da Fiserv. Escolha **Argentina** como país e **Posnet** como revendedor.
2. Informe o nome da loja e a chave compartilhada fornecidos pela Fiserv.
3. Em "Authorisation Method", use **Hosted Payment**. Assim, o cartão é digitado na página da Fiserv e não na loja.
4. Verifique se a Fiserv consegue acessar `https://SEU-DOMINIO/wc-api/fdnotify`.
5. Nas configurações da ClearSale, adicione a Fiserv a "Medios de pago a analizar" (Meios de pagamento a analisar). **Ao atualizar da 0.1.1, ela não é adicionada automaticamente.**
6. Se a loja pede o DNI no checkout, informe seu metadado em "Campo del documento" (Campo do documento).

Detalhes:

- O plugin da Fiserv envia o nome de cobrança como titular. Se ele voltar igual, não é informado à ClearSale, porque não comprova quem é o titular.
- Os meios locais sem cartão são enviados como "outro meio de pagamento".
- O plugin global "Fiserv Checkout for WooCommerce", publicado no WordPress.org, é outro produto e não tem adaptador. Seus pedidos podem ser enviados, mas sem dados de cartão.

### Caso de uso: Mobbex

1. O cliente escolhe a Mobbex e paga com cartão na página da Mobbex ou, se a loja usa Transparent, em um formulário da própria loja.
2. A Mobbex confirma o pagamento com uma notificação direta ao servidor. Ela inclui o cartão com o número mascarado, por exemplo `450799******0010`, o titular, seu DNI, a validade e as parcelas.
3. O plugin da Mobbex valida a notificação, salva-a no pedido e o marca como pago.
4. O plugin da ClearSale lê esses dados e envia o pedido. Não lê nada do que o cliente digita no formulário.
5. Se o cliente pagou com vários cartões, é enviado um pagamento para cada um, com seu valor. Os recusados não são enviados.

### Configuração com a Mobbex

1. Verifique se o site usa HTTPS. Sem HTTPS, o plugin da Mobbex não funciona.
2. Instale o ZIP da [última versão publicada](https://github.com/mobbexco/woocommerce/releases/latest) e informe a API Key e o Access Token da Mobbex.
3. Para os testes, ative o modo de teste da Mobbex e use seus [cartões de teste](https://mobbex.dev/medios-de-pago-para-pruebas).
4. Verifique se a Mobbex consegue acessar `https://SEU-DOMINIO/wp-json/mobbex/v1/webhook`. Sem essa notificação, o pedido não é confirmado nem analisado.
5. Nas configurações da ClearSale, adicione a Mobbex a "Medios de pago a analizar" (Meios de pagamento a analisar). Se a loja usa Transparent, adicione também esse meio. **Ao atualizar de uma versão anterior, eles não são adicionados automaticamente.**
6. Deixe "Campo del documento" (Campo do documento) vazio para usar o DNI do titular. Se você o preencher, esse documento tem prioridade.

Detalhes:

- Convém cobrar na página da Mobbex. Com Transparent, o cartão passa pelo servidor da loja, o que traz obrigações PCI maiores.
- Os pagamentos sem cartão, como dinheiro ou transferência, são enviados como "outro meio de pagamento", com o documento do comprador se a Mobbex o informar.
- Com vários cartões, é enviado o documento do comprador, porque pode haver mais de um titular.
- Se a Mobbex repetir o aviso de um pagamento aprovado, o pedido continua retido até que a ClearSale decida.

### Getnet não é viável para a ClearSale

**A Getnet Argentina está excluída desta integração.** Com seu plugin atual não é possível obter os dados do cartão, de que a ClearSale precisa para uma boa análise.

O [Getnet Argentina para WooCommerce](https://wordpress.org/plugins/integrar-getnet-con-woo/) 0.1.5 foi avaliado em dezembro de 2026:

- **O cliente não digita o cartão na loja.** Ele paga na página da Getnet, que está em outro domínio, e o navegador impede que a loja leia o que é digitado ali.
- **A Getnet não documenta esses dados em sua resposta.** A API que ela usa só descreve o status, o código de autorização e a referência do pagamento. Não constam BIN, últimos 4 dígitos, titular, validade nem parcelas. Isso vem da [documentação pública](https://docs.sipago.coop/docs/API%20Cobros/EstadoOrden) da SiPago, outra marca da mesma plataforma (Geopagos), porque não foi encontrada uma da Getnet Argentina.
- **Pedir o cartão na loja antes de ir para a Getnet não é uma alternativa.** O cliente o digitaria duas vezes e a loja assumiria obrigações de segurança PCI muito maiores.

Na prática:

- A Getnet não aparece em "Medios de pago a analizar" (Meios de pagamento a analisar). Seus pedidos não são enviados à ClearSale, nem automática nem manualmente.
- A loja pode continuar cobrando com a Getnet, mas **esses pedidos não têm análise de fraude da ClearSale**.

A decisão pode ser revista se a Getnet passar a informar BIN, últimos 4 dígitos, titular e parcelas por sua API ou seu webhook.
