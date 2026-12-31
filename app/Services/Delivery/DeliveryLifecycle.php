<?php

namespace App\Services\Delivery;

use App\Events\DeliveryStatusUpdated;
use App\Jobs\ResolveDeliverySector;
use App\Models\BusinessWalletEntry;
use App\Models\CourierWalletEntry;
use App\Models\Delivery;
use App\Models\User;
use App\Notifications\DeliveryCourierReleasedPushNotification;
use App\Services\WhatsAppDeliveryCodeSender;
use App\Services\WhatsAppFreeformSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Ciclo de vida de una entrega (vertical Delivery, Fase 5/6) — a diferencia
 * de App\Services\Ride\RideLifecycle (que valida cada transición a mano,
 * sin una tabla de estados compartida — ver el informe de auditoría), acá
 * cada método apoya su validación en Delivery::canTransitionTo(), y cada
 * cambio de estado queda logueado en delivery_events (trazabilidad que
 * rides/ride_requests no tienen).
 */
class DeliveryLifecycle
{
    public function create(array $attributes, User $createdBy): Delivery
    {
        $delivery = DB::transaction(function () use ($attributes, $createdBy) {
            $delivery = Delivery::query()->create([
                ...$attributes,
                'created_by_user_id' => $createdBy->id,
                'dispatch_pool' => 'fleet',
                'status' => 'created',
            ]);

            $this->recordEvent($delivery, 'created', $createdBy);

            $this->transition($delivery, 'searching_courier', $createdBy);

            return $delivery;
        });

        // Fuera de la transacción de creación (igual que
        // RideDispatchAdvancer del lado de pasajeros): arma la primera
        // oferta automática si hay algún motorizado elegible — si no hay
        // ninguno, queda abierta para reclamo manual (Fase 5, ahora como
        // respaldo de la Fase 6).
        DeliveryDispatchAdvancer::startDispatch($delivery);

        // Respaldo gratis vía Nominatim para el sector que Google Places no
        // haya podido resolver (pedido explícito del usuario, ver
        // App\Jobs\ResolveDeliverySector) — solo se encola lo que de verdad
        // hace falta, nunca pisa un sector que ya vino en $attributes (de
        // Google o copiado de una devolución, ver createReturn() más abajo).
        // config('services.nominatim.enabled'): apagado en phpunit.xml, ver
        // comentario en config/services.php — toda entrega en todo test
        // tiene lat/lng, así que sin este apagador cada test de Delivery
        // dispararía una llamada de red real.
        if (config('services.nominatim.enabled')) {
            if ($delivery->origin_sector === null) {
                ResolveDeliverySector::dispatch($delivery->id, 'origin_sector', (float) $delivery->origin_lat, (float) $delivery->origin_lng);
            }
            if ($delivery->destination_sector === null) {
                ResolveDeliverySector::dispatch($delivery->id, 'destination_sector', (float) $delivery->destination_lat, (float) $delivery->destination_lng);
            }
        }

        return $delivery->fresh();
    }

    /**
     * Confirma la entrega — funciona tanto si el motorizado la reclamó a
     * mano de la lista abierta (`courier_user_id` todavía null) como si
     * está aceptando la oferta automática que le tocó a él (`courier_user_id`
     * ya es el suyo, ver DeliveryDispatchAdvancer::offerTo()).
     */
    public function claim(Delivery $delivery, User $courier): void
    {
        DB::transaction(function () use ($delivery, $courier) {
            $delivery->refresh();

            $isOpenOrMyOffer = $delivery->courier_user_id === null || $delivery->courier_user_id === $courier->id;

            if (! $isOpenOrMyOffer || ! $delivery->canTransitionTo('courier_assigned')) {
                throw ValidationException::withMessages(['delivery' => 'Esta entrega ya no está disponible.']);
            }

            $delivery->courier_user_id = $courier->id;
            $delivery->assigned_at = now();
            $delivery->offer_candidate_ids = null;
            $delivery->current_offer_expires_at = null;
            $this->transition($delivery, 'courier_assigned', $courier);
        });
    }

    /**
     * Pedido explícito del usuario: el motorizado puede arrepentirse de una
     * entrega que ya había aceptado (no solo durante la ventana de 30s de
     * una oferta automática, ver CourierDeliveryController::rejectOffer())
     * — mientras todavía no recogió el paquete (después de eso ya es un
     * problema de entrega en curso, no de asignación: ver fail()). Vuelve a
     * 'searching_courier' sin motorizado, igual que cuando se agota la cola
     * automática (ver DeliveryDispatchAdvancer::markPoolExhausted()) — el
     * negocio la vuelve a ver como "buscando motorizado" y puede reasignarla
     * a mano o esperar a que alguien más de su flota la reclame.
     */
    public function releaseByCourier(Delivery $delivery, User $courier): void
    {
        DB::transaction(function () use ($delivery, $courier) {
            $delivery->refresh();

            if ($delivery->courier_user_id !== $courier->id) {
                throw ValidationException::withMessages(['delivery' => 'Esta entrega no está asignada a usted.']);
            }

            if (! in_array($delivery->status, ['courier_assigned', 'to_pickup', 'arrived_pickup'], true)) {
                throw ValidationException::withMessages(['delivery' => 'Ya recogió el paquete — no se puede soltar la entrega. Reporte el problema en vez de esto.']);
            }

            $delivery->courier_user_id = null;
            $delivery->assigned_at = null;
            $delivery->to_pickup_at = null;
            $delivery->arrived_pickup_at = null;
            $this->transition($delivery, 'searching_courier', $courier);

            $delivery->loadMissing('business.user');
            $delivery->business?->user?->notify(new DeliveryCourierReleasedPushNotification($delivery, $courier->name));
        });
    }

    /** Transiciones que exigen el código de confirmación correcto antes de avanzar. */
    private const CODE_REQUIRED_FOR = ['picked_up' => 'pickup_code', 'delivered' => 'delivery_code'];

    /**
     * Prefijo de columnas de foto por estado — pedido explícito del
     * usuario: "que el motorizado pueda tomar una foto cuando vaya a
     * retirar el pedido al local. Y también que tome la foto cuando le
     * entregue al cliente" — antes solo existía la de entrega
     * (`proof_photo_*`); `pickup_photo_*` es la misma idea para la
     * recogida (ver migración add_pickup_photo_to_deliveries_table).
     */
    private const PHOTO_COLUMN_PREFIX = ['picked_up' => 'pickup_photo', 'delivered' => 'proof_photo'];

    /**
     * @param  array{path: string, mime: string, original_size: int, stored_size: int}|null  $photo  foto de evidencia (ver App\Services\PrivateImageOptimizer::store()) — solo tiene efecto cuando $status está en self::PHOTO_COLUMN_PREFIX ('picked_up' o 'delivered').
     * @param  string|null  $paymentMethod  'efectivo'|'facturado' — solo tiene efecto cuando $status === 'delivered', ver recordWalletEntries().
     * @param  string|null  $code  código de confirmación (ver sección "Códigos de confirmación") — obligatorio y validado contra pickup_code/delivery_code solo cuando $status está en CODE_REQUIRED_FOR.
     */
    public function advance(Delivery $delivery, string $status, User $actor, ?array $photo = null, ?string $paymentMethod = null, ?string $code = null): void
    {
        $timestampColumn = [
            'to_pickup' => 'to_pickup_at',
            'arrived_pickup' => 'arrived_pickup_at',
            'picked_up' => 'picked_up_at',
            'in_transit' => 'in_transit_at',
            'arrived_destination' => 'arrived_destination_at',
            'delivered' => 'delivered_at',
        ][$status] ?? null;

        $photoColumnPrefix = self::PHOTO_COLUMN_PREFIX[$status] ?? null;

        DB::transaction(function () use ($delivery, $status, $actor, $timestampColumn, $photo, $photoColumnPrefix, $paymentMethod, $code) {
            $delivery->refresh();
            $previousPhotoPath = $photoColumnPrefix ? $delivery->{"{$photoColumnPrefix}_path"} : null;

            $codeColumn = self::CODE_REQUIRED_FOR[$status] ?? null;
            if ($codeColumn !== null && $code !== $delivery->{$codeColumn}) {
                throw ValidationException::withMessages(['code' => 'El código no coincide. Verifique con '.($status === 'picked_up' ? 'el negocio' : 'el destinatario').'.']);
            }

            if ($timestampColumn) {
                $delivery->{$timestampColumn} = now();
            }

            if ($photoColumnPrefix !== null && $photo !== null) {
                $delivery->{"{$photoColumnPrefix}_path"} = $photo['path'];
                $delivery->{"{$photoColumnPrefix}_mime"} = $photo['mime'];
                $delivery->{"{$photoColumnPrefix}_original_size"} = $photo['original_size'];
                $delivery->{"{$photoColumnPrefix}_stored_size"} = $photo['stored_size'];
                $delivery->{"{$photoColumnPrefix}_uploaded_at"} = now();
            }

            if ($status === 'delivered' && $paymentMethod !== null) {
                $delivery->payment_method = $paymentMethod;
            }

            $this->transition($delivery, $status, $actor);

            if ($status === 'delivered') {
                $this->recordWalletEntries($delivery);
            }

            // El motorizado ya va en camino con el paquete — momento natural
            // para que el destinatario tenga a mano su código de entrega.
            // No bloquea nada si WhatsApp no está configurado o falla: el
            // mismo código también se puede ver en el link público de
            // seguimiento (ver PublicDeliveryTrackingController).
            if ($status === 'in_transit') {
                WhatsAppDeliveryCodeSender::send($delivery);
                // Pedido explícito del usuario: avisarle también al negocio
                // (por si el cliente le pregunta) — best-effort, no bloquea
                // nada si no tiene la ventana de WhatsApp abierta.
                WhatsAppFreeformSender::sendDeliveryCodeToBusiness($delivery);
            }

            if ($photo !== null && $previousPhotoPath && $previousPhotoPath !== $photo['path']) {
                Storage::disk('local')->delete($previousPhotoPath);
            }
        });
    }

    /**
     * Paso 1, del motorizado: avisa que ya le entregó el efectivo al
     * negocio — pedido explícito del usuario: antes esto marcaba
     * directamente `cash_settled_at` solo porque el motorizado lo decía,
     * sin que el negocio pudiera confirmar ni disputarlo. Ahora es un
     * aviso previo, no la confirmación final — eso lo decide el negocio en
     * confirmCashSettlement().
     */
    public function requestCashSettlement(Delivery $delivery, User $actor): void
    {
        if ($delivery->cash_settled_at !== null || $delivery->cash_settlement_requested_at !== null) {
            return;
        }

        $delivery->update(['cash_settlement_requested_at' => now()]);
        $this->recordEvent($delivery, 'cash_settlement_requested', $actor);
        DeliveryWebhookNotifier::notify($delivery, 'cash_settlement_requested');
        broadcast(new DeliveryStatusUpdated($delivery))->toOthers();
    }

    /**
     * Paso 2, del negocio: confirma que de verdad recibió el efectivo —
     * pedido explícito del usuario: "no es limitante que el motorizado sea
     * quien solicite... lo puede hacer de una vez el local" — el negocio
     * puede confirmar esto aunque el motorizado nunca haya tocado su botón
     * de requestCashSettlement(); esta es la confirmación que de verdad
     * cierra el ciclo (`cash_settled_at`) y la que dispara el webhook
     * 'cash_settled' que ya consume un integrador externo.
     */
    public function confirmCashSettlement(Delivery $delivery, User $actor): void
    {
        if ($delivery->cash_settled_at !== null) {
            return;
        }

        $delivery->update(['cash_settled_at' => now()]);
        $this->recordEvent($delivery, 'cash_settled', $actor);
        DeliveryWebhookNotifier::notify($delivery, 'cash_settled');
        broadcast(new DeliveryStatusUpdated($delivery))->toOthers();
    }

    /**
     * Billetera de pagos Delivery (pedido explícito del usuario) — solo
     * genera algo si el negocio tiene el pago periódico activado
     * (Business::hasPlatformPayout()) Y su flota configuró una tarifa de
     * pago (DeliveryFleet.courier_pay_rate_per_km) — igual criterio que
     * RideLifecycle::recordCooperativeWalletEntry(): si falta cualquiera
     * de las dos, no hay nada que repartir.
     *
     * Confirmado por el usuario cómo funciona hoy en la calle: en
     * 'efectivo' es el CLIENTE/destinatario quien le paga el valor
     * completo de la entrega al motorizado, no el negocio. Por eso ese
     * dinero se neta contra lo que el motorizado debía cobrar
     * (courier_pay) y el negocio NO queda debiendo nada por esa entrega —
     * ya la pagó el cliente. En 'facturado' (o sin especificar), nadie
     * cobró nada en el momento: la plataforma le debe su parte al
     * motorizado y el negocio le queda debiendo esa misma plata a la
     * plataforma (pass-through, sin comisión).
     */
    public function recordWalletEntries(Delivery $delivery): void
    {
        $delivery->loadMissing('business');
        $business = $delivery->business;

        if (! $business || ! $business->hasPlatformPayout()) {
            return;
        }

        $fleet = $business->primaryDeliveryFleet();
        if (! $fleet->courier_pay_rate_per_km) {
            return;
        }

        $courierPay = round((float) $delivery->distance_km * (float) $fleet->courier_pay_rate_per_km, 2);
        $cashCollected = $delivery->payment_method === 'efectivo' ? (float) $delivery->price : 0.0;

        if ($cashCollected > 0) {
            $diff = round($cashCollected - $courierPay, 2);

            if ($diff > 0) {
                CourierWalletEntry::create([
                    'courier_user_id' => $delivery->courier_user_id,
                    'business_id' => $business->id,
                    'delivery_id' => $delivery->id,
                    'direction' => 'courier_owes_platform',
                    'amount' => $diff,
                ]);
            } elseif ($diff < 0) {
                CourierWalletEntry::create([
                    'courier_user_id' => $delivery->courier_user_id,
                    'business_id' => $business->id,
                    'delivery_id' => $delivery->id,
                    'direction' => 'platform_owes_courier',
                    'amount' => -$diff,
                ]);
            }

            // El negocio no debe nada por esta entrega puntual: el cliente
            // ya le pagó el valor completo al motorizado.
            return;
        }

        CourierWalletEntry::create([
            'courier_user_id' => $delivery->courier_user_id,
            'business_id' => $business->id,
            'delivery_id' => $delivery->id,
            'direction' => 'platform_owes_courier',
            'amount' => $courierPay,
        ]);

        BusinessWalletEntry::create([
            'business_id' => $business->id,
            'delivery_id' => $delivery->id,
            'direction' => 'business_owes_platform',
            'amount' => $courierPay,
        ]);
    }

    public function cancel(Delivery $delivery, User $actor, string $cancelledBy, ?string $reason): void
    {
        DB::transaction(function () use ($delivery, $actor, $cancelledBy, $reason) {
            $delivery->refresh();

            if (! $delivery->isCancellable()) {
                throw ValidationException::withMessages(['delivery' => 'Esta entrega ya no se puede cancelar.']);
            }

            $delivery->cancelled_at = now();
            $delivery->cancelled_by = $cancelledBy;
            $delivery->cancellation_reason = $reason;
            $this->transition($delivery, 'cancelled', $actor, ['reason' => $reason]);
        });
    }

    /**
     * @param  array{path: string, mime: string, original_size: int, stored_size: int}|null  $proofPhoto  evidencia de por qué falló (ej. dirección inexistente), mismo formato que advance().
     */
    public function fail(Delivery $delivery, User $actor, string $reason, ?array $proofPhoto = null): void
    {
        DB::transaction(function () use ($delivery, $actor, $reason, $proofPhoto) {
            $delivery->refresh();
            $previousProofPath = $delivery->proof_photo_path;

            $delivery->failed_at = now();
            $delivery->failure_reason = $reason;

            if ($proofPhoto !== null) {
                $delivery->proof_photo_path = $proofPhoto['path'];
                $delivery->proof_photo_mime = $proofPhoto['mime'];
                $delivery->proof_photo_original_size = $proofPhoto['original_size'];
                $delivery->proof_photo_stored_size = $proofPhoto['stored_size'];
                $delivery->proof_photo_uploaded_at = now();
            }

            $this->transition($delivery, 'delivery_failed', $actor, ['reason' => $reason]);

            if ($proofPhoto !== null && $previousProofPath && $previousProofPath !== $proofPhoto['path']) {
                Storage::disk('local')->delete($previousProofPath);
            }
        });
    }

    /**
     * Devolución (vertical Delivery, Fase 6) — en vez de un sub-sistema
     * paralelo con su propia máquina de estados, es una Delivery NUEVA con
     * origen/destino invertidos (vuelve al negocio), enlazada a la
     * original — reusa todo el motor ya construido (despacho automático,
     * cotizador, tracking público, eventos) sin duplicarlo.
     */
    public function createReturn(Delivery $original, User $requestedBy, ?string $reason): Delivery
    {
        if (! $original->canRequestReturn()) {
            throw ValidationException::withMessages([
                'delivery' => 'Solo se puede pedir una devolución de una entrega ya entregada o fallida, y una sola vez.',
            ]);
        }

        return $this->create([
            'business_id' => $original->business_id,
            'business_branch_id' => $original->business_branch_id,
            'delivery_fleet_id' => $original->delivery_fleet_id,
            'origin_lat' => $original->destination_lat,
            'origin_lng' => $original->destination_lng,
            'origin_address' => $original->destination_address,
            'origin_sector' => $original->destination_sector,
            'destination_lat' => $original->origin_lat,
            'destination_lng' => $original->origin_lng,
            'destination_address' => $original->origin_address,
            'destination_sector' => $original->origin_sector,
            'recipient_name' => $original->business->name,
            'recipient_phone' => $original->business->phone,
            'package_description' => $reason ?? 'Devolución de la entrega '.$original->public_id,
            'package_weight_kg' => $original->package_weight_kg,
            'distance_km' => $original->distance_km,
            'rate_per_km_snapshot' => $original->rate_per_km_snapshot,
            'price' => $original->price,
            // Mismo criterio que el resto de esta función: reusa el
            // desglose de la original en vez de recalcularlo (mismo
            // distance_km/rate_per_km_snapshot de arriba) — la devolución
            // vuelve por la misma ruta, no tiene sentido que cambie de
            // precio ni de motivo de recargo.
            'base_price' => $original->base_price,
            'night_surcharge' => $original->night_surcharge,
            'night_surcharge_percent' => $original->night_surcharge_percent,
            'is_night' => $original->is_night,
            'risk_surcharge' => $original->risk_surcharge,
            'risk_surcharge_percent' => $original->risk_surcharge_percent,
            'risk_zone_name' => $original->risk_zone_name,
            'risk_zones_snapshot' => $original->risk_zones_snapshot,
            'is_return' => true,
            'original_delivery_id' => $original->id,
        ], $requestedBy);
    }

    private function transition(Delivery $delivery, string $status, User $actor, array $meta = []): void
    {
        if (! $delivery->canTransitionTo($status)) {
            throw ValidationException::withMessages(['delivery' => "No se puede pasar de \"{$delivery->status}\" a \"{$status}\"."]);
        }

        $delivery->status = $status;
        $delivery->save();

        $this->recordEvent($delivery, $status, $actor, $meta);

        // API externa (negocios B2B) — un solo punto de enganche para
        // todos los cambios de estado, ver DeliveryWebhookNotifier. No
        // bloquea nada: si el negocio no tiene ningún webhook activo, la
        // consulta de endpoints sale vacía y no se encola nada.
        DeliveryWebhookNotifier::notify($delivery, $status);

        // Tiempo real (vertical Delivery) — mismo punto único de enganche
        // que el webhook de arriba, para que negocio/motorizado vean el
        // cambio sin recargar la página (ver app/Events/DeliveryStatusUpdated.php).
        broadcast(new DeliveryStatusUpdated($delivery))->toOthers();
    }

    private function recordEvent(Delivery $delivery, string $event, ?User $causedBy, array $meta = []): void
    {
        $delivery->events()->create([
            'event' => $event,
            'caused_by_user_id' => $causedBy?->id,
            'meta' => $meta ?: null,
        ]);
    }
}
