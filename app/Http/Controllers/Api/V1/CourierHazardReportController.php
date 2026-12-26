<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\CourierHazardReportResource;
use App\Models\CourierHazardReport;
use App\Services\Delivery\CourierHazardReportRegistrar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Zonas de riesgo colaborativas (vertical Delivery) — pedido explícito del
 * usuario: cualquier motorizado conectado reporta un punto con categoría y
 * severidad, y puede confirmar o descartar los de otros, sin restricción de
 * dueño (ver App\Services\Delivery\CourierHazardReportRegistrar para el
 * consenso). Los reportes "cerca" viajan en Api\V1\CourierController::status()
 * y ::updateLocation(), no acá — reusan el polling que ya existe.
 */
class CourierHazardReportController extends Controller
{
    public function __construct(private readonly CourierHazardReportRegistrar $registrar) {}

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'category' => ['required', 'string', 'in:'.implode(',', CourierHazardReport::CATEGORIES)],
            'severity' => ['required', 'string', 'in:'.implode(',', CourierHazardReport::SEVERITIES)],
        ]);

        $report = $this->registrar->report(
            $request->user(),
            (float) $validated['lat'],
            (float) $validated['lng'],
            $validated['category'],
            $validated['severity'],
        );

        return response()->json(['report' => new CourierHazardReportResource($report->load('votes'))], 201);
    }

    public function confirm(Request $request, CourierHazardReport $hazardReport): JsonResponse
    {
        $report = $this->registrar->confirm($hazardReport, $request->user());

        return response()->json(['report' => new CourierHazardReportResource($report->load('votes'))]);
    }

    public function dismiss(Request $request, CourierHazardReport $hazardReport): JsonResponse
    {
        $report = $this->registrar->dismiss($hazardReport, $request->user());

        return response()->json(['report' => new CourierHazardReportResource($report->load('votes'))]);
    }
}
