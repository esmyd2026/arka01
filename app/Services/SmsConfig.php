<?php

namespace App\Services;

use App\Models\LoginCodeSetting;

/**
 * Jerarquía única de dónde sale cada credencial de Twilio (SMS) — calco
 * exacto de App\Services\WhatsAppConfig: 1) lo que el admin configuró
 * desde /admin/integraciones/login-por-codigo, 2) si no hay nada ahí, el
 * respaldo de .env (config/services.php).
 */
class SmsConfig
{
    public static function accountSid(): ?string
    {
        return LoginCodeSetting::current()->twilio_account_sid ?: config('services.twilio.account_sid');
    }

    public static function authToken(): ?string
    {
        return LoginCodeSetting::current()->twilio_auth_token ?: config('services.twilio.auth_token');
    }

    public static function fromNumber(): ?string
    {
        return LoginCodeSetting::current()->twilio_from_number ?: config('services.twilio.from_number');
    }
}
