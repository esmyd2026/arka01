<?php

namespace App\Services\Delivery;

use App\Models\Business;
use App\Models\Country;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryQuote;
use App\Services\Haversine;
use App\Services\PriceCalculator;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Cotizador de una entrega (vertical Delivery, Fase 7/8) — calco recortado
 * de App\Services\PriceCalculator::suggestedPrice(): base + tarifa mínima +
 * recargo nocturno + recargo por zona de riesgo. Sin recargo de hora pico
 * (simplificación explícita del plan — no se pidió para Delivery).
 */
class DeliveryQuoteCalculator
{
    /**
     * @param  DeliveryCooperative|null  $cooperative  Pedido explícito del usuario: "las cooperativas [puedan]
     *                                                   construir su tabla de costos... parametrizados". Si se pasa Y
     *                                                   tiene tarifa propia configurada (tabla de tramos o tarifa
     *                                                   plana por km, ver DeliveryCooperative::priceForDistance()),
     *                                                   reemplaza SOLO el cálculo de distancia × tarifa — el resto
     *                                                   (tarifa mínima, recargo nocturno, recargo de zona) sigue
     *                                                   viniendo de la tarifa del negocio/país de siempre. Si la
     *                                                   cooperativa no tiene tarifa propia, no cambia nada.
     * @return array{distance_km: float, base_price: float, night_surcharge: float, risk_surcharge: float, total_price: float, is_night: bool, rate_per_km: float}
     */
    public static function calculate(
        Business $business,
        float $originLat,
        float $originLng,
        float $destinationLat,
        float $destinationLng,
        ?Carbon $at = null,
        ?DeliveryCooperative $cooperative = null,
    ): array {
        $at ??= now();
        $business->loadMissing('user');
        $settings = DeliveryPricingResolver::forBusiness($business);
        $distanceKm = Haversine::distanceKm($originLat, $originLng, $destinationLat, $destinationLng);

        // Pedido de un integrador externo (dpikeos): la cotización debe
        // poder responder "está fuera de alcance" con un mensaje claro, no
        // calcular un precio para cualquier distancia. Nulo = sin límite
        // (default — nadie lo pierde hasta que un admin lo configure).
        if ($settings->max_distance_km !== null && $distanceKm > (float) $settings->max_distance_km) {
            throw ValidationException::withMessages([
                'distance_km' => sprintf(
                    'Esta entrega está fuera de alcance — la distancia (%.2f km) supera el máximo configurado (%.2f km).',
                    $distanceKm, (float) $settings->max_distance_km,
                ),
            ]);
        }

        $cooperativePrice = $cooperative?->priceForDistance($distanceKm);
        $effectiveRatePerKm = (float) $settings->rate_per_km;

        if ($cooperativePrice !== null) {
            $basePrice = max($cooperativePrice, (float) $settings->minimum_fare);
            // No hay un "por km" único cuando el precio sale de una tabla de
            // tramos (es plano para todo el rango) — se deriva uno
            // equivalente solo para que `rate_per_km_snapshot` (auditoría)
            // siga teniendo un número que tenga sentido.
            $effectiveRatePerKm = $distanceKm > 0 ? round($cooperativePrice / $distanceKm, 4) : 0.0;
        } else {
            $basePrice = max(
                round($distanceKm * (float) $settings->rate_per_km, 2) + (float) $settings->base_fee,
                (float) $settings->minimum_fare,
            );
        }

        $isNight = self::isNightTime($at, (int) $settings->night_starts_at, (int) $settings->night_ends_at);
        $nightSurcharge = $isNight ? round($basePrice * ($settings->night_surcharge_percent / 100), 2) : 0.0;

        // Zona de riesgo (Fase 8): bloqueo duro si origen O destino caen en
        // una zona que bloquea entregas; si no, recargo MÁXIMO entre las
        // zonas que matchean (nunca se suman) — ver DeliveryZoneResolver.
        // Cascada (pedido explícito del usuario): si el negocio armó sus
        // propias zonas, se usan ESAS (ignorando las de la cooperativa y
        // las del admin); si no, las de la cooperativa de destino (si se
        // conoce ya — ver dispatch_pool=cooperative); si tampoco, las
        // globales del país, de siempre.
        $country = $business->user->country() ?? Country::default();
        $zoneMatch = DeliveryZoneResolver::resolveForRoute(
            $country, $originLat, $originLng, $destinationLat, $destinationLng,
            business: $business, cooperative: $cooperative,
        );

        if ($zoneMatch['blocked']) {
            throw ValidationException::withMessages([
                'destination_lat' => 'El origen o el destino cae dentro de una zona donde no se hacen entregas por ahora.',
            ]);
        }

        $riskSurcharge = round($basePrice * ($zoneMatch['surcharge_percent'] / 100), 2);

        return [
            'distance_km' => round($distanceKm, 2),
            'rate_per_km' => $effectiveRatePerKm,
            'base_price' => $basePrice,
            'night_surcharge' => $nightSurcharge,
            'risk_surcharge' => $riskSurcharge,
            'total_price' => PriceCalculator::roundUpToDime($basePrice + $nightSurcharge + $riskSurcharge),
            'is_night' => $isNight,
        ];
    }

    public static function quote(
        Business $business,
        float $originLat,
        float $originLng,
        ?string $originAddress,
        float $destinationLat,
        float $destinationLng,
        ?string $destinationAddress,
        ?int $businessBranchId = null,
        ?DeliveryCooperative $cooperative = null,
    ): DeliveryQuote {
        $breakdown = self::calculate($business, $originLat, $originLng, $destinationLat, $destinationLng, cooperative: $cooperative);

        return DeliveryQuote::query()->create([
            'business_id' => $business->id,
            'business_branch_id' => $businessBranchId,
            'origin_lat' => $originLat,
            'origin_lng' => $originLng,
            'origin_address' => $originAddress,
            'destination_lat' => $destinationLat,
            'destination_lng' => $destinationLng,
            'destination_address' => $destinationAddress,
            'distance_km' => $breakdown['distance_km'],
            'base_price' => $breakdown['base_price'],
            'night_surcharge' => $breakdown['night_surcharge'],
            'risk_surcharge' => $breakdown['risk_surcharge'],
            'total_price' => $breakdown['total_price'],
            'breakdown' => $breakdown,
            'expires_at' => now()->addMinutes(30),
        ]);
    }

    /** Mismo criterio que PriceCalculator::isWithinHourRange() (cruce de medianoche). */
    private static function isNightTime(Carbon $at, int $start, int $end): bool
    {
        $hour = (int) $at->format('G');

        if ($start > $end) {
            return $hour >= $start || $hour < $end;
        }

        return $hour >= $start && $hour < $end;
    }
}
