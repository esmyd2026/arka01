<?php

namespace App\Services\Trust;

use App\Models\Delivery;
use App\Models\DeliveryIncident;
use App\Models\User;

/**
 * Índice de confianza de un motorizado (vertical Delivery, Fase 6) — calco
 * conceptual de TrustIndexCalculator (siempre explicable por componentes,
 * nunca una puntuación opaca), pero con los componentes que sí aplican acá:
 * no hay reseñas de couriers ni círculo de confianza, así que esos dos
 * componentes se reemplazan por uno que sí existe en Delivery
 * (`incident_free`, basado en App\Models\DeliveryIncident).
 */
class CourierTrustIndexCalculator
{
    private const EXPERIENCE_CEILING = 20;

    private const INCIDENT_LOOKBACK_DAYS = 90;

    public function calculate(User $courier): array
    {
        $counts = Delivery::query()
            ->where('courier_user_id', $courier->id)
            ->whereIn('status', ['delivered', 'delivery_failed', 'cancelled'])
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) as delivered")
            ->first();

        $delivered = (int) ($counts?->delivered ?? 0);
        $total = (int) ($counts?->total ?? 0);

        $incidentCount = DeliveryIncident::query()
            ->whereHas('delivery', fn ($query) => $query->where('courier_user_id', $courier->id))
            ->where('created_at', '>=', now()->subDays(self::INCIDENT_LOOKBACK_DAYS))
            ->count();

        $reliabilityPoints = $total > 0 ? round(($delivered / $total) * 55) : 30;
        $experiencePoints = round(min($delivered / self::EXPERIENCE_CEILING, 1) * 25);
        // Sin incidencias en los últimos 90 días = puntos completos; cada
        // una resta, hasta agotar el componente — nunca negativo.
        $incidentFreePoints = max(0, 20 - ($incidentCount * 5));

        $score = max(0, min(100, $reliabilityPoints + $experiencePoints + $incidentFreePoints));

        return [
            'score' => $score,
            'level' => match (true) {
                $score >= 85 => 'Muy alta',
                $score >= 70 => 'Alta',
                $score >= 50 => 'En crecimiento',
                default => 'Nueva',
            },
            'delivered_count' => $delivered,
            'incident_count' => $incidentCount,
            'components' => [
                ['key' => 'reliability', 'label' => 'Entregas completadas', 'points' => $reliabilityPoints, 'maximum' => 55],
                ['key' => 'experience', 'label' => 'Experiencia', 'points' => $experiencePoints, 'maximum' => 25],
                ['key' => 'incident_free', 'label' => 'Sin incidencias recientes', 'points' => $incidentFreePoints, 'maximum' => 20],
            ],
        ];
    }
}
