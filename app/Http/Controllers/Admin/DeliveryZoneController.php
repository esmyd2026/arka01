<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Country;
use App\Models\DeliveryZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Mantenimiento admin de zonas de riesgo (vertical Delivery, Fase 8) — el
 * polígono se edita como una lista de puntos lat/lng (sin mapa interactivo
 * de dibujo todavía: nadie lo pidió en esta ronda, y un admin puede armar
 * los puntos desde Google Maps copiando coordenadas).
 *
 * Deliberadamente acotado a las zonas GLOBALES (`business_id`/
 * `delivery_cooperative_id` ambos null) — pedido explícito del usuario:
 * "¿son por negocio o todos ven todas? porque veo que en el admin estoy
 * viendo repetidos". Causa real: al agregar que un negocio/cooperativa
 * arme sus propias zonas (mismo `delivery_zones`, ver
 * DeliveryZoneResolver), este controlador nunca se actualizó para
 * excluirlas, así que la lista mezclaba las globales con las de cada
 * negocio y cada cooperativa sin ninguna etiqueta de dueño — dos filas con
 * nombres parecidos pero recargos distintos (ej. "Bastión popular" 70% y
 * "Bastión Popular" 60%) no eran un duplicado real, eran de dueños
 * distintos. Las zonas propias de un negocio/cooperativa se siguen
 * administrando desde SU propia pantalla (BusinessDeliveryZoneController/
 * DeliveryCooperativeZoneController) — nunca desde acá.
 */
class DeliveryZoneController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/DeliveryZones/Index', [
            'zones' => DeliveryZone::query()
                ->whereNull('business_id')
                ->whereNull('delivery_cooperative_id')
                ->with('country', 'city')
                ->orderBy('country_id')
                ->orderBy('name')
                ->get(),
            'countries' => Country::active()->values(),
            // lat/lng (pedido explícito del usuario: "si selecciono arriba
            // la ciudad... el mapa se pueda establecer en esas
            // coordenadas") — antes solo iba el nombre y el mapa del
            // editor se quedaba siempre en su centro por defecto.
            'cities' => City::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'lat', 'lng']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        DeliveryZone::query()->create($this->validated($request));

        return back()->with('status', 'Zona creada.');
    }

    public function update(Request $request, DeliveryZone $zone): RedirectResponse
    {
        $this->assertGlobal($zone);

        $zone->update($this->validated($request));

        return back()->with('status', 'Zona actualizada.');
    }

    public function destroy(DeliveryZone $zone): RedirectResponse
    {
        $this->assertGlobal($zone);

        $zone->delete();

        return back()->with('status', 'Zona eliminada.');
    }

    /**
     * Sin esto, un admin podría editar/eliminar la zona propia de un
     * negocio o cooperativa manipulando el id en la URL directamente —
     * esta pantalla es solo para las globales, las de cada quien se tocan
     * desde su propia pantalla (ver comentario de clase).
     */
    private function assertGlobal(DeliveryZone $zone): void
    {
        abort_if($zone->business_id !== null || $zone->delivery_cooperative_id !== null, 404);
    }

    private function validated(Request $request): array
    {
        $validated = $request->validate([
            'country_id' => ['required', 'integer', 'exists:countries,id'],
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

        $validated['blocks_delivery'] = $request->boolean('blocks_delivery');
        $validated['is_active'] = $request->boolean('is_active', true);

        return $validated;
    }
}
