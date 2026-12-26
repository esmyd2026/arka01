<?php

namespace App\Services\Delivery;

use App\Models\CourierHazardReport;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Consenso de zonas de riesgo colaborativas — pedido explícito del usuario:
 * "si ese punto o esa zona alrededor ha sido también declarada por otro, se
 * vaya colocando como una zona peligrosa... así como Waze". Un reporte nuevo
 * cerca de uno activo de la misma categoría se cuenta como confirmación en
 * vez de crear un duplicado; suficientes "ya no está" lo desactivan.
 */
class CourierHazardReportRegistrar
{
    /** Radio para considerar que dos reportes son "el mismo punto". */
    private const SAME_SPOT_RADIUS_KM = 0.3;

    public function report(User $reporter, float $lat, float $lng, string $category, string $severity): CourierHazardReport
    {
        $existing = CourierHazardReport::query()
            ->active()
            ->where('category', $category)
            ->get()
            ->first(fn (CourierHazardReport $report) => $report->distanceKmTo($lat, $lng) <= self::SAME_SPOT_RADIUS_KM);

        if ($existing) {
            return $this->confirm($existing, $reporter);
        }

        $report = CourierHazardReport::create([
            'reporter_user_id' => $reporter->id,
            'category' => $category,
            'severity' => $severity,
            'lat' => $lat,
            'lng' => $lng,
            'confirmations_count' => 1,
            'dismiss_count' => 0,
            'expires_at' => $this->expiresAt($severity),
            'is_active' => true,
        ]);

        $report->votes()->create(['courier_user_id' => $reporter->id, 'vote' => 'confirm']);

        return $report;
    }

    public function confirm(CourierHazardReport $report, User $courier): CourierHazardReport
    {
        $previousVote = $report->voteFrom($courier->id);

        $report->votes()->updateOrCreate(
            ['courier_user_id' => $courier->id],
            ['vote' => 'confirm'],
        );

        if ($previousVote !== 'confirm') {
            $report->increment('confirmations_count');
            if ($previousVote === 'dismiss') {
                $report->decrement('dismiss_count');
            }
        }

        $report->update(['expires_at' => $this->expiresAt($report->severity)]);

        return $report->fresh();
    }

    public function dismiss(CourierHazardReport $report, User $courier): CourierHazardReport
    {
        $previousVote = $report->voteFrom($courier->id);

        $report->votes()->updateOrCreate(
            ['courier_user_id' => $courier->id],
            ['vote' => 'dismiss'],
        );

        if ($previousVote !== 'dismiss') {
            $report->increment('dismiss_count');
            if ($previousVote === 'confirm') {
                $report->decrement('confirmations_count');
            }
        }

        $report->refresh();

        if ($report->dismiss_count - $report->confirmations_count >= CourierHazardReport::DISMISS_THRESHOLD) {
            $report->update(['is_active' => false]);
        }

        return $report->fresh();
    }

    private function expiresAt(string $severity): Carbon
    {
        return now()->addHours(CourierHazardReport::TTL_HOURS[$severity] ?? CourierHazardReport::TTL_HOURS['medium']);
    }
}
