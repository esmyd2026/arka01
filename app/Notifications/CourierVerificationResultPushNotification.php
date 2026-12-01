<?php

namespace App\Notifications;

use App\Models\CourierProfile;
use App\Notifications\Channels\FcmChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Calco de DriverVerificationResultPushNotification (lado pasajeros), con
 * una diferencia a propósito: acá SÍ va por FcmChannel además de WebPush
 * — pedido explícito del usuario ("que el teléfono suene y vibre"), porque
 * el motorizado se entera desde la app Flutter (no siempre con el
 * navegador abierto), a diferencia del conductor de pasajeros que recibía
 * este aviso con la web ya abierta.
 */
class CourierVerificationResultPushNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly CourierProfile $profile,
        private readonly bool $approved,
    ) {}

    public function via(object $notifiable): array
    {
        return [WebPushChannel::class, FcmChannel::class];
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        $reason = $this->profile->verification_rejection_reason
            ? " Motivo: {$this->profile->verification_rejection_reason}"
            : '';

        return (new WebPushMessage)
            ->title($this->approved ? '¡Ya eres parte de Arka01 Delivery!' : 'Revisa tu verificación')
            ->body($this->approved
                ? 'Tu perfil de motorizado fue aprobado. Ya puedes conectarte y empezar a recibir entregas.'
                : "No pudimos aprobar tus documentos.{$reason}")
            ->icon('/icons/icon.svg')
            ->data(['url' => route('courier.profile.edit')])
            ->action($this->approved ? 'Ir a mi perfil' : 'Revisar perfil', 'view');
    }
}
