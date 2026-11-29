<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Código de login por SMS vía Twilio — calco de
 * App\Services\WhatsAppVerificationSender, pero contra la API REST simple
 * de Twilio (Basic Auth + form POST, sin el SDK: una sola llamada no
 * justifica una dependencia nueva). Canal de respaldo, ver
 * App\Services\Auth\LoginCodeDispatcher.
 *
 * Si no está configurado (sin credenciales en el panel admin ni en
 * .env), simplemente no se manda nada — mismo criterio que WhatsApp,
 * nunca bloquea al usuario por una integración a medio configurar.
 */
class SmsVerificationSender
{
    public static function enabled(): bool
    {
        return filled(SmsConfig::accountSid()) && filled(SmsConfig::authToken()) && filled(SmsConfig::fromNumber());
    }

    /**
     * @param  string  $phoneE164  Ej. "+593991234567"
     */
    public static function sendCode(string $phoneE164, string $code): bool
    {
        if (! self::enabled()) {
            return false;
        }

        try {
            $response = Http::asForm()
                ->withBasicAuth(SmsConfig::accountSid(), SmsConfig::authToken())
                ->connectTimeout(3)
                ->timeout(8)
                ->retry(1, 200)
                ->post("https://api.twilio.com/2010-04-01/Accounts/".SmsConfig::accountSid().'/Messages.json', [
                    'To' => $phoneE164,
                    'From' => SmsConfig::fromNumber(),
                    'Body' => "Tu código de acceso a Arka01 es {$code}. Vence en 10 minutos.",
                ]);
        } catch (Throwable $exception) {
            Log::warning('No se pudo conectar con Twilio para enviar el código por SMS.', [
                'exception' => $exception::class,
            ]);

            SystemEventLogger::log(
                eventType: 'sms_verification_unavailable',
                module: 'sms',
                message: 'Twilio no estuvo disponible para enviar un código de verificación.',
                severity: 'error',
                context: ['exception' => $exception::class],
                channel: 'sms',
            );

            return false;
        }

        if ($response->failed()) {
            Log::warning('No se pudo enviar el código de verificación por SMS.', [
                'status' => $response->status(),
                'provider_error_code' => $response->json('code'),
            ]);

            SystemEventLogger::log(
                eventType: 'sms_verification_send_failed',
                module: 'sms',
                message: 'Twilio rechazó el envío de un código de verificación.',
                severity: 'error',
                context: ['status' => $response->status(), 'provider_error_code' => $response->json('code')],
                channel: 'sms',
                providerErrorCode: (string) $response->status(),
            );
        }

        return $response->successful();
    }
}
