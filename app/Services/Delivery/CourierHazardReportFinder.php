<?php

namespace App\Services\Delivery;

use App\Models\CourierHazardReport;
use Illuminate\Support\Collection;

/**
 * Reportes de riesgo colaborativos cerca de un punto. A diferencia de
 * Api\V1\CourierController::riskZonesFor() (App\Models\DeliveryZone, acotado
 * por país porque son polígonos administrativos a escala de ciudad), acá
 * basta con el radio real: los reportes expiran en pocas horas (ver
 * CourierHazardReport::TTL_HOURS) así que la tabla "activa" siempre es
 * chica, y el filtro por distancia ya descarta cualquier otro país.
 */
class CourierHazardReportFinder
{
    public function near(float $lat, float $lng, float $radiusKm = 8.0): Collection
    {
        return CourierHazardReport::query()
            ->active()
            ->with('votes')
            ->get()
            ->filter(fn (CourierHazardReport $report) => $report->distanceKmTo($lat, $lng) <= $radiusKm)
            ->values();
    }
}
