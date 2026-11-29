<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Fila append-only de la trazabilidad de una entrega — ver
 * create_delivery_events_table para el porqué. Se crea siempre desde
 * App\Services\Delivery\DeliveryLifecycle, nunca se actualiza ni se borra.
 */
class DeliveryEvent extends Model
{
    use HasFactory;

    protected $fillable = [
        'delivery_id',
        'event',
        'caused_by_user_id',
        'lat',
        'lng',
        'meta',
    ];

    protected $casts = [
        'lat' => 'decimal:7',
        'lng' => 'decimal:7',
        'meta' => 'array',
    ];

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function causedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'caused_by_user_id');
    }
}
