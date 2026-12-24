<?php

namespace App\Http\Controllers;

use App\Services\Delivery\DeliveryQuoteCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Cotizador de una entrega (vertical Delivery, Fase 7) — preview de precio
 * ANTES de confirmar la entrega de verdad (DeliveryController::store() ya
 * calcula el precio real al crear, por su cuenta — esto es solo para que el
 * negocio vea el número antes de decidir). JSON puro, sin Inertia: se
 * llama desde el formulario de "Nueva entrega" sin navegar.
 */
class DeliveryQuoteController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($business->isApproved(), 403, 'El negocio debe estar aprobado para cotizar entregas.');

        $validated = $request->validate([
            'business_branch_id' => ['nullable', 'integer', Rule::exists('business_branches', 'id')->where('business_id', $business->id)],
            'origin_lat' => ['required_without:business_branch_id', 'numeric', 'between:-90,90'],
            'origin_lng' => ['required_without:business_branch_id', 'numeric', 'between:-180,180'],
            'origin_address' => ['nullable', 'string', 'max:255'],
            'destination_lat' => ['required', 'numeric', 'between:-90,90'],
            'destination_lng' => ['required', 'numeric', 'between:-180,180'],
            'destination_address' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validated['business_branch_id'] ?? null) {
            $branch = $business->branches()->findOrFail($validated['business_branch_id']);
            $validated['origin_lat'] = $branch->lat;
            $validated['origin_lng'] = $branch->lng;
            $validated['origin_address'] = $branch->address;
        }

        $quote = DeliveryQuoteCalculator::quote(
            $business,
            (float) $validated['origin_lat'], (float) $validated['origin_lng'], $validated['origin_address'] ?? null,
            (float) $validated['destination_lat'], (float) $validated['destination_lng'], $validated['destination_address'] ?? null,
            $validated['business_branch_id'] ?? null,
        );

        // Mismo criterio que la API externa (ver Api\External\DeliveryQuoteController):
        // el formulario de "Nueva entrega" solo necesita el desglose, nunca
        // las columnas internas del modelo.
        return response()->json(collect($quote->breakdown)->except('risk_zones_snapshot'));
    }
}
