# Antifraude ClearSale para WooCommerce

**Guía completa · Complete guide · Guia completo:** [Español](https://github.com/Pablovildo/clearsale-woocommerce/blob/main/docs/guia.es.md) · [English](https://github.com/Pablovildo/clearsale-woocommerce/blob/main/docs/guide.en.md) · [Português](https://github.com/Pablovildo/clearsale-woocommerce/blob/main/docs/guia.pt-BR.md)

Plugin de WooCommerce que envía los pedidos a ClearSale para el análisis de fraude y aplica su decisión en la tienda. Es un proyecto independiente, no un producto oficial de ClearSale, Payway, Fiserv ni Mobbex.

**Estado: 0.7.1, en desarrollo.** Probado con el sandbox de ClearSale, los plugins reales de Fiserv y Mobbex con respuestas simuladas, una pasarela que imita al plugin oficial de Payway y [Payway para WooCommerce](https://github.com/Pablovildo/payway-woocommerce) con cobros en el ambiente de pruebas de Payway. Faltan el webhook desde ClearSale y cobros de prueba con los demás plugins: no usar en producción.

## Qué hace

- Carga el fingerprint y el mapper en la tienda, y envía el mismo `SessionID` con el pedido.
- Envía BIN, últimos 4 dígitos, titular, vencimiento, marca, cuotas y DNI de los pagos con Payway Argentina, y los datos equivalentes que informan Fiserv y Mobbex. [Getnet Argentina está excluida](https://github.com/Pablovildo/clearsale-woocommerce/blob/main/docs/guia.es.md#getnet-no-es-viable-para-clearsale) porque no entrega datos de la tarjeta. Nunca lee el número completo ni el CVV.
- Retiene el pedido mientras no hay decisión y reintenta si ClearSale no responde.
- Recibe la decisión por webhook, con una consulta periódica de respaldo.
- No pisa cambios de estado hechos a mano ni reembolsa por su cuenta.
- Funciona con HPOS.

## Requisitos

WordPress 6.5, WooCommerce 8.2 y PHP 7.4 o superiores. Credenciales de ClearSale: `ApiKey`, `ClientID` y `ClientSecret`.

## Instalación

1. Genera el ZIP con `bin/build.sh` y súbelo en **Plugins > Añadir nuevo > Subir plugin**.
2. Abre **WooCommerce > Ajustes > Integración > ClearSale**.
3. Carga las credenciales de sandbox. Al guardar se comprueba la conexión.
4. Entrega a ClearSale la URL del webhook que aparece en esa pantalla.
5. Empieza en **modo pasivo**: registra las decisiones sin cambiar los pedidos.

Las credenciales también se pueden definir en `wp-config.php` con `CSFW_API_KEY`, `CSFW_CLIENT_ID` y `CSFW_CLIENT_SECRET`.

El plugin necesita que WP-Cron funcione. En producción conviene ejecutarlo con un cron del servidor.

## Privacidad

El plugin comparte con ClearSale datos del comprador, del pago y del dispositivo. Inclúyelo en la política de privacidad de la tienda. Los datos de tarjeta de Payway y Fiserv se borran del pedido cuando ClearSale lo recibe, o si el pago falla, se cancela o se reembolsa; si queda abandonado, a los siete días. Con Mobbex no se guarda ninguno: se leen los que deja su propio plugin.

Para esperar el consentimiento de cookies:

```php
add_filter( 'csfw_load_fingerprint', fn() => mi_funcion_de_consentimiento() );
```

## Extensión

| Filtro | Uso |
|---|---|
| `csfw_payment_data` | Agregar los datos de tarjeta de otra pasarela |
| `csfw_payments` | Informar varios pagos en un pedido |
| `csfw_order_data` | Ajustar el pedido antes de enviarlo |
| `csfw_legal_document` | Indicar el documento del comprador |
| `csfw_should_analyze_order` | Decidir qué pedidos se analizan |
| `csfw_load_fingerprint` | Condicionar la carga del fingerprint |
| `csfw_api_base_url` | Cambiar el servidor de ClearSale |

## Desarrollo

```bash
WP_PATH=/ruta/a/un/wordpress/de/prueba php tests/integration.php
```

Usa un sitio descartable: la prueba crea pedidos y cambia los ajustes.

- [Requisitos y pendientes](https://github.com/Pablovildo/clearsale-woocommerce/blob/main/docs/requisitos.md)
- [Resumen de la API de ClearSale](https://github.com/Pablovildo/clearsale-woocommerce/blob/main/docs/api-clearsale.md)
