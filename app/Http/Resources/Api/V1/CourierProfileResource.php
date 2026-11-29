<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Perfil editable del motorizado para la app móvil Flutter — calco
 * recortado de App\Http\Resources\Api\V1\DriverProfileResource (sin URLs
 * de documentos: no existe hoy ninguna ruta que sirva los documentos del
 * PROPIO motorizado, solo al admin para verificarlo — alcanza con que la
 * app sepa si ya los subió).
 */
class CourierProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'vehicle_type' => $this->vehicle_type,
            'vehicle_plate' => $this->vehicle_plate,
            'cargo_capacity_kg' => $this->cargo_capacity_kg !== null ? (float) $this->cargo_capacity_kg : null,
            'rate_per_km' => $this->rate_per_km !== null ? (float) $this->rate_per_km : null,
            'minimum_fare' => $this->minimum_fare !== null ? (float) $this->minimum_fare : null,
            'accepts_cash' => (bool) $this->accepts_cash,
            'accepts_transfer' => (bool) $this->accepts_transfer,
            'max_request_distance_km' => $this->max_request_distance_km,
            'is_public' => (bool) $this->is_public,
            'verification_status' => $this->verification_status,
            'verification_rejection_reason' => $this->verification_rejection_reason,
            'has_identity_document' => filled($this->identity_document_path),
            'has_license_photo' => filled($this->license_photo_path),
            'has_vehicle_registration' => filled($this->vehicle_registration_path),
            'invite_code' => $this->invite_code,
            'deactivated_at' => $this->deactivated_at,
        ];
    }
}
