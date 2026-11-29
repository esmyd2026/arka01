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
            ],
            'occurred_at' => now()->toIso8601String(),
        ];

        foreach ($endpoints as $endpoint) {
            DispatchWebhookDelivery::dispatch($endpoint->id, $delivery->id, $event, $payload);
        }
    }
}
