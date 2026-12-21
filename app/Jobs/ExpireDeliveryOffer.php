<?php

namespace App\Jobs;

use App\Services\Delivery\DeliveryDispatchAdvancer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;

/**
 * Despacho secuencial de una entrega (vertical Delivery, Fase 6) — calco de
 * App\Jobs\ExpireRideOffer. Se encola al ofrecerle la entrega a un
 * candidato, con 30 segundos de retraso (DeliveryDispatchAdvancer::offerTo()).
 * Si para cuando corre ya respondió (o alguien más ya hizo avanzar la
 * cascada), no hace nada — DeliveryDispatchAdvancer se encarga de ese
 * chequeo.
 *
 * $expectedExpiresAt (bug real reportado por el usuario: una oferta
 * reenviada al MISMO motorizado dejaba de salirle) — ver el comentario
 * completo en DeliveryDispatchAdvancer::advanceOrExpire().
 */
class ExpireDeliveryOffer implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $deliveryId,
        public readonly ?int $expectedCurrentCourierId,
        public readonly ?Carbon $expectedExpiresAt = null,
    ) {}

    public function handle(): void
    {
        DeliveryDispatchAdvancer::advanceOrExpire($this->deliveryId, $this->expectedCurrentCourierId, 'timeout', $this->expectedExpiresAt);
    }
}
