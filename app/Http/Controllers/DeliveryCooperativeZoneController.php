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
 * riesgo, también... las cooperativas... creen sus propias zonas de
 * riesgo" — calco exacto de BusinessDeliveryZoneController, acotado a las
 * zonas DE LA PROPIA cooperativa. Ver
 * App\Services\Delivery\DeliveryZoneResolver: solo aplican cuando la
 * entrega se despacha por esta cooperativa Y el negocio no tiene sus
 * propias zonas (el negocio siempre prevalece primero).
 */
class DeliveryCooperativeZoneController extends Controller
{
    public function index(Request $request): Response
    {
        $cooperative = $request->user()->deliveryCooperative()->firstOrFail();

        return Inertia::render('DeliveryCooperative/DeliveryZones/Index', [
            'zones' => $cooperative->deliveryZones()->orderBy('name')->get(),
            'cities' => City::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'lat', 'lng']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $cooperative = $request->user()->deliveryCooperative()->firstOrFail();
        abort_unless($cooperative->isApproved(), 403, 'La cooperativa debe estar aprobada para configurar zonas de riesgo.');

        $cooperative->deliveryZones()->create($this->validated($request, $cooperative));

        return back()->with('status', 'Zona creada.');
    }

    public function update(Request $request, DeliveryZone $zone): RedirectResponse
    {
        $cooperative = $request->user()->deliveryCooperative()->firstOrFail();
        abort_unless($zone->delivery_cooperative_id === $cooperative->id, 403);

        $zone->update($this->validated($request, $cooperative));

        return back()->with('status', 'Zona actualizada.');
    }

    public function destroy(Request $request, DeliveryZone $zone): RedirectResponse
    {
        $cooperative = $request->user()->deliveryCooperative()->firstOrFail();
        abort_unless($zone->delivery_cooperative_id === $cooperative->id, 403);

        $zone->delete();

        return back()->with('status', 'Zona eliminada.');
    }

    private function validated(Request $request, $cooperative): array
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

        $validated['country_id'] = ($cooperative->user->country() ?? Country::default())->id;
        $validated['blocks_delivery'] = $request->boolean('blocks_delivery');
        $validated['is_active'] = $request->boolean('is_active', true);

        return $validated;
    }
}
