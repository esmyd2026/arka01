<?php

namespace App\Services\Delivery;

use App\Models\Country;
use App\Models\DeliveryZone;

/**
 * Resuelve si un punto cae dentro de alguna zona de riesgo (vertical
 * Delivery, Fase 8) — bloqueo duro si CUALQUIER zona que matchea bloquea
 * entregas, y recargo MÁXIMO entre las zonas que matchean (nunca se suman,
 * pedido explícito del plan).
 */
class DeliveryZoneResolver
{
    /**
     * @return array{blocked: bool, surcharge_percent: int, zones: array<int, DeliveryZone>}
     */
    public static function resolve(Country $country, float $lat, float $lng): array
    {
        $matching = DeliveryZone::query()
            ->where('country_id', $country->id)
            ->where('is_active', true)
            ->get()
            ->filter(fn (DeliveryZone $zone) => $zone->containsPoint($lat, $lng))
            ->values();

        return [
            'blocked' => $matching->contains('blocks_delivery', true),
            'surcharge_percent' => (int) $matching->max('surcharge_percent'),
            'zones' => $matching->all(),
        ];
    }

    /**
     * Resuelve origen Y destino juntos — una entrega que pasa por CUALQUIERA
     * de los dos puntos en una zona bloqueada no se puede crear; el recargo
     * es el máximo entre los dos puntos (de nuevo, nunca se suman).
     */
    public static function resolveForRoute(Country $country, float $originLat, float $originLng, float $destinationLat, float $destinationLng): array
    {
        $origin = self::resolve($country, $originLat, $originLng);
        $destination = self::resolve($country, $destinationLat, $destinationLng);

        return [
            'blocked' => $origin['blocked'] || $destination['blocked'],
            'surcharge_percent' => max($origin['surcharge_percent'], $destination['surcharge_percent']),
            'zones' => [...$origin['zones'], ...$destination['zones']],
        ];
    }
}
