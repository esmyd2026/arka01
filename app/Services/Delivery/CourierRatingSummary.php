<?php

namespace App\Services\Delivery;

use App\Models\DeliveryRating;
use Illuminate\Support\Collection;

/**
 * Calificación promedio de un motorizado (pedido explícito del usuario:
 * "colocando la foto del conductor y los indicadores también como hacemos
 * en Arka de los conductores... quiero igual con los motorizados") — mismo
 * dato que ya muestra la tarjeta de un conductor en la flota (★ promedio +
 * cantidad de reseñas), pero para couriers viene de DeliveryRating (no hay
 * Review para delivery) unida a `deliveries.courier_user_id`.
 */
class CourierRatingSummary
{
    /** @return array{average: float, count: int} */
    public function forOne(int $courierUserId): array
    {
        return $this->forMany([$courierUserId])->get($courierUserId) ?? ['average' => 0.0, 'count' => 0];
    }

    /**
     * @param  array<int, int>  $courierUserIds
     * @return Collection<int, array{average: float, count: int}> keyed por courier_user_id
     */
    public function forMany(array $courierUserIds): Collection
    {
        if ($courierUserIds === []) {
            return collect();
        }

        return DeliveryRating::query()
            ->join('deliveries', 'deliveries.id', '=', 'delivery_ratings.delivery_id')
            ->whereIn('deliveries.courier_user_id', $courierUserIds)
            ->selectRaw('deliveries.courier_user_id as courier_user_id, AVG(delivery_ratings.rating) as avg_rating, COUNT(*) as review_count')
            ->groupBy('deliveries.courier_user_id')
            ->get()
            ->keyBy('courier_user_id')
            ->map(fn ($row) => ['average' => round((float) $row->avg_rating, 1), 'count' => (int) $row->review_count]);
    }
}
