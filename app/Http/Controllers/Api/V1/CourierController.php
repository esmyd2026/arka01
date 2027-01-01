<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\CourierHazardReportResource;
use App\Http\Resources\Api\V1\CourierProfileResource;
use App\Http\Resources\Api\V1\CourierStatusResource;
use App\Models\Business;
use App\Models\Country;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryCooperativeMembership;
use App\Models\DeliveryFleetMember;
use App\Models\DeliveryZone;
use App\Models\User;
use App\Services\Delivery\CourierAvailabilityUpdater;
use App\Services\Delivery\CourierHazardReportFinder;
use App\Services\Delivery\CourierProfileUpdater;
use App\Services\Delivery\DeliveryZoneResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Conectarse/desconectarse, publicar ubicación y editar el perfil de
 * motorizado desde la app Flutter (vertical Delivery) — calco de
 * Api\V1\DriverController, reusando App\Services\Delivery\CourierAvailabilityUpdater/
 * CourierProfileUpdater (misma regla que ya usa la web, nunca duplicada).
 */
class CourierController extends Controller
{
    public function __construct(
        private readonly CourierAvailabilityUpdater $availabilityUpdater,
        private readonly CourierProfileUpdater $profileUpdater,
        private readonly CourierHazardReportFinder $hazardReportFinder,
    ) {}

    public function status(Request $request): JsonResponse
    {
        $profile = $request->user()->courierProfile;

        if (! $profile) {
            return response()->json(['message' => 'Todavía no activó su perfil de motorizado.'], 403);
        }

        return response()->json([
            'courier' => new CourierStatusResource($profile),
            // Zonas de riesgo (pedido explícito del usuario: "que se pueda
            // ver en un mapa trazado las zonas de riesgo... al motorizado
            // también en su mapa") — mismo criterio de país que ya aplica
            // DeliveryQuoteCalculator al cotizar, acá solo para pintarlas.
            'risk_zones' => $this->riskZonesFor($request->user()),
            // Zonas de riesgo colaborativas (puntos reportados por otros
            // motorizados, estilo Waze) — solo si ya hay una última
            // ubicación conocida; si nunca se conectó, no hay desde dónde
            // medir "cerca". El siguiente ping de updateLocation() las trae.
            'hazard_reports' => $profile->current_lat !== null && $profile->current_lng !== null
                ? CourierHazardReportResource::collection(
                    $this->hazardReportFinder->near((float) $profile->current_lat, (float) $profile->current_lng),
                )
                : [],
            // Pedido explícito del usuario: "colocar en el mapa las
            // sucursales o los negocios al cual está afiliado y indicarle
            // de dónde están saliendo más pedidos ahora... y con eso se
            // acerca" — sucursales activas de SUS flotas (nunca de un
            // negocio ajeno), con cuántos pedidos sin motorizado tiene
            // AHORA ese negocio, para que decida hacia dónde moverse.
            'affiliated_points' => $this->affiliatedPointsFor($request->user()),
            // Pedido explícito del usuario: "un indicador flotante... la
            // cantidad de carreras que hemos realizado y el monto de los
            // totales de envío" — de HOY, no de siempre (confirmado con
            // pregunta directa), y lo que de verdad ganó el motorizado, no
            // el valor del envío que pagó el negocio.
            'today_stats' => $this->todayStats($request->user()),
        ]);
    }

    /**
     * Entregado hoy (hora local, APP_TIMEZONE) + lo que de verdad ganó por
     * esas entregas. No sale de `courier_wallet_entries`: esa tabla guarda
     * la DIFERENCIA contra el efectivo ya cobrado cuando corresponde (ver
     * DeliveryLifecycle::recordWalletEntries()), no el pago por km en sí —
     * acá se recalcula la misma fórmula directo, así sale igual sin
     * importar cómo haya quedado esa reconciliación. Queda en $0 para
     * cualquier negocio sin "pago por plataforma" activado: ahí el
     * motorizado cobra directo, fuera de la app, y no hay ningún dato que
     * mostrar — no es un error del indicador.
     *
     * @return array{deliveries_count: int, earnings: float}
     */
    private function todayStats(User $courier): array
    {
        $deliveries = Delivery::query()
            ->where('courier_user_id', $courier->id)
            ->where('status', 'delivered')
            ->whereDate('delivered_at', now()->toDateString())
            ->with('business', 'deliveryFleet')
            ->get();

        $earnings = $deliveries->sum(function (Delivery $delivery) {
            $fleet = $delivery->deliveryFleet;
            if (! $fleet?->courier_pay_rate_per_km || ! $delivery->business?->hasPlatformPayout()) {
                return 0;
            }

            return round((float) $delivery->distance_km * (float) $fleet->courier_pay_rate_per_km, 2);
        });

        return [
            'deliveries_count' => $deliveries->count(),
            'earnings' => round($earnings, 2),
        ];
    }

    /** @return array<int, array{id: string, business_name: string, name: ?string, lat: float, lng: float, open_orders_count: int}> */
    private function affiliatedPointsFor(User $courier): array
    {
        $branches = DeliveryFleetMember::query()
            ->where('courier_user_id', $courier->id)
            ->whereNull('left_at')
            ->with('deliveryFleet.business.activeBranches')
            ->get()
            ->pluck('deliveryFleet.business')
            ->filter()
            ->unique('id')
            ->flatMap(fn ($business) => $business->activeBranches->map(fn ($branch) => [$business, $branch]));

        if ($branches->isEmpty()) {
            return [];
        }

        // Conteo por NEGOCIO, no por sucursal puntual — un pedido no
        // siempre trae `business_branch_id` (es opcional, ver
        // CreateDeliveryRequest), así que agrupar por sucursal exacta
        // subcontaría. Si un negocio tiene varias sucursales, todas
        // muestran el mismo total del negocio — suficiente para "hacia
        // qué negocio acercarse", no pretende ser por sucursal exacta.
        $businessIds = $branches->map(fn ($pair) => $pair[0]->id)->unique();
        $openCountsByBusiness = Delivery::query()
            ->whereIn('business_id', $businessIds)
            ->where('status', 'searching_courier')
            ->whereNull('courier_user_id')
            ->selectRaw('business_id, count(*) as total')
            ->groupBy('business_id')
            ->pluck('total', 'business_id');

        return $branches
            ->map(function (array $pair) use ($openCountsByBusiness) {
                [$business, $branch] = $pair;

                return [
                    'id' => "branch-{$branch->id}",
                    'business_name' => $business->name,
                    'name' => $branch->name,
                    'lat' => (float) $branch->lat,
                    'lng' => (float) $branch->lng,
                    'open_orders_count' => (int) ($openCountsByBusiness[$business->id] ?? 0),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Pedido explícito del usuario (con evidencia real: dos zonas del mismo
     * lugar en el mapa, una del admin y otra del negocio): antes acá se
     * mezclaban TODAS las zonas activas del país sin aplicar la misma
     * cascada que ya usa DeliveryQuoteCalculator (negocio > cooperativa >
     * admin, nunca combinadas) — un motorizado afiliado a un negocio con
     * zona propia veía ADEMÁS la global del admin para la misma área,
     * duplicada. Ahora se resuelve esa cascada para cada negocio/
     * cooperativa al que esté afiliado y se unen los resultados (sin
     * repetir zonas); si todavía no está afiliado a ninguno, se cae a las
     * globales del país, igual que antes.
     */
    private function riskZonesFor(User $user): array
    {
        $country = $user->country() ?? Country::default();

        $businessIds = DeliveryFleetMember::query()
            ->where('courier_user_id', $user->id)
            ->whereNull('left_at')
            ->with('deliveryFleet')
            ->get()
            ->pluck('deliveryFleet.business_id')
            ->filter()
            ->unique();

        $cooperativeIds = DeliveryCooperativeMembership::query()
            ->where('courier_user_id', $user->id)
            ->where('status', 'accepted')
            ->whereNull('ended_at')
            ->pluck('delivery_cooperative_id')
            ->unique();

        if ($businessIds->isEmpty() && $cooperativeIds->isEmpty()) {
            $zones = DeliveryZoneResolver::ownZones($country, null, null);
        } else {
            $zones = $businessIds
                ->map(fn ($businessId) => DeliveryZoneResolver::ownZones($country, Business::find($businessId), null))
                ->reduce(fn ($carry, $set) => $carry->merge($set), collect());

            $zones = $cooperativeIds
                ->map(fn ($cooperativeId) => DeliveryZoneResolver::ownZones($country, null, DeliveryCooperative::find($cooperativeId)))
                ->reduce(fn ($carry, $set) => $carry->merge($set), $zones);
        }

        return $zones
            ->unique('id')
            ->map(fn (DeliveryZone $zone) => ['id' => $zone->id, 'points' => $zone->polygon])
            ->values()
            ->all();
    }

    public function updateLocation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'is_available' => ['required', 'boolean'],
        ]);

        $profile = $request->user()->courierProfile;

        if (! $profile) {
            abort(403, 'Todavía no activó su perfil de motorizado.');
        }

        $this->availabilityUpdater->update($profile, (float) $validated['lat'], (float) $validated['lng'], (bool) $validated['is_available']);

        return response()->json([
            'courier' => new CourierStatusResource($profile->fresh()),
            // Mismo ping de ubicación que ya se repite cada 20s mientras está
            // conectado (ver LocationTracker en la app Flutter) — se aprovecha
            // para traer también las zonas de riesgo colaborativas cerca de
            // su posición actual, sin agregar un endpoint ni un timer nuevo.
            'hazard_reports' => CourierHazardReportResource::collection(
                $this->hazardReportFinder->near((float) $validated['lat'], (float) $validated['lng']),
            ),
            // Mismo criterio que arriba: se refresca en cada ping para que
            // "dónde hay más pedidos ahora" no quede desactualizado
            // mientras sigue conectado.
            'affiliated_points' => $this->affiliatedPointsFor($request->user()),
            // Mismo criterio: si completa una entrega mientras sigue
            // conectado, el indicador flotante de Inicio tiene que subir
            // solo, sin esperar a desconectarse y reconectarse.
            'today_stats' => $this->todayStats($request->user()),
        ]);
    }

    public function profile(Request $request): JsonResponse
    {
        $profile = $request->user()->courierProfile;

        return response()->json([
            'profile' => $profile ? new CourierProfileResource($profile) : null,
            'vehicle_types' => CourierProfile::vehicleTypes(),
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $profile = $this->profileUpdater->update($request);

        return response()->json(['profile' => new CourierProfileResource($profile->fresh())]);
    }

    public function deactivate(Request $request): JsonResponse
    {
        $this->profileUpdater->deactivate($request->user());

        return response()->json(['message' => 'Perfil de motorizado pausado.']);
    }

    public function reactivate(Request $request): JsonResponse
    {
        $this->profileUpdater->reactivate($request->user());

        return response()->json(['profile' => new CourierProfileResource($request->user()->courierProfile->fresh())]);
    }
}
