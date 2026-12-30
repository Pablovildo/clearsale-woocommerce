# Requisitos y pendientes

Objetivo: que ClearSale reciba datos completos y correctos, porque de ellos depende la calidad del análisis de fraude.

## Contexto

- País: Argentina. `AnalysisLocation`: `USA`. Pasarelas: Payway (ex Decidir), ID `payway_gateway`; Fiserv (ex First Data), ID `spyr_firstdata_gateway`; y Mobbex, ID `mobbex` y `mobbex_transparent`.

## Decisiones tomadas

| Tema | Decisión |
|---|---|
| Momento del análisis | Después del pago: el plugin de Payway cobra y confirma en el mismo paso |
| Payway para WooCommerce | [Plugin propio](https://github.com/Pablovildo/payway-woocommerce), ID `pwfw`. Entrega los datos con los filtros públicos, sin adaptador. En dos pasos cobra después de la decisión |
| Datos de tarjeta de Fiserv | Se leen de la confirmación del pago. Vale más la notificación directa que el regreso por el navegador |
| Getnet Argentina | Excluida: cobra en su propia página y su API no documenta datos de la tarjeta. Revisar si Getnet empieza a informarlos |
| Datos de tarjeta de Mobbex | Se leen del metadato `mobbex_webhook`, que guarda su plugin después de validar la notificación. No se copian ni se borran |
| Varias tarjetas con Mobbex | Un pago por cada tarjeta aprobada, con su importe. Documento del comprador |
| Aviso repetido de Mobbex | No saca el pedido de la retención de ClearSale |
| Titular con Fiserv | Se omite si es igual al nombre de facturación, porque el plugin de Fiserv lo envía así |
| Pedido rechazado | Queda en un estado propio, sin reembolso automático |
| ClearSale no responde | El pedido queda retenido y se reintenta durante unas 22 horas |
| Datos faltantes | Los opcionales se omiten. Provincia `XX` y código postal `00000000` solo si faltan, porque son obligatorios |
| Teléfono con área de cuatro dígitos | Va completo en `Number`: ClearSale admite tres dígitos de área |

## Confirmar con ClearSale

1. Servidor de producción: `integration.clear.sale` o `integration.clearsale.com.br`.
2. `APP_ID` del fingerprint, y si `fp.js` y `cs.js` siguen siendo los scripts vigentes.
3. Reintentos del webhook y alta de su URL.
4. Formato de provincia, país y tarjetas de débito.

## Próximos pasos

- [x] Envío, consulta y fingerprint con el sandbox de ClearSale.
- [ ] Webhook enviado por ClearSale a un staging público.
- [x] Cobro con Payway para WooCommerce en los ambientes de prueba de Payway y ClearSale.
- [ ] Prueba con el plugin oficial de Payway en modo de prueba, con y sin 3DS.
- [x] Plugin real de Fiserv 2.1 con respuestas simuladas.
- [ ] Cobro en el ambiente de pruebas de Fiserv, con y sin 3DS.
- [x] Plugin real de Mobbex 6.0.1 con respuestas simuladas.
- [ ] Cobro en el modo de prueba de Mobbex.
- [ ] Reembolso opcional al rechazar.
- [ ] Informar a ClearSale cancelaciones y contracargos (`updatestatus`).
- [ ] Soporte del checkout de bloques para los datos de tarjeta: el plugin oficial de Payway usa el checkout clásico.
