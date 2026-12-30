# Guía completa del plugin

**Español** · [English](guide.en.md) · [Português](guia.pt-BR.md)

Versión documentada: 0.1.1. Última actualización: 30 de diciembre de 2026.

## 1. Resumen

Este plugin conecta una tienda WooCommerce con ClearSale. Envía cada pedido pagado para su análisis de fraude, retiene el pedido mientras no hay decisión y aplica el resultado en la tienda.

**Estado:** listo para que un equipo técnico lo valide. **Todavía no se debe usar en producción**, porque faltan las pruebas de la [sección 9](#9-qué-está-probado-y-qué-falta).

Es un proyecto independiente. No es un producto oficial de ClearSale ni de Payway.

## 2. Por qué se hizo

La calidad del análisis depende de los datos que recibe ClearSale. El objetivo principal es enviarlos completos y correctos:

- El fingerprint del dispositivo, con el mismo identificador de sesión que el pedido.
- Los datos disponibles de la tarjeta: BIN, últimos 4 dígitos, titular, vencimiento, marca y cuotas.
- Totales que respetan cantidades, descuentos e impuestos.
- Datos reales del comprador. Si falta un dato opcional, se omite; no se inventa.

El plugin se escribió desde cero, sin reutilizar código de otros plugins de ClearSale. El primer caso de uso es Argentina con la pasarela Payway (antes Decidir).

## 3. Cómo funciona

1. **El cliente navega.** El plugin carga los scripts de ClearSale y crea un identificador de sesión en la cookie `csfw_sid`.
2. **El cliente paga.** El plugin guarda la sesión en el pedido y, si paga con Payway, los datos permitidos de la tarjeta.
3. **El pago se confirma.** El pedido pasa a "Procesando" o "Completado" y se programa el envío para 30 segundos después. Esa pausa permite que la pasarela termine de guardar sus datos.
4. **El pedido se envía.** Fuera del modo pasivo, queda en el estado "En análisis de fraude".
5. **ClearSale decide.** La respuesta llega por webhook. Como respaldo, el plugin consulta a los 5, 10, 15 y 30 minutos, y luego cada hora durante unos siete días.
6. **El plugin aplica la decisión.** Cambia el estado del pedido y agrega una nota.

El análisis ocurre **después del cobro**, porque Payway cobra y confirma en un solo paso.

### Resultado según la respuesta de ClearSale

| Códigos | Significado | Qué pasa con el pedido |
|---|---|---|
| `NVO`, `AMA`, `APG` | En análisis o esperando pago | Sigue retenido |
| `APA`, `APM` | Aprobado | Vuelve al estado anterior, o al que se configure |
| `RPM`, `RPA`, `RPP`, `SUS`, `FRD` | Rechazado | Pasa a "Rechazado por fraude", o al que se configure |
| `CAN` | El cliente pidió cancelar | Igual que un rechazo |
| `ERR` | Error de integración | Sigue retenido y requiere revisión |

### Reglas de seguridad operativa

- **Modo pasivo:** viene activado. Registra las decisiones sin cambiar ningún pedido.
- **Cambios manuales:** si una persona cambia el estado de un pedido retenido, el plugin no lo pisa.
- **Reembolsos:** el plugin nunca reembolsa. Lo decide el comercio.
- **ClearSale no responde:** se reintenta después de 1, 5, 15, 60, 180, 360 y 720 minutos, unas 22 horas en total. Si todo falla, el pedido sigue retenido y queda una nota.
- **Pedidos repetidos:** si ClearSale ya tenía el pedido, el plugin consulta su estado en lugar de fallar.

## 4. Requisitos

- WordPress 6.5, WooCommerce 8.2 y PHP 7.4, o versiones posteriores.
- `ApiKey`, `ClientID` y `ClientSecret` de ClearSale.
- Un sitio público con HTTPS, para recibir el webhook.
- WP-Cron en funcionamiento. En producción conviene ejecutarlo con un cron del servidor.
- Para los datos de tarjeta de Payway, la página de pago clásica con `[woocommerce_checkout]`.

## 5. Instalación

1. Si hay otro plugin de ClearSale, desactívalo para no enviar los pedidos dos veces.
2. Sube el ZIP en **Plugins > Añadir nuevo > Subir plugin** y actívalo.
3. Abre **WooCommerce > Ajustes > Integración > ClearSale**.
4. Elige el ambiente de pruebas y carga las credenciales. Al guardar se comprueba la conexión.
5. Copia la URL del webhook que muestra la pantalla y entrégala a ClearSale.
6. Mantén el modo pasivo durante las primeras pruebas.

Para generar el ZIP desde el repositorio, ejecuta `bin/build.sh`. El archivo queda en `dist/`.

### Ajustes

| Ajuste | Uso | Valor inicial |
|---|---|---|
| Activar | Enciende el envío de pedidos | No |
| Ambiente | Pruebas o producción | Pruebas |
| ApiKey, ClientID, ClientSecret | Credenciales de ClearSale | Vacío |
| APP_ID del fingerprint | Identificador que usan los scripts | Primeros 10 caracteres del ClientID |
| Región de análisis | `USA` o `BRA`. La cuenta usada en las pruebas de Argentina funciona con `USA` | `USA` |
| Medios de pago a analizar | Pasarelas cuyos pedidos se envían | Payway |
| Medios que cobran con tarjeta | Pasarelas que se informan como tarjeta aunque no guarden sus datos | Ninguno |
| Estados que inician el análisis | Cuándo se envía el pedido | Procesando y Completado |
| Modo pasivo | Registra sin cambiar pedidos | Sí |
| Estado: en análisis, aprobado, rechazado | Estados que aplica el plugin | Propios; al aprobar, el anterior |
| Campo del documento | Metadato con el documento del comprador | Vacío; con Payway se usa el DNI del titular |
| Prefijo del pedido | Distingue tiendas que comparten cuenta | Vacío |

Las credenciales también se pueden definir en `wp-config.php` con `CSFW_API_KEY`, `CSFW_CLIENT_ID` y `CSFW_CLIENT_SECRET`.

## 6. Webhook

ClearSale debe enviar las decisiones a:

```
POST https://TU-DOMINIO/wp-json/csfw/v1/status
```

Ejemplo de solicitud:

```http
Content-Type: application/json
clearsale-apikey: LA_API_KEY_DE_LA_CUENTA

{"ID": "1234", "Status": "APA", "Score": "12.5"}
```

| Respuesta | Motivo |
|---|---|
| 200 | Decisión recibida |
| 400 | Falta el `ID` o el estado no es válido |
| 401 | La clave falta o es incorrecta |
| 404 | El pedido no existe o no se analizó |
| 409 | El pedido todavía se está enviando |

Si el sitio tiene contraseña de servidor o un firewall, hay que permitir la ruta `/wp-json/csfw/`.

## 7. Datos que se envían

| Grupo | Datos |
|---|---|
| Pedido | ID, fecha, correo, totales, envío, moneda, IP y número visible |
| Comprador | Nombre, correo, documento, dirección y teléfono de facturación y de envío |
| Productos | ID, nombre, precio cobrado, cantidad y categoría |
| Pago | Tipo, fecha, importe, pasarela y número de transacción |
| Tarjeta (Payway) | BIN, últimos 4 dígitos, titular, vencimiento, marca, cuotas y ticket, según lo que entregue la pasarela |
| Dispositivo | Identificador de sesión del fingerprint |

Detalles importantes:

- **Teléfonos argentinos:** se quitan los prefijos 54, 9, 0 y 15, y se separa el código de área. Los códigos de cuatro dígitos van junto con el número, porque ClearSale admite tres.
- **Provincia y código postal:** son obligatorios para ClearSale. Si faltan, se envían `XX` y `00000000`.
- **Cuotas:** se envía la cantidad real del plan, no el código interno de Payway.
- **Marca de la tarjeta:** si Payway no la informa, se deduce del BIN.

### Privacidad y seguridad

- El plugin nunca lee ni guarda el número completo de la tarjeta ni el CVV.
- Los datos tomados del formulario de Payway se guardan temporalmente en el pedido. Se borran cuando ClearSale lo recibe, o si el pago falla o se cancela.
- La pantalla de ajustes no muestra los secretos guardados.
- Los registros ocultan credenciales y correos.
- La tienda debe informar en su política de privacidad que comparte datos con ClearSale.
- El fingerprint puede esperar el consentimiento de cookies con el filtro `csfw_load_fingerprint`.

## 8. Uso diario y problemas frecuentes

Cada pedido analizado muestra la decisión y el puntaje, si ClearSale lo informa. El menú de acciones incluye **"Enviar a ClearSale o actualizar"**. Los errores están en **WooCommerce > Estado > Registros**, con el origen `clearsale`.

| Situación | Qué revisar |
|---|---|
| El pedido no se envía | Que el plugin esté activado, la pasarela elegida y WP-Cron funcionando. Los pedidos creados en el panel no se envían solos |
| Aparece "Sin fingerprint" | Bloqueadores, consentimiento de cookies u optimizadores de JavaScript |
| Aparece "No se pudo analizar" | La nota del pedido indica el error. Corrígelo y usa la acción manual |
| La decisión no llega | La URL y la clave del webhook. La consulta periódica debería traerla igual |
| Faltan datos de tarjeta | Que se use la página de pago clásica y el plugin de Payway |

**Antes de desactivar el plugin**, resuelve los pedidos en "En análisis de fraude". Al desactivarlo se cancelan los envíos y consultas pendientes, y sus estados propios dejan de estar disponibles.

## 9. Qué está probado y qué falta

Pruebas realizadas el 30 de diciembre de 2026 con WordPress 7.2 y WooCommerce 11.4.2.

| Área | Estado |
|---|---|
| Login, envío y consulta | Probado con el sandbox real de ClearSale |
| Pedidos sin provincia, código postal, teléfono o calle | Aceptados por el sandbox |
| Fingerprint | Probado en navegador con los scripts reales |
| Aprobación y rechazo | Probado con el sandbox, forzando la decisión por API |
| Reintentos, duplicados y cambios manuales | Probado con respuestas simuladas |
| Almacenamiento de pedidos clásico y HPOS | Probado |
| Webhook | Probado solo con llamadas propias |
| Payway | Probado solo con una pasarela que lo imita |
| Producción | Sin probar |
| Versiones mínimas de PHP, WordPress y WooCommerce | Sin probar |

El sandbox permitió detectar y corregir un error de la versión 0.1.0: ClearSale rechaza los campos personalizados que no conoce. **No se debe usar la 0.1.0.**

### Lista de validación

- [ ] ClearSale envía el webhook a un sitio público y el pedido cambia de estado.
- [ ] Compra con el plugin real de Payway, sin 3DS.
- [ ] Compra con el plugin real de Payway, con 3DS.
- [ ] Compra en cuotas: ClearSale recibe la cantidad correcta.
- [ ] Pago rechazado: no se envía y se borran los datos de la tarjeta.
- [ ] ClearSale confirma el servidor de producción: `integration.clear.sale` o `integration.clearsale.com.br`.
- [ ] ClearSale confirma el `APP_ID` y que los scripts del fingerprint son los vigentes.
- [ ] ClearSale confirma si reintenta el webhook y cómo tratar las tarjetas de débito.
- [ ] Prueba con las versiones mínimas declaradas.
- [ ] Revisión de código y de seguridad por otra persona.

## 10. Si va a reemplazar a otro plugin de ClearSale

- **Pasarelas:** solo Payway tiene un adaptador completo. Las demás pueden enviar menos datos de tarjeta hasta que se agregue el suyo.
- **Migración:** no se importan la configuración ni los análisis en curso. Conviene resolver los pendientes antes del cambio.
- **Página de pago de bloques:** los pedidos se envían, pero sin los datos que se toman del formulario de Payway.
- **Idioma:** la pantalla y las notas están solo en español. Los textos están preparados para traducirse.
- **Titularidad:** hay que definir nombre, marca, soporte y mantenimiento.

Orden recomendado: validar en un sitio de pruebas, activar en modo pasivo en una tienda real, comparar las decisiones y, por último, desactivar el modo pasivo.

## 11. Para desarrolladores

| Archivo | Responsabilidad |
|---|---|
| `src/Analysis.php` | Ciclo del análisis: envío, reintentos, consultas y decisión |
| `src/OrderMapper.php` | Convierte el pedido al formato de ClearSale |
| `src/PaymentData.php` | Datos de pago permitidos |
| `src/Gateways/Payway.php` | Adaptador de Payway |
| `src/Client.php` | Comunicación con la API |
| `src/Webhook.php` | Recepción de decisiones |
| `src/Fingerprint.php`, `assets/fingerprint.js` | Scripts y sesión del dispositivo |
| `src/Settings.php`, `src/OrderAdmin.php` | Pantallas del panel |

| Filtro | Uso |
|---|---|
| `csfw_payment_data` | Agregar los datos de tarjeta de otra pasarela |
| `csfw_order_data` | Ajustar el pedido antes de enviarlo |
| `csfw_legal_document` | Indicar el documento del comprador |
| `csfw_should_analyze_order` | Decidir qué pedidos se analizan |
| `csfw_load_fingerprint` | Condicionar la carga del fingerprint |
| `csfw_api_base_url` | Cambiar el servidor de ClearSale |

Acciones disponibles: `csfw_session_captured`, `csfw_order_submitted` y `csfw_status_received`.

Para ejecutar las pruebas en un sitio descartable, porque crean pedidos y cambian ajustes:

```bash
WP_PATH=/ruta/a/un/wordpress/de/prueba php tests/integration.php
```

Más detalles, en español: [API de ClearSale](api-clearsale.md) y [requisitos y pendientes](requisitos.md).
