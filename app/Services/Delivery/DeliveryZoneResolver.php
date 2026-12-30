<?php

namespace App\Services\Delivery;

use App\Models\Business;
use App\Models\Country;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryZone;
use Illuminate\Support\Collection;

/**
 * Resuelve si un punto cae dentro de alguna zona de riesgo (vertical
 * Delivery, Fase 8) — bloqueo duro si CUALQUIER zona que matchea bloquea
 * entregas, y recargo MÁXIMO entre las zonas que matchean (nunca se suman,
 * pedido explícito del plan).
 *
 * Pedido explícito del usuario: "así mismo como el admin hace las zonas de
 * riesgo, también las empresas... y las cooperativas... creen sus propias
 * zonas de riesgo... la que prevalece primero es la de la empresa... la
 * del admin es por default si ninguna de ellas tiene". Cascada (la
 * primera lista NO VACÍA gana, nunca se combinan entre sí): negocio >
 * cooperativa > admin (global, por país). Mismo criterio de "primero no
 * vacío gana" que DeliveryCooperative::priceForDistance()/DeliveryPricingResolver.
 */
class DeliveryZoneResolver
{
    /**
     * Pública a propósito (pedido explícito del usuario: "aparece dos
     * zonas de riesgo del mismo lugar... duplicado porque uno es del admin
     * y el otro es del negocio") — Api\V1\CourierController::riskZonesFor()
     * la usa para pintarle al motorizado SOLO las zonas que de verdad le
     * aplican a cada negocio/cooperativa suyo (la misma cascada que ya usa
     * el cotizador), en vez de la unión cruda de todas las zonas del país.
     *
     * @return Collection<int, DeliveryZone>
     */
    public static function ownZones(Country $country, ?Business $business, ?DeliveryCooperative $cooperative): Collection
    {
        if ($business) {
            $own = DeliveryZone::query()->where('business_id', $business->id)->where('is_active', true)->get();
            if ($own->isNotEmpty()) {
                return $own;
            }
        }

        if ($cooperative) {
            $own = DeliveryZone::query()->where('delivery_cooperative_id', $cooperative->id)->where('is_active', true)->get();
            if ($own->isNotEmpty()) {
                return $own;
            }
        }

        return DeliveryZone::query()
            ->whereNull('business_id')
            ->whereNull('delivery_cooperative_id')
            ->where('country_id', $country->id)
            ->where('is_active', true)
            ->get();
    }

    /**
     * @return array{blocked: bool, surcharge_percent: int, zones: array<int, DeliveryZone>}
     */
    private static function matchPoint(Collection $zones, float $lat, float $lng): array
    {
        $matching = $zones->filter(fn (DeliveryZone $zone) => $zone->containsPoint($lat, $lng))->values();

        return [
            'blocked' => $matching->contains('blocks_delivery', true),
            'surcharge_percent' => (int) $matching->max('surcharge_percent'),
            'zones' => $matching->all(),
        ];
    }

    /**
     * @return array{blocked: bool, surcharge_percent: int, zones: array<int, DeliveryZone>}
     */
    public static function resolve(Country $country, float $lat, float $lng, ?Business $business = null, ?DeliveryCooperative $cooperative = null): array
    {
        return self::matchPoint(self::ownZones($country, $business, $cooperative), $lat, $lng);
    }

    /**
     * Resuelve origen Y destino juntos — una entrega que pasa por CUALQUIERA
     * de los dos puntos en una zona bloqueada no se puede crear; el recargo
     * es el máximo entre los dos puntos (de nuevo, nunca se suman).
     *
     * $business/$cooperative: a cuál le toca resolverle la zona a esta
     * entrega — ver DeliveryQuoteCalculator::calculate(). Siempre se
     * calcula UNA sola vez cuál lista de zonas aplica (cascada de arriba) y
     * se evalúan ambos puntos contra esa misma lista — nunca mezclada
     * (ej. origen con la del negocio y destino con la del país).
     */
    public static function resolveForRoute(
        Country $country,
        float $originLat, float $originLng,
        float $destinationLat, float $destinationLng,
        ?Business $business = null,
        ?DeliveryCooperative $cooperative = null,
    ): array {
        $zones = self::ownZones($country, $business, $cooperative);

        $origin = self::matchPoint($zones, $originLat, $originLng);
        $destination = self::matchPoint($zones, $destinationLat, $destinationLng);

        return [
            'blocked' => $origin['blocked'] || $destination['blocked'],
            'surcharge_percent' => max($origin['surcharge_percent'], $destination['surcharge_percent']),
            'zones' => [...$origin['zones'], ...$destination['zones']],
        ];
    }
}
