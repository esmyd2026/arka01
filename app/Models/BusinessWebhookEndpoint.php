<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * Destino de webhooks salientes de un negocio — ver migración
 * create_business_webhook_endpoints_table.
 */
class BusinessWebhookEndpoint extends Model
{
    protected $fillable = [
        'business_id',
        'url',
        'secret',
        'events',
        'is_active',
    ];

    protected $casts = [
        'events' => 'array',
        'is_active' => 'boolean',
    ];

    protected $hidden = ['secret'];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    /** null = suscrito a todos los eventos. */
    public function isSubscribedTo(string $event): bool
    {
        return $this->events === null || in_array($event, $this->events, true);
    }

    public static function generateSecret(): string
    {
        return Str::random(48);
    }

    /**
     * Firma de HMAC-SHA256 que el negocio verifica del otro lado (ver
     * X-Webhook-Signature) — un solo lugar para calcularla, usado tanto por
     * el envío real (App\Jobs\DispatchWebhookDelivery) como por el botón
     * "Probar webhook" (BusinessWebhookController::test()), para que nunca
     * puedan quedar desincronizados.
     */
    public function sign(string $body): string
    {
        return 'sha256='.hash_hmac('sha256', $body, $this->secret);
    }
}
