<?php

namespace App\Services\Delivery;

use App\Models\Delivery;
use App\Models\DeliveryIncident;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Reporte de un problema en una entrega — calco de
 * App\Services\Express\ExpressIncidentReporter::report(). Solo el negocio
 * dueño o el motorizado asignado de esa entrega puntual pueden reportar.
 */
class DeliveryIncidentReporter
{
    public function report(Delivery $delivery, User $reporter, array $validated): DeliveryIncident
    {
        $isOwnerBusiness = $delivery->business->user_id === $reporter->id;
        $isAssignedCourier = $delivery->courier_user_id === $reporter->id;

        if (! $isOwnerBusiness && ! $isAssignedCourier) {
            throw ValidationException::withMessages([
                'delivery' => 'No puede reportar un problema en una entrega que no es suya.',
            ]);
        }

        return $delivery->incidents()->create([
            'reported_by_user_id' => $reporter->id,
            'type' => $validated['type'],
            'description' => $validated['description'],
        ]);
    }
}
