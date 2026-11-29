<?php

namespace App\Http\Controllers;

use App\Models\BusinessWebhookEndpoint;
use App\Models\WebhookDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
}
