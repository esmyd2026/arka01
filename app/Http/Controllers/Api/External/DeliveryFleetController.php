<?php

namespace App\Http\Controllers\Api\External;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Delivery;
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

        $members = $fleet->activeMembers()
            ->where('requests_disabled', false)
            ->with('courier.courierProfile')
            ->get()
            ->filter(fn ($member) => $member->courier?->courierProfile?->verification_status === 'approved');

        // Pregunta explícita de un integrador externo: "¿tiene una
        // limitante para los negocios? ¿se le puede asignar a un
        // motorizado varios pedidos?" — confirmado, no hay límite (mismo
        // criterio que el panel web, ver DeliveryController::fleetMap());
        // `is_available` de abajo solo dice si está conectado, NUNCA si ya
        // va cargando otro pedido — sin esto, Piqueos no tenía forma de
        // saberlo antes de mandar `assign_courier_user_id`.
        $activeDeliveriesCountByCourier = Delivery::query()
            ->whereIn('courier_user_id', $members->pluck('courier_user_id'))
            ->whereNotIn('status', ['delivered', 'cancelled', 'delivery_failed'])
            ->selectRaw('courier_user_id, count(*) as total')
            ->groupBy('courier_user_id')
            ->pluck('total', 'courier_user_id');

        $fleetCouriers = $members
            ->map(fn ($member) => [
                'courier_user_id' => $member->courier_user_id,
                'name' => $member->courier->full_name,
                'phone' => $member->courier->phone,
                'is_available' => (bool) $member->courier->courierProfile->is_available,
                'active_deliveries_count' => (int) ($activeDeliveriesCountByCourier[$member->courier_user_id] ?? 0),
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
