# Guía completa del plugin

**Español** · [English](guide.en.md) · [Português](guia.pt-BR.md)

Versión documentada: 0.7.2. Última actualización: 31 de diciembre de 2026.

## 1. Resumen

Este plugin conecta una tienda WooCommerce con ClearSale. Envía cada pedido pagado para su análisis de fraude, retiene el pedido mientras no hay decisión y aplica el resultado en la tienda.

**Estado:** listo para que un equipo técnico lo valide. **Todavía no se debe usar en producción**, porque faltan las pruebas de la [sección 9](#9-qué-está-probado-y-qué-falta).

Es un proyecto independiente. No es un producto oficial de ClearSale, de Payway, de Fiserv ni de Mobbex.

## 2. Por qué se hizo

La calidad del análisis depende de los datos que recibe ClearSale. El objetivo principal es enviarlos completos y correctos:

- El fingerprint del dispositivo, con el mismo identificador de sesión que el pedido.
- Los datos disponibles de la tarjeta: BIN, últimos 4 dígitos, titular, vencimiento, marca y cuotas.
- Totales que respetan cantidades, descuentos e impuestos.
- Datos reales del comprador. Si falta un dato opcional, se omite; no se inventa.

El plugin se escribió desde cero, sin reutilizar código de otros plugins de ClearSale. Los casos de uso actuales son de Argentina: las pasarelas [Payway, Fiserv y Mobbex](#12-pasarelas-de-argentina). Getnet está [excluida](#getnet-no-es-viable-para-clearsale).

## 3. Cómo funciona

1. **El cliente navega.** El plugin carga los scripts de ClearSale y crea un identificador de sesión en la cookie `csfw_sid`.
2. **El cliente paga.** El plugin guarda la sesión en el pedido y, si paga con Payway o Fiserv, los datos permitidos de la tarjeta. Con Fiserv, la mayoría llega al confirmarse el pago. Con Mobbex, todos.
3. **El pago se confirma.** El pedido pasa a "Procesando" o "Completado" y queda retenido enseguida como "En análisis de fraude", salvo en modo pasivo.
4. **El pedido se envía** unos 30 segundos después. Esa pausa permite que la pasarela termine de guardar sus datos. Si el proceso de compra se corta, el envío se retoma a los dos minutos.
5. **ClearSale decide.** La respuesta llega por webhook. Como respaldo, el plugin consulta a los 5, 15, 30 y 60 minutos, y luego cada hora durante unos siete días.
6. **El plugin aplica la decisión.** Cambia el estado del pedido y agrega una nota.

El análisis ocurre **después del cobro**, porque Payway, Fiserv y Mobbex, en su configuración habitual, cobran y confirman en un solo paso. La excepción es [Payway para WooCommerce](#payway-para-woocommerce) en un comercio de dos pasos: ahí se analiza **antes** de cobrar.

### Resultado según la respuesta de ClearSale

| Códigos | Significado | Qué pasa con el pedido |
|---|---|---|
| `NVO`, `AMA`, `APG` | En análisis, o aprobado en la primera etapa y a la espera del pago | Sigue retenido |
| `APA`, `APM` | Aprobado | Vuelve al estado anterior, o al que se configure |
| `RPM`, `RPA`, `RPP`, `SUS`, `FRD` | Rechazado | Pasa a "Rechazado por fraude", o al que se configure |
| `CAN` | El cliente pidió cancelar | Igual que un rechazo |
| `ERR` | Error de integración | Sigue retenido y requiere revisión |

### Reglas de seguridad operativa

- **Modo pasivo:** viene activado. Registra las decisiones sin cambiar ningún pedido.
- **Cambios manuales:** si una persona cambia el estado de un pedido retenido, el plugin no lo pisa. Solo una persona puede liberarlo: si lo intenta una pasarela o una tarea programada, el pedido vuelve a la retención o al rechazo.
- **Otro intento de pago:** si el pago falla y el cliente paga de nuevo, el pedido se analiza otra vez con los datos nuevos.
- **Fiserv:** después de un rechazo, otro número de transacción no alcanza para analizar de nuevo. Una persona tiene que revisar el pedido.
- **Aprobado después de un rechazo:** el pedido vuelve al estado que tenía antes del análisis, aunque se haya configurado otro para los aprobados. Revisa que el pago siga vigente, porque la pasarela pudo anularlo.
- **Decisión repetida:** una segunda aprobación, o un segundo rechazo, solo agrega una nota.
- **Rechazo posterior al cobro:** si ClearSale rechaza un pedido que ya había aprobado, el pedido se retiene, también si la pasarela lo cobró en dos pasos.
- **Procesos cortados:** si el servidor se corta mientras cambia el estado de un pedido, la tarea siguiente termina ese cambio.
- **Reembolsos:** el plugin nunca reembolsa. Lo decide el comercio.
- **Stock:** un rechazo no devuelve el stock, porque el pedido sigue abierto hasta que lo resuelvas. WooCommerce lo devuelve cuando el pedido pasa a "Cancelado".
- **ClearSale no responde:** se reintenta después de 1, 5, 15, 60, 180, 360 y 720 minutos, unas 22 horas en total. Si todo falla, el pedido sigue retenido y queda una nota.
- **Pedidos repetidos:** si ClearSale ya tenía el pedido porque se cortó un envío, el plugin consulta su estado. Si es de otra tienda, avisa que falta el prefijo y no acepta decisiones sobre él.
- **Tareas perdidas:** una vez por día se retoman los envíos y consultas que quedaron sin programar.
- **Avisos de WooCommerce:** al volver de la retención no se repite el correo al cliente, pero las acciones internas de "Procesando" o "Completado" se ejecutan otra vez. Comprueba que tus extensiones de facturación o envío lo toleren.

## 4. Requisitos

- WordPress 6.5, WooCommerce 8.2 y PHP 7.4, o versiones posteriores.
- `ApiKey`, `ClientID` y `ClientSecret` de ClearSale.
- Un sitio público con HTTPS, para recibir el webhook.
- WP-Cron en funcionamiento. En producción conviene ejecutarlo con un cron del servidor.
- Para los datos de tarjeta de Payway y Fiserv, la página de pago clásica con `[woocommerce_checkout]`. Mobbex y Payway para WooCommerce funcionan con la clásica y con la de bloques.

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
| Activar | Enciende el envío de pedidos. Al apagarlo, los que ya estaban en curso terminan su análisis | No |
| Ambiente | Pruebas o producción | Pruebas |
| ApiKey, ClientID, ClientSecret | Credenciales de ClearSale | Vacío |
| APP_ID del fingerprint | Identificador que usan los scripts | Primeros 10 caracteres del ClientID |
| Región de análisis | `USA` o `BRA`. La cuenta usada en las pruebas de Argentina funciona con `USA` | `USA` |
| Medios de pago a analizar | Pasarelas cuyos pedidos se envían | Payway para WooCommerce, Payway, Fiserv y Mobbex |
| Medios que cobran con tarjeta | Pasarelas que se informan como tarjeta aunque no guarden sus datos | Ninguno |
| Estados que inician el análisis | Cuándo se envía el pedido | Procesando y Completado |
| Modo pasivo | Registra sin cambiar pedidos. Los que ya estaban retenidos se liberan o rechazan igual | Sí |
| Estado: en análisis, aprobado, rechazado | Estados que aplica el plugin | Propios; al aprobar, el anterior |
| Campo del documento | Metadato con el documento del comprador | Vacío; con Payway y Mobbex se usa el DNI del titular. Conviene completarlo si se usa Fiserv |
| Prefijo del pedido | Obligatorio si varias tiendas, o una tienda y su copia de pruebas, comparten cuenta | Vacío |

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
| 409 | El pedido todavía se está enviando, o esta tienda no lo envió |

Si el sitio tiene contraseña de servidor o un firewall, hay que permitir la ruta `/wp-json/csfw/`.

## 7. Datos que se envían

| Grupo | Datos |
|---|---|
| Pedido | ID, fecha, correo, totales, envío, moneda, IP y número visible |
| Comprador | Nombre, correo, documento, dirección y teléfono de facturación y de envío |
| Productos | ID, nombre, precio cobrado, cantidad y categoría |
| Pago | Tipo, fecha, importe, pasarela y número de transacción |
| Tarjeta (Payway, Fiserv y Mobbex) | BIN, últimos 4 dígitos, titular, vencimiento, marca, cuotas y ticket, según lo que entregue la pasarela |
| Dispositivo | Identificador de sesión del fingerprint |

Detalles importantes:

- **Teléfonos argentinos:** se quitan los prefijos 54, 9, 0 y 15, y se separa el código de área. Los códigos de cuatro dígitos van junto con el número, porque ClearSale admite tres.
- **Documento:** se envía con los datos de facturación. En los de envío, solo si recibe la misma persona.
- **Provincia y código postal:** son obligatorios para ClearSale. Si faltan, se envían `XX` y `00000000`.
- **IP:** se usa la dirección que vio el servidor o el último proxy, no la que puede escribir el comprador. Cloudflare se reconoce solo. Con otra CDN, configura el servidor para que reciba la IP real o usa el filtro `csfw_customer_ip`.
- **Cuotas:** se envía la cantidad real del plan, no el código interno de la pasarela.
- **Pagos con varias tarjetas:** con Mobbex se informa cada tarjeta aprobada con su importe.
- **Marca de la tarjeta:** si la pasarela no la informa, se deduce del BIN.

### Privacidad y seguridad

- El plugin nunca lee ni guarda el número completo de la tarjeta ni el CVV.
- Los datos de tarjeta de Payway y Fiserv se guardan temporalmente en el pedido. Se borran cuando ClearSale lo acepta, o si el pago falla, se cancela o se reembolsa. Si el pedido queda abandonado, a los siete días. También al desinstalar el plugin.
- Con Mobbex, este plugin no guarda datos de tarjeta: lee los que el plugin de Mobbex deja en el pedido. Esos datos, con el número enmascarado, permanecen ahí porque son de Mobbex.
- La pantalla de ajustes no muestra los secretos guardados.
- La API de WooCommerce y sus webhooks no incluyen los datos de tarjeta que guarda este plugin.
- El cliente ve "En revisión" o "No aprobado" en su cuenta y en la página de seguimiento, no la palabra fraude.
- Los registros y las notas ocultan credenciales y correos.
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
| El pedido sigue "Pendiente de envío" | WP-Cron. El pedido queda retenido hasta que las tareas vuelvan a ejecutarse |
| Faltan datos de tarjeta | Que se use la página de pago clásica (salvo con Mobbex) y uno de los plugins de la [sección 12](#12-pasarelas-de-argentina) |

**Antes de desactivar el plugin**, resuelve los pedidos en "En análisis de fraude". Al desactivarlo se detienen los envíos y consultas pendientes, y sus estados propios dejan de estar disponibles. Si lo vuelves a activar, se retoman.

## 9. Qué está probado y qué falta

Pruebas realizadas el 30 y 31 de diciembre de 2026 con WordPress 7.2 y WooCommerce 11.4.2.

| Área | Estado |
|---|---|
| Login, envío y consulta | Probado con el sandbox real de ClearSale |
| Pedidos sin provincia, código postal, teléfono o calle | Aceptados por el sandbox |
| Fingerprint | Probado en navegador con los scripts reales |
| Aprobación y rechazo | Probado con el sandbox, forzando la decisión por API |
| Reintentos, duplicados y cambios manuales | Probado con respuestas simuladas |
| Almacenamiento de pedidos clásico y HPOS | Probado |
| Webhook | Probado solo con llamadas propias |
| Payway para WooCommerce | Probado con los ambientes de prueba reales de Payway y ClearSale, en uno y dos pasos |
| Payway, plugin oficial | Probado solo con una pasarela que lo imita |
| Fiserv | Probado con su plugin real 2.1 y el sandbox de ClearSale. La página de pago y las respuestas de Fiserv fueron simuladas |
| Mobbex | Probado con su plugin real 6.0.1 y el sandbox de ClearSale: página de Mobbex, dos tarjetas y formulario en la tienda. Las respuestas de Mobbex fueron simuladas según su documentación |
| Producción | Sin probar |
| Versiones mínimas | Probado con WordPress 6.5 y WooCommerce 8.2, sobre PHP 8.3. Falta PHP 7.4 |

El sandbox permitió detectar y corregir un error de la versión 0.1.0: ClearSale rechaza los campos personalizados que no conoce. **No se debe usar la 0.1.0.**

### Lista de validación

- [ ] ClearSale envía el webhook a un sitio público y el pedido cambia de estado.
- [ ] Compra con el plugin real de Payway, sin 3DS.
- [ ] Compra con el plugin real de Payway, con 3DS.
- [ ] Compra con el ambiente de pruebas de Fiserv, con y sin 3DS.
- [ ] Fiserv informa BIN, vencimiento, titular y cuotas en su confirmación para Argentina.
- [ ] Compra en el modo de prueba de Mobbex: ClearSale recibe BIN, últimos 4 dígitos, titular, vencimiento, cuotas y DNI.
- [ ] Compra con dos tarjetas en Mobbex, si la tienda usa esa opción.
- [ ] Compra en cuotas: ClearSale recibe la cantidad correcta.
- [ ] Pago rechazado: no se envía y se borran los datos de la tarjeta.
- [ ] ClearSale confirma el servidor de producción: `integration.clear.sale` o `integration.clearsale.com.br`.
- [ ] ClearSale confirma el `APP_ID` y que los scripts del fingerprint son los vigentes.
- [ ] ClearSale confirma si reintenta el webhook y cómo tratar las tarjetas de débito.
- [ ] ClearSale confirma si hay que informar el pago (`PGA`) cuando responde `APG`, y cómo quiere recibir el recargo financiero, que hoy va solo en los totales.
- [ ] Prueba con PHP 7.4.
- [ ] Revisión de código y de seguridad por otra persona.

## 10. Si va a reemplazar a otro plugin de ClearSale

- **Pasarelas:** solo Payway, Fiserv y Mobbex tienen un adaptador propio. Las demás pueden enviar menos datos de tarjeta hasta que se agregue el suyo. Getnet está [excluida](#getnet-no-es-viable-para-clearsale).
- **Migración:** no se importan la configuración ni los análisis en curso. Conviene resolver los pendientes antes del cambio.
- **Página de pago de bloques:** los pedidos se envían, pero sin los datos de tarjeta del plugin oficial de Payway. El plugin de Fiserv usa la página clásica. Con Mobbex y con Payway para WooCommerce llegan completos.
- **Idioma:** la pantalla y las notas están solo en español. Los textos están preparados para traducirse.
- **Titularidad:** hay que definir nombre, marca, soporte y mantenimiento.

Orden recomendado: validar en un sitio de pruebas, activar en modo pasivo en una tienda real, comparar las decisiones y, por último, desactivar el modo pasivo.

## 11. Para desarrolladores

| Archivo | Responsabilidad |
|---|---|
| `src/Analysis.php` | Ciclo del análisis: envío, reintentos, consultas y decisión |
| `src/OrderMapper.php` | Convierte el pedido al formato de ClearSale |
| `src/PaymentData.php` | Datos de pago permitidos |
| `src/CustomerIp.php` | IP del comprador |
| `src/Gateways/CardGateway.php` | Base común para nuevos adaptadores |
| `src/Gateways/Payway.php`, `src/Gateways/Fiserv.php`, `src/Gateways/Mobbex.php` | Adaptadores de Payway, Fiserv y Mobbex |
| `src/Client.php` | Comunicación con la API |
| `src/Webhook.php` | Recepción de decisiones |
| `src/Fingerprint.php`, `assets/fingerprint.js` | Scripts y sesión del dispositivo |
| `src/Settings.php`, `src/OrderAdmin.php` | Pantallas del panel |

| Filtro | Uso |
|---|---|
| `csfw_payment_data` | Agregar los datos de tarjeta de otra pasarela |
| `csfw_payments` | Informar varios pagos en un pedido |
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

## 12. Pasarelas de Argentina

| | Payway | Fiserv | Mobbex |
|---|---|---|---|
| Plugin compatible | `payway-ar/plugin-woocommerce` y su versión comunitaria | [Fiserv - WooCommerce Gateway](https://www.fiserv.com.mx/plugins/) 2.1 | [Mobbex for WooCommerce](https://github.com/mobbexco/woocommerce) 6.0 |
| ID en WooCommerce | `payway_gateway` | `spyr_firstdata_gateway` | `mobbex` y `mobbex_transparent` |
| Dónde paga el cliente | En la tienda | En la página de Fiserv | En la página de Mobbex o, con Transparent, en la tienda |
| BIN, últimos 4 dígitos, vencimiento y marca | Sí | Sí, al confirmarse el pago | Sí, al confirmarse el pago |
| Titular | Sí | Solo si Fiserv informa un nombre distinto del de facturación | Sí |
| Documento | DNI del titular | No lo pide: hay que configurar "Campo del documento" | DNI del titular |
| Cuotas | Sí | Sí | Sí |

### Payway para WooCommerce

[Payway para WooCommerce](https://github.com/Pablovildo/payway-woocommerce) es un plugin independiente, hecho para trabajar con este. Es la opción recomendada para cobrar con Payway:

- Informa BIN, últimos 4 dígitos, titular, DNI, vencimiento, marca, cuotas, cupón e ID del pago. Casi todos se confirman con Payway después del cobro.
- Funciona con la página de pago clásica, la de bloques y HPOS.
- En comercios de dos pasos, cobra cuando ClearSale aprueba y anula cuando rechaza.
- El número y el código de la tarjeta no pasan por la tienda.

Configuración:

1. En "Medios de pago a analizar", elige **Payway (pwfw)**. **Al actualizar desde una versión anterior no se agrega solo.**
2. Si tu comercio opera en dos pasos, agrega **En espera** en "Estados que inician el análisis".
3. Desactiva el modo pasivo cuando quieras que la decisión cobre o anule.

No necesita un adaptador en este plugin: usa sus filtros públicos. La columna "Payway" de la tabla anterior corresponde al plugin oficial.

### Caso de uso: Fiserv

1. El cliente elige Fiserv y, si la tienda las ofrece, las cuotas. El plugin guarda la cantidad de cuotas.
2. El cliente paga en la página de Fiserv. La tienda no ve el número de la tarjeta.
3. Fiserv confirma el pago por dos vías: una notificación directa al servidor y el regreso del cliente a la tienda.
4. El plugin toma de esa confirmación los datos permitidos de la tarjeta. Si llegan las dos, **vale la notificación directa**, porque no pasa por el navegador del cliente.
5. El pedido se envía a ClearSale y los datos de la tarjeta se borran de la tienda.

### Configuración con Fiserv

1. Instala el plugin de Fiserv. Elige **Argentina** como país y **Posnet** como revendedor.
2. Carga el nombre de tienda y la clave compartida que entrega Fiserv.
3. En "Authorisation Method", usa **Hosted Payment**. Así la tarjeta se escribe en la página de Fiserv y no en la tienda.
4. Comprueba que Fiserv pueda llegar a `https://TU-DOMINIO/wc-api/fdnotify`.
5. En los ajustes de ClearSale, agrega Fiserv a "Medios de pago a analizar". **Al actualizar desde la 0.1.1 no se agrega solo.**
6. Si la tienda pide el DNI en el checkout, indica su metadato en "Campo del documento".

Detalles:

- El plugin de Fiserv envía el nombre de facturación como titular. Si vuelve igual, no se informa a ClearSale, porque no demuestra quién es el titular.
- Los medios locales sin tarjeta se envían como "otro medio de pago".
- El plugin global "Fiserv Checkout for WooCommerce", publicado en WordPress.org, es otro producto y no tiene adaptador. Sus pedidos se pueden enviar, pero sin datos de tarjeta.

### Caso de uso: Mobbex

1. El cliente elige Mobbex y paga con tarjeta en la página de Mobbex o, si la tienda usa Transparent, en un formulario de la propia tienda.
2. Mobbex confirma el pago con una notificación directa al servidor. Incluye la tarjeta con el número enmascarado, por ejemplo `450799******0010`, el titular, su DNI, el vencimiento y las cuotas.
3. El plugin de Mobbex valida la notificación, la guarda en el pedido y lo marca como pagado.
4. El plugin de ClearSale lee esos datos y envía el pedido. No lee nada de lo que el cliente escribe en el formulario.
5. Si el cliente pagó con varias tarjetas, se envía un pago por cada una, con su importe. Las rechazadas no se envían.

### Configuración con Mobbex

1. Comprueba que el sitio use HTTPS. Sin HTTPS, el plugin de Mobbex no funciona.
2. Instala el ZIP de la [última versión publicada](https://github.com/mobbexco/woocommerce/releases/latest) y carga la API Key y el Access Token de Mobbex.
3. Para las pruebas, activa el modo de prueba de Mobbex y usa sus [tarjetas de prueba](https://mobbex.dev/medios-de-pago-para-pruebas).
4. Comprueba que Mobbex pueda llegar a `https://TU-DOMINIO/wp-json/mobbex/v1/webhook`. Sin esa notificación el pedido no se confirma ni se analiza.
5. En los ajustes de ClearSale, agrega Mobbex a "Medios de pago a analizar". Si la tienda usa Transparent, agrega también ese medio. **Al actualizar desde una versión anterior no se agregan solos.**
6. Deja "Campo del documento" vacío para usar el DNI del titular. Si lo completas, ese documento tiene prioridad.

Detalles:

- Conviene cobrar en la página de Mobbex. Con Transparent la tarjeta pasa por el servidor de la tienda, lo que exige cumplir obligaciones PCI mayores.
- Los pagos sin tarjeta, como efectivo o transferencia, se envían como "otro medio de pago", con el documento del comprador si Mobbex lo informa.
- Con varias tarjetas se envía el documento del comprador, porque puede haber más de un titular.
- Si Mobbex repite el aviso de un pago aprobado, el pedido sigue retenido hasta que ClearSale decida.

### Getnet no es viable para ClearSale

**Getnet Argentina está excluida de esta integración.** Con su plugin actual no se pueden obtener los datos de la tarjeta, que ClearSale necesita para un buen análisis.

Se evaluó [Getnet Argentina para WooCommerce](https://wordpress.org/plugins/integrar-getnet-con-woo/) 0.1.5 en diciembre de 2026:

- **El cliente no escribe la tarjeta en la tienda.** Paga en la página de Getnet, que está en otro dominio, y el navegador impide que la tienda lea lo que escribe ahí.
- **Getnet no documenta esos datos en su respuesta.** La API que usa solo describe el estado, el código de autorización y la referencia del pago. No figuran BIN, últimos 4 dígitos, titular, vencimiento ni cuotas. Esto surge de la [documentación pública](https://docs.sipago.coop/docs/API%20Cobros/EstadoOrden) de SiPago, otra marca de la misma plataforma (Geopagos), porque no se encontró una de Getnet Argentina.
- **Pedir la tarjeta en la tienda antes de pasar a Getnet no es una alternativa.** El cliente la escribiría dos veces y la tienda asumiría obligaciones de seguridad PCI mucho mayores.

En la práctica:

- Getnet no aparece en "Medios de pago a analizar". Sus pedidos no se envían a ClearSale, ni de forma automática ni a mano.
- La tienda puede seguir cobrando con Getnet, pero **esos pedidos no tienen análisis de fraude de ClearSale**.

La decisión se puede revisar si Getnet empieza a informar BIN, últimos 4 dígitos, titular y cuotas por su API o su webhook.
