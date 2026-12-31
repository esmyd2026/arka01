<?php

namespace App\Events;

use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryCooperativeMembership;
use App\Models\DeliveryFleetMember;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Un motorizado actualizó su posición (vertical Delivery) — calco de
 * DriverLocationUpdated, pero al canal PERSONAL de cada negocio/cooperativa
 * interesada en vez de un canal compartido de flota: a diferencia de
 * pasajeros, acá quien mira el mapa es siempre un único dueño (negocio o
 * cooperativa), nunca varios motorizados entre sí.
 */
class CourierLocationUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public CourierProfile $courierProfile) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        $courierId = $this->courierProfile->user_id;

        $businessUserIds = DeliveryFleetMember::query()
            ->where('courier_user_id', $courierId)
            ->whereNull('left_at')
            ->with('deliveryFleet.business')
            ->get()
            ->pluck('deliveryFleet.business.user_id')
            ->filter();

        $cooperativeUserIds = DeliveryCooperativeMembership::query()
            ->where('courier_user_id', $courierId)
            ->where('status', 'accepted')
            ->whereNull('ended_at')
            ->with('deliveryCooperative')
            ->get()
            ->pluck('deliveryCooperative.user_id')
            ->filter();

        $channels = $businessUserIds->merge($cooperativeUserIds)
            ->unique()
            ->map(fn ($userId) => new PrivateChannel("App.Models.User.{$userId}"))
            ->values()
            ->all();

        // Bug real reportado por el usuario ("esto no se refleja activo si
        // no hasta que recargo la página") — el "Mapa en vivo" de
        // Admin/Couriers/Index.vue nunca tenía a qué canal suscribirse: este
        // evento solo avisaba al negocio/cooperativa dueños de ESTE
        // motorizado puntual, nunca al admin en general. Mismo canal
        // `admins` que ya usan los avisos de soporte/WhatsApp (ver
        // routes/channels.php) — cualquier admin conectado lo recibe.
        $channels[] = new PrivateChannel('admins');

        $activeDeliveryId = Delivery::query()
            ->where('courier_user_id', $courierId)
            ->whereNotIn('status', ['delivered', 'cancelled', 'delivery_failed'])
            ->value('id');

        if ($activeDeliveryId) {
            $channels[] = new PrivateChannel("delivery.{$activeDeliveryId}");
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'courier.location.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'courier_user_id' => $this->courierProfile->user_id,
            'lat' => $this->courierProfile->current_lat,
            'lng' => $this->courierProfile->current_lng,
            'is_available' => $this->courierProfile->is_available,
        ];
    }
}
