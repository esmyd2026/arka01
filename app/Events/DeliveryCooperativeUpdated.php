<?php

namespace App\Events;

use App\Models\Delivery;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Una entrega de su pool cambió (vertical Delivery) — calco literal de
 * CooperativeRideUpdated: avisa al canal personal del dueño de la
 * cooperativa para que su dashboard se refresque solo, sin canal compartido
 * nuevo.
 */
class DeliveryCooperativeUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public Delivery $delivery, public string $action = 'updated') {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $cooperativeUserId = $this->delivery->deliveryCooperative?->user_id;

        return $cooperativeUserId
            ? [new PrivateChannel("App.Models.User.{$cooperativeUserId}")]
            : [];
    }

    public function broadcastAs(): string
    {
        return 'delivery-cooperative.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return ['delivery_id' => $this->delivery->id, 'action' => $this->action, 'status' => $this->delivery->status];
    }
}
