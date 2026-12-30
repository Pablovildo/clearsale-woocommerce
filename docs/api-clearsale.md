# API de ClearSale

Fuente: https://www.clear.sale/developers/api (consultada el 2026-12-30).

| Operación | Método y ruta |
|---|---|
| Login | `POST /api/auth/login` |
| Enviar pedido | `POST /api/order/send` |
| Consultar estado | `POST /api/order/get` |
| Actualizar estado | `PUT /api/order/updatestatus` |

- Sandbox: `https://sandbox.clear.sale`
- Producción: `https://integration.clear.sale` según la documentación. Confirmar con ClearSale: también existe `https://integration.clearsale.com.br`.
- Credenciales: `ApiKey`, `ClientID`, `ClientSecret`. El login devuelve un token con `ExpirationDate`.
- `AnalysisLocation`: `BRA` o `USA`.
- Webhook: `POST` JSON con `ID`, `Status` y `Score`; la API key llega en la cabecera `clearsale-apikey`.
- Fingerprint: el `SessionID` enviado con el pedido debe ser el mismo que usa el script, y único por sesión.
- `APP_ID`: se usan los primeros 10 caracteres del `ClientID`. Confirmar con ClearSale.
- Productos: la tabla usa `ID/Name/ItemValue/Qty`; el ejemplo, `ProductId/ProductTitle/Price/Quantity`. Se usa el formato del ejemplo.

## Estados

| Grupo | Códigos |
|---|---|
| Aprobado | `APA`, `APM` |
| En análisis | `NVO`, `AMA` |
| Rechazado | `RPM`, `RPA`, `RPP`, `SUS`, `FRD` |
| Cancelado por el cliente | `CAN` |
| Aprobado en la primera etapa, en espera del pago | `APG` |
| Error | `ERR` |

## Comprobado en el sandbox (2026-12-30)

- `CustomFields` solo admite nombres conocidos. Funcionan `GATEWAY`, `TRANSACTION_ID`, `AVS_RESPONSE` y `CVV_RESULT_CODE`; uno desconocido devuelve HTTP 500 `Unexpected Error`.
- El ID vuelve en mayúsculas.
- Un pedido repetido devuelve HTTP 400 `Order already exists`; con `Reanalysis: true` se acepta. Si el pedido no existía, `Reanalysis: true` devuelve el mismo error.
- Un pedido inexistente devuelve HTTP 404.
- El token dura 24 horas.
- Se aceptan el país `AR`, provincias de una letra, la moneda `ARS` y un comprador sin teléfono.
