<?php

namespace App\Events;

use App\Models\Delivery;
use App\Models\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Pedido explícito del usuario: "recuerda que... [hay que] indicarle al
 * negocio que el motorizado no la tomó, y vuelve a intentar con otro en el
 * caso de que sea automático" — antes DeliveryDispatchAdvancer::advanceOrExpire()
 * solo dejaba un rastro en `delivery_events` (visible recién si el negocio
 * entra a revisar el historial); esto avisa EN VIVO a quien tiene abierta
 * Business/Deliveries/Show.vue, ya sea porque venció el cronómetro o porque
 * el motorizado la rechazó a mano.
 *
 * No manda push (WebPush/FCM): a diferencia de
 * DeliveryPoolExhaustedPushNotification (que sí es push, porque ahí ya no
 * queda nadie más y de verdad hace falta que el negocio decida algo), este
 * evento puede repetirse varias veces seguidas mientras la cola avanza
 * candidato por candidato — un push por cada uno sería ruido, no aviso.
 */
class DeliveryOfferNotTaken implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public Delivery $delivery,
        public int $previousCourierId,
        public string $reason,
        public bool $poolExhausted,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $this->delivery->loadMissing('business');

        return [
            new PrivateChannel("App.Models.User.{$this->delivery->business->user_id}"),
            new PrivateChannel("delivery.{$this->delivery->id}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'delivery.offer.not-taken';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'delivery_id' => $this->delivery->id,
            'courier_name' => User::find($this->previousCourierId)?->name,
            // 'timeout' (ExpireDeliveryOffer) o 'rejected' (el motorizado la
            // rechazó a mano) — mismo valor que ya guarda el evento en
            // `delivery_events.meta.reason` (ver advanceOrExpire()).
            'reason' => $this->reason,
            'pool_exhausted' => $this->poolExhausted,
        ];
    }
}
