<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Estado de conexión de un motorizado para la app móvil Flutter — calco de
 * App\Http\Resources\Api\V1\DriverStatusResource.
 */
class CourierStatusResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'is_available' => (bool) $this->is_available,
            'can_connect' => ! $this->isSuspended() && $this->verification_status === 'approved',
            'connection_block_reason' => $this->isSuspended()
                ? 'Su cuenta de motorizado está suspendida.'
                : ($this->verification_status !== 'approved' ? 'Su perfil de motorizado todavía no está verificado y aprobado.' : null),
            'current_lat' => $this->current_lat !== null ? (float) $this->current_lat : null,
            'current_lng' => $this->current_lng !== null ? (float) $this->current_lng : null,
            'location_updated_at' => $this->location_updated_at,
            'verification_status' => $this->verification_status,
        ];
    }
}
