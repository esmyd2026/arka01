<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Un App\Models\CourierHazardReport para el mapa del motorizado en la app
 * Flutter — `my_vote` le permite a la app deshabilitar el botón que el
 * propio usuario ya tocó ("sigue ahí" / "ya no está").
 */
class CourierHazardReportResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category' => $this->category,
            'severity' => $this->severity,
            'lat' => (float) $this->lat,
            'lng' => (float) $this->lng,
            'confirmations_count' => $this->confirmations_count,
            'created_at' => $this->created_at,
            'is_active' => (bool) $this->is_active,
            'my_vote' => $this->voteFrom($request->user()->id),
        ];
    }
}
