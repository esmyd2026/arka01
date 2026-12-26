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
        'rate_tiers',
        'max_distance_km',
        'coverage_radius_km',
        'minimum_fare',
        'base_fee',
        'night_surcharge_percent',
        'night_starts_at',
        'night_ends_at',
    ];

    protected $casts = [
        'rate_per_km' => 'decimal:2',
        'rate_tiers' => 'array',
        'max_distance_km' => 'decimal:2',
        'coverage_radius_km' => 'decimal:2',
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

    /**
     * Pedido explícito del usuario: "la tabla... los rangos por
     * kilómetro... y si el tramo no existe toma el cálculo por costo por
     * km" — a diferencia de App\Models\DeliveryCooperative::priceForDistance()
     * (que exige una tabla continua, sin huecos, con el último tramo
     * siempre abierto), acá un hueco es válido a propósito: esta entrega
     * simplemente no tiene precio por tabla y DeliveryQuoteCalculator cae
     * al `rate_per_km` plano de siempre. Mismo formato de tramo
     * ({from_km, to_km, price}, precio plano del tramo, nunca por km
     * dentro de él) y misma prioridad (null = "no hay tabla o no cubre
     * esta distancia").
     */
    public function priceForDistance(float $distanceKm): ?float
    {
        if (empty($this->rate_tiers)) {
            return null;
        }

        foreach ($this->rate_tiers as $tier) {
            $from = (float) $tier['from_km'];
            $to = isset($tier['to_km']) && $tier['to_km'] !== null ? (float) $tier['to_km'] : null;

            if ($distanceKm >= $from && ($to === null || $distanceKm < $to)) {
                return (float) $tier['price'];
            }
        }

        return null;
    }
}
