<?php

namespace App\Models;

use App\Services\Geo\PointInPolygon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Zona de riesgo (vertical Delivery, Fase 8) — ver migración
 * create_delivery_zones_table. `polygon` es un array de puntos
 * [{lat,lng}, ...] en orden, al menos 3 — ver App\Services\Geo\PointInPolygon.
 */
class DeliveryZone extends Model
{
    protected $fillable = [
        'country_id',
        'city_id',
        'business_id',
        'delivery_cooperative_id',
        'name',
        'risk_level',
        'polygon',
        'blocks_delivery',
        'surcharge_percent',
        'is_active',
    ];

    protected $casts = [
        'polygon' => 'array',
        'blocks_delivery' => 'boolean',
        'surcharge_percent' => 'integer',
        'is_active' => 'boolean',
    ];

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function city(): BelongsTo
    {
        return $this->belongsTo(City::class);
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function deliveryCooperative(): BelongsTo
    {
        return $this->belongsTo(DeliveryCooperative::class);
    }

    public function containsPoint(float $lat, float $lng): bool
    {
        return PointInPolygon::contains($lat, $lng, $this->polygon);
    }
}
