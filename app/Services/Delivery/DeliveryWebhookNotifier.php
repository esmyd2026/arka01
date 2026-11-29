<?php

namespace App\Services\Delivery;

use App\Jobs\DispatchWebhookDelivery;
use App\Models\Delivery;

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
        $delivery->loadMissing('business.webhookEndpoints');

        $endpoints = $delivery->business->webhookEndpoints
            ->where('is_active', true)
            ->filter(fn ($endpoint) => $endpoint->isSubscribedTo($event));

        foreach ($endpoints as $endpoint) {
            $payload = [
                'event' => $event,
                'delivery' => [
                    'public_id' => $delivery->public_id,
                    'status' => $delivery->status,
                    'recipient_name' => $delivery->recipient_name,
                    'courier_assigned' => $delivery->courier_user_id !== null,
                ],
                'occurred_at' => now()->toIso8601String(),
            ];

            DispatchWebhookDelivery::dispatch($endpoint->id, $delivery->id, $event, $payload);
        }
    }
}
