<?php

namespace App\Http\Controllers\Api\External;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Delivery;
use App\Services\Delivery\DeliveryLifecycle;
use App\Services\Delivery\DeliveryQuoteCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;

/**
 * API externa de Delivery (negocios B2B, autenticados por API-key — ver
 * App\Http\Middleware\EnsureValidBusinessApiKey) — mismas reglas de
 * negocio que App\Http\Controllers\DeliveryController (web/Inertia), pero
 * devolviendo JSON y resolviendo el negocio desde los atributos del
 * request en vez de `$request->user()->business()` (acá no hay usuario
 * autenticado, hay un negocio autenticado por key).
 */
class DeliveryController extends Controller
{
    public function __construct(private readonly DeliveryLifecycle $lifecycle) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Business $business */
        $business = $request->attributes->get('business');

        $deliveries = $business->deliveries()
            ->with('courier:id,name,phone', 'branch')
            ->latest()
            ->paginate(20);

        return response()->json($deliveries);
    }

    public function show(Request $request, Delivery $delivery): JsonResponse
    {
        $this->ownedDelivery($request, $delivery);

        $delivery->load('courier:id,name,phone', 'branch', 'events', 'rating');
        // El negocio es quien opera la caja — necesita el código de
        // recogida para dictárselo al motorizado (mismo criterio que
        // DeliveryController::show() del lado web). delivery_code sigue
        // oculto: es solo del destinatario.
        $delivery->makeVisible('pickup_code');

        return response()->json([...$delivery->toArray(), 'tracking_url' => $this->trackingUrl($delivery)]);
    }

    /**
     * Pedido explícito del usuario (integración tipo Piqueo: "recibir el
     * número de orden, nombre y teléfono del cliente, origen y destino con
     * coordenadas, el total del pedido, detalle de productos con notas, el
     * costo de envío, las notas... devolver un enlace para el seguimiento"):
     * el contrato queda deliberadamente parecido al de cualquier plataforma
     * de delivery de comida — el flujo interno (despacho, estados,
     * webhooks) lo sigue decidiendo Arka01, esto solo amplía qué datos
     * puede mandar y recibir un negocio externo.
     */
    public function store(Request $request): JsonResponse
    {
        /** @var Business $business */
        $business = $request->attributes->get('business');
        abort_unless($business->isApproved(), 403, 'El negocio debe estar aprobado para crear entregas.');

        $validated = $request->validate([
            // Número de pedido del SISTEMA EXTERNO (ej. Piqueo) — nunca el
            // id interno de Arka01, es lo que el negocio usa para
            // correlacionar su propio pedido con esta entrega.
            'external_order_number' => ['nullable', 'string', 'max:100'],
            'business_branch_id' => ['nullable', 'integer', Rule::exists('business_branches', 'id')->where('business_id', $business->id)],
            'origin_lat' => ['required_without:business_branch_id', 'numeric', 'between:-90,90'],
            'origin_lng' => ['required_without:business_branch_id', 'numeric', 'between:-180,180'],
            'origin_address' => ['nullable', 'string', 'max:255'],
            'destination_lat' => ['required', 'numeric', 'between:-90,90'],
            'destination_lng' => ['required', 'numeric', 'between:-180,180'],
            'destination_address' => ['nullable', 'string', 'max:255'],
            'recipient_name' => ['required', 'string', 'max:150'],
            // Siempre quien RECIBE en la puerta — si el pedido es "para
            // otra persona" (alguien pide y paga por WhatsApp, pero
            // entrega a un tercero), acá va el teléfono de ese tercero,
            // nunca el de quien escribió. Es con quien el motorizado
            // coordina al llegar.
            'recipient_phone' => ['nullable', 'string', 'max:30'],
            // Respaldo cuando el destinatario no contesta — típicamente
            // quien hizo y pagó el pedido (pedido explícito de un
            // integrador externo: "que el motorizado tenga a quién llamar
            // si el destinatario no responde").
            'secondary_contact_name' => ['nullable', 'string', 'max:150'],
            'secondary_contact_phone' => ['nullable', 'string', 'max:30'],
            'package_description' => ['nullable', 'string', 'max:2000'],
            'package_weight_kg' => ['nullable', 'numeric', 'min:0'],
            // Lo que vale el PEDIDO (comida/productos) — informativo, nunca
            // lo que Arka01 cobra (eso sigue siendo `price`, el costo de
            // envío calculado abajo).
            'order_total' => ['nullable', 'numeric', 'min:0'],
            'order_items' => ['nullable', 'array', 'max:50'],
            'order_items.*.name' => ['required_with:order_items', 'string', 'max:150'],
            'order_items.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'order_items.*.notes' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $fleet = $business->primaryDeliveryFleet();

        if ($validated['business_branch_id'] ?? null) {
            $branch = $business->branches()->findOrFail($validated['business_branch_id']);
            $validated['origin_lat'] = $branch->lat;
            $validated['origin_lng'] = $branch->lng;
            $validated['origin_address'] = $branch->address;
        }

        $quote = DeliveryQuoteCalculator::calculate(
            $business, (float) $validated['origin_lat'], (float) $validated['origin_lng'],
            (float) $validated['destination_lat'], (float) $validated['destination_lng'],
        );

        $delivery = $this->lifecycle->create([
            ...$validated,
            'business_id' => $business->id,
            'delivery_fleet_id' => $fleet->id,
            'distance_km' => $quote['distance_km'],
            'rate_per_km_snapshot' => $quote['rate_per_km'],
            'price' => $quote['total_price'],
        ], $business->user);

        $delivery->makeVisible('pickup_code');

        return response()->json([...$delivery->toArray(), 'tracking_url' => $this->trackingUrl($delivery)], 201);
    }

    private function trackingUrl(Delivery $delivery): string
    {
        return URL::temporarySignedRoute('public.deliveries.track', now()->addHours(24), ['delivery' => $delivery->public_id]);
    }

    public function cancel(Request $request, Delivery $delivery): JsonResponse
    {
        $business = $this->ownedDelivery($request, $delivery);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $this->lifecycle->cancel($delivery, $business->user, 'business', $validated['reason'] ?? null);

        return response()->json($delivery->fresh());
    }

    private function ownedDelivery(Request $request, Delivery $delivery): Business
    {
        /** @var Business $business */
        $business = $request->attributes->get('business');
        abort_unless($delivery->business_id === $business->id, 404);

        return $business;
    }
}
