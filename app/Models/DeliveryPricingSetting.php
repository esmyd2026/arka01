<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Tarifa de delivery (vertical Delivery, Fase 7) — ver migración
 * create_delivery_pricing_settings_table para el porqué de la jerarquía de
 * tres niveles. Sin cache propio (a diferencia de App\Models\PricingSetting,
 * que se consulta decenas de veces por carrera bajo carga real) — acá se
 * resuelve una sola vez por cotización, no hace falta todavía.
 */
class DeliveryPricingSetting extends Model
{
    protected $fillable = [
        'country_id',
        'business_id',
        'delivery_cooperative_id',
        'rate_per_km',
        'max_distance_km',
        'minimum_fare',
        'base_fee',
        'night_surcharge_percent',
        'night_starts_at',
        'night_ends_at',
    ];

    protected $casts = [
        'rate_per_km' => 'decimal:2',
        'max_distance_km' => 'decimal:2',
        'minimum_fare' => 'decimal:2',
        'base_fee' => 'decimal:2',
        'night_surcharge_percent' => 'integer',
        'night_starts_at' => 'integer',
        'night_ends_at' => 'integer',
    ];

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function deliveryCooperative(): BelongsTo
    {
        return $this->belongsTo(DeliveryCooperative::class);
    }
}
