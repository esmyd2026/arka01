<?php

namespace App\Events;

use App\Models\Delivery;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Se le ofreció una entrega a un motorizado puntual (vertical Delivery) —
 * calco de RideRequested, pero sin ramificación por flota: acá siempre hay
 * un único destinatario (DeliveryDispatchAdvancer::offerTo() ya resolvió a
 * quién le toca el turno), así que el canal personal ya existente
 * (App.Models.User.{id}) alcanza sin necesidad de un canal nuevo.
 */
class DeliveryOfferCreated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Delivery $delivery) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [new PrivateChannel("App.Models.User.{$this->delivery->courier_user_id}")];
    }

    public function broadcastAs(): string
    {
        return 'delivery-offer.created';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'delivery_id' => $this->delivery->id,
            'current_offer_expires_at' => $this->delivery->current_offer_expires_at,
        ];
    }
}
