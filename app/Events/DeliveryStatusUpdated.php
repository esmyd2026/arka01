<?php

namespace App\Events;

use App\Models\Delivery;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Cambio de estado de una entrega (vertical Delivery) — calco conceptual de
 * RideStarted/RideCompleted, pero un solo evento para las 9 transiciones: a
 * diferencia de Ride, Delivery ya tiene una máquina de estados formal
 * (Delivery::TRANSITIONS) que resuelve cuál transición es válida, así que no
 * hace falta un evento por hito.
 */
class DeliveryStatusUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Delivery $delivery) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $this->delivery->loadMissing('business', 'courier.courierProfile');

        $channels = [new PrivateChannel("App.Models.User.{$this->delivery->business->user_id}")];

        if ($this->delivery->courier_user_id) {
            $channels[] = new PrivateChannel("App.Models.User.{$this->delivery->courier_user_id}");
            $channels[] = new PrivateChannel("delivery.{$this->delivery->id}");
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'delivery.status.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $profile = $this->delivery->courier?->courierProfile;

        return [
            'delivery_id' => $this->delivery->id,
            'status' => $this->delivery->status,
            'courier_lat' => $profile?->current_lat,
            'courier_lng' => $profile?->current_lng,
        ];
    }
}
