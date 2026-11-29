<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fila append-only de un intento de entrega de webhook — ver migración
 * create_webhook_deliveries_table. Se crea siempre desde
 * App\Jobs\DispatchWebhookDelivery, éxito o fallo, nunca se actualiza.
 */
class WebhookDelivery extends Model
{
    protected $fillable = [
        'business_webhook_endpoint_id',
        'delivery_id',
        'event',
        'payload',
        'response_status',
        'attempt_number',
        'delivered_at',
        'failed_at',
    ];

    protected $casts = [
        'payload' => 'array',
        'delivered_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public function endpoint(): BelongsTo
    {
        return $this->belongsTo(BusinessWebhookEndpoint::class, 'business_webhook_endpoint_id');
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function wasSuccessful(): bool
    {
        return $this->delivered_at !== null;
    }
}
