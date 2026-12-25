<?php

namespace App\Services\Delivery;

use App\Models\Delivery;
use App\Models\User;
use App\Services\Haversine;
use Illuminate\Support\Collection;

/**
 * Pedido explícito del usuario: "un motorizado se puede llevar varios
 * pedidos... va a construir como una ruta de envío... que el motorizado
 * también tenga presente cuál fue el primer pedido que se le asignó y que
 * también se le pueda indicar cuál es el pedido que le queda más cerca".
 *
 * Deliberadamente un servicio aparte, de solo lectura, que NO toca el
 * despacho (DeliveryDispatchAdvancer/DeliveryDispatchCandidates) ni agrega
 * columnas a `deliveries` — pedido explícito del usuario: "hacerlo como un
 * microservicio... para que no se force tanto el código y que no se rompa
 * nada". Nada impedía hoy que un motorizado tuviera varias entregas
 * activas a la vez (el despacho AUTOMÁTICO ya evita ofrecerle más mientras
 * está ocupado — ver DeliveryDispatchCandidates::isBusy() — pero una
 * asignación MANUAL nunca estuvo bloqueada); lo que faltaba era que la
 * plataforma se lo mostrara ordenado, no que lo permitiera.
 *
 * "Más cerca" es la próxima PARADA de cada entrega (el local si todavía no
 * la recogió, el destino si ya la lleva encima) — nunca el origen fijo,
 * porque el motorizado se va moviendo. Sin optimizador de ruta real (TSP):
 * con 2-4 paradas alcanza con "la más cercana primero", el mismo criterio
 * ya usado en DeliveryDispatchCandidates::order().
 */
class CourierActiveRunResolver
{
    /** Entregas ya aceptadas, ninguna todavía terminada ni una oferta sin responder. */
    private const ACTIVE_STATUSES = ['courier_assigned', 'to_pickup', 'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination'];

    /**
     * @return Collection<int, array{delivery_id: int, assignment_order: int, next_stop: string, distance_km: ?float}>
     *         indexado por delivery_id, ordenado por `distance_km` ascendente (null al final).
     */
    public static function forCourier(User $courier): Collection
    {
        $profile = $courier->courierProfile;
        $hasPosition = $profile?->current_lat !== null && $profile?->current_lng !== null;

        return Delivery::query()
            ->where('courier_user_id', $courier->id)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->orderBy('assigned_at')
            ->get()
            ->values()
            ->map(function (Delivery $delivery, int $index) use ($hasPosition, $profile) {
                $pendingPickup = ! in_array($delivery->status, ['picked_up', 'in_transit', 'arrived_destination'], true);
                $stopLat = $pendingPickup ? $delivery->origin_lat : $delivery->destination_lat;
                $stopLng = $pendingPickup ? $delivery->origin_lng : $delivery->destination_lng;

                return [
                    'delivery_id' => $delivery->id,
                    // "Cuál fue el primer pedido que se le asignó" — 1-based,
                    // por orden real de asignación (assigned_at), no por id.
                    'assignment_order' => $index + 1,
                    'next_stop' => $pendingPickup ? 'pickup' : 'dropoff',
                    'distance_km' => $hasPosition ? round(Haversine::distanceKm(
                        (float) $profile->current_lat, (float) $profile->current_lng,
                        (float) $stopLat, (float) $stopLng,
                    ), 2) : null,
                ];
            })
            ->sortBy('distance_km')
            ->values()
            // "Cuál le queda más cerca" — posición 1 = la próxima parada
            // sugerida. Explícito (no implícito en el orden del array): un
            // consumidor JSON no debería depender del orden de llaves.
            ->map(function (array $entry, int $rank) {
                $entry['route_rank'] = $rank + 1;

                return $entry;
            })
            ->keyBy('delivery_id');
    }

    /**
     * Le pega `assignment_order`/`route_rank`/`next_stop_distance_km` a
     * cada modelo de la colección (atributos dinámicos, calco del mismo
     * patrón ya usado para `can_request_return` en DeliveryController::show())
     * — para que DeliveryResource y los Vue de negocio/motorizado los vean
     * sin tener que repetir esta consulta en cada controlador.
     *
     * @param  Collection<int, Delivery>  $deliveries
     * @return Collection<int, Delivery>
     */
    public static function annotate(Collection $deliveries, User $courier): Collection
    {
        $run = self::forCourier($courier);

        return $deliveries->each(function (Delivery $delivery) use ($run) {
            $entry = $run->get($delivery->id);
            $delivery->assignment_order = $entry['assignment_order'] ?? null;
            $delivery->route_rank = $entry['route_rank'] ?? null;
            $delivery->next_stop_distance_km = $entry['distance_km'] ?? null;
            $delivery->next_stop = $entry['next_stop'] ?? null;
        });
    }
}
