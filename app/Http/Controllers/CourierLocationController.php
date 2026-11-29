<?php

namespace App\Http\Controllers;

use App\Services\Delivery\CourierAvailabilityUpdater;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ping de ubicación/disponibilidad del motorizado — calco recortado de
 * DriverLocationController. Sin DriverActivityTracker ni aviso de WhatsApp
 * al desconectarse (esas integraciones no entran en este plan todavía).
 * Lógica extraída a CourierAvailabilityUpdater para que la API móvil
 * Flutter (Api\V1\CourierController::updateLocation()) use exactamente la
 * misma regla.
 */
class CourierLocationController extends Controller
{
    public function __construct(private readonly CourierAvailabilityUpdater $availabilityUpdater) {}

    public function update(Request $request): JsonResponse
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

        return response()->json(['ok' => true]);
    }
}
