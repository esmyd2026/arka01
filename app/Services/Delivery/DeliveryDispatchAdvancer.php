<?php

namespace App\Services\Delivery;

use App\Jobs\ExpireDeliveryOffer;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Despacho secuencial de una entrega (vertical Delivery, Fase 6) — calco
 * recortado de App\Services\RideDispatchAdvancer, sin cooperativa todavía
 * (ver DeliveryDispatchCandidates) y sin notificación push/WhatsApp
 * (simplificación explícita del plan — se puede sumar después sin romper
 * nada). Mientras el motorizado actual (`courier_user_id`) tiene su turno,
 * el estado sigue en 'searching_courier' — recién pasa a 'courier_assigned'
 * cuando ACEPTA (ver CourierDeliveryController::claim()).
 */
class DeliveryDispatchAdvancer
{
    private const OFFER_SECONDS = 30;

    /**
     * Arma la primera oferta al crear la entrega. Si no hay ningún
     * candidato elegible todavía, queda abierta para que cualquier
     * motorizado activo de la flota la reclame a mano (mismo
     * comportamiento que la Fase 5, ahora como respaldo).
     */
    public static function startDispatch(Delivery $delivery): void
    {
        $delivery->loadMissing('deliveryFleet.business.user');
        $fleet = $delivery->deliveryFleet;

        if (! $fleet) {
            return;
        }

        $candidates = DeliveryDispatchCandidates::forFleet(
            $fleet, $fleet->business->user,
            (float) $delivery->origin_lat, (float) $delivery->origin_lng,
            $delivery->package_weight_kg !== null ? (float) $delivery->package_weight_kg : null,
        );

        if (empty($candidates)) {
            return;
        }

        $firstCourierId = array_shift($candidates);
        self::offerTo($delivery, $firstCourierId, $candidates);
    }

    /**
     * @param  int|null  $expectedCurrentCourierId  si se pasa, no hace nada si
     *                                               la entrega ya avanzó desde que se encoló este chequeo
     *                                               (protege contra una carrera entre el Job y una respuesta real).
     * @param  string  $reason  "timeout" (ExpireDeliveryOffer) o "rejected" (CourierDeliveryController::rejectOffer()).
     */
    public static function advanceOrExpire(int $deliveryId, ?int $expectedCurrentCourierId = null, string $reason = 'timeout'): void
    {
        DB::transaction(function () use ($deliveryId, $expectedCurrentCourierId, $reason) {
            $delivery = Delivery::query()->lockForUpdate()->with('deliveryFleet.business.user')->find($deliveryId);

            if (! $delivery || $delivery->status !== 'searching_courier' || $delivery->courier_user_id === null) {
                return;
            }

            if ($expectedCurrentCourierId !== null && $delivery->courier_user_id !== $expectedCurrentCourierId) {
                return;
            }

            $previousCourierId = $delivery->courier_user_id;
            $fleet = $delivery->deliveryFleet;
            $remaining = $delivery->offer_candidate_ids ?? [];

            $nextCourierId = null;

            while (! empty($remaining)) {
                $candidateId = array_shift($remaining);

                if ($fleet && DeliveryDispatchCandidates::isStillEligible(
                    $candidateId, $fleet, $fleet->business->user,
                    (float) $delivery->origin_lat, (float) $delivery->origin_lng,
                    $delivery->package_weight_kg !== null ? (float) $delivery->package_weight_kg : null,
                )) {
                    $nextCourierId = $candidateId;
                    break;
                }

                Log::info('Se saltó un candidato de entrega que ya no está elegible.', [
                    'delivery_id' => $delivery->id,
                    'courier_user_id' => $candidateId,
                ]);
            }

            $delivery->events()->create([
                'event' => 'offer_'.($nextCourierId !== null ? 'advanced' : 'exhausted'),
                'caused_by_user_id' => $previousCourierId,
                'meta' => ['reason' => $reason, 'previous_courier_user_id' => $previousCourierId],
            ]);

            if ($nextCourierId === null) {
                // Nadie más elegible: queda abierta para reclamo manual,
                // mismo criterio que la Fase 5.
                $delivery->update(['courier_user_id' => null, 'offer_candidate_ids' => null, 'current_offer_expires_at' => null]);

                return;
            }

            self::offerTo($delivery, $nextCourierId, $remaining);
        });
    }

    private static function offerTo(Delivery $delivery, int $courierId, array $remainingCandidates): void
    {
        $expiresAt = now()->addSeconds(self::OFFER_SECONDS);

        $delivery->update([
            'courier_user_id' => $courierId,
            'offer_candidate_ids' => $remainingCandidates ?: null,
            'current_offer_expires_at' => $expiresAt,
        ]);

        $delivery->events()->create([
            'event' => 'offered',
            'caused_by_user_id' => null,
            'meta' => ['courier_user_id' => $courierId],
        ]);

        ExpireDeliveryOffer::dispatch($delivery->id, $courierId)->delay($expiresAt);
    }
}
