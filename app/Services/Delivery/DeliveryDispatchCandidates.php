<?php

namespace App\Services\Delivery;

use App\Models\Delivery;
use App\Models\DeliveryFleet;
use App\Models\User;
use App\Services\Haversine;
use Illuminate\Support\Collection;

/**
 * Candidatos elegibles para ofrecer una entrega, ordenados por cercanía real
 * al punto de recogida — calco recortado de App\Services\RideDispatchCandidates,
 * SIN SmartDispatchScorer (acá el orden es solo Haversine ascendente,
 * simplificación explícita del plan) y SIN bolsa de cooperativa todavía
 * (DeliveryCooperative existe desde la Fase 4, pero ninguna entrega la usa
 * como pool aún — se deja para una fase futura en vez de construir un
 * forCooperative() que hoy nadie llamaría).
 *
 * Reusa User::isInSameCountryAs() tal cual para el mismo bloqueo de país que
 * ya existe del lado de pasajeros.
 */
class DeliveryDispatchCandidates
{
    /**
     * @return array<int, int> ids de motorizado, el más cerca primero
     */
    public static function forFleet(
        DeliveryFleet $fleet,
        User $businessOwner,
        float $originLat,
        float $originLng,
        ?float $packageWeightKg = null,
    ): array {
        return self::eligibleMembers($fleet, $businessOwner, $originLat, $originLng, $packageWeightKg)
            ->sortBy(fn (User $courier) => Haversine::distanceKm(
                $originLat, $originLng,
                (float) $courier->courierProfile->current_lat, (float) $courier->courierProfile->current_lng,
            ))
            ->pluck('id')
            ->values()
            ->all();
    }

    /**
     * Mismo motivo que RideDispatchCandidates::isStillEligible(): la cascada
     * (DeliveryDispatchAdvancer) toma el siguiente candidato de una lista
     * armada al principio — hay que revalidar que siga elegible antes de
     * ofrecerle, no asumir que sigue igual que cuando se armó la lista.
     */
    public static function isStillEligible(
        int $courierUserId,
        DeliveryFleet $fleet,
        User $businessOwner,
        float $originLat,
        float $originLng,
        ?float $packageWeightKg = null,
    ): bool {
        return self::eligibleMembers($fleet, $businessOwner, $originLat, $originLng, $packageWeightKg)
            ->contains('id', $courierUserId);
    }

    private const REASON_NO_MEMBERS = 'no_members';

    private const REASON_NONE_CONNECTED = 'none_connected';

    private const REASON_NO_CAPACITY = 'no_capacity';

    private const REASON_OUT_OF_RANGE = 'out_of_range';

    private const REASON_ALL_BUSY = 'all_busy';

    private const REASON_OTHER = 'other';

    public static function explainEmptyPool(
        DeliveryFleet $fleet,
        User $businessOwner,
        float $originLat,
        float $originLng,
        ?float $packageWeightKg = null,
    ): string {
        return match (self::poolEmptyReason($fleet, $businessOwner, $originLat, $originLng, $packageWeightKg)) {
            self::REASON_NO_MEMBERS => 'Todavía no tiene motorizados en su flota.',
            self::REASON_NONE_CONNECTED => 'Ninguno de sus motorizados está conectado ahora mismo.',
            self::REASON_NO_CAPACITY => 'Ninguno de sus motorizados conectados tiene capacidad para ese peso.',
            self::REASON_OUT_OF_RANGE => 'Sus motorizados disponibles no reciben entregas tan lejos de su zona.',
            self::REASON_ALL_BUSY => 'Todos sus motorizados disponibles están en otra entrega ahora mismo.',
            default => 'No hay motorizados disponibles ahora mismo con esas características.',
        };
    }

    private static function poolEmptyReason(
        DeliveryFleet $fleet,
        User $businessOwner,
        float $originLat,
        float $originLng,
        ?float $packageWeightKg,
    ): string {
        $members = self::activeMembers($fleet, $businessOwner);

        if ($members->isEmpty()) {
            return self::REASON_NO_MEMBERS;
        }

        $connected = $members->filter(fn (User $courier) => self::isConnected($courier));
        if ($connected->isEmpty()) {
            return self::REASON_NONE_CONNECTED;
        }

        $withCapacity = $connected->filter(fn (User $courier) => self::hasCapacity($courier, $packageWeightKg));
        if ($withCapacity->isEmpty()) {
            return self::REASON_NO_CAPACITY;
        }

        $inRange = $withCapacity->filter(fn (User $courier) => $courier->courierProfile->isWithinRangeOf($originLat, $originLng));
        if ($inRange->isEmpty()) {
            return self::REASON_OUT_OF_RANGE;
        }

        if ($inRange->every(fn (User $courier) => self::isBusy($courier->id))) {
            return self::REASON_ALL_BUSY;
        }

        return self::REASON_OTHER;
    }

    /** @return Collection<int, User> */
    private static function activeMembers(DeliveryFleet $fleet, User $businessOwner): Collection
    {
        return $fleet->activeMembers()
            ->where('requests_disabled', false)
            ->with('courier.courierProfile')
            ->get()
            ->map(fn ($member) => $member->courier)
            ->filter(fn (?User $courier) => $courier && $businessOwner->isInSameCountryAs($courier));
    }

    /** @return Collection<int, User> */
    private static function eligibleMembers(
        DeliveryFleet $fleet,
        User $businessOwner,
        float $originLat,
        float $originLng,
        ?float $packageWeightKg,
    ): Collection {
        return self::activeMembers($fleet, $businessOwner)
            ->filter(fn (User $courier) => self::isConnected($courier)
                && self::hasCapacity($courier, $packageWeightKg)
                && ! self::isBusy($courier->id)
                && $courier->courierProfile->isWithinRangeOf($originLat, $originLng));
    }

    private static function isConnected(User $courier): bool
    {
        $profile = $courier->courierProfile;

        return $profile
            && $profile->verification_status === 'approved'
            && $profile->is_available
            && ! $profile->isSuspended()
            && ! $profile->isDeactivated()
            && $profile->isReachable();
    }

    private static function hasCapacity(User $courier, ?float $packageWeightKg): bool
    {
        $capacity = $courier->courierProfile->cargo_capacity_kg;

        return $packageWeightKg === null || $capacity === null || (float) $capacity >= $packageWeightKg;
    }

    private static function isBusy(int $courierUserId): bool
    {
        return Delivery::query()
            ->where('courier_user_id', $courierUserId)
            ->whereNotIn('status', ['delivered', 'cancelled', 'delivery_failed'])
            ->exists();
    }
}
