# Complete plugin guide

[Español](guia.es.md) · **English** · [Português](guia.pt-BR.md)

Documented version: 0.7.2. Last updated: December 31, 2026.

## 1. Summary

This plugin connects a WooCommerce store to ClearSale. It sends each paid order for fraud analysis, holds the order until there is a decision, and applies the result in the store.

**Status:** ready for a technical team to validate. **Do not use it in production yet**: the tests listed in [section 9](#9-what-has-been-tested-and-what-is-missing) are still pending.

This is an independent project. It is not an official ClearSale, Payway, Fiserv or Mobbex product.

## 2. Why it was built

The quality of the analysis depends on the data ClearSale receives. The main goal is to send complete and correct data:

- The device fingerprint, with the same session identifier as the order.
- The available card data: BIN, last 4 digits, cardholder, expiration date, brand and installments.
- Totals that reflect quantities, discounts and taxes.
- Real buyer data. If an optional value is missing, it is left out, not made up.

The plugin was written from scratch, without reusing code from other ClearSale plugins. The current use cases are for Argentina: the [Payway, Fiserv and Mobbex](#12-gateways-in-argentina) gateways. Getnet is [excluded](#getnet-is-not-viable-for-clearsale).

## 3. How it works

1. **The customer browses.** The plugin loads the ClearSale scripts and creates a session identifier in the `csfw_sid` cookie.
2. **The customer pays.** The plugin saves the session in the order and, for Payway or Fiserv payments, the permitted card data. With Fiserv, most of it arrives when the payment is confirmed. With Mobbex, all of it does.
3. **The payment is confirmed.** The order moves to "Processing" or "Completed", and is held right away as "En análisis de fraude" (Under fraud analysis), except in passive mode.
4. **The order is sent** about 30 seconds later. This pause lets the gateway finish saving its data. If the purchase process is cut off, the order is sent after two minutes.
5. **ClearSale decides.** The answer arrives by webhook. As a backup, the plugin checks at 5, 15, 30 and 60 minutes, and then every hour for about seven days.
6. **The plugin applies the decision.** It changes the order status and adds a note.

The analysis happens **after the charge**, because Payway, Fiserv and Mobbex, in their usual configuration, charge and confirm in a single step. The exception is [Payway para WooCommerce](#payway-para-woocommerce) with a two-step merchant: there the analysis happens **before** the charge.

### Result for each ClearSale answer

| Codes | Meaning | What happens to the order |
|---|---|---|
| `NVO`, `AMA`, `APG` | Under analysis, or approved in the first stage and awaiting payment | Stays on hold |
| `APA`, `APM` | Approved | Returns to its previous status, or to the configured one |
| `RPM`, `RPA`, `RPP`, `SUS`, `FRD` | Rejected | Moves to "Rechazado por fraude" (Rejected for fraud), or to the configured status |
| `CAN` | The customer asked to cancel | Same as a rejection |
| `ERR` | Integration error | Stays on hold and needs review |

### Operating safeguards

- **Passive mode:** on by default. It records decisions without changing any order.
- **Manual changes:** if a person changes the status of a held order, the plugin does not overwrite it. Only a person can release it: if a gateway or a scheduled task tries to, the order goes back on hold or back to rejected.
- **Another payment attempt:** if the payment fails and the customer pays again, the order is analyzed again with the new data.
- **Fiserv:** after a rejection, a different transaction number is not enough to analyze the order again. A person must review it.
- **Approved after a rejection:** the order returns to the status it had before the analysis, even if another one is configured for approved orders. Check that the payment is still valid, because the gateway may have voided it.
- **Repeated decision:** a second approval, or a second rejection, only adds a note.
- **Rejection after the charge:** if ClearSale rejects an order it had already approved, the order is held, even if the gateway charged it in two steps.
- **Interrupted processes:** if the server stops while an order is changing status, the next task finishes that change.
- **Refunds:** the plugin never issues refunds. The merchant decides.
- **Stock:** a rejection does not restore stock, because the order stays open until you resolve it. WooCommerce restores it when the order changes to "Cancelled".
- **ClearSale does not respond:** the plugin retries after 1, 5, 15, 60, 180, 360 and 720 minutes, about 22 hours in total. If every attempt fails, the order stays on hold and gets a note.
- **Repeated orders:** if ClearSale already has the order because a submission was cut off, the plugin checks its status. If it belongs to another store, it warns that the prefix is missing and does not accept decisions for it.
- **Lost tasks:** once a day, submissions and checks that were left unscheduled are resumed.
- **WooCommerce notices:** when an order returns from being on hold, the customer email is not repeated, but the internal "Processing" or "Completed" actions run again. Check that your invoicing or shipping extensions can handle this.

## 4. Requirements

- WordPress 6.5, WooCommerce 8.2 and PHP 7.4, or later versions.
- `ApiKey`, `ClientID` and `ClientSecret` from ClearSale.
- A public site with HTTPS, to receive the webhook.
- A working WP-Cron. In production, running it from a server cron job is recommended.
- For Payway and Fiserv card data, the classic checkout page with `[woocommerce_checkout]`. Mobbex and Payway para WooCommerce work with both the classic and the block-based page.

## 5. Installation

1. If another ClearSale plugin is active, deactivate it so orders are not sent twice.
2. Upload the ZIP in **Plugins > Add New > Upload Plugin** and activate it.
3. Open **WooCommerce > Settings > Integration > ClearSale**.
4. Choose the sandbox environment and enter the credentials. Saving tests the connection.
5. Copy the webhook URL shown on the screen and give it to ClearSale.
6. Keep passive mode on during the first tests.

To build the ZIP from the repository, run `bin/build.sh`. The file is created in `dist/`.

### Settings

The plugin's own screen is only in Spanish, so the table shows each label with its translation.

| Setting | Purpose | Default |
|---|---|---|
| Activar (Enable) | Turns order submission on. When turned off, orders already in progress finish their analysis | No |
| Ambiente (Environment) | Sandbox or production | Sandbox |
| ApiKey, ClientID, ClientSecret | ClearSale credentials | Empty |
| APP_ID del fingerprint (Fingerprint APP_ID) | Identifier used by the scripts | First 10 characters of the ClientID |
| Región de análisis (Analysis region) | `USA` or `BRA`. The account used for the Argentina tests works with `USA` | `USA` |
| Medios de pago a analizar (Payment methods to analyze) | Gateways whose orders are sent | Payway para WooCommerce, Payway, Fiserv and Mobbex |
| Medios que cobran con tarjeta (Methods that charge cards) | Gateways reported as card payments even if they do not store card data | None |
| Estados que inician el análisis (Statuses that start the analysis) | When the order is sent | Processing and Completed |
| Modo pasivo (Passive mode) | Records without changing orders. Orders already on hold are still released or rejected | Yes |
| Estado: en análisis, aprobado, rechazado (Status: under analysis, approved, rejected) | Statuses the plugin applies | The plugin's own; on approval, the previous one |
| Campo del documento (Document field) | Order metadata with the buyer's ID document | Empty; with Payway and Mobbex, the cardholder's DNI is used. Filling it in is recommended with Fiserv |
| Prefijo del pedido (Order prefix) | Required if several stores, or a store and its test copy, share an account | Empty |

Credentials can also be defined in `wp-config.php` with `CSFW_API_KEY`, `CSFW_CLIENT_ID` and `CSFW_CLIENT_SECRET`.

## 6. Webhook

ClearSale must send decisions to:

```
POST https://YOUR-DOMAIN/wp-json/csfw/v1/status
```

Sample request:

```http
Content-Type: application/json
clearsale-apikey: THE_ACCOUNT_API_KEY

{"ID": "1234", "Status": "APA", "Score": "12.5"}
```

| Response | Reason |
|---|---|
| 200 | Decision received |
| 400 | The `ID` is missing or the status is not valid |
| 401 | The key is missing or incorrect |
| 404 | The order does not exist or was not analyzed |
| 409 | The order is still being sent, or this store did not send it |

If the site uses a server password or a firewall, the `/wp-json/csfw/` path must be allowed.

## 7. Data sent

| Group | Data |
|---|---|
| Order | ID, date, email, totals, shipping, currency, IP and visible number |
| Buyer | Name, email, ID document, address and phone for billing and shipping |
| Products | ID, name, price charged, quantity and category |
| Payment | Type, date, amount, gateway and transaction number |
| Card (Payway, Fiserv and Mobbex) | BIN, last 4 digits, cardholder, expiration date, brand, installments and ticket, depending on what the gateway provides |
| Device | Fingerprint session identifier |

Important details:

- **Argentine phone numbers:** the prefixes 54, 9, 0 and 15 are removed, and the area code is separated. Four-digit area codes are sent together with the number, because ClearSale accepts three digits.
- **ID document:** it is sent with the billing data. In the shipping data, only if the same person receives the order.
- **State and postal code:** ClearSale requires both. If they are missing, `XX` and `00000000` are sent.
- **IP:** the address seen by the server or by the last proxy is used, not one the buyer can write. Cloudflare is recognized automatically. With another CDN, configure the server to receive the real IP or use the `csfw_customer_ip` filter.
- **Installments:** the real number of installments in the plan is sent, not the gateway's internal code.
- **Payments with several cards:** with Mobbex, each approved card is reported with its amount.
- **Card brand:** if the gateway does not report it, it is inferred from the BIN.

### Privacy and security

- The plugin never reads or stores the full card number or the CVV.
- Payway and Fiserv card data is stored temporarily in the order. It is deleted when ClearSale accepts the order, or if the payment fails, is cancelled or is refunded. If the order is abandoned, after seven days. Also when the plugin is uninstalled.
- With Mobbex, this plugin does not store card data: it reads what the Mobbex plugin leaves in the order. That data, with the masked number, stays there because it belongs to Mobbex.
- The settings screen does not display saved secrets.
- The WooCommerce API and its webhooks do not include the card data stored by this plugin.
- The customer sees "En revisión" (Under review) or "No aprobado" (Not approved) in their account and on the order tracking page, not the word fraud.
- Logs and notes hide credentials and email addresses.
- The store must state in its privacy policy that it shares data with ClearSale.
- The fingerprint can wait for cookie consent through the `csfw_load_fingerprint` filter.

## 8. Daily use and common problems

Each analyzed order shows the decision and, if ClearSale reports it, the score. The order actions menu includes **"Enviar a ClearSale o actualizar"** (Send to ClearSale or refresh). Errors are in **WooCommerce > Status > Logs**, under the `clearsale` source.

| Situation | What to check |
|---|---|
| The order is not sent | That the plugin is enabled, the gateway is selected and WP-Cron works. Orders created in the admin panel are not sent automatically |
| "Sin fingerprint" (No fingerprint) appears | Blockers, cookie consent or JavaScript optimizers |
| "No se pudo analizar" (Could not be analyzed) appears | The order note states the error. Fix it and use the manual action |
| The decision does not arrive | The webhook URL and key. The periodic check should still retrieve it |
| The order stays in "Pendiente de envío" (Waiting to be sent) | WP-Cron. The order stays on hold until tasks run again |
| Card data is missing | That the classic checkout page (except with Mobbex) and one of the plugins in [section 12](#12-gateways-in-argentina) are in use |

**Before deactivating the plugin**, resolve the orders in "En análisis de fraude". Deactivating it stops pending submissions and checks, and its own statuses are no longer available. If you activate it again, they are resumed.

## 9. What has been tested and what is missing

Tests were run on December 30 and 31, 2026 with WordPress 7.2 and WooCommerce 11.4.2.

| Area | Status |
|---|---|
| Login, submission and status check | Tested with the real ClearSale sandbox |
| Orders without state, postal code, phone or street | Accepted by the sandbox |
| Fingerprint | Tested in a browser with the real scripts |
| Approval and rejection | Tested with the sandbox, forcing the decision through the API |
| Retries, duplicates and manual changes | Tested with simulated responses |
| Classic order storage and HPOS | Tested |
| Webhook | Tested only with our own calls |
| Payway para WooCommerce | Tested with the real Payway and ClearSale test environments, in one and two steps |
| Payway, official plugin | Tested only with a gateway that imitates it |
| Fiserv | Tested with its real 2.1 plugin and the ClearSale sandbox. The Fiserv payment page and responses were simulated |
| Mobbex | Tested with its real 6.0.1 plugin and the ClearSale sandbox: Mobbex page, two cards and in-store form. The Mobbex responses were simulated according to its documentation |
| Production | Not tested |
| Minimum versions | Tested with WordPress 6.5 and WooCommerce 8.2, on PHP 8.3. PHP 7.4 is still missing |

The sandbox revealed an error in version 0.1.0, now fixed: ClearSale rejects custom fields it does not know. **Version 0.1.0 must not be used.**

### Validation checklist

- [ ] ClearSale sends the webhook to a public site and the order changes status.
- [ ] Purchase with the real Payway plugin, without 3DS.
- [ ] Purchase with the real Payway plugin, with 3DS.
- [ ] Purchase with the Fiserv test environment, with and without 3DS.
- [ ] Fiserv reports BIN, expiration date, cardholder and installments in its confirmation for Argentina.
- [ ] Purchase in Mobbex test mode: ClearSale receives BIN, last 4 digits, cardholder, expiration date, installments and DNI.
- [ ] Purchase with two cards in Mobbex, if the store uses that option.
- [ ] Purchase in installments: ClearSale receives the correct number.
- [ ] Declined payment: it is not sent and the card data is deleted.
- [ ] ClearSale confirms the production server: `integration.clear.sale` or `integration.clearsale.com.br`.
- [ ] ClearSale confirms the `APP_ID` and that the fingerprint scripts are current.
- [ ] ClearSale confirms whether it retries the webhook and how to handle debit cards.
- [ ] ClearSale confirms whether the payment must be reported (`PGA`) when it answers `APG`, and how it wants to receive the financing surcharge, which is currently only in the totals.
- [ ] Test with PHP 7.4.
- [ ] Code and security review by another person.

## 10. If it will replace another ClearSale plugin

- **Gateways:** only Payway, Fiserv and Mobbex have their own adapter. The others may send less card data until their own is added. Getnet is [excluded](#getnet-is-not-viable-for-clearsale).
- **Migration:** settings and analyses in progress are not imported. Resolve pending orders before switching.
- **Block-based checkout:** orders are sent, but without the card data of the official Payway plugin. The Fiserv plugin uses the classic page. With Mobbex and Payway para WooCommerce, the data arrives complete.
- **Language:** the screen and notes are only in Spanish. The texts are ready to be translated.
- **Ownership:** the name, brand, support and maintenance must be defined.

Recommended order: validate on a test site, turn it on in passive mode in a real store, compare the decisions and, finally, turn passive mode off.

## 11. For developers

| File | Responsibility |
|---|---|
| `src/Analysis.php` | Analysis cycle: submission, retries, checks and decision |
| `src/OrderMapper.php` | Converts the order to the ClearSale format |
| `src/PaymentData.php` | Permitted payment data |
| `src/CustomerIp.php` | Buyer IP address |
| `src/Gateways/CardGateway.php` | Shared base for new adapters |
| `src/Gateways/Payway.php`, `src/Gateways/Fiserv.php`, `src/Gateways/Mobbex.php` | Payway, Fiserv and Mobbex adapters |
| `src/Client.php` | Communication with the API |
| `src/Webhook.php` | Receives decisions |
| `src/Fingerprint.php`, `assets/fingerprint.js` | Device scripts and session |
| `src/Settings.php`, `src/OrderAdmin.php` | Admin screens |

| Filter | Purpose |
|---|---|
| `csfw_payment_data` | Add card data from another gateway |
| `csfw_payments` | Report several payments in one order |
| `csfw_order_data` | Adjust the order before sending it |
| `csfw_legal_document` | Provide the buyer's ID document |
| `csfw_should_analyze_order` | Decide which orders are analyzed |
| `csfw_load_fingerprint` | Control when the fingerprint loads |
| `csfw_api_base_url` | Change the ClearSale server |

Available actions: `csfw_session_captured`, `csfw_order_submitted` and `csfw_status_received`.

Run the tests on a disposable site, because they create orders and change settings:

```bash
WP_PATH=/path/to/a/test/wordpress php tests/integration.php
```

More details, in Spanish: [ClearSale API](api-clearsale.md) and [requirements and pending work](requisitos.md).

## 12. Gateways in Argentina

| | Payway | Fiserv | Mobbex |
|---|---|---|---|
| Compatible plugin | `payway-ar/plugin-woocommerce` and its community version | [Fiserv - WooCommerce Gateway](https://www.fiserv.com.mx/plugins/) 2.1 | [Mobbex for WooCommerce](https://github.com/mobbexco/woocommerce) 6.0 |
| ID in WooCommerce | `payway_gateway` | `spyr_firstdata_gateway` | `mobbex` and `mobbex_transparent` |
| Where the customer pays | In the store | On the Fiserv page | On the Mobbex page or, with Transparent, in the store |
| BIN, last 4 digits, expiration date and brand | Yes | Yes, when the payment is confirmed | Yes, when the payment is confirmed |
| Cardholder | Yes | Only if Fiserv reports a name different from the billing name | Yes |
| ID document | Cardholder's DNI | Not requested: "Campo del documento" must be configured | Cardholder's DNI |
| Installments | Yes | Yes | Yes |

### Payway para WooCommerce

[Payway para WooCommerce](https://github.com/Pablovildo/payway-woocommerce) is an independent plugin, made to work with this one. It is the recommended option to take payments with Payway:

- It reports BIN, last 4 digits, cardholder, DNI, expiration date, brand, installments, ticket and payment ID. Almost all of them are confirmed with Payway after the payment.
- It works with the classic checkout, the block-based checkout and HPOS.
- With two-step merchants, it charges when ClearSale approves and voids when it rejects.
- The card number and code do not go through the store.

Configuration:

1. In "Medios de pago a analizar" (Payment methods to analyze), choose **Payway (pwfw)**. **It is not added automatically when updating from an earlier version.**
2. If you are a two-step merchant, add **En espera** (On hold) in "Estados que inician el análisis" (Statuses that start the analysis).
3. Turn off passive mode when you want the decision to charge or void.

It needs no adapter in this plugin: it uses its public filters. The "Payway" column in the table above refers to the official plugin.

### Use case: Fiserv

1. The customer chooses Fiserv and, if the store offers them, the installments. The plugin saves the number of installments.
2. The customer pays on the Fiserv page. The store does not see the card number.
3. Fiserv confirms the payment in two ways: a direct notification to the server and the customer's return to the store.
4. The plugin takes the permitted card data from that confirmation. If both arrive, **the direct notification prevails**, because it does not go through the customer's browser.
5. The order is sent to ClearSale and the card data is deleted from the store.

### Setup with Fiserv

1. Install the Fiserv plugin. Choose **Argentina** as the country and **Posnet** as the reseller.
2. Enter the store name and shared secret provided by Fiserv.
3. Under "Authorisation Method", use **Hosted Payment**. This way the card is entered on the Fiserv page and not in the store.
4. Check that Fiserv can reach `https://YOUR-DOMAIN/wc-api/fdnotify`.
5. In the ClearSale settings, add Fiserv to "Medios de pago a analizar" (Payment methods to analyze). **It is not added automatically when updating from 0.1.1.**
6. If the store asks for the DNI at checkout, enter its metadata key in "Campo del documento" (Document field).

Details:

- The Fiserv plugin sends the billing name as the cardholder. If it comes back unchanged, it is not reported to ClearSale, because it does not prove who the cardholder is.
- Local methods without a card are sent as "other payment method".
- The global "Fiserv Checkout for WooCommerce" plugin, published on WordPress.org, is a different product and has no adapter. Its orders can be sent, but without card data.

### Use case: Mobbex

1. The customer chooses Mobbex and pays by card on the Mobbex page or, if the store uses Transparent, in a form in the store itself.
2. Mobbex confirms the payment with a direct notification to the server. It includes the card with a masked number, for example `450799******0010`, the cardholder, their DNI, the expiration date and the installments.
3. The Mobbex plugin validates the notification, saves it in the order and marks the order as paid.
4. The ClearSale plugin reads that data and sends the order. It does not read anything the customer types in the form.
5. If the customer paid with several cards, one payment is sent for each, with its amount. Declined cards are not sent.

### Setup with Mobbex

1. Check that the site uses HTTPS. Without HTTPS, the Mobbex plugin does not work.
2. Install the ZIP from the [latest release](https://github.com/mobbexco/woocommerce/releases/latest) and enter the Mobbex API Key and Access Token.
3. For testing, turn on Mobbex test mode and use its [test cards](https://mobbex.dev/medios-de-pago-para-pruebas).
4. Check that Mobbex can reach `https://YOUR-DOMAIN/wp-json/mobbex/v1/webhook`. Without that notification, the order is neither confirmed nor analyzed.
5. In the ClearSale settings, add Mobbex to "Medios de pago a analizar" (Payment methods to analyze). If the store uses Transparent, add that method too. **They are not added automatically when updating from an earlier version.**
6. Leave "Campo del documento" (Document field) empty to use the cardholder's DNI. If you fill it in, that document takes priority.

Details:

- Charging on the Mobbex page is recommended. With Transparent, the card passes through the store's server, which brings greater PCI obligations.
- Payments without a card, such as cash or bank transfer, are sent as "other payment method", with the buyer's document if Mobbex reports it.
- With several cards, the buyer's document is sent, because there may be more than one cardholder.
- If Mobbex repeats the notification of an approved payment, the order stays on hold until ClearSale decides.

### Getnet is not viable for ClearSale

**Getnet Argentina is excluded from this integration.** With its current plugin, it is not possible to obtain the card data that ClearSale needs for a good analysis.

[Getnet Argentina para WooCommerce](https://wordpress.org/plugins/integrar-getnet-con-woo/) 0.1.5 was evaluated in December 2026:

- **The customer does not enter the card in the store.** They pay on the Getnet page, which is on another domain, and the browser prevents the store from reading what they type there.
- **Getnet does not document that data in its response.** The API it uses only describes the status, authorization code and payment reference. BIN, last 4 digits, cardholder, expiration date and installments are not listed. This comes from the [public documentation](https://docs.sipago.coop/docs/API%20Cobros/EstadoOrden) of SiPago, another brand on the same platform (Geopagos), because none was found for Getnet Argentina.
- **Asking for the card in the store before going to Getnet is not an alternative.** The customer would enter it twice, and the store would take on much greater PCI security obligations.

In practice:

- Getnet does not appear under "Medios de pago a analizar" (Payment methods to analyze). Its orders are not sent to ClearSale, either automatically or manually.
- The store can keep charging with Getnet, but **those orders have no ClearSale fraud analysis**.

The decision can be reviewed if Getnet starts reporting BIN, last 4 digits, cardholder and installments through its API or webhook.
