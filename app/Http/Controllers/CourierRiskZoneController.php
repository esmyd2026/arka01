<?php

namespace App\Http\Controllers;

use App\Models\CourierRiskZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pedido explícito del usuario: "así mismo como el admin hace las zonas de
 * riesgo, también... los motorizados creen sus propias zonas de riesgo" —
 * a diferencia de App\Http\Controllers\BusinessDeliveryZoneController
 * (negocio/cooperativa), acá NO hay risk_level/blocks_delivery/surcharge_percent
 * ni país/ciudad: es un filtro personal, nunca bloquea ni recarga la
 * entrega para nadie más — ver App\Services\Delivery\DeliveryDispatchCandidates,
 * que simplemente no le ofrece a ESTE motorizado una entrega cuyo origen o
 * destino caiga en su propia zona.
 */
class CourierRiskZoneController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Courier/RiskZones', [
            'zones' => $request->user()->courierRiskZones()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->user()->courierRiskZones()->create($this->validated($request));

        return back()->with('status', 'Zona creada.');
    }

    public function update(Request $request, CourierRiskZone $zone): RedirectResponse
    {
        abort_unless($zone->courier_user_id === $request->user()->id, 403);

        $zone->update($this->validated($request));

        return back()->with('status', 'Zona actualizada.');
    }

    public function destroy(Request $request, CourierRiskZone $zone): RedirectResponse
    {
        abort_unless($zone->courier_user_id === $request->user()->id, 403);

        $zone->delete();

        return back()->with('status', 'Zona eliminada.');
    }

    private function validated(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'polygon' => ['required', 'array', 'min:3'],
            'polygon.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'polygon.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'is_active' => ['boolean'],
        ]);

        $validated['is_active'] = $request->boolean('is_active', true);

        return $validated;
    }
}
