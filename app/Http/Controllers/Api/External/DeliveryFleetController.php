<?php

namespace App\Http\Controllers\Api\External;

use App\Http\Controllers\Controller;
use App\Models\Business;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pedido explícito de un integrador externo (dpikeos): "poder saber
 * quiénes son los que van a manejar su pedido y poder decidir si es una
 * cooperativa o un motorizado en su flota" — antes la API externa solo
 * dejaba crear una entrega y esperar el despacho automático, sin ninguna
 * forma de ver con qué cuenta el negocio antes de pedir. Solo expone la
 * flota PROPIA del negocio (los motorizados que él mismo administra) — la
 * cooperativa de respaldo se informa solo por nombre, nunca su roster
 * interno, que no es del negocio sino de la cooperativa.
 */
class DeliveryFleetController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        /** @var Business $business */
        $business = $request->attributes->get('business');
        $fleet = $business->primaryDeliveryFleet();

        $fleetCouriers = $fleet->activeMembers()
            ->where('requests_disabled', false)
            ->with('courier.courierProfile')
            ->get()
            ->filter(fn ($member) => $member->courier?->courierProfile?->verification_status === 'approved')
            ->map(fn ($member) => [
                'courier_user_id' => $member->courier_user_id,
                'name' => $member->courier->full_name,
                'phone' => $member->courier->phone,
                'is_available' => (bool) $member->courier->courierProfile->is_available,
            ])
            ->values();

        $business->loadMissing('deliveryCooperative');

        return response()->json([
            'fleet_couriers' => $fleetCouriers,
            // Sin roster: es la flota DE LA COOPERATIVA, no del negocio — acá
            // solo se confirma que hay una configurada como respaldo (ver
            // `dispatch_pool: "cooperative"` en POST /deliveries).
            'cooperative' => $business->deliveryCooperative ? [
                'id' => $business->deliveryCooperative->id,
                'name' => $business->deliveryCooperative->name,
            ] : null,
        ]);
    }
}
