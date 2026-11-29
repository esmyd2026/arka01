<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LoginCodeSetting;
use App\Services\AdminAuditLogger;
use App\Services\WhatsAppVerificationSender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Configuración → Integraciones → Login por código (pedido explícito del
 * usuario: que el canal del código de login — WhatsApp/SMS/email — sea
 * configurable desde acá en vez de estar hardcodeado). Calco del patrón
 * de Admin\WhatsAppSettingController (campos sensibles nunca viajan al
 * frontend, solo si están "configurados" o no).
 */
class LoginCodeSettingController extends Controller
{
    private const SENSITIVE_FIELDS = ['twilio_account_sid', 'twilio_auth_token'];

    private const ALL_FIELDS = [
        'whatsapp_enabled', 'sms_enabled', 'email_enabled', 'channel_priority',
        'bypass_verification_enabled',
        'twilio_account_sid', 'twilio_auth_token', 'twilio_from_number',
    ];

    public function edit(): Response
    {
        $settings = LoginCodeSetting::current();

        return Inertia::render('Admin/Integrations/LoginCode', [
            'settings' => [
                'whatsapp_enabled' => $settings->whatsapp_enabled,
                'sms_enabled' => $settings->sms_enabled,
                'email_enabled' => $settings->email_enabled,
                'channel_priority' => $settings->channel_priority,
                'bypass_verification_enabled' => $settings->bypass_verification_enabled,
                'has_twilio_account_sid' => filled($settings->twilio_account_sid),
                'has_twilio_auth_token' => filled($settings->twilio_auth_token),
                'twilio_from_number' => $settings->twilio_from_number,
                'updated_at' => $settings->updated_at?->toIso8601String(),
                'updated_by_name' => $settings->updatedBy?->name,
            ],
            // Para que la pantalla pueda explicar por qué un canal
            // "habilitado" igual no manda nada (ej. WhatsApp habilitado
            // pero sin token cargado todavía).
            'channelsReady' => [
                'whatsapp' => WhatsAppVerificationSender::enabled(),
                'sms' => filled($settings->twilio_account_sid) || filled(config('services.twilio.account_sid')),
                'email' => true,
            ],
            'envFallback' => [
                'has_twilio_account_sid' => filled(config('services.twilio.account_sid')),
                'has_twilio_auth_token' => filled(config('services.twilio.auth_token')),
                'twilio_from_number' => config('services.twilio.from_number'),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'whatsapp_enabled' => ['sometimes', 'boolean'],
            'sms_enabled' => ['sometimes', 'boolean'],
            'email_enabled' => ['sometimes', 'boolean'],
            'bypass_verification_enabled' => ['sometimes', 'boolean'],
            'channel_priority' => ['sometimes', 'array'],
            'channel_priority.*' => ['string', Rule::in(['whatsapp', 'sms', 'email'])],
            'twilio_account_sid' => ['nullable', 'string', 'max:255'],
            'twilio_auth_token' => ['nullable', 'string', 'max:255'],
            'twilio_from_number' => ['nullable', 'string', 'max:20'],
        ]);

        $settings = LoginCodeSetting::current();
        $before = $settings->only(self::ALL_FIELDS);

        foreach (self::SENSITIVE_FIELDS as $key) {
            if (blank($validated[$key] ?? null)) {
                unset($validated[$key]);
            }
        }

        $validated['updated_by'] = $request->user()->id;
        $settings->update($validated);

        AdminAuditLogger::log(
            adminUserId: $request->user()->id,
            action: 'login_code_settings.update',
            module: 'integrations',
            oldValue: $before,
            newValue: $settings->fresh()->only(self::ALL_FIELDS),
            sensitiveKeys: self::SENSITIVE_FIELDS,
        );

        return back()->with('status', 'Configuración de login por código actualizada.');
    }
}
