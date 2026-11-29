<?php

namespace App\Jobs;

use App\Services\Delivery\DeliveryDispatchAdvancer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Despacho secuencial de una entrega (vertical Delivery, Fase 6) — calco de
 * App\Jobs\ExpireRideOffer. Se encola al ofrecerle la entrega a un
 * candidato, con 30 segundos de retraso (DeliveryDispatchAdvancer::offerTo()).
 * Si para cuando corre ya respondió (o alguien más ya hizo avanzar la
 * cascada), no hace nada — DeliveryDispatchAdvancer se encarga de ese
 * chequeo.
 */
class ExpireDeliveryOffer implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $deliveryId,
        public readonly ?int $expectedCurrentCourierId,
    ) {}

    public function handle(): void
    {
        DeliveryDispatchAdvancer::advanceOrExpire($this->deliveryId, $this->expectedCurrentCourierId);
    }
}
