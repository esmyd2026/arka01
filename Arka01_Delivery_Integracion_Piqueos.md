# Cómo conectar Piqueos (o cualquier plataforma externa) al módulo Delivery de Arka01

Esta guía es para quien programe el lado de Piqueos (o de cualquier otro sistema externo: un ERP, un e-commerce, otra app de pedidos). Del lado de Arka01 todo esto ya está construido y funcionando — acá se explica cómo usarlo, no cómo construirlo.

Referencia técnica completa (todos los campos, todos los errores posibles): `docs/openapi/delivery-api.yaml`.

## 1. Generar la API-key

Desde el panel de Arka01, el dueño del negocio entra a **Entregas → Billetera/API keys** (`/negocio/api-keys`) y crea una API-key. Se muestra en texto plano **una sola vez** — hay que guardarla en ese momento, no se puede volver a ver después.

Esa key va en cada request a la API externa, en el header:

```
X-Api-Key: <la key generada>
```

## 2. (Opcional) Elegir una cooperativa de respaldo

Si el negocio quiere que, cuando su propia flota de motorizados no dé abasto, Arka01 pueda buscar en una cooperativa externa de motorizados, el dueño del negocio la elige desde `/negocio/cooperativa-delivery`. Esto no lo controla Piqueos — es una decisión que toma el negocio una sola vez desde su panel.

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
| Nombre del cliente | `recipient_name` | |
| Teléfono del cliente | `recipient_phone` | Opcional, pero sin esto el motorizado no puede llamarlo si no encuentra la dirección. |
| Detalle del pedido | `package_description`, `package_weight_kg` | |
| Total del pedido (productos) | `order_total` | Informativo — nunca es lo que Arka01 cobra por el envío. |
| Ítems del pedido | `order_items` (array de `{name, quantity, notes}`) | Hasta 50 ítems. |
| Notas generales | `notes` | Ej. "tocar el timbre dos veces". |

**Respuesta** (201): trae `public_id` (guárdalo, es el identificador de esta entrega en Arka01), `pickup_code` (el código de 4 dígitos que tu cajero le dicta al motorizado cuando llega a recoger — mantenlo visible en tu propio sistema de caja) y, lo más importante para el cliente final:

```json
"tracking_url": "https://tu-dominio-arka01.com/entregas/seguir/<uuid>?signature=..."
```

Ese `tracking_url` es el feedback al cliente final que pediste: un link público (válido 24h, sin necesidad de cuenta) que muestra en vivo si el pedido fue asignado, si el motorizado llegó al local, si va en camino, y cuándo se entregó — con una calificación automática al final. **Mándaselo a tu cliente apenas lo recibas** (SMS, WhatsApp, la pantalla de confirmación de tu propio pedido, donde prefieras).

Si quieres cotizar el envío ANTES de confirmarle el pedido al cliente (por ejemplo, para mostrarle el costo de envío antes de que pague), usa `POST /api/external/v1/quotes` con el mismo origen/destino — no crea ninguna entrega, solo devuelve el precio.

## 4. Guardar el registro en tu lado

Guarda `public_id` + `tracking_url` junto a tu propio pedido. Con eso puedes en cualquier momento:
- Consultar el estado actual: `GET /api/external/v1/deliveries/{public_id}`.
- Listar todas tus entregas: `GET /api/external/v1/deliveries`.
- Cancelarla (solo antes de que el motorizado la recoja): `POST /api/external/v1/deliveries/{public_id}/cancel`.

## 5. Registrar el webhook (así no tienes que preguntar todo el tiempo)

Desde `/negocio/webhooks`, registra la URL de tu propio backend que va a recibir los avisos. Arka01 manda un `POST` a esa URL **cada vez que la entrega cambia de estado** — no hace falta pedirlo.

Cada request llega con:

```
X-Webhook-Signature: sha256=<firma>
X-Webhook-Event: <uno de los 11 estados>
```

```json
{
  "event": "delivered",
  "delivery": {
    "public_id": "uuid",
    "external_order_number": "PIQ-10293",
    "status": "delivered",
    "recipient_name": "Juan Pérez",
    "courier": { "name": "Carlos Andrade", "phone": "0991234567" },
    "failure_reason": null,
    "cancellation_reason": null,
    "tracking_url": "https://tu-dominio-arka01.com/entregas/seguir/uuid?signature=..."
  },
  "occurred_at": "2026-12-13T14:00:00+00:00"
}
```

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

Solo en `delivery_failed` y `cancelled` vienen `failure_reason`/`cancellation_reason` con contenido — en el resto de los eventos ambos llegan `null`. `courier` es `null` mientras sigue en `searching_courier` (todavía no se le asignó nadie).
