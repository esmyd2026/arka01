<?php

namespace App\Http\Controllers\Api\External;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Delivery;
use App\Services\Delivery\DeliveryLifecycle;
use App\Services\Delivery\DeliveryQuoteCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
        $business = $this->ownedDelivery($request, $delivery);

        $delivery->load('courier:id,name,phone', 'branch', 'events');

        return response()->json($delivery);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var Business $business */
        $business = $request->attributes->get('business');
        abort_unless($business->isApproved(), 403, 'El negocio debe estar aprobado para crear entregas.');

        $validated = $request->validate([
            'business_branch_id' => ['nullable', 'integer', Rule::exists('business_branches', 'id')->where('business_id', $business->id)],
            'origin_lat' => ['required_without:business_branch_id', 'numeric', 'between:-90,90'],
            'origin_lng' => ['required_without:business_branch_id', 'numeric', 'between:-180,180'],
            'origin_address' => ['nullable', 'string', 'max:255'],
            'destination_lat' => ['required', 'numeric', 'between:-90,90'],
            'destination_lng' => ['required', 'numeric', 'between:-180,180'],
            'destination_address' => ['nullable', 'string', 'max:255'],
            'recipient_name' => ['required', 'string', 'max:150'],
            'recipient_phone' => ['nullable', 'string', 'max:30'],
            'package_description' => ['nullable', 'string', 'max:255'],
            'package_weight_kg' => ['nullable', 'numeric', 'min:0'],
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

        return response()->json($delivery, 201);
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
