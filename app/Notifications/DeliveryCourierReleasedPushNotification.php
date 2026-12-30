<?php

namespace App\Notifications;

use App\Models\Delivery;
use App\Notifications\Channels\FcmChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Avisa al negocio cuando el motorizado que ya tenía asignada una entrega
 * la soltó antes de recogerla (DeliveryLifecycle::releaseByCourier()) —
 * pedido explícito del usuario: "que en la parte del negocio aparezca como
 * que no tiene motorizado asignado". Distinta de DeliveryPoolExhaustedPushNotification
 * (esa es "nadie de tu flota pudo") — acá alguien SÍ la había tomado y se
 * arrepintió, el negocio necesita saber la diferencia para decidir qué hacer.
 */
class DeliveryCourierReleasedPushNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly Delivery $delivery, private readonly string $courierName) {}

    public function via(object $notifiable): array
    {
        return [WebPushChannel::class, FcmChannel::class];
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title('Un motorizado soltó una entrega')
            ->body("{$this->courierName} ya no va a hacer la entrega para {$this->delivery->recipient_name} — quedó sin motorizado asignado.")
            ->icon('/icons/icon.svg')
            ->data(['url' => route('business.deliveries.show', $this->delivery->id)])
            ->action('Ver entrega', 'view');
    }
}
