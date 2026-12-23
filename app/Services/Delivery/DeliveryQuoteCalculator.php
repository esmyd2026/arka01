<?php

namespace App\Services\Delivery;

use App\Models\Business;
use App\Models\Country;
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
     * @return array{distance_km: float, base_price: float, night_surcharge: float, risk_surcharge: float, total_price: float, is_night: bool, rate_per_km: float}
     */
    public static function calculate(
        Business $business,
        float $originLat,
        float $originLng,
        float $destinationLat,
        float $destinationLng,
        ?Carbon $at = null,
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

        $basePrice = max(
            round($distanceKm * (float) $settings->rate_per_km, 2) + (float) $settings->base_fee,
            (float) $settings->minimum_fare,
        );

        $isNight = self::isNightTime($at, (int) $settings->night_starts_at, (int) $settings->night_ends_at);
        $nightSurcharge = $isNight ? round($basePrice * ($settings->night_surcharge_percent / 100), 2) : 0.0;

        // Zona de riesgo (Fase 8): bloqueo duro si origen O destino caen en
        // una zona que bloquea entregas; si no, recargo MÁXIMO entre las
        // zonas que matchean (nunca se suman) — ver DeliveryZoneResolver.
        $country = $business->user->country() ?? Country::default();
        $zoneMatch = DeliveryZoneResolver::resolveForRoute($country, $originLat, $originLng, $destinationLat, $destinationLng);

        if ($zoneMatch['blocked']) {
            throw ValidationException::withMessages([
                'destination_lat' => 'El origen o el destino cae dentro de una zona donde no se hacen entregas por ahora.',
            ]);
        }

        $riskSurcharge = round($basePrice * ($zoneMatch['surcharge_percent'] / 100), 2);

        return [
            'distance_km' => round($distanceKm, 2),
            'rate_per_km' => (float) $settings->rate_per_km,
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
    ): DeliveryQuote {
        $breakdown = self::calculate($business, $originLat, $originLng, $destinationLat, $destinationLng);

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
