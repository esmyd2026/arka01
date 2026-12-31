<?php

namespace App\Services\Delivery;

use App\Jobs\DispatchWebhookDelivery;
use App\Models\Delivery;
use Illuminate\Support\Facades\URL;

/**
 * Dispara los webhooks salientes de un negocio cuando una entrega cambia
 * de estado — se llama desde DeliveryLifecycle::transition(), un solo
 * punto de enganche. Nunca bloquea la respuesta al usuario: solo encola
 * un Job por endpoint suscrito, el envío real (HTTP + reintentos) pasa en
 * segundo plano (ver App\Jobs\DispatchWebhookDelivery).
 */
class DeliveryWebhookNotifier
{
    public static function notify(Delivery $delivery, string $event): void
    {
        $delivery->loadMissing('business.webhookEndpoints', 'courier:id,name,phone');

        $endpoints = $delivery->business->webhookEndpoints
            ->where('is_active', true)
            ->filter(fn ($endpoint) => $endpoint->isSubscribedTo($event));

        if ($endpoints->isEmpty()) {
            return;
        }

        $payload = [
            'event' => $event,
            'delivery' => [
                'public_id' => $delivery->public_id,
                // El negocio externo (ej. Piqueo) correlaciona el
                // webhook con SU PROPIO pedido por este campo — pedido
                // explícito del usuario, sin esto el webhook no sirve
                // para una integración real.
                'external_order_number' => $delivery->external_order_number,
                'status' => $delivery->status,
                // Desglose del precio (pedido explícito del usuario: "enviar
                // por la API a la empresa... el porcentaje que está
                // recibiendo de recargo por la zona de riesgo... en un
                // texto") — mismo contrato que GET /deliveries/{id} y la API
                // del motorizado, ver Delivery::priceBreakdown().
                'price_breakdown' => $delivery->priceBreakdown(),
                'recipient_name' => $delivery->recipient_name,
                // Motorizado asignado — null mientras se sigue buscando.
                // El negocio externo lo necesita para mostrarle al
                // cliente final quién le está llevando el pedido (nombre
                // y teléfono de contacto), no solo un booleano.
                'courier' => $delivery->courier ? [
                    'name' => $delivery->courier->name,
                    'phone' => $delivery->courier->phone,
                ] : null,
                // Solo tienen contenido en los eventos a los que
                // corresponden ('delivery_failed'/'cancelled') — pedido
                // explícito del usuario ("errores"): sin esto, el evento
                // llega pero la plataforma externa no sabe POR QUÉ.
                'failure_reason' => $event === 'delivery_failed' ? $delivery->failure_reason : null,
                'cancellation_reason' => $event === 'cancelled' ? $delivery->cancellation_reason : null,
                'tracking_url' => URL::temporarySignedRoute(
                    'public.deliveries.track', now()->addHours(24), ['delivery' => $delivery->public_id]
                ),
                // Cobro contra entrega (pedido explícito de un integrador
                // externo, en la misma consulta que el usuario): cómo paga
                // el cliente el PEDIDO (no la tarifa de envío), cuánto
                // cobrar en efectivo si aplica, y si el motorizado ya le
                // entregó ese efectivo al negocio.
                'order_payment_method' => $delivery->order_payment_method,
                'cash_to_collect' => $delivery->cash_to_collect !== null ? (float) $delivery->cash_to_collect : null,
                // Propina que el destinatario eligió desde el seguimiento
                // público (pedido explícito del usuario) — en efectivo,
                // directo para el motorizado, nunca parte de `cash_to_collect`.
                'tip_amount' => $delivery->tip_amount !== null ? (float) $delivery->tip_amount : null,
                'cash_settlement_requested_at' => $delivery->cash_settlement_requested_at?->toIso8601String(),
                'cash_settled_at' => $delivery->cash_settled_at?->toIso8601String(),
                // Foto de evidencia — pedido del mismo integrador: "si
                // agregan captura de foto... ¿la expondrían como una URL?".
                // Null hasta que exista esa foto en particular.
                'pickup_photo_url' => $delivery->pickup_photo_path ? URL::temporarySignedRoute(
                    'public.deliveries.photo', now()->addHours(24), ['delivery' => $delivery->public_id, 'type' => 'pickup']
                ) : null,
                'proof_photo_url' => $delivery->proof_photo_path ? URL::temporarySignedRoute(
                    'public.deliveries.photo', now()->addHours(24), ['delivery' => $delivery->public_id, 'type' => 'proof']
                ) : null,
            ],
            'occurred_at' => now()->toIso8601String(),
        ];

        foreach ($endpoints as $endpoint) {
            DispatchWebhookDelivery::dispatch($endpoint->id, $delivery->id, $event, $payload);
        }
    }
}
