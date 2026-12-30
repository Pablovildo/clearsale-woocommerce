# Requisitos y pendientes

Objetivo: que ClearSale reciba datos completos y correctos, porque de ellos depende la calidad del análisis de fraude.

## Contexto

- País: Argentina. `AnalysisLocation`: `USA`. Pasarelas: Payway (ex Decidir), ID `payway_gateway`, Fiserv (ex First Data), ID `spyr_firstdata_gateway`, y Getnet, ID `getnet_gateway`.

## Decisiones tomadas

| Tema | Decisión |
|---|---|
| Momento del análisis | Después del pago: el plugin de Payway cobra y confirma en el mismo paso |
| Datos de tarjeta de Fiserv | Se leen de la confirmación del pago. Vale más la notificación directa que el regreso por el navegador |
| Datos de Getnet | Solo la referencia, leída de la consulta que hace su plugin. El aviso no viene firmado y la API no documenta datos de tarjeta |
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
- [ ] Prueba con el plugin real de Payway en modo de prueba, con y sin 3DS.
- [x] Plugin real de Fiserv 2.1 con respuestas simuladas.
- [x] Plugin real de Getnet 0.1.5 con respuestas simuladas.
- [ ] Cobro real con Getnet. Preguntar si puede informar BIN, últimos 4 dígitos, titular y cuotas.
- [ ] Cobro en el ambiente de pruebas de Fiserv, con y sin 3DS.
- [ ] Reembolso opcional al rechazar.
- [ ] Informar a ClearSale cancelaciones y contracargos (`updatestatus`).
- [ ] Soporte del checkout de bloques para los datos de tarjeta: el plugin de Payway usa el checkout clásico.
