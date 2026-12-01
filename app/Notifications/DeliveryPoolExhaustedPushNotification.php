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
 * Avisa al negocio cuando su flota se agotó sin encontrar a nadie para una
 * entrega (DeliveryDispatchAdvancer::markPoolExhausted()) — pedido
 * explícito del usuario: "que no deje de buscar... que diga no conseguimos,
 * quiere buscar en público o en cooperativa". La entrega sigue abierta
 * para reclamo manual de la flota mientras tanto; esto solo informa que
 * también puede ampliar la búsqueda desde Business/Deliveries/Show.vue.
 */
class DeliveryPoolExhaustedPushNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly Delivery $delivery) {}

    public function via(object $notifiable): array
    {
        return [WebPushChannel::class, FcmChannel::class];
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        return (new WebPushMessage)
            ->title('No encontramos motorizado en tu flota')
            ->body("La entrega para {$this->delivery->recipient_name} sigue sin asignar. Puedes ampliar la búsqueda a cooperativa o motorizados públicos.")
            ->icon('/icons/icon.svg')
            ->data(['url' => route('business.deliveries.show', $this->delivery->id)])
            ->action('Ver entrega', 'view');
    }
}
