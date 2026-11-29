<?php

namespace App\Notifications;

use App\Models\DeliveryFleetInvitation;
use App\Notifications\Channels\FcmChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Aviso push de "te invitaron a una flota de delivery" o "un motorizado
 * quiere unirse a tu flota" — calco de App\Notifications\FleetInvitationPushNotification
 * (lado pasajeros), sin la dirección 'referral' (DeliveryFleetInvitationManager
 * no la tiene). Hasta ahora esta invitación se creaba sin avisar a nadie
 * (ver el comentario histórico en DeliveryFleetInvitationManager) — el
 * negocio invitaba y el motorizado nunca se enteraba salvo que entrara a
 * revisar su perfil a mano.
 */
class DeliveryFleetInvitationPushNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(private readonly DeliveryFleetInvitation $invitation) {}

    /**
     * @return array<int, string>
     */
    public function via($notifiable): array
    {
        return [WebPushChannel::class, FcmChannel::class];
    }

    public function toWebPush($notifiable, $notification): WebPushMessage
    {
        if ($this->invitation->initiatedByCourier()) {
            return (new WebPushMessage)
                ->title('Un motorizado quiere unirse a tu flota')
                ->body("{$this->invitation->courier->name} te mandó una solicitud para unirse a tu flota de delivery.")
                ->icon('/icons/icon.svg')
                ->data(['url' => '/negocio/flota'])
                ->action('Ver', 'view');
        }

        $businessName = $this->invitation->deliveryFleet->business->name;

        return (new WebPushMessage)
            ->title('Nueva invitación a una flota de delivery')
            ->body("{$businessName} te invitó a su flota de delivery.")
            ->icon('/icons/icon.svg')
            ->data(['url' => '/motorizado/flotas'])
            ->action('Ver', 'view');
    }
}
