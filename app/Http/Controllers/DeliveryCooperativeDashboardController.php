<?php

namespace App\Http\Controllers;

use App\Models\Country;
use App\Models\Delivery;
use App\Services\Delivery\DeliveryStatusBucket;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Panel operativo de la cooperativa de motorizados (vertical Delivery) —
 * calco recortado de App\Http\Controllers\CooperativeDashboardController
 * (pasajeros): roster de su flota con estado en vivo (disponible/ocupado/
 * desconectado) + las entregas de su pool todavía sin motorizado, para
 * asignarlas a mano (ver DeliveryCooperativeAssignmentController).
 */
class DeliveryCooperativeDashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $cooperative = $request->user()->deliveryCooperative()->firstOrFail();

        $memberships = $cooperative->activeMemberships()->with('courier.courierProfile')->get();
        $courierIds = $memberships->pluck('courier_user_id');

        // Una entrega en curso tiene prioridad visual sobre el switch de
        // disponibilidad — mismo criterio que activeRidesByDriver del lado
        // pasajeros: un motorizado con is_available=true pero ya ocupado no
        // debe parecer libre en el panel.
        // Pedido explícito del usuario: "un motorizado se puede llevar
        // varios pedidos... la cooperativa [tiene que tener] esta
        // información también" — antes era keyBy() (un solo valor por
        // motorizado, pisaba silenciosamente las demás si llevaba más de
        // una entrega a la vez); agrupado (groupBy) para no perder
        // ninguna.
        $activeDeliveriesByCourier = Delivery::query()
            ->whereIn('courier_user_id', $courierIds)
            ->whereNotIn('status', ['delivered', 'cancelled', 'delivery_failed'])
            ->with('business:id,name')
            ->get()
            ->groupBy('courier_user_id');

        // Entregas de ESTE pool (delivery_cooperative_id = mía, ver
        // DeliveryDispatchAdvancer::expandSearch()) que ya tienen oferta
        // puesta — el motorizado puntual todavía tiene que aceptarla.
        $pendingAcceptance = Delivery::query()
            ->where('delivery_cooperative_id', $cooperative->id)
            ->where('status', 'searching_courier')
            ->whereNotNull('courier_user_id')
            ->with('business:id,name', 'courier:id,name')
            ->latest()
            ->get();

        // Entregas de este pool sin ningún candidato (agotado o recién
        // expandido) — las que el operador puede asignar a mano.
        $needsAssignment = Delivery::query()
            ->where('delivery_cooperative_id', $cooperative->id)
            ->where('status', 'searching_courier')
            ->whereNull('courier_user_id')
            ->with('business:id,name')
            ->latest()
            ->get();

        // Reporte dividido (pedido explícito del usuario: "las entregas
        // debería existir un reporte dividido por lo entregado, lo que
        // está en gestión y las nuevas solicitudes... en todas [las
        // pantallas]") — acotado SIEMPRE a `delivery_cooperative_id = mía`,
        // igual que needsAssignment/pendingAcceptance de arriba: un
        // motorizado de esta flota puede estar ocupado con una entrega de
        // OTRO negocio que no pasó por este pool, eso no es asunto de esta
        // cooperativa.
        $managing = Delivery::query()
            ->where('delivery_cooperative_id', $cooperative->id)
            ->whereIn('status', DeliveryStatusBucket::statusesFor(DeliveryStatusBucket::MANAGING))
            ->with('business:id,name', 'courier:id,name')
            ->latest()
            ->get();

        $delivered = Delivery::query()
            ->where('delivery_cooperative_id', $cooperative->id)
            ->whereIn('status', DeliveryStatusBucket::statusesFor(DeliveryStatusBucket::DELIVERED))
            ->with('business:id,name', 'courier:id,name')
            ->latest()
            ->paginate(10, pageName: 'delivered_page');

        return Inertia::render('Cooperative/Delivery/Dashboard', [
            'cooperative' => $cooperative,
            'stats' => [
                'couriers' => $memberships->count(),
                'available' => $memberships->filter(fn ($membership) => $this->operationalStatus($membership, $activeDeliveriesByCourier) === 'available')->count(),
                'busy' => $activeDeliveriesByCourier->count(),
                'needsAssignment' => $needsAssignment->count(),
                'pendingAcceptance' => $pendingAcceptance->count(),
                'managing' => $managing->count(),
                'delivered' => $delivered->total(),
            ],
            'managing' => $managing,
            'delivered' => $delivered,
            // Pedido explícito del usuario: "tanto que lo tenga el cliente,
            // la cooperativa, el motorizado y las empresas" vean el costo
            // del envío — acá alcanza con el total (no el desglose
            // completo, esta es una lista operativa densa, no el detalle
            // de una entrega puntual).
            'country' => ($cooperative->user->country() ?? Country::default())->publicPayload(),
            'couriers' => $memberships->map(function ($membership) use ($activeDeliveriesByCourier) {
                $profile = $membership->courier->courierProfile;
                $activeDeliveries = $activeDeliveriesByCourier->get($membership->courier_user_id, collect());

                return [
                    'membership_id' => $membership->id,
                    'user_id' => $membership->courier_user_id,
                    'name' => $membership->courier->full_name,
                    'operational_status' => $this->operationalStatus($membership, $activeDeliveriesByCourier),
                    'vehicle_type' => $profile?->vehicle_type,
                    'vehicle_plate' => $profile?->maskedPlate(),
                    'lat' => $profile?->current_lat,
                    'lng' => $profile?->current_lng,
                    'location_updated_at' => $profile?->location_updated_at?->toIso8601String(),
                    // Pedido explícito del usuario: "un motorizado se puede
                    // llevar varios pedidos... la cooperativa [tiene que
                    // tener] esta información" — antes solo se veía UNA
                    // (keyBy pisaba las demás si llevaba más de una).
                    'active_deliveries_count' => $activeDeliveries->count(),
                    'active_deliveries' => $activeDeliveries->map(fn ($active) => [
                        'id' => $active->id,
                        'status' => $active->status,
                        'business_name' => $active->business?->name,
                    ])->values(),
                ];
            })->values(),
            'needsAssignment' => $needsAssignment,
            'pendingAcceptance' => $pendingAcceptance,
        ]);
    }

    /** @return 'busy'|'available'|'offline' */
    private function operationalStatus($membership, $activeDeliveriesByCourier): string
    {
        if ($activeDeliveriesByCourier->has($membership->courier_user_id)) {
            return 'busy';
        }

        $profile = $membership->courier->courierProfile;

        return ($profile?->is_available && ! $profile->isStale()) ? 'available' : 'offline';
    }
}
