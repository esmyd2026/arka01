<?php

namespace App\Http\Controllers\Api\External;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\Delivery\DeliveryQuoteCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Cotizador vía API externa — mismo criterio que
 * App\Http\Controllers\DeliveryQuoteController (web), resolviendo el
 * negocio desde los atributos del request (ver EnsureValidBusinessApiKey).
 */
class DeliveryQuoteController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        /** @var Business $business */
        $business = $request->attributes->get('business');
        abort_unless($business->isApproved(), 403, 'El negocio debe estar aprobado para cotizar entregas.');

        $validated = $request->validate([
            'business_branch_id' => ['nullable', 'integer', Rule::exists('business_branches', 'id')->where('business_id', $business->id)],
            'origin_lat' => ['required_without:business_branch_id', 'numeric', 'between:-90,90'],
            'origin_lng' => ['required_without:business_branch_id', 'numeric', 'between:-180,180'],
            'origin_address' => ['nullable', 'string', 'max:255'],
            'destination_lat' => ['required', 'numeric', 'between:-90,90'],
            'destination_lng' => ['required', 'numeric', 'between:-180,180'],
            'destination_address' => ['nullable', 'string', 'max:255'],
            // Pedido explícito del usuario: si va a terminar despachada a
            // la cooperativa de respaldo, la cotización debe reflejar SU
            // tarifa propia (tabla de tramos o tarifa plana por km), no la
            // del negocio/país — mismo campo que ya acepta POST /deliveries.
            'dispatch_pool' => ['nullable', 'string', Rule::in(['cooperative'])],
        ]);

        if ($validated['business_branch_id'] ?? null) {
            $branch = $business->branches()->findOrFail($validated['business_branch_id']);
            $validated['origin_lat'] = $branch->lat;
            $validated['origin_lng'] = $branch->lng;
            $validated['origin_address'] = $branch->address;
        }

        $cooperative = ($validated['dispatch_pool'] ?? null) === 'cooperative'
            ? $business->requireDeliveryCooperative()
            : null;

        $quote = DeliveryQuoteCalculator::quote(
            $business,
            (float) $validated['origin_lat'], (float) $validated['origin_lng'], $validated['origin_address'] ?? null,
            (float) $validated['destination_lat'], (float) $validated['destination_lng'], $validated['destination_address'] ?? null,
            $validated['business_branch_id'] ?? null,
            $cooperative,
        );

        // Contrato documentado (docs/openapi/delivery-api.yaml, schema
        // Quote) — nunca el modelo Eloquent crudo (traía columnas internas
        // como business_id/public_id que ningún integrador pidió ni debía
        // ver). `risk_zones_snapshot` queda afuera a propósito: es
        // geometría completa, solo tiene sentido una vez que la entrega ya
        // existe y hay un tracking_url para dibujarla (ver
        // Api\External\DeliveryController::deliveryPayload()).
        return response()->json(collect($quote->breakdown)->except('risk_zones_snapshot'), 201);
    }
}
