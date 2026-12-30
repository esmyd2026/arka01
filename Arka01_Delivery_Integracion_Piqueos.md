# Cómo conectar Piqueos (o cualquier plataforma externa) al módulo Delivery de Arka01

Esta guía es para quien programe el lado de Piqueos (o de cualquier otro sistema externo: un ERP, un e-commerce, otra app de pedidos). Del lado de Arka01 todo esto ya está construido y funcionando — acá se explica cómo usarlo, no cómo construirlo.

Referencia técnica completa (todos los campos, todos los errores posibles): `docs/openapi/delivery-api.yaml`.

## 0. La cuenta de Arka01 es la unidad de trazabilidad

Todo lo que sigue cuelga de UNA cuenta de negocio en Arka01 — no hay forma de integrarse sin ella, porque la API-key del paso 1 siempre resuelve a esa cuenta, y es ahí donde vive toda la trazabilidad (flota, billetera, historial, reportes).

1. En `tu-dominio-arka01.com/register`, elegir tipo de cuenta **"negocio"** — esto crea el registro y redirige a completar el perfil.
2. Completar los datos del negocio en `/negocio/perfil`.
3. Esperar a que un admin de Arka01 **apruebe** la cuenta — hasta entonces no se puede crear ninguna entrega, ni por panel ni por API (pasos 4 en adelante quedan bloqueados).

Una vez aprobado, seguir con el paso 1.

## 1. Generar la API-key

Desde el panel de Arka01, el dueño del negocio entra a **Entregas → Billetera/API keys** (`/negocio/api-keys`) y crea una API-key. Se muestra en texto plano **una sola vez** — hay que guardarla en ese momento, no se puede volver a ver después.

Esa key va en cada request a la API externa, en el header:

```
X-Api-Key: <la key generada>
```

## 2. (Opcional) Armar la flota propia y/o elegir una cooperativa de respaldo

Si el negocio tiene sus propios motorizados de confianza, los invita a su flota desde `/negocio/flota`. Si además quiere que, cuando esa flota no dé abasto, Arka01 pueda buscar en una cooperativa externa de motorizados, la elige desde `/negocio/cooperativa-delivery`. Ninguna de las dos la controla Piqueos — son decisiones que toma el negocio desde su panel.

Antes de crear un pedido, Piqueos puede consultar quién está disponible en ese momento:

```
GET /api/external/v1/fleet
```

```json
{
  "fleet_couriers": [
    { "courier_user_id": 12, "name": "Carlos Andrade", "phone": "0991234567", "is_available": true, "active_deliveries_count": 0 }
  ],
  "cooperative": { "id": 3, "name": "Cooperativa Norte" }
}
```

`cooperative` sale `null` si el negocio no configuró ninguna. No se expone el roster interno de la cooperativa — solo que existe, para poder usarla en el paso 3.

**v1.1 — respuesta a la consulta "¿tiene una limitante para los negocios? ¿se le puede asignar a un motorizado varios pedidos?":** confirmado, no hay ningún límite — `assign_courier_user_id` (punto 3) acepta un motorizado aunque ya tenga otros pedidos en curso, igual que en el panel web. `is_available` solo dice si está conectado, nunca si ya va cargando algo — para eso está el campo nuevo `active_deliveries_count` (0 = libre, cualquier otro número = cuántos lleva ahora mismo). Úsenlo para decidir con esa información antes de asignar, en vez de mandarlo a ciegas.

Si esa cooperativa armó su propia tarifa (una tabla de tramos por distancia, o una tarifa plana por km — lo configura ella desde su propio panel), el precio que se cotiza/cobra cuando se manda `dispatch_pool: "cooperative"` usa SU tarifa, no la del negocio/país — así que conviene cotizar primero con ese mismo `dispatch_pool` (paso 3) para saber el precio real antes de confirmarle el pedido al cliente.

## 3. Crear una entrega cuando Piqueos recibe un pedido

```
POST https://tu-dominio-arka01.com/api/external/v1/deliveries
```

Campos que Piqueos manda (ver `CreateDeliveryRequest` en el OpenAPI para la lista completa):

| Campo Piqueos | Campo Arka01 | Notas |
|---|---|---|
| Número de tu pedido | `external_order_number` | **Clave para correlacionar** — viaja de vuelta en la respuesta y en cada webhook. Nunca uses el id de Arka01 como tu propia referencia. |
| Dirección del local | `business_branch_id` (si ya registraste la sucursal) **o** `origin_lat`/`origin_lng`/`origin_address` | Si tienes varias sucursales, regístralas una vez en `/negocio/perfil` y después solo mandas el id. |
| Dirección del cliente | `destination_lat`, `destination_lng`, `destination_address` | |
| Nombre del cliente | `recipient_name` | Siempre quien RECIBE en la puerta. |
| Teléfono del cliente | `recipient_phone` | El motorizado llama a ESTE número al llegar. Si el pedido es "para otra persona" (alguien pide y paga, pero el destinatario es otro), acá va el teléfono real de quien recibe — nunca el de quien escribió. |
| Teléfono de quien hizo/pagó el pedido (si es distinto del destinatario) | `secondary_contact_name`, `secondary_contact_phone` | Respaldo para cuando el destinatario no contesta. Opcional. |
| Detalle del pedido | `package_description`, `package_weight_kg` | |
| Total del pedido (productos) | `order_total` | Informativo — nunca es lo que Arka01 cobra por el envío. |
| Ítems del pedido | `order_items` (array de `{name, quantity, notes}`) | Hasta 50 ítems. |
| Cómo paga el cliente | `order_payment_method` (`transfer` o `cash`) | **No es la tarifa de envío** — es si el PEDIDO (productos) ya está pagado o no. `transfer` = ya pagado, el motorizado no cobra nada al entregar. `cash` = el motorizado cobra en la puerta. |
| Monto a cobrar en la puerta | `cash_to_collect` | Solo aplica con `order_payment_method: "cash"`. Si no lo mandas y sí mandaste `order_total`, Arka01 usa ese valor por defecto — así que mandar `order_total` siempre es buena idea aunque calcules `cash_to_collect` tú mismo. |
| Notas generales | `notes` | Ej. "tocar el timbre dos veces". |
| Motorizado puntual de la flota (si Piqueos ya eligió uno con el paso 2) | `assign_courier_user_id` | Es una oferta, no una asignación forzada — el motorizado todavía debe aceptarla. No se puede mandar junto con `dispatch_pool`. |
| Saltar directo a la cooperativa de respaldo | `dispatch_pool: "cooperative"` | Sin esto, el despacho es automático: primero la flota propia, y si se agota, el negocio decide ampliar la búsqueda desde su panel. No se puede mandar junto con `assign_courier_user_id`. |

Si no se manda `assign_courier_user_id` ni `dispatch_pool`, el despacho sigue siendo 100% automático (igual que siempre).

**Respuesta** (201): trae `public_id` (guárdalo, es el identificador de esta entrega en Arka01), `pickup_code` (el código de 4 dígitos que tu cajero le dicta al motorizado cuando llega a recoger — mantenlo visible en tu propio sistema de caja) y, lo más importante para el cliente final:

```json
"tracking_url": "https://tu-dominio-arka01.com/entregas/seguir/<uuid>?signature=..."
```

Ese `tracking_url` es el feedback al cliente final que pediste: un link público (válido 24h, sin necesidad de cuenta) que muestra en vivo si el pedido fue asignado, si el motorizado llegó al local, si va en camino, y cuándo se entregó — con una calificación automática al final. **Mándaselo a tu cliente apenas lo recibas** (SMS, WhatsApp, la pantalla de confirmación de tu propio pedido, donde prefieras).

Si quieres cotizar el envío ANTES de confirmarle el pedido al cliente (por ejemplo, para mostrarle el costo de envío antes de que pague), usa `POST /api/external/v1/quotes` con el mismo origen/destino — no crea ninguna entrega, solo devuelve el precio. Es libre: se puede llamar cuantas veces haga falta (al cambiar la dirección del cliente, por ejemplo) para integrarlo a tu propia lógica de costo de envío.

### Novedad v1.1 — desglose del recargo, con el motivo en texto

Pedido explícito de un integrador externo: saber el % de recargo por zona de riesgo y un motivo en texto, no solo el monto. Ya está construido — `POST /quotes` (y toda entrega creada) ahora responde así (campo a campo, nada de lo que ya tenías cambió de nombre ni de significado):

```json
{
  "distance_km": 4.8,
  "rate_per_km": 0.45,
  "base_price": 2.16,
  "night_surcharge": 0,
  "night_surcharge_percent": 0,
  "is_night": false,
  "risk_surcharge": 0.32,
  "risk_surcharge_percent": 15,
  "risk_zone_name": "Zona roja — El Guasmo",
  "total_price": 2.75,
  "surcharges": [
    { "concept": "Zona roja — El Guasmo", "percent": 15, "amount": 0.32 }
  ]
}
```

- Los 7 campos que ya consumías (`distance_km` … `is_night`) siguen exactamente igual — no hace falta tocar el mapeo que ya tienes para esos.
- Nuevo: `night_surcharge_percent` y `risk_surcharge_percent` (el % usado para calcular cada recargo), `risk_zone_name` (el nombre que le puso quien armó la zona — admin, negocio o cooperativa; `null` si no cayó en ninguna) y `surcharges`: un arreglo con una fila por cada recargo que sí aplicó (vacío si ninguno), cada una con `concept` (el texto a mostrar), `percent` y `amount` — pensado para que lo recorras directo sin tener que armar el texto vos mismo.
- Mismo desglose, con el precio ya real (no estimado), viaja en `GET/POST /deliveries` como el campo `price_breakdown`, y en cada webhook (ver sección 5) — así que tu checkout, tu "Mis pedidos" y tu bot pueden leer SIEMPRE la misma forma sin importar en qué punto del flujo estén.
- Para tu mapeo en `StorefrontDeliveryQuoteService::quote()`: la fila a mostrar bajo "Envío $X" es literalmente `surcharges[0].concept` + `surcharges[0].amount` (si hay más de uno, iterá el arreglo completo — nunca se suman dos zonas entre sí, pero zona + recargo nocturno sí pueden venir juntos).

### Novedad v1.2 — `distance_km` ahora es de ruta real, no línea recta

Hasta v1.1, `distance_km` salía de la línea recta entre origen y destino (Haversine) — en ciudades con ríos, cerros o avenidas que obligan a dar vuelta, eso subestimaba bastante el recorrido real (y por lo tanto el costo). Desde v1.2:

- `distance_km` sale de la distancia de RUTA real (Google Routes), igual que la que ya se dibuja en el mapa de seguimiento en vivo.
- Se le suma un colchón fijo de **+200 m** sobre ese resultado (cubre el tramo final a la puerta, que ninguna API mide exacto) — ya viene sumado, no hay que ajustarlo de tu lado.
- Si la API de rutas no responde, se cae a línea recta × 1.3 (con el mismo colchón de 200 m encima) — nunca bloquea la cotización ni la entrega.
- El nombre, el tipo (`number`) y el significado del campo ("distancia del tramo, en km") no cambiaron — solo el método de cálculo. Si comparas el valor contra una línea recta trazada a mano en un mapa vas a ver un número más alto; es esperado.
- El precio (`base_price`, `total_price`) ya sale calculado sobre este `distance_km` nuevo — no hace falta que recalcules nada, solo que no te sorprenda si el número de km es distinto al que esperabas con la versión anterior.

### Novedad v1.2 — `delivery_code` ahora viaja en `GET`/`POST /deliveries`

Hasta v1.1, `GET /deliveries/{id}` y la respuesta de `POST /deliveries` solo traían `pickup_code` (el que tu cajero le dicta al motorizado al recoger). El código que el motorizado le pide al CLIENTE FINAL al entregar (`delivery_code`) se quedaba oculto — el destinatario lo recibe por WhatsApp y en su `tracking_url` apenas el motorizado sale con el paquete, pero si lo pierde o no lo vio, no había forma de que tú se lo dieras.

Desde v1.2, `delivery_code` viaja en ambas respuestas, igual que `pickup_code`:

```json
{
  "public_id": "d41f9c72-6cc4-40d8-beab-3b4fccffede1",
  "pickup_code": "4821",
  "delivery_code": "9757",
  "...": "resto de los campos de siempre"
}
```

Úsalo para que, si tu cliente te escribe diciendo que no le llegó el código, puedas dárselo tú directamente (por tu propio chat, WhatsApp Business, o como ya le hables a tus clientes) — no hace falta que lo mandes de entrada, el sistema ya se lo manda apenas sale el motorizado; esto es solo tu respaldo si algo falla de su lado.

Si el origen o destino cae fuera del alcance configurado, o dentro de una zona donde no se hacen entregas, la respuesta es `422` con un mensaje claro y predecible:

```json
{ "errors": { "distance_km": ["Esta entrega está fuera de alcance — la distancia (18.40 km) supera el máximo configurado (15.00 km)."] } }
```

```json
{ "errors": { "destination_lat": ["El origen o el destino cae dentro de una zona donde no se hacen entregas por ahora."] } }
```

**v1.1** — nuevo: si el punto de recogida (`origin_lat`/`origin_lng`, o el de la sucursal si mandaste `business_branch_id`) queda muy lejos de dónde el negocio realmente opera, también es `422`:

```json
{ "errors": { "origin_lat": ["El punto de recogida está fuera de cobertura — la sucursal activa más cercana queda a 187.32 km (el máximo configurado es 30.00 km)."] } }
```

Es el radio de cobertura del negocio (por defecto 30km desde su sucursal activa más cercana, configurable desde `/negocio/tarifas`) — a diferencia de `distance_km` (que mide el tramo completo origen→destino), esto mide solo qué tan lejos cae el ORIGEN de donde el negocio de verdad tiene presencia. Ejemplo real: un negocio con sucursales solo en Guayaquil, y les llega un pedido con origen en Quito — antes pasaba sin error, ahora se rechaza acá. Sin efecto si el negocio todavía no registró ninguna sucursal (nada contra qué medir).

Revisa la clave de `errors` (no el texto) para ramificar tu lógica: `distance_km` = fuera de alcance, `destination_lat`/`origin_lat` = zona de riesgo bloqueada, `origin_lat` con el texto "fuera de cobertura" = el punto de recogida está lejos de la operación real del negocio.

## 4. Guardar el registro en tu lado

Guarda `public_id` + `tracking_url` junto a tu propio pedido. Con eso puedes en cualquier momento:
- Consultar el estado actual: `GET /api/external/v1/deliveries/{public_id}`.
- Listar todas tus entregas: `GET /api/external/v1/deliveries`.
- Cancelarla (solo antes de que el motorizado la recoja): `POST /api/external/v1/deliveries/{public_id}/cancel`.

## 5. Registrar el webhook (así no tienes que preguntar todo el tiempo)

Desde `/negocio/webhooks`, registra la URL de tu propio backend que va a recibir los avisos. Arka01 manda un `POST` a esa URL **cada vez que la entrega cambia de estado** — no hace falta pedirlo. Además hay dos eventos que no son un estado de la entrega: `cash_settlement_requested` y `cash_settled` (ver punto 2 de las respuestas más abajo).

Cada request llega con:

```
X-Webhook-Signature: sha256=<firma>
X-Webhook-Event: <uno de los 11 estados, o cash_settlement_requested/cash_settled>
```

```json
{
  "event": "delivered",
  "delivery": {
    "public_id": "uuid",
    "external_order_number": "PIQ-10293",
    "status": "delivered",
    "recipient_name": "Juan Pérez",
    "order_payment_method": "cash",
    "cash_to_collect": 18.50,
    "cash_settlement_requested_at": null,
    "cash_settled_at": null,
    "price_breakdown": {
      "base_price": 2.16,
      "night_surcharge": 0,
      "night_surcharge_percent": 0,
      "is_night": false,
      "risk_surcharge": 0.32,
      "risk_surcharge_percent": 15,
      "risk_zone_name": "Zona roja — El Guasmo",
      "total_price": 2.75,
      "surcharges": [
        { "concept": "Zona roja — El Guasmo", "percent": 15, "amount": 0.32 }
      ]
    },
    "pickup_photo_url": "https://tu-dominio-arka01.com/entregas/seguir/uuid/foto/pickup?signature=...",
    "proof_photo_url": "https://tu-dominio-arka01.com/entregas/seguir/uuid/foto/proof?signature=...",
    "courier": { "name": "Carlos Andrade", "phone": "0991234567" },
    "failure_reason": null,
    "cancellation_reason": null,
    "tracking_url": "https://tu-dominio-arka01.com/entregas/seguir/uuid?signature=..."
  },
  "occurred_at": "2026-12-13T14:00:00+00:00"
}
```

`pickup_photo_url`/`proof_photo_url` llegan `null` hasta que el motorizado toma esa foto (tomarla es opcional para él, nunca bloquea que avance la entrega) — son enlaces firmados temporales, no URLs públicas permanentes, así que no los guardes para mostrarlos meses después; si necesitas la foto más adelante, vuelve a pedir el estado con `GET /deliveries/{public_id}`, que trae la misma URL recién firmada.

**Verificar la firma** (no te fíes de un webhook sin verificar — cualquiera podría mandarte un POST falso):

```php
$esperado = hash_hmac('sha256', $rawBodyRecibido, $tuSecretGuardado);
$recibido = str_replace('sha256=', '', $_SERVER['HTTP_X_WEBHOOK_SIGNATURE']);
if (! hash_equals($esperado, $recibido)) {
    // rechazar, no es de Arka01
}
```

Usa `hash_equals()` (o el equivalente de tiempo constante en tu lenguaje) — nunca una comparación directa (`===`), que es vulnerable a timing attacks.

Si tu endpoint no responde 2xx, Arka01 reintenta 3 veces con backoff creciente (10s, 60s, 5min). Si se agotan los 3 intentos, el intento queda registrado en tu panel `/negocio/webhooks` (sección "Últimos intentos de envío") pero no se reintenta más — revísalo ahí si algo no te llegó.

## 6. Qué hacer con cada estado

| `status` | Qué pasó | Acción típica en tu sistema |
|---|---|---|
| `searching_courier` | Se creó, buscando motorizado | — |
| `courier_assigned` | Un motorizado aceptó la oferta | Mostrarle al cliente "ya tienes repartidor" |
| `to_pickup` | El motorizado va en camino al local | — |
| `arrived_pickup` | El motorizado llegó al local | Avisa a tu cajero que dicte el `pickup_code` |
| `picked_up` | El motorizado recogió el pedido (código correcto) | — |
| `in_transit` | En camino al cliente | Mostrarle al cliente el `tracking_url` si no se lo mandaste antes |
| `arrived_destination` | Llegó a la dirección del cliente | — |
| `delivered` | Entregado (el cliente dio su código) | Cerrar el pedido en tu sistema |
| `cancelled` | Se canceló | `cancellation_reason` trae el motivo |
| `delivery_failed` | No se pudo entregar | `failure_reason` trae el motivo — decidir si reintentar con una entrega nueva |

Aparte de estos 11, hay dos webhooks más que no son un `status` de la tabla, el cobro contra entrega en dos pasos: `cash_settlement_requested` (el motorizado avisa desde su app que ya le entregó el efectivo al negocio — es solo un aviso previo) y `cash_settled` (**cambio de semántica**: ahora lo dispara el NEGOCIO al confirmar desde su propio panel web — puede hacerlo directo, sin esperar el aviso del motorizado. Si ya escuchabas `cash_settled`, te sigue llegando igual, mismo nombre y payload — solo que ahora es una confirmación real, no una autodeclaración). Usa `cash_settled` para marcar la liquidación como cerrada en tu propio sistema; `cash_settlement_requested` es opcional, útil si querés avisarle a tu propio equipo que hay que confirmar.

Solo en `delivery_failed` y `cancelled` vienen `failure_reason`/`cancellation_reason` con contenido — en el resto de los eventos ambos llegan `null`. `courier` es `null` mientras sigue en `searching_courier` (todavía no se le asignó nadie).

## 7. Respuestas a la consulta del equipo de Piqueos (dpikeos)

1. **"¿Podrían agregar un campo estructurado para método de pago y monto a cobrar en `POST /deliveries`, y avisarnos por webhook cuando el motorizado confirma que ya entregó el efectivo?"** — Sí, ya está, con un ajuste reciente: manda `order_payment_method` (`transfer`/`cash`) y `cash_to_collect` al crear la entrega (punto 3 de esta guía). El cobro contra entrega quedó en dos pasos — cuando el motorizado marca en su app que ya le entregó el efectivo, se dispara `event: "cash_settlement_requested"` (aviso previo, `cash_settlement_requested_at` deja de ser `null`); cuando el NEGOCIO confirma desde su propio panel web (puede hacerlo directo, sin depender de que el motorizado haya avisado) se dispara `event: "cash_settled"` y recién ahí `cash_settled_at` deja de ser `null`. Si ya integraste `cash_settled`, no tenés que cambiar nada — mismo nombre y payload, solo que ahora es una confirmación real del negocio en vez de la palabra del motorizado.
2. **"Si en el futuro agregan foto en recogida y entrega, ¿la expondrían en el webhook o en `GET /deliveries/{id}` como una URL?"** — Ya está construido, no es "futuro": `pickup_photo_url` y `proof_photo_url` vienen en ambos lugares — en cada webhook (punto 5) y en `GET /api/external/v1/deliveries/{public_id}` — como enlace firmado temporal, listas para mostrarlas al negocio y al cliente. Tomarlas es opcional para el motorizado (nunca bloquea que la entrega avance), así que pueden llegar `null`.
3. **"¿Confirman que no existe hoy ningún endpoint de ubicación en tiempo real fuera de `tracking_url`?"** — Confirmado, sigue siendo así: no hay un endpoint de API que devuelva lat/lng en vivo del motorizado para que Piqueos lo consuma directamente. El único lugar con posición en tiempo real es la página pública de `tracking_url` (ahora además muestra la ruta trazada en el mapa y el tiempo estimado de llegada). Para un cliente final, seguir mandándolo a ese enlace es la vía correcta hoy.

## 8. v1.1 — ya está listo para mapear el desglose (campos confirmados)

Respuesta directa al mensaje de Piqueos esperando "los campos reales" antes de cablear la lectura: ya están, con los nombres y formas finales — ver la sección "Novedad v1.1" en el punto 3 de esta guía para el ejemplo completo de `/quotes`, y el ejemplo de webhook actualizado en el punto 5 (campo `price_breakdown`). Resumen para los tres puntos de enganche que mencionaron:

- **`StorefrontDeliveryQuoteService::quote()`**: la respuesta de `/quotes` SIGUE siendo los mismos 7 campos que ya leen (`distance_km`, `rate_per_km`, `base_price`, `night_surcharge`, `risk_surcharge`, `total_price`, `is_night`) — nada de eso cambió de nombre ni de forma. Lo nuevo se agrega al lado: `night_surcharge_percent`, `risk_surcharge_percent`, `risk_zone_name` (string o `null`) y `surcharges` (arreglo de `{concept, percent, amount}`, vacío si no hay ningún recargo). El "motivo en texto" que pedían es `risk_zone_name` / `surcharges[].concept` — no hay un campo separado de "motivo", el nombre de la zona YA es ese texto (lo escribe quien armó la zona en Arka01, ej. "Zona roja — El Guasmo", nunca un código).
- **Checkout web (`storefrontCartDeliveryRow`/`kioskCartDetailDeliveryRow`)**: para la línea bajo "Envío $X", iteren `surcharges` directo — cada elemento ya trae el texto (`concept`) y el monto (`amount`) listos para mostrar, uno por fila. No hace falta sumarlos ustedes ni calcular el %, Arka01 ya mandó el monto final.
- **Seguimiento del cliente ("Mis pedidos")**: el mismo `price_breakdown` que guarden vía `applyToCart()` al crear el pedido es el que deben mostrar después — es el precio YA cobrado (no una estimación), así que no hace falta volver a pedirlo a Arka01 salvo que quieran la versión más actual de la URL de foto (esas sí expiran, el desglose de precio no).
