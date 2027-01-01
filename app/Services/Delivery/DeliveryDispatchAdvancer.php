<?php

namespace App\Services\Delivery;

use App\Events\DeliveryCooperativeUpdated;
use App\Events\DeliveryOfferCreated;
use App\Events\DeliveryOfferNotTaken;
use App\Jobs\ExpireDeliveryOffer;
use App\Models\Delivery;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use App\Notifications\DeliveryOfferedPushNotification;
use App\Notifications\DeliveryPoolExhaustedPushNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Despacho secuencial de una entrega (vertical Delivery, Fase 6) — calco
 * recortado de App\Services\RideDispatchAdvancer. Mientras el motorizado
 * actual (`courier_user_id`) tiene su turno, el estado sigue en
 * 'searching_courier' — recién pasa a 'courier_assigned' cuando ACEPTA (ver
 * CourierDeliveryController::claim()).
 *
 * Tres bolsas posibles (`dispatch_pool`, pedido explícito del usuario: "que
 * no deje de buscar... debería buscar también en cooperativa o público"):
 * siempre arranca en 'fleet'; si se agota sin encontrar a nadie, NUNCA pasa
 * sola a 'cooperative'/'public' — se avisa al negocio (ver
 * DeliveryPoolExhaustedPushNotification) y queda esperando que el negocio
 * mismo decida ampliar la búsqueda (expandSearch()) o simplemente dejarla
 * abierta para que alguien de su flota la reclame a mano.
 *
 * Cuánto dura cada oferta puntual antes de pasar al siguiente candidato
 * (pedido explícito del usuario: "el negocio pueda colocar el tiempo de
 * vencimiento... o simplemente no colocarle tiempo") lo decide cada
 * negocio por su cuenta — ver Business::offerTimeoutSeconds() — nunca un
 * número fijo para toda la plataforma.
 */
class DeliveryDispatchAdvancer
{
    /** Solo de respaldo si por algo no se pudo cargar el negocio de la entrega — en la práctica, siempre manda Business::offerTimeoutSeconds(). */
    private const OFFER_SECONDS = 30;

    /**
     * Arma la primera oferta al crear la entrega. Si no hay ningún
     * candidato elegible todavía, queda abierta para que cualquier
     * motorizado activo de la flota la reclame a mano (mismo
     * comportamiento que la Fase 5, ahora como respaldo).
     */
    /**
     * Pedido explícito del usuario: "que se pueda... colocar como una
     * asignación automática... que el que esté más cercano, que esté
     * disponible, se le pueda asignar automáticamente si llega. Pero eso
     * sí, yo lo puedo activar o no" — cuando la flota se agotó
     * (pool_exhausted_at) la entrega queda abierta solo para reclamo
     * manual; si el negocio prendió este toggle (Business::auto_reassign_courier),
     * apenas uno de sus motorizados se conecta se le ofrece automáticamente
     * la más antigua para la que siga siendo elegible (rango, capacidad,
     * zona de riesgo propia — mismas reglas de siempre, ver
     * DeliveryDispatchCandidates::isStillEligible()). Se llama desde
     * CourierAvailabilityUpdater::update() solo en la transición
     * desconectado→disponible, nunca en cada ping de ubicación.
     */
    public static function offerExhaustedDeliveriesTo(User $courier): void
    {
        $fleetIds = DeliveryFleetMember::query()
            ->where('courier_user_id', $courier->id)
            ->whereNull('left_at')
            ->whereHas('deliveryFleet.business', fn ($query) => $query->where('auto_reassign_courier', true))
            ->pluck('delivery_fleet_id');

        if ($fleetIds->isEmpty()) {
            return;
        }

        $exhausted = Delivery::query()
            ->whereIn('delivery_fleet_id', $fleetIds)
            ->where('status', 'searching_courier')
            ->whereNull('courier_user_id')
            ->whereNotNull('pool_exhausted_at')
            ->oldest('pool_exhausted_at')
            ->get();

        $delivery = $exhausted->first(fn (Delivery $delivery) => DeliveryDispatchCandidates::isStillEligible(
            $courier->id, (float) $delivery->origin_lat, (float) $delivery->origin_lng,
            $delivery->package_weight_kg !== null ? (float) $delivery->package_weight_kg : null,
            (float) $delivery->destination_lat, (float) $delivery->destination_lng,
        ));

        if ($delivery) {
            self::offerToSpecificCourier($delivery, $courier->id);
        }
    }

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
            (float) $delivery->destination_lat, (float) $delivery->destination_lng,
        );

        $delivery->update(['dispatch_pool' => 'fleet']);

        if (empty($candidates)) {
            self::markPoolExhausted($delivery);

            return;
        }

        $firstCourierId = array_shift($candidates);
        self::offerTo($delivery, $firstCourierId, $candidates);
    }

    /**
     * El negocio decide ampliar la búsqueda a una bolsa más amplia tras
     * agotarse la flota — nunca automático (ver nota de clase). Reemplaza
     * cualquier oferta pendiente de la bolsa anterior por una cadena nueva
     * en la bolsa elegida.
     */
    public static function expandSearch(Delivery $delivery, string $pool): void
    {
        if (! in_array($pool, ['cooperative', 'public'], true)) {
            return;
        }

        $delivery->loadMissing('deliveryFleet.business.user', 'business.user', 'business.deliveryCooperative');
        $businessOwner = $delivery->deliveryFleet?->business?->user ?? $delivery->business->user;

        $cooperative = null;

        if ($pool === 'cooperative') {
            $cooperative = $delivery->business->deliveryCooperative;

            if (! $cooperative) {
                throw ValidationException::withMessages([
                    'pool' => 'Este negocio todavía no eligió una cooperativa de respaldo.',
                ]);
            }
        }

        $candidates = $pool === 'cooperative'
            ? DeliveryDispatchCandidates::forCooperativePool(
                $cooperative, $businessOwner, (float) $delivery->origin_lat, (float) $delivery->origin_lng,
                $delivery->package_weight_kg !== null ? (float) $delivery->package_weight_kg : null,
                (float) $delivery->destination_lat, (float) $delivery->destination_lng,
            )
            : DeliveryDispatchCandidates::forPublicPool(
                $businessOwner, (float) $delivery->origin_lat, (float) $delivery->origin_lng,
                $delivery->package_weight_kg !== null ? (float) $delivery->package_weight_kg : null,
                (float) $delivery->destination_lat, (float) $delivery->destination_lng,
            );

        // Deja la entrega vinculada a esta cooperativa puntual (hoy nunca se
        // escribía esta columna) — es lo que le permite a su panel
        // (DeliveryCooperativeDashboardController) encontrarla.
        $delivery->update([
            'dispatch_pool' => $pool,
            'pool_exhausted_at' => null,
            'delivery_cooperative_id' => $cooperative?->id,
        ]);

        $delivery->events()->create([
            'event' => 'search_expanded',
            'caused_by_user_id' => null,
            'meta' => ['pool' => $pool, 'candidates_found' => count($candidates)],
        ]);

        if (empty($candidates)) {
            self::markPoolExhausted($delivery);

            return;
        }

        $firstCourierId = array_shift($candidates);
        self::offerTo($delivery, $firstCourierId, $candidates);
    }

    /**
     * El negocio elige a un motorizado puntual desde el buscador de la
     * entrega (pedido explícito del usuario: "debería poner para... enviar
     * a un motorizado en específico el delivery", para no tener que
     * esperar a que se agote toda la cola automática). Es una OFERTA igual
     * que cualquier otra — el motorizado todavía tiene que aceptarla antes
     * de que venza — nunca una asignación forzada; mismo criterio que
     * CooperativeRideAssignmentController::assign() del lado pasajeros.
     * Reemplaza cualquier oferta pendiente de la cola automática: si este
     * motorizado puntual no responde, la entrega cae directo a "sin
     * motorizado" (markPoolExhausted) en vez de seguir la cola vieja, que
     * ya no aplica una vez que el negocio intervino a mano.
     */
    public static function offerToSpecificCourier(Delivery $delivery, int $courierId): void
    {
        self::offerTo($delivery, $courierId, []);
    }

    private static function markPoolExhausted(Delivery $delivery): void
    {
        $delivery->update(['courier_user_id' => null, 'offer_candidate_ids' => null, 'current_offer_expires_at' => null, 'pool_exhausted_at' => now()]);

        $delivery->loadMissing('business.user');
        $delivery->business->user->notify(new DeliveryPoolExhaustedPushNotification($delivery));

        if ($delivery->delivery_cooperative_id !== null) {
            broadcast(new DeliveryCooperativeUpdated($delivery, 'pool_exhausted'));
        }
    }

    /**
     * @param  int|null  $expectedCurrentCourierId  si se pasa, no hace nada si
     *                                               la entrega ya avanzó desde que se encoló este chequeo
     *                                               (protege contra una carrera entre el Job y una respuesta real).
     * @param  string  $reason  "timeout" (ExpireDeliveryOffer) o "rejected" (CourierDeliveryController::rejectOffer()).
     * @param  \Illuminate\Support\Carbon|null  $expectedExpiresAt  bug real reportado por el usuario ("el negocio le
     *                                               siguió enviando [la oferta] pero al motorizado no le siguió saliendo"):
     *                                               si el negocio reasigna la MISMA entrega al MISMO motorizado más de una
     *                                               vez (ej. reenviar la oferta a mano tras un rechazo), cada intento
     *                                               encola su propio ExpireDeliveryOffer con el mismo $expectedCurrentCourierId
     *                                               — sin este chequeo, el job del intento VIEJO (su ventana de 30s vence
     *                                               antes) expiraba la oferta fresca que recién se había reenviado, porque
     *                                               "¿sigue siendo el mismo motorizado?" daba que sí. Comparando también
     *                                               contra el vencimiento que tenía la entrega CUANDO SE ENCOLÓ este job
     *                                               puntual, un reenvío más nuevo (que ya pisó ese vencimiento) deja al job
     *                                               viejo sin nada que hacer — el job del reenvío nuevo es el que de verdad
     *                                               va a expirarlo, en su propio momento.
     */
    public static function advanceOrExpire(int $deliveryId, ?int $expectedCurrentCourierId = null, string $reason = 'timeout', $expectedExpiresAt = null): void
    {
        DB::transaction(function () use ($deliveryId, $expectedCurrentCourierId, $reason, $expectedExpiresAt) {
            $delivery = Delivery::query()->lockForUpdate()->with('deliveryFleet.business.user')->find($deliveryId);

            if (! $delivery || $delivery->status !== 'searching_courier' || $delivery->courier_user_id === null) {
                return;
            }

            if ($expectedCurrentCourierId !== null && $delivery->courier_user_id !== $expectedCurrentCourierId) {
                return;
            }

            if ($expectedExpiresAt !== null
                && $delivery->current_offer_expires_at !== null
                && ! $delivery->current_offer_expires_at->equalTo($expectedExpiresAt)) {
                return;
            }

            $previousCourierId = $delivery->courier_user_id;
            $remaining = $delivery->offer_candidate_ids ?? [];

            $nextCourierId = null;

            while (! empty($remaining)) {
                $candidateId = array_shift($remaining);

                if (DeliveryDispatchCandidates::isStillEligible(
                    $candidateId,
                    (float) $delivery->origin_lat, (float) $delivery->origin_lng,
                    $delivery->package_weight_kg !== null ? (float) $delivery->package_weight_kg : null,
                    (float) $delivery->destination_lat, (float) $delivery->destination_lng,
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

            // Pedido explícito del usuario: "indicarle al negocio que el
            // motorizado no la tomó" — en vivo, no solo en el historial.
            broadcast(new DeliveryOfferNotTaken($delivery, $previousCourierId, $reason, poolExhausted: $nextCourierId === null));

            if ($nextCourierId === null) {
                // Nadie más elegible en esta bolsa: queda abierta para
                // reclamo manual, y se avisa al negocio (ver
                // markPoolExhausted()) — nunca pasa sola a cooperativa o
                // público, eso lo decide el negocio.
                self::markPoolExhausted($delivery);

                return;
            }

            self::offerTo($delivery, $nextCourierId, $remaining);
        });
    }

    private static function offerTo(Delivery $delivery, int $courierId, array $remainingCandidates): void
    {
        $delivery->loadMissing('business');

        // Pedido explícito del usuario: "permite que el negocio pueda
        // colocar el tiempo de vencimiento... o simplemente no colocarle
        // tiempo" — ver Business::offerTimeoutSeconds() (null = sin
        // límite). Solo cae al default fijo de siempre si el negocio
        // mismo no se pudo cargar (no debería pasar en la práctica).
        $timeoutSeconds = $delivery->business
            ? $delivery->business->offerTimeoutSeconds()
            : self::OFFER_SECONDS;
        $expiresAt = $timeoutSeconds !== null ? now()->addSeconds($timeoutSeconds) : null;

        $delivery->update([
            'courier_user_id' => $courierId,
            'offer_candidate_ids' => $remainingCandidates ?: null,
            'current_offer_expires_at' => $expiresAt,
        ]);

        if ($expiresAt !== null) {
            // La columna es un `timestamp` SQL (sin microsegundos) — el
            // objeto Carbon de arriba sí los tiene en memoria. Si se le
            // pasara ese mismo objeto al job de abajo, su comparación en
            // advanceOrExpire() nunca daría igual contra el valor que se
            // vuelve a leer de la base (ya truncado), y el chequeo
            // anti-carrera de un reenvío (ver esa función) rechazaría
            // CUALQUIER expiración, no solo las de un reenvío viejo.
            // Releer de la base ahora iguala la precisión de los dos lados
            // de esa comparación.
            $expiresAt = $delivery->refresh()->current_offer_expires_at;
        }

        $delivery->events()->create([
            'event' => 'offered',
            'caused_by_user_id' => null,
            'meta' => ['courier_user_id' => $courierId],
        ]);

        // Pedido explícito del usuario: "que le lleguen las notificaciones
        // de cada solicitud que se le pide" — antes el motorizado solo se
        // enteraba de una oferta nueva si tenía la app abierta justo cuando
        // tocaba el sondeo cada 20s (ver CourierDeliveryController::index()).
        User::find($courierId)?->notify(new DeliveryOfferedPushNotification($delivery));
        broadcast(new DeliveryOfferCreated($delivery));

        if ($delivery->delivery_cooperative_id !== null) {
            broadcast(new DeliveryCooperativeUpdated($delivery, 'offered'));
        }

        // Pedido explícito del usuario ("o simplemente no colocarle
        // tiempo"): sin vencimiento no hay nada que expirar solo — la
        // entrega queda asignada a este motorizado hasta que él mismo la
        // acepte/rechace, o el negocio intervenga a mano.
        if ($expiresAt !== null) {
            ExpireDeliveryOffer::dispatch($delivery->id, $courierId, $expiresAt)->delay($expiresAt);
        }
    }
}
