# Complete plugin guide

[Español](guia.es.md) · **English** · [Português](guia.pt-BR.md)

Documented version: 0.3.0. Last updated: December 30, 2026.

## 1. Summary

This plugin connects a WooCommerce store to ClearSale. It sends each paid order for fraud analysis, holds the order until there is a decision, and applies the result in the store.

**Status:** ready for a technical team to validate. **Do not use it in production yet**: the tests listed in [section 9](#9-what-has-been-tested-and-what-is-missing) are still pending.

This is an independent project. It is not an official ClearSale, Payway, Fiserv or Getnet product.

## 2. Why it was built

The quality of the analysis depends on the data ClearSale receives. The main goal is to send complete and correct data:

- The device fingerprint, with the same session identifier as the order.
- The available card data: BIN, last 4 digits, cardholder, expiration date, brand and installments.
- Totals that reflect quantities, discounts and taxes.
- Real buyer data. If an optional value is missing, it is left out, not made up.

The plugin was written from scratch, without reusing code from other ClearSale plugins. The current use cases are for Argentina: the [Payway, Fiserv and Getnet](#12-gateways-in-argentina) gateways.

## 3. How it works

1. **The customer browses.** The plugin loads the ClearSale scripts and creates a session identifier in the `csfw_sid` cookie.
2. **The customer pays.** The plugin saves the session in the order and, for Payway or Fiserv payments, the permitted card data. With Fiserv, most of it arrives when the payment is confirmed. Getnet does not provide card data.
3. **The payment is confirmed.** The order moves to "Processing" or "Completed", and sending is scheduled for 30 seconds later. This pause lets the gateway finish saving its data.
4. **The order is sent.** Outside passive mode, it is held in the "En análisis de fraude" (Under fraud analysis) status.
5. **ClearSale decides.** The answer arrives by webhook. As a backup, the plugin checks after 5, 10, 15 and 30 minutes, and then every hour for about seven days.
6. **The plugin applies the decision.** It changes the order status and adds a note.

The analysis happens **after the charge**, because the Payway, Fiserv and Getnet plugins charge and confirm in a single step.

### Result for each ClearSale answer

| Codes | Meaning | What happens to the order |
|---|---|---|
| `NVO`, `AMA`, `APG` | Under analysis or awaiting payment | Stays on hold |
| `APA`, `APM` | Approved | Returns to its previous status, or to the configured one |
| `RPM`, `RPA`, `RPP`, `SUS`, `FRD` | Rejected | Moves to "Rechazado por fraude" (Rejected for fraud), or to the configured status |
| `CAN` | The customer asked to cancel | Same as a rejection |
| `ERR` | Integration error | Stays on hold and needs review |

### Operating safeguards

- **Passive mode:** on by default. It records decisions without changing any order.
- **Manual changes:** if a person changes the status of a held order, the plugin does not overwrite it.
- **Refunds:** the plugin never issues refunds. The merchant decides.
- **ClearSale does not respond:** the plugin retries after 1, 5, 15, 60, 180, 360 and 720 minutes, about 22 hours in total. If every attempt fails, the order stays on hold and gets a note.
- **Repeated orders:** if ClearSale already has the order, the plugin checks its status instead of failing.

## 4. Requirements

- WordPress 6.5, WooCommerce 8.2 and PHP 7.4, or later versions.
- `ApiKey`, `ClientID` and `ClientSecret` from ClearSale.
- A public site with HTTPS, to receive the webhook.
- A working WP-Cron. In production, running it from a server cron job is recommended.
- For Payway and Fiserv card data, the classic checkout page with `[woocommerce_checkout]`.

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
| Activar (Enable) | Turns order submission on | No |
| Ambiente (Environment) | Sandbox or production | Sandbox |
| ApiKey, ClientID, ClientSecret | ClearSale credentials | Empty |
| APP_ID del fingerprint (Fingerprint APP_ID) | Identifier used by the scripts | First 10 characters of the ClientID |
| Región de análisis (Analysis region) | `USA` or `BRA`. The account used for the Argentina tests works with `USA` | `USA` |
| Medios de pago a analizar (Payment methods to analyze) | Gateways whose orders are sent | Payway, Fiserv and Getnet |
| Medios que cobran con tarjeta (Methods that charge cards) | Gateways reported as card payments even if they do not store card data | None |
| Estados que inician el análisis (Statuses that start the analysis) | When the order is sent | Processing and Completed |
| Modo pasivo (Passive mode) | Records without changing orders | Yes |
| Estado: en análisis, aprobado, rechazado (Status: under analysis, approved, rejected) | Statuses the plugin applies | The plugin's own; on approval, the previous one |
| Campo del documento (Document field) | Order metadata with the buyer's ID document | Empty; with Payway, the cardholder's DNI is used. Filling it in is recommended with Fiserv or Getnet |
| Prefijo del pedido (Order prefix) | Tells apart stores that share an account | Empty |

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
| 409 | The order is still being sent |

If the site uses a server password or a firewall, the `/wp-json/csfw/` path must be allowed.

## 7. Data sent

| Group | Data |
|---|---|
| Order | ID, date, email, totals, shipping, currency, IP and visible number |
| Buyer | Name, email, ID document, address and phone for billing and shipping |
| Products | ID, name, price charged, quantity and category |
| Payment | Type, date, amount, gateway and transaction number |
| Card (Payway and Fiserv) | BIN, last 4 digits, cardholder, expiration date, brand, installments and ticket, depending on what the gateway provides |
| Payment (Getnet) | "Card" type and reference number |
| Device | Fingerprint session identifier |

Important details:

- **Argentine phone numbers:** the prefixes 54, 9, 0 and 15 are removed, and the area code is separated. Four-digit area codes are sent together with the number, because ClearSale accepts three digits.
- **State and postal code:** ClearSale requires both. If they are missing, `XX` and `00000000` are sent.
- **Installments:** the real number of installments in the plan is sent, not the gateway's internal code.
- **Card brand:** if the gateway does not report it, it is inferred from the BIN.

### Privacy and security

- The plugin never reads or stores the full card number or the CVV.
- Payway and Fiserv card data is stored temporarily in the order. It is deleted when ClearSale receives the order, or if the payment fails or is cancelled.
- The settings screen does not display saved secrets.
- Logs hide credentials and email addresses.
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
| Card data is missing | That the classic checkout page and one of the plugins in [section 12](#12-gateways-in-argentina) are in use |

**Before deactivating the plugin**, resolve the orders in "En análisis de fraude". Deactivating it cancels pending submissions and checks, and its own statuses are no longer available.

## 9. What has been tested and what is missing

Tests were run on December 30, 2026 with WordPress 7.2 and WooCommerce 11.4.2.

| Area | Status |
|---|---|
| Login, submission and status check | Tested with the real ClearSale sandbox |
| Orders without state, postal code, phone or street | Accepted by the sandbox |
| Fingerprint | Tested in a browser with the real scripts |
| Approval and rejection | Tested with the sandbox, forcing the decision through the API |
| Retries, duplicates and manual changes | Tested with simulated responses |
| Classic order storage and HPOS | Tested |
| Webhook | Tested only with our own calls |
| Payway | Tested only with a gateway that imitates it |
| Fiserv | Tested with its real 2.1 plugin and the ClearSale sandbox. The Fiserv payment page and responses were simulated |
| Getnet | Tested with its real 0.1.5 plugin and the ClearSale sandbox. The Getnet payment page and responses were simulated |
| Production | Not tested |
| Minimum PHP, WordPress and WooCommerce versions | Not tested |

The sandbox revealed an error in version 0.1.0, now fixed: ClearSale rejects custom fields it does not know. **Version 0.1.0 must not be used.**

### Validation checklist

- [ ] ClearSale sends the webhook to a public site and the order changes status.
- [ ] Purchase with the real Payway plugin, without 3DS.
- [ ] Purchase with the real Payway plugin, with 3DS.
- [ ] Purchase with the Fiserv test environment, with and without 3DS.
- [ ] Purchase with a Getnet account: the order is approved and the reference reaches ClearSale.
- [ ] Fiserv reports BIN, expiration date, cardholder and installments in its confirmation for Argentina.
- [ ] Purchase in installments: ClearSale receives the correct number.
- [ ] Declined payment: it is not sent and the card data is deleted.
- [ ] ClearSale confirms the production server: `integration.clear.sale` or `integration.clearsale.com.br`.
- [ ] ClearSale confirms the `APP_ID` and that the fingerprint scripts are current.
- [ ] ClearSale confirms whether it retries the webhook and how to handle debit cards.
- [ ] Test with the declared minimum versions.
- [ ] Code and security review by another person.

## 10. If it will replace another ClearSale plugin

- **Gateways:** only Payway, Fiserv and Getnet have their own adapter. The others may send less card data until their own is added.
- **Migration:** settings and analyses in progress are not imported. Resolve pending orders before switching.
- **Block-based checkout:** orders are sent, but without the Payway card data. The Fiserv and Getnet plugins use the classic page.
- **Language:** the screen and notes are only in Spanish. The texts are ready to be translated.
- **Ownership:** the name, brand, support and maintenance must be defined.

Recommended order: validate on a test site, turn it on in passive mode in a real store, compare the decisions and, finally, turn passive mode off.

## 11. For developers

| File | Responsibility |
|---|---|
| `src/Analysis.php` | Analysis cycle: submission, retries, checks and decision |
| `src/OrderMapper.php` | Converts the order to the ClearSale format |
| `src/PaymentData.php` | Permitted payment data |
| `src/Gateways/CardGateway.php` | Shared base for new adapters |
| `src/Gateways/Payway.php`, `src/Gateways/Fiserv.php`, `src/Gateways/Getnet.php` | Payway, Fiserv and Getnet adapters |
| `src/Client.php` | Communication with the API |
| `src/Webhook.php` | Receives decisions |
| `src/Fingerprint.php`, `assets/fingerprint.js` | Device scripts and session |
| `src/Settings.php`, `src/OrderAdmin.php` | Admin screens |

| Filter | Purpose |
|---|---|
| `csfw_payment_data` | Add card data from another gateway |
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

| | Payway | Fiserv | Getnet |
|---|---|---|---|
| Compatible plugin | `payway-ar/plugin-woocommerce` and its community version | [Fiserv - WooCommerce Gateway](https://www.fiserv.com.mx/plugins/) 2.1 | [Getnet Argentina para WooCommerce](https://wordpress.org/plugins/integrar-getnet-con-woo/) 0.1.5 |
| ID in WooCommerce | `payway_gateway` | `spyr_firstdata_gateway` | `getnet_gateway` |
| Where the customer pays | In the store | On the Fiserv page | On the Getnet page |
| BIN, last 4 digits, expiration date and brand | Yes | Yes, when the payment is confirmed | No |
| Cardholder | Yes | Only if Fiserv reports a name different from the billing name | No |
| ID document | Cardholder's DNI | Not requested: "Campo del documento" must be configured | Not provided: "Campo del documento" must be configured |
| Installments | Yes | Yes | No |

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

### Use case: Getnet

1. The customer chooses Getnet and pays on the Getnet page. The store does not see the card.
2. Getnet notifies the store. Its plugin checks the payment status before approving the order.
3. The ClearSale plugin takes the approved payment reference from **that check**, not from the notification, because the notification is not signed.
4. The order is sent to ClearSale as a card payment, with the reference and the usual customer, delivery, product and device data.

**Important limitation:** the API used by Getnet does not document BIN, last digits, cardholder, expiration date or installments. ClearSale analyzes these orders with less information than Payway or Fiserv orders. The [public documentation of that API](https://docs.sipago.coop/docs/API%20Cobros/EstadoOrden) belongs to SiPago, another brand on the same platform (Geopagos). Getnet must confirm whether it can report that data.

### Setup with Getnet

1. Install the Getnet plugin and enter the production Client ID and Client Secret. The plugin has no test mode.
2. Check that Getnet can reach `https://YOUR-DOMAIN/?wc-api=getnet`.
3. In the ClearSale settings, add Getnet to "Medios de pago a analizar" (Payment methods to analyze). **It is not added automatically when updating from an earlier version.**
4. Ask for the DNI at checkout and enter its metadata key in "Campo del documento" (Document field). This is especially important with Getnet, because it makes up for part of the missing data.
