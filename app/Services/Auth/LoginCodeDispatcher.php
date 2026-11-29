<?php

namespace App\Services\Auth;

use App\Mail\PhoneLoginCodeMail;
use App\Models\LoginCodeSetting;
use App\Models\User;
use App\Services\SmsVerificationSender;
use App\Services\WhatsAppVerificationSender;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Único punto donde se decide "a qué canal mandar el código de login" —
 * extraído de App\Http\Controllers\Auth\PhoneLoginController::sendCode()
 * (que antes tenía esta lógica hardcodeada: WhatsApp, y si fallaba,
 * email) para que la web Y la API móvil (Api\V1\PhoneLoginController)
 * usen exactamente la misma regla, nunca duplicada. Ahora configurable
 * desde /admin/integraciones/login-por-codigo (qué canales están
 * habilitados y en qué orden se intentan, ver App\Models\LoginCodeSetting).
 *
 * Mismo comportamiento de siempre si el admin no toca nada: WhatsApp
 * primero, email como respaldo — son los defaults de la tabla.
 */
class LoginCodeDispatcher
{
    /**
     * Pedido explícito del usuario ("coloquemos un código por default para
     * las pruebas antes de conectar alguna plataforma"): mientras ningún
     * canal esté configurado todavía, siempre el mismo código fijo — así se
     * puede probar sin mirar la respuesta cada vez (ej. a mano con curl).
     * Nunca pisa un código que sí se mandó por algún canal de verdad, y
     * solo se usa en debug (mismo criterio que `debug_code` en
     * Api\V1\PhoneLoginController::sendCode()).
     */
    public const DEFAULT_TEST_CODE = '123456';

    /**
     * `code` viaja siempre en el resultado, incluso si `sent` queda en
     * `false` (ningún canal configurado todavía) — pedido explícito del
     * usuario para poder probar el login antes de conectar un proveedor de
     * verdad (ver `debug_code` en Api\V1\PhoneLoginController::sendCode()).
     * Nunca lanza, nunca delata a qué canal se intentó mandar.
     *
     * @return array{sent: bool, code: string}
     */
    public static function dispatch(User $user): array
    {
        $code = $user->issueLoginCode();
        $settings = LoginCodeSetting::current();

        foreach ($settings->enabledChannelsInOrder() as $channel) {
            $sent = match ($channel) {
                'whatsapp' => WhatsAppVerificationSender::enabled() && WhatsAppVerificationSender::sendCode($user->phone, $code),
                'sms' => SmsVerificationSender::enabled() && SmsVerificationSender::sendCode($user->phone, $code),
                'email' => self::sendByEmail($user, $code),
                default => false,
            };

            if ($sent) {
                Log::info('Código de login enviado.', ['user_id' => $user->id, 'canal' => $channel]);

                return ['sent' => true, 'code' => $code];
            }
        }

        if (config('app.debug')) {
            $code = self::DEFAULT_TEST_CODE;
            $user->forceFill([
                'login_code' => Hash::make($code),
                'login_code_expires_at' => now()->addMinutes(10),
            ])->save();
        }

        return ['sent' => false, 'code' => $code];
    }

    private static function sendByEmail(User $user, string $code): bool
    {
        if (! $user->hasRealEmail()) {
            return false;
        }

        try {
            Mail::to($user->email)->send(new PhoneLoginCodeMail($user, $code));

            return true;
        } catch (\Throwable $exception) {
            Log::warning('No se pudo mandar el código de login por correo.', [
                'user_id' => $user->id,
                'error' => $exception->getMessage(),
            ]);

            return false;
        }
    }
}
