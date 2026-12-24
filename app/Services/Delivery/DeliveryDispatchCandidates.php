<?php

namespace App\Services\Delivery;

use App\Models\CourierProfile;
use App\Models\CourierRiskZone;
use App\Models\Delivery;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryFleet;
use App\Models\User;
use App\Services\Haversine;
use Illuminate\Support\Collection;

/**
 * Candidatos elegibles para ofrecer una entrega, ordenados por cercanía real
 * al punto de recogida — calco recortado de App\Services\RideDispatchCandidates,
 * SIN SmartDispatchScorer (acá el orden es solo Haversine ascendente,
 * simplificación explícita del plan).
 *
 * Tres bolsas (pedido explícito del usuario: "que no deje de buscar...
 * debería buscar también en cooperativa o público"):
 * - `forFleet()`: la flota propia del negocio — siempre la primera, al
 *   crear la entrega.
 * - `forCooperativePool()`: cualquier motorizado afiliado a una cooperativa
 *   de motorizados aprobada, del mismo país — el negocio la activa a mano
 *   cuando se agota su flota (ver DeliveryDispatchAdvancer::expandSearch()).
 * - `forPublicPool()`: cualquier motorizado aprobado de la plataforma,
 *   mismo país — el negocio la activa a mano, nunca automático (es
 *   deliberadamente una decisión suya, no todos quieren que cualquiera
 *   reciba sus pedidos).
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
        ?float $destinationLat = null,
        ?float $destinationLng = null,
    ): array {
        return self::order(
            self::fleetMembers($fleet, $businessOwner)
                ->filter(fn (User $courier) => self::isEligible($courier, $originLat, $originLng, $packageWeightKg, $destinationLat, $destinationLng)),
            $originLat, $originLng,
        );
    }

    /**
     * Acotado a LA cooperativa que el negocio eligió como proveedor —
     * calco exacto de App\Services\RideDispatchCandidates::forCooperative()
     * (pasajeros). Antes barría motorizados de TODAS las cooperativas
     * aprobadas de la plataforma, sin distinguir cuál: un negocio no puede
     * elegir con qué cooperativa trabajar, cualquiera le vale. Corregido —
     * ver App\Services\Delivery\DeliveryCooperativeDirectoryFinder.
     *
     * @return array<int, int>
     */
    public static function forCooperativePool(
        DeliveryCooperative $cooperative,
        User $businessOwner,
        float $originLat,
        float $originLng,
        ?float $packageWeightKg = null,
        ?float $destinationLat = null,
        ?float $destinationLng = null,
    ): array {
        $courierIds = $cooperative->activeMemberships()
            // Pedido explícito del usuario: "un motorizado puede pertenecer
            // a varias cooperativas... si pone las de una, le va a llegar
            // solo las de una" — mismo criterio que fleetMembers() de abajo
            // (requests_disabled), acá replicado para cooperativas.
            ->where('requests_disabled', false)
            ->with('courier.courierProfile')
            ->get()
            ->pluck('courier')
            ->filter()
            ->filter(fn (User $courier) => $businessOwner->isInSameCountryAs($courier))
            ->filter(fn (User $courier) => self::isEligible($courier, $originLat, $originLng, $packageWeightKg, $destinationLat, $destinationLng));

        return self::order($courierIds, $originLat, $originLng);
    }

    /**
     * @return array<int, int>
     */
    public static function forPublicPool(
        User $businessOwner,
        float $originLat,
        float $originLng,
        ?float $packageWeightKg = null,
        ?float $destinationLat = null,
        ?float $destinationLng = null,
    ): array {
        $courierIds = CourierProfile::query()
            ->where('verification_status', 'approved')
            ->whereNull('deactivated_at')
            ->with('user')
            ->get()
            ->pluck('user')
            ->filter()
            ->filter(fn (User $courier) => $businessOwner->isInSameCountryAs($courier))
            ->filter(fn (User $courier) => self::isEligible($courier, $originLat, $originLng, $packageWeightKg, $destinationLat, $destinationLng));

        return self::order($courierIds, $originLat, $originLng);
    }

    /**
     * Mismo motivo que RideDispatchCandidates::isStillEligible(): la cascada
     * (DeliveryDispatchAdvancer) toma el siguiente candidato de una lista
     * armada al principio — hay que revalidar que siga elegible antes de
     * ofrecerle, no asumir que sigue igual que cuando se armó la lista.
     * Válido para cualquiera de las tres bolsas: la elegibilidad individual
     * (conectado, con capacidad, en rango, libre) no depende de cuál bolsa
     * lo trajo.
     */
    public static function isStillEligible(
        int $courierUserId,
        float $originLat,
        float $originLng,
        ?float $packageWeightKg = null,
        ?float $destinationLat = null,
        ?float $destinationLng = null,
    ): bool {
        $courier = User::with('courierProfile')->find($courierUserId);

        return $courier && self::isEligible($courier, $originLat, $originLng, $packageWeightKg, $destinationLat, $destinationLng);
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
        $members = self::fleetMembers($fleet, $businessOwner);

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
    private static function fleetMembers(DeliveryFleet $fleet, User $businessOwner): Collection
    {
        return $fleet->activeMembers()
            ->where('requests_disabled', false)
            ->with('courier.courierProfile')
            ->get()
            ->map(fn ($member) => $member->courier)
            ->filter(fn (?User $courier) => $courier && $businessOwner->isInSameCountryAs($courier));
    }

    private static function isEligible(
        User $courier,
        float $originLat,
        float $originLng,
        ?float $packageWeightKg,
        ?float $destinationLat = null,
        ?float $destinationLng = null,
    ): bool {
        return self::isConnected($courier)
            && self::hasCapacity($courier, $packageWeightKg)
            && ! self::isBusy($courier->id)
            && $courier->courierProfile->isWithinRangeOf($originLat, $originLng)
            && ! self::isInCouriersOwnRiskZone($courier->id, $originLat, $originLng, $destinationLat, $destinationLng);
    }

    /**
     * Pedido explícito del usuario: que un motorizado pueda marcar sus
     * propias zonas de riesgo, como un filtro personal — nunca bloquea la
     * entrega ni cambia el precio para nadie más, el despacho simplemente
     * no se la ofrece a ÉL si el origen o el destino cae en SU zona.
     */
    private static function isInCouriersOwnRiskZone(
        int $courierUserId,
        float $originLat,
        float $originLng,
        ?float $destinationLat,
        ?float $destinationLng,
    ): bool {
        $points = [['lat' => $originLat, 'lng' => $originLng]];
        if ($destinationLat !== null && $destinationLng !== null) {
            $points[] = ['lat' => $destinationLat, 'lng' => $destinationLng];
        }

        return CourierRiskZone::excludesCourier($courierUserId, $points);
    }

    /**
     * @param  Collection<int, User>  $couriers
     * @return array<int, int>
     */
    private static function order(Collection $couriers, float $originLat, float $originLng): array
    {
        return $couriers
            ->sortBy(fn (User $courier) => Haversine::distanceKm(
                $originLat, $originLng,
                (float) $courier->courierProfile->current_lat, (float) $courier->courierProfile->current_lng,
            ))
            ->pluck('id')
            ->values()
            ->all();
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
