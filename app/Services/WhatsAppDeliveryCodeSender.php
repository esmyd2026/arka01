<?php

namespace App\Services;

use App\Models\Delivery;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Código de confirmación de entrega por WhatsApp (vertical Delivery) — calco
 * de WhatsAppVerificationSender: usa la API oficial de WhatsApp Cloud (Meta)
 * con una plantilla pre-aprobada distinta (WhatsAppConfig::deliveryCodeTemplate()),
 * nunca la misma que la de verificación de teléfono — cada plantilla de Meta
 * tiene un propósito fijo. Se manda cuando la entrega pasa a 'in_transit'
 * (ver DeliveryLifecycle::advance()): el motorizado ya va en camino con el
 * paquete, es el momento natural para que el destinatario tenga su código a
 * mano. Si falla o no está configurado, no bloquea nada — el destinatario
 * también puede ver su código en el link público de seguimiento (ver
 * PublicDeliveryTrackingController::publicPayload()).
 */
class WhatsAppDeliveryCodeSender
{
    private const TEMPLATE_LANGUAGE = 'es_EC';

    public static function enabled(): bool
    {
        return filled(WhatsAppConfig::token()) && filled(WhatsAppConfig::phoneNumberId()) && filled(WhatsAppConfig::deliveryCodeTemplate());
    }

    public static function send(Delivery $delivery): bool
    {
        if (! self::enabled() || blank($delivery->recipient_phone) || blank($delivery->delivery_code)) {
            return false;
        }

        try {
            $response = Http::withToken(WhatsAppConfig::token())
                ->connectTimeout(3)
                ->timeout(8)
                ->retry(1, 200)
                ->post('https://graph.facebook.com/v20.0/'.WhatsAppConfig::phoneNumberId().'/messages', [
                    'messaging_product' => 'whatsapp',
                    'to' => ltrim($delivery->recipient_phone, '+'),
                    'type' => 'template',
                    'template' => [
                        'name' => WhatsAppConfig::deliveryCodeTemplate(),
                        'language' => ['code' => self::TEMPLATE_LANGUAGE],
                        'components' => [
                            [
                                'type' => 'body',
                                'parameters' => [['type' => 'text', 'text' => $delivery->delivery_code]],
                            ],
                        ],
                    ],
                ]);
        } catch (Throwable $exception) {
            Log::warning('No se pudo conectar con WhatsApp para enviar el código de entrega.', [
                'delivery_id' => $delivery->id,
                'exception' => $exception::class,
            ]);

            SystemEventLogger::log(
                eventType: 'whatsapp_delivery_code_unavailable',
                module: 'whatsapp',
                message: 'WhatsApp no estuvo disponible para enviar un código de entrega.',
                severity: 'error',
                context: ['delivery_id' => $delivery->id, 'exception' => $exception::class],
                channel: 'whatsapp',
            );

            return false;
        }

        if ($response->failed()) {
            Log::warning('No se pudo enviar el código de entrega por WhatsApp.', [
                'delivery_id' => $delivery->id,
                'status' => $response->status(),
                'provider_error_code' => $response->json('error.code'),
                'template' => WhatsAppConfig::deliveryCodeTemplate(),
            ]);

            SystemEventLogger::log(
                eventType: 'whatsapp_delivery_code_send_failed',
                module: 'whatsapp',
                message: 'WhatsApp rechazó el envío de un código de entrega.',
                severity: 'error',
                context: [
                    'delivery_id' => $delivery->id,
                    'status' => $response->status(),
                    'provider_error_code' => $response->json('error.code'),
                    'template' => WhatsAppConfig::deliveryCodeTemplate(),
                ],
                channel: 'whatsapp',
                providerErrorCode: (string) $response->status(),
            );
        }

        return $response->successful();
    }
}
