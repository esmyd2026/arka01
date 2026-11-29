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
}
