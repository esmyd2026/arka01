<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Cotización de una entrega (vertical Delivery, Fase 7) — ver migración
 * create_delivery_quotes_table. Se crea desde
 * App\Services\Delivery\DeliveryQuoteCalculator, nunca se actualiza.
 */
class DeliveryQuote extends Model
{
    use HasFactory;

    protected $fillable = [
        'business_id',
        'business_branch_id',
        'origin_lat',
        'origin_lng',
        'origin_address',
        'destination_lat',
        'destination_lng',
        'destination_address',
        'distance_km',
        'base_price',
        'night_surcharge',
        'risk_surcharge',
        'total_price',
        'breakdown',
        'expires_at',
    ];

    protected $casts = [
        'origin_lat' => 'decimal:7',
        'origin_lng' => 'decimal:7',
        'destination_lat' => 'decimal:7',
        'destination_lng' => 'decimal:7',
        'distance_km' => 'decimal:2',
        'base_price' => 'decimal:2',
        'night_surcharge' => 'decimal:2',
        'risk_surcharge' => 'decimal:2',
        'total_price' => 'decimal:2',
        'breakdown' => 'array',
        'expires_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (DeliveryQuote $quote) {
            $quote->public_id ??= (string) Str::uuid();
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(BusinessBranch::class, 'business_branch_id');
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
