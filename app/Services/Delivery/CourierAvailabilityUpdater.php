<?php

namespace App\Services\Delivery;

use App\Events\CourierLocationUpdated;
use App\Models\CourierProfile;

/**
 * Conectar/desconectar y publicar la posición de un motorizado — extraído
 * de CourierLocationController::update() (API móvil Flutter, para no
 * duplicar esta regla entre web y móvil, mismo criterio que
 * App\Services\Driver\DriverAvailabilityUpdater). A diferencia de ese
 * equivalente de pasajeros, acá no hay DriverActivityTracker ni aviso de
 * WhatsApp al desconectarse — esas integraciones no entran en este plan
 * todavía (simplificación ya documentada del vertical Delivery).
 */
class CourierAvailabilityUpdater
{
    public function update(CourierProfile $profile, float $lat, float $lng, bool $isAvailable): void
    {
        if ($isAvailable && ($profile->isSuspended() || $profile->verification_status !== 'approved')) {
            abort(403, 'Su perfil de motorizado todavía no está verificado y aprobado.');
        }

        // Capturado ANTES de guardar — hace falta la transición
        // desconectado→disponible, no "sigue disponible" (este método
        // también se llama en cada ping periódico de ubicación mientras ya
        // está disponible, no solo al conectarse).
        $justBecameAvailable = $isAvailable && ! $profile->is_available;

        $profile->update([
            'current_lat' => $lat,
            'current_lng' => $lng,
            'is_available' => $isAvailable,
            'location_updated_at' => now(),
        ]);

        broadcast(new CourierLocationUpdated($profile))->toOthers();

        // Pedido explícito del usuario: "que el que esté más cercano, que
        // esté disponible, se le pueda asignar automáticamente si llega"
        // — ver DeliveryDispatchAdvancer::offerExhaustedDeliveriesTo().
        if ($justBecameAvailable) {
            DeliveryDispatchAdvancer::offerExhaustedDeliveriesTo($profile->user);
        }
    }
}
