<?php

namespace App\Services\Delivery;

use App\Models\CourierProfile;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Crea o actualiza el perfil de motorizado del usuario autenticado —
 * extraído de CourierProfileController::update() (API móvil Flutter, para
 * no duplicar esta regla entre web y móvil, mismo criterio que
 * App\Services\Driver\DriverProfileUpdater). Mucho más simple que su
 * equivalente de pasajeros a propósito: sin cascada de re-verificación al
 * editar, sin DriverVerificationRequirementRegistry ni cambio de teléfono
 * desde acá — simplificaciones ya documentadas del vertical Delivery.
 */
class CourierProfileUpdater
{
    public function update(Request $request): CourierProfile
    {
        $user = $request->user();
        $profile = $user->courierProfile;

        if (! $profile && ($user->isBusiness() || $user->isCooperative())) {
            throw ValidationException::withMessages([
                'courier' => 'Esta cuenta es organizacional (negocio o cooperativa) y no puede activar un perfil de motorizado.',
            ]);
        }

        $validated = $request->validate([
            'vehicle_type' => ['required', 'string', Rule::in(array_keys(CourierProfile::vehicleTypes()))],
            'vehicle_plate' => ['nullable', 'string', 'max:20'],
            'cargo_capacity_kg' => ['nullable', 'numeric', 'min:0', 'max:1000'],
            'rate_per_km' => ['required', 'numeric', 'min:0'],
            'minimum_fare' => ['nullable', 'numeric', 'min:0'],
            'accepts_cash' => ['boolean'],
            'accepts_transfer' => ['boolean'],
            'max_request_distance_km' => ['nullable', 'integer', 'min:1', 'max:500'],
            'identity_document' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
            'license_photo' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
            'vehicle_registration' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ]);

        $documentsPath = 'courier-documents/'.($profile->id ?? $user->id);
        foreach (['identity_document' => 'identity_document_path', 'license_photo' => 'license_photo_path', 'vehicle_registration' => 'vehicle_registration_path'] as $field => $column) {
            if ($request->hasFile($field)) {
                $validated[$column] = $request->file($field)->store($documentsPath, 'local');
            }
        }

        if ($profile) {
            $profile->update($validated);
        } else {
            $profile = $user->courierProfile()->create($validated);
        }

        return $profile;
    }

    /** "Pasarme a cliente/conductor": pausa el perfil de motorizado sin borrar nada. */
    public function deactivate(User $user): void
    {
        $profile = $user->courierProfile()->firstOrFail();
        $profile->forceFill(['deactivated_at' => now(), 'is_available' => false])->save();
    }

    public function reactivate(User $user): void
    {
        $profile = $user->courierProfile()->firstOrFail();
        $profile->forceFill(['deactivated_at' => null])->save();
    }
}
