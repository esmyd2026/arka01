<?php

namespace App\Services\Delivery;

use App\Models\Business;
use App\Models\DeliveryCooperative;
use Illuminate\Support\Collection;

/**
 * Selector de la cooperativa de motorizados que un negocio elige como
 * proveedor externo, alternativa a tener flota propia (vertical Delivery) —
 * calco conceptual recortado de App\Services\Cooperative\CooperativeDirectoryFinder
 * (pasajeros), simplificado a una sola elección en vez de una red de varias:
 * acá un negocio reemplaza cualquier elección previa en vez de acumularlas.
 */
class DeliveryCooperativeDirectoryFinder
{
    /**
     * Cooperativas disponibles para elegir — aprobadas y no suspendidas,
     * mismo criterio que DeliveryDispatchCandidates.
     */
    public function browse(): Collection
    {
        return DeliveryCooperative::query()
            ->where('status', 'approved')
            ->whereNull('suspended_at')
            ->orderBy('name')
            ->get(['id', 'name', 'city_id']);
    }

    public function choose(Business $business, DeliveryCooperative $cooperative): void
    {
        $business->update(['delivery_cooperative_id' => $cooperative->id]);
    }

    public function clear(Business $business): void
    {
        $business->update(['delivery_cooperative_id' => null]);
    }
}
