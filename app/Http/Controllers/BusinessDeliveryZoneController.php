<?php

namespace App\Http\Controllers;

use App\Models\City;
use App\Models\Country;
use App\Models\DeliveryZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Pedido explícito del usuario: "así mismo como el admin hace las zonas de
 * riesgo, también las empresas... creen sus propias zonas de riesgo" —
 * calco recortado de Admin\DeliveryZoneController, acotado a las zonas
 * DEL PROPIO negocio (nunca ve ni toca las de otro negocio, ni las de
 * cooperativas, ni las globales del admin). Ver
 * App\Services\Delivery\DeliveryZoneResolver: si este negocio tiene
 * alguna zona propia activa, esas reemplazan por completo a las del
 * admin al cotizar — nunca se combinan.
 */
class BusinessDeliveryZoneController extends Controller
{
    public function index(Request $request): Response
    {
        $business = $request->user()->business()->firstOrFail();

        return Inertia::render('Business/DeliveryZones/Index', [
            'zones' => $business->deliveryZones()->orderBy('name')->get(),
            'cities' => City::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'lat', 'lng']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($business->isApproved(), 403, 'El negocio debe estar aprobado para configurar zonas de riesgo.');

        $business->deliveryZones()->create($this->validated($request, $business));

        return back()->with('status', 'Zona creada.');
    }

    public function update(Request $request, DeliveryZone $zone): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($zone->business_id === $business->id, 403);

        $zone->update($this->validated($request, $business));

        return back()->with('status', 'Zona actualizada.');
    }

    public function destroy(Request $request, DeliveryZone $zone): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($zone->business_id === $business->id, 403);

        $zone->delete();

        return back()->with('status', 'Zona eliminada.');
    }

    private function validated(Request $request, $business): array
    {
        $validated = $request->validate([
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'name' => ['required', 'string', 'max:150'],
            'risk_level' => ['required', 'string', 'in:low,medium,high'],
            'polygon' => ['required', 'array', 'min:3'],
            'polygon.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'polygon.*.lng' => ['required', 'numeric', 'between:-180,180'],
            'blocks_delivery' => ['boolean'],
            'surcharge_percent' => ['required', 'integer', 'min:0', 'max:200'],
            'is_active' => ['boolean'],
        ]);

        // Siempre el país del propio negocio — a diferencia del admin
        // (que administra zonas de cualquier país), acá no hace falta
        // elegirlo, el negocio ya opera en el suyo.
        $validated['country_id'] = ($business->user->country() ?? Country::default())->id;
        $validated['blocks_delivery'] = $request->boolean('blocks_delivery');
        $validated['is_active'] = $request->boolean('is_active', true);

        return $validated;
    }
}
