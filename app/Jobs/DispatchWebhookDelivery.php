<?php

namespace App\Jobs;

use App\Models\BusinessWebhookEndpoint;
use App\Models\WebhookDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Envía un webhook saliente a un negocio — firma el body con HMAC-SHA256
 * usando el `secret` del endpoint (mismo algoritmo que
 * App\Http\Middleware\VerifyWhatsAppSignature, pero firmando en vez de
 * verificando), y deja registrado el intento en `webhook_deliveries`
 * siempre, éxito o fallo (mismo criterio que
 * App\Services\WhatsAppFreeformSender::logOutbound()). 3 intentos con
 * backoff creciente — si se agotan, queda registrado para que el negocio
 * lo vea en su panel, no se reintenta indefinidamente.
 */
class DispatchWebhookDelivery implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly int $endpointId,
        public readonly int $deliveryId,
        public readonly string $event,
        public readonly array $payload,
    ) {}

    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(): void
    {
        $endpoint = BusinessWebhookEndpoint::find($this->endpointId);

        if (! $endpoint || ! $endpoint->is_active) {
            return;
        }

        $body = json_encode($this->payload);
        $signature = 'sha256='.hash_hmac('sha256', $body, $endpoint->secret);

        $response = null;
        $attemptNumber = $this->attempts();

        try {
            // withBody() en vez de post($url, $array): el body tiene que
            // viajar EXACTAMENTE igual a como se firmó arriba — si Laravel
            // lo reserializara, el orden de llaves o los espacios podrían
            // cambiar y la firma ya no coincidiría del otro lado.
            $response = Http::withHeaders([
                'X-Webhook-Signature' => $signature,
                'X-Webhook-Event' => $this->event,
            ])->withBody($body, 'application/json')->timeout(10)->post($endpoint->url);
        } catch (\Throwable $e) {
            Log::warning('Delivery: fallo al enviar webhook saliente.', [
                'endpoint_id' => $endpoint->id,
                'event' => $this->event,
                'error' => $e->getMessage(),
            ]);
        }

        WebhookDelivery::query()->create([
            'business_webhook_endpoint_id' => $endpoint->id,
            'delivery_id' => $this->deliveryId,
            'event' => $this->event,
            'payload' => $this->payload,
            'response_status' => $response?->status(),
            'attempt_number' => $attemptNumber,
            'delivered_at' => $response?->successful() ? now() : null,
            'failed_at' => ($response === null || $response->failed()) ? now() : null,
        ]);

        if ($response === null || $response->failed()) {
            // Lanza la excepción (no $this->fail(), que cancelaría el job
            // sin reintentar) para que Laravel vuelva a correr handle() con
            // $attempts()+1 si todavía quedan intentos — ver $tries/backoff().
            throw new \RuntimeException('Webhook falló: '.($response?->status() ?? 'sin respuesta'));
        }
    }
}
