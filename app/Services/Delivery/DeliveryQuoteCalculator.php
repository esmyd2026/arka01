<?php

namespace App\Services\Delivery;

use App\Models\Business;
use App\Models\Country;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryQuote;
use App\Services\GoogleRoutesService;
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
     * @return array{distance_km: float, base_price: float, night_surcharge: float, night_surcharge_percent: int, risk_surcharge: float, risk_surcharge_percent: int, risk_zone_name: ?string, total_price: float, is_night: bool, rate_per_km: float}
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
        $distanceKm = self::resolveDistanceKm($originLat, $originLng, $destinationLat, $destinationLng);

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

        // Radio de cobertura (pedido explícito del usuario: "si no estamos
        // cubriendo Quito porque solo tenemos sucursales en Guayaquil...
        // que salga sin cobertura") — a diferencia de max_distance_km (el
        // largo del TRAMO completo), esto mide qué tan lejos cae el PUNTO
        // DE RECOGIDA de la sucursal activa más cercana del negocio. Activo
        // desde el día uno (30km por defecto, ver la migración) — nunca se
        // inventa un radio para un negocio que todavía no registró ninguna
        // sucursal, ahí no hay contra qué medir.
        self::assertWithinCoverage($business, $originLat, $originLng, (float) $settings->coverage_radius_km);

        $cooperativePrice = $cooperative?->priceForDistance($distanceKm);
        // Tabla de tramos del propio negocio (o del país, si el negocio no
        // armó la suya — pedido explícito del usuario: "la tabla... los
        // rangos por kilómetro"). Solo se consulta si NO hay una
        // cooperativa con su propio precio para esta ruta — misma
        // prioridad que ya regía entre cooperativa y tarifa plana.
        $tieredPrice = $cooperativePrice === null ? $settings->priceForDistance($distanceKm) : null;
        $effectiveRatePerKm = (float) $settings->rate_per_km;

        if ($cooperativePrice !== null) {
            $basePrice = max($cooperativePrice, (float) $settings->minimum_fare);
            // No hay un "por km" único cuando el precio sale de una tabla de
            // tramos (es plano para todo el rango) — se deriva uno
            // equivalente solo para que `rate_per_km_snapshot` (auditoría)
            // siga teniendo un número que tenga sentido.
            $effectiveRatePerKm = $distanceKm > 0 ? round($cooperativePrice / $distanceKm, 4) : 0.0;
        } elseif ($tieredPrice !== null) {
            $basePrice = max($tieredPrice, (float) $settings->minimum_fare);
            $effectiveRatePerKm = $distanceKm > 0 ? round($tieredPrice / $distanceKm, 4) : 0.0;
        } else {
            // Pedido explícito del usuario: "si el tramo no existe toma el
            // cálculo por costo por km" — mismo cálculo de siempre, ya sea
            // porque el negocio nunca armó una tabla o porque esta
            // distancia en particular cayó en un hueco de la suya.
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

        // Nombre de la zona que explica el recargo (pedido de un integrador
        // externo: un "motivo en texto", no solo el monto) — entre las
        // zonas que matchearon (origen y/o destino), la que tiene el
        // porcentaje que de verdad se aplicó (el máximo, nunca se suman).
        // Si empatan, gana la primera — da igual cuál mientras el % sea el
        // mismo.
        $riskZone = collect($zoneMatch['zones'])->first(fn ($zone) => $zone->surcharge_percent === $zoneMatch['surcharge_percent']);

        return [
            'distance_km' => round($distanceKm, 2),
            'rate_per_km' => $effectiveRatePerKm,
            'base_price' => $basePrice,
            'night_surcharge' => $nightSurcharge,
            'night_surcharge_percent' => $isNight ? (int) $settings->night_surcharge_percent : 0,
            'is_night' => $isNight,
            'risk_surcharge' => $riskSurcharge,
            'risk_surcharge_percent' => (int) $zoneMatch['surcharge_percent'],
            'risk_zone_name' => $riskSurcharge > 0 ? $riskZone?->name : null,
            // Snapshot de TODAS las zonas que matchearon (no solo la que
            // ganó el recargo) — para dibujar el trazado completo en el
            // mapa de seguimiento, ver Delivery::priceBreakdown() y
            // PublicDeliveryTrackingController.
            'risk_zones_snapshot' => collect($zoneMatch['zones'])->map(fn ($zone) => [
                'id' => $zone->id,
                'name' => $zone->name,
                'risk_level' => $zone->risk_level,
                'surcharge_percent' => $zone->surcharge_percent,
                'polygon' => $zone->polygon,
            ])->values()->all(),
            // Filas listas para iterar (pedido explícito del usuario: "una
            // variable de recargo y abajo el concepto de ese recargo") —
            // mismo criterio/forma que Delivery::priceBreakdown(), acá
            // repetido porque esto corre ANTES de que exista la entrega.
            'surcharges' => array_values(array_filter([
                $isNight && $nightSurcharge > 0 ? [
                    'concept' => 'Recargo nocturno',
                    'percent' => (int) $settings->night_surcharge_percent,
                    'amount' => $nightSurcharge,
                ] : null,
                $riskSurcharge > 0 ? [
                    'concept' => $riskZone?->name ?? 'Zona de riesgo',
                    'percent' => (int) $zoneMatch['surcharge_percent'],
                    'amount' => $riskSurcharge,
                ] : null,
            ])),
            'total_price' => PriceCalculator::roundUpToDime($basePrice + $nightSurcharge + $riskSurcharge),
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

    /**
     * Pedido explícito del usuario (con evidencia real: un tramo de 1.4 km
     * en línea recta que en Google Maps son casi 5 km de recorrido real,
     * por un río/cerro de por medio): la línea recta (Haversine) subestima
     * brutalmente el costo en cualquier ciudad con barreras geográficas —
     * ahora se cotiza con la distancia de RUTA real, mismo
     * GoogleRoutesService que ya dibuja el trazado en el seguimiento en
     * vivo (antes solo se usaba para eso, nunca para el precio). Si la API
     * no está configurada o falla, nunca se bloquea la cotización: se cae a
     * Haversine con un colchón del 30% (aproximación conocida de cuánto más
     * larga es una ruta real que la línea recta en una ciudad típica) —
     * sigue siendo mejor que cobrar la línea recta sola.
     *
     * Colchón fijo de 200 m adicionales (pedido explícito del usuario, tras
     * sus propias pruebas: "subí 200m... y queda mejor") sobre el resultado
     * final, venga de la ruta real o del respaldo — compensa el tramo final
     * a la puerta que ni Google ni la línea recta miden exactamente igual
     * al recorrido real de la moto. Se suma UNA sola vez acá, nunca en cada
     * lugar que muestra `distance_km` — así el desglose, el precio y el
     * seguimiento siempre coinciden con el mismo número.
     */
    private static function resolveDistanceKm(float $originLat, float $originLng, float $destinationLat, float $destinationLng): float
    {
        $route = app(GoogleRoutesService::class)->route($originLat, $originLng, $destinationLat, $destinationLng);

        $distanceKm = ($route !== null && $route['distance_km'] !== null)
            ? $route['distance_km']
            : round(Haversine::distanceKm($originLat, $originLng, $destinationLat, $destinationLng) * 1.3, 3);

        return round($distanceKm + 0.2, 3);
    }

    /**
     * Pedido explícito del usuario: "que tenga un rango de cobertura y que
     * salga sin cobertura cuando un cliente pida una solicitud que
     * sobrepase esa cobertura... por default para cualquier local". Mide
     * contra TODAS las sucursales activas del negocio y se queda con la
     * más cercana — con una sola que esté dentro del radio ya alcanza
     * (puede tener sucursales en varias ciudades). Si el negocio no tiene
     * ninguna sucursal registrada todavía, no hay nada contra qué medir y
     * se deja pasar (mismo criterio que `max_distance_km === null`).
     */
    private static function assertWithinCoverage(Business $business, float $originLat, float $originLng, float $coverageRadiusKm): void
    {
        $branches = $business->branches()->where('is_active', true)->get(['lat', 'lng']);

        if ($branches->isEmpty()) {
            return;
        }

        $nearestKm = $branches
            ->map(fn ($branch) => Haversine::distanceKm($originLat, $originLng, (float) $branch->lat, (float) $branch->lng))
            ->min();

        if ($nearestKm > $coverageRadiusKm) {
            throw ValidationException::withMessages([
                'origin_lat' => sprintf(
                    'El punto de recogida está fuera de cobertura — la sucursal activa más cercana queda a %.2f km (el máximo configurado es %.2f km).',
                    $nearestKm, $coverageRadiusKm,
                ),
            ]);
        }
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
