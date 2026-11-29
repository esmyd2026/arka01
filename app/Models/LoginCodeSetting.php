<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * Fila única con la configuración de canales del login por código (pedido
 * explícito del usuario: WhatsApp/SMS/email configurables desde
 * /admin/integraciones/login-por-codigo) — mismo patrón singleton
 * cacheado que App\Models\WhatsAppSetting.
 */
class LoginCodeSetting extends Model
{
    use HasFactory;

    private const CACHE_KEY = 'login_code_settings.current';

    protected $fillable = [
        'whatsapp_enabled',
        'sms_enabled',
        'email_enabled',
        'channel_priority',
        'bypass_verification_enabled',
        'twilio_account_sid',
        'twilio_auth_token',
        'twilio_from_number',
        'updated_by',
    ];

    protected $casts = [
        'whatsapp_enabled' => 'boolean',
        'sms_enabled' => 'boolean',
        'email_enabled' => 'boolean',
        'channel_priority' => 'array',
        'bypass_verification_enabled' => 'boolean',
        'twilio_account_sid' => 'encrypted',
        'twilio_auth_token' => 'encrypted',
    ];

    protected $hidden = [
        'twilio_account_sid',
        'twilio_auth_token',
    ];

    public static function current(): self
    {
        return Cache::remember(self::CACHE_KEY, now()->addHour(), fn () => self::query()->firstOrFail());
    }

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget(self::CACHE_KEY));
        static::deleted(fn () => Cache::forget(self::CACHE_KEY));
    }

    /** Canales habilitados, en el orden configurado — salta cualquier nombre inválido que haya quedado guardado. */
    public function enabledChannelsInOrder(): array
    {
        $enabled = [
            'whatsapp' => $this->whatsapp_enabled,
            'sms' => $this->sms_enabled,
            'email' => $this->email_enabled,
        ];

        return collect($this->channel_priority ?? ['whatsapp', 'sms', 'email'])
            ->filter(fn ($channel) => $enabled[$channel] ?? false)
            ->values()
            ->all();
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
