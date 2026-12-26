<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\CourierHazardReportResource;
use App\Http\Resources\Api\V1\CourierProfileResource;
use App\Http\Resources\Api\V1\CourierStatusResource;
use App\Models\Country;
use App\Models\CourierProfile;
use App\Models\DeliveryZone;
use App\Models\User;
use App\Services\Delivery\CourierAvailabilityUpdater;
use App\Services\Delivery\CourierHazardReportFinder;
use App\Services\Delivery\CourierProfileUpdater;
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
        ]);
    }

    private function riskZonesFor(User $user): array
    {
        $country = $user->country() ?? Country::default();

        return DeliveryZone::query()
            ->where('country_id', $country->id)
            ->where('is_active', true)
            ->get(['id', 'polygon'])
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
