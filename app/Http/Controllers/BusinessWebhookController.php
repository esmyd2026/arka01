<?php

namespace App\Http\Controllers;

use App\Models\BusinessWebhookEndpoint;
use App\Models\WebhookDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Panel del negocio sobre sus propios webhook endpoints (vertical
 * Delivery, API externa) — el `secret` se muestra UNA SOLA VEZ, al crear
 * el endpoint; después se usa internamente para firmar cada envío (ver
 * App\Jobs\DispatchWebhookDelivery) pero nunca se vuelve a mostrar.
 */
class BusinessWebhookController extends Controller
{
    private const EVENTS = [
        'created', 'searching_courier', 'courier_assigned', 'to_pickup',
        'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination',
        'delivered', 'cancelled', 'delivery_failed',
        // No son estados de la entrega — son los dos pasos del cobro
        // contra entrega: 'cash_settlement_requested' es el AVISO del
        // motorizado ("ya te pagué"), 'cash_settled' es la CONFIRMACIÓN
        // real del negocio (pedido explícito del usuario: "no es
        // limitante que el motorizado sea quien solicite... lo puede
        // hacer de una vez el local" — ver DeliveryLifecycle).
        'cash_settlement_requested',
        'cash_settled',
    ];

    public function index(Request $request): Response
    {
        $business = $request->user()->business()->firstOrFail();

        return Inertia::render('Business/Webhooks/Index', [
            'endpoints' => $business->webhookEndpoints()->latest()->get(),
            'recentDeliveries' => WebhookDelivery::query()
                ->whereIn('business_webhook_endpoint_id', $business->webhookEndpoints()->pluck('id'))
                ->latest()
                ->limit(50)
                ->get(),
            'availableEvents' => self::EVENTS,
        ]);
    }

    public function store(Request $request): Response
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($business->isApproved(), 403, 'El negocio debe estar aprobado para configurar webhooks.');

        $validated = $request->validate([
            'url' => ['required', 'url', 'max:255'],
            'events' => ['nullable', 'array'],
            'events.*' => ['string', 'in:'.implode(',', self::EVENTS)],
        ]);

        $secret = BusinessWebhookEndpoint::generateSecret();

        $business->webhookEndpoints()->create([
            'url' => $validated['url'],
            'secret' => $secret,
            'events' => $validated['events'] ?? null,
        ]);

        return Inertia::render('Business/Webhooks/Index', [
            'endpoints' => $business->webhookEndpoints()->latest()->get(),
            'recentDeliveries' => [],
            'availableEvents' => self::EVENTS,
            'newSecret' => $secret,
        ]);
    }

    public function toggle(Request $request, BusinessWebhookEndpoint $endpoint): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($endpoint->business_id === $business->id, 403);

        $endpoint->update(['is_active' => ! $endpoint->is_active]);

        return back()->with('status', $endpoint->is_active ? 'Webhook activado.' : 'Webhook pausado.');
    }

    public function destroy(Request $request, BusinessWebhookEndpoint $endpoint): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($endpoint->business_id === $business->id, 403);

        $endpoint->delete();

        return back()->with('status', 'Webhook eliminado.');
    }

    /**
     * Pedido explícito del usuario: "algo que me diga que si está
     * funcionando" — sin esperar a que llegue un pedido real de verdad, un
     * aviso sintético firmado igual que uno real, enviado AL TIRO (no por
     * cola) para que el negocio vea de inmediato si su endpoint responde.
     * Queda registrado en `webhook_deliveries` con `event: 'test'` para
     * que también aparezca en "Últimos intentos de envío".
     */
    public function test(Request $request, BusinessWebhookEndpoint $endpoint): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($endpoint->business_id === $business->id, 403);

        $payload = [
            'event' => 'test',
            'delivery' => [
                'public_id' => (string) Str::uuid(),
                'external_order_number' => 'PRUEBA-'.now()->format('His'),
                'status' => 'test',
                'recipient_name' => 'Esto es un envío de prueba desde su panel de Arka01',
                'courier' => null,
                'failure_reason' => null,
                'cancellation_reason' => null,
                'tracking_url' => null,
            ],
            'occurred_at' => now()->toIso8601String(),
        ];

        $body = json_encode($payload);
        $response = null;

        try {
            $response = Http::withHeaders([
                'X-Webhook-Signature' => $endpoint->sign($body),
                'X-Webhook-Event' => 'test',
            ])->withBody($body, 'application/json')->timeout(10)->post($endpoint->url);
        } catch (\Throwable) {
            // Sin respuesta (DNS, timeout, rechazo de conexión) — queda
            // registrado como fallo sin código, igual que un intento real.
        }

        WebhookDelivery::query()->create([
            'business_webhook_endpoint_id' => $endpoint->id,
            'delivery_id' => null,
            'event' => 'test',
            'payload' => $payload,
            'response_status' => $response?->status(),
            'attempt_number' => 1,
            'delivered_at' => $response?->successful() ? now() : null,
            'failed_at' => ($response === null || $response->failed()) ? now() : null,
        ]);

        return back()->with('status', $response?->successful()
            ? "Webhook de prueba entregado — su endpoint respondió {$response->status()}. La conexión funciona."
            : 'El webhook de prueba falló'.($response ? " (su endpoint respondió {$response->status()})" : ' (no hubo respuesta — revise que la URL esté accesible desde internet)').'.');
    }
}
