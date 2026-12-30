# Requisitos y pendientes

Objetivo: que ClearSale reciba datos completos y correctos, porque de ellos depende la calidad del análisis de fraude.

## Contexto

- País: Argentina. `AnalysisLocation`: `USA`. Pasarela: Payway (ex Decidir), ID `payway_gateway`.

## Decisiones tomadas

| Tema | Decisión |
|---|---|
| Momento del análisis | Después del pago: el plugin de Payway cobra y confirma en el mismo paso |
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
- [ ] Reembolso opcional al rechazar.
- [ ] Informar a ClearSale cancelaciones y contracargos (`updatestatus`).
- [ ] Soporte del checkout de bloques para los datos de tarjeta: el plugin de Payway usa el checkout clásico.
