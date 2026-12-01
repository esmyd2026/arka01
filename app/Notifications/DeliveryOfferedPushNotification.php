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
 * Aviso push de "te están ofreciendo una entrega" — calco de
 * RideRequestedPushNotification (lado pasajeros). Hasta ahora
 * DeliveryDispatchAdvancer::offerTo() no avisaba a nadie: el motorizado solo
 * se enteraba de una oferta nueva si tenía la app abierta en el momento justo
 * del sondeo cada 20s (pedido explícito del usuario: "que le lleguen las
 * notificaciones de cada solicitud que se le pide").
 */
class DeliveryOfferedPushNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly Delivery $delivery) {}

    /**
     * @return array<int, string>
     */
    public function via($notifiable): array
    {
        return [WebPushChannel::class, FcmChannel::class];
    }

    public function toWebPush($notifiable, $notification): WebPushMessage
    {
        $businessName = $this->delivery->business?->name ?? 'Un negocio';
        // Nunca el costo de envío (price) acá — es lo que paga el negocio, no
        // la ganancia del motorizado (mismo criterio que Courier/Deliveries/
        // Show.vue, que deliberadamente no se lo muestra).
        $distance = $this->delivery->distance_km !== null ? round((float) $this->delivery->distance_km, 1).' km' : null;

        return (new WebPushMessage)
            ->title('Nueva entrega para recoger')
            ->body($distance
                ? "{$businessName} te ofrece una entrega a {$distance}. Tienes 30 segundos para responder."
                : "{$businessName} te ofrece una entrega. Tienes 30 segundos para responder.")
            ->icon('/icons/icon.svg')
            ->data([
                'url' => '/motorizado/entregas',
                'category' => 'incoming_delivery',
                'delivery_id' => $this->delivery->id,
            ])
            ->action('Ver', 'view');
    }
}
