<?php

namespace App\Models;

use App\Services\Haversine;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Reporte colaborativo de zona de riesgo (vertical Delivery) — ver la
 * migración create_courier_hazard_reports_table para el porqué de este
 * modelo frente a App\Models\DeliveryZone y App\Models\CourierRiskZone.
 */
class CourierHazardReport extends Model
{
    public const CATEGORIES = ['robbery', 'danger_zone', 'accident', 'police_control', 'road_closed', 'other'];

    public const SEVERITIES = ['low', 'medium', 'high'];

    /**
     * Horas que dura activo sin que nadie lo confirme de nuevo — más alto
     * cuanto más grave, igual criterio que el "¿sigue ahí?" de Waze: la
     * ventana se reinicia en cada confirmación (ver
     * App\Services\Delivery\CourierHazardReportRegistrar::confirm()).
     */
    public const TTL_HOURS = ['low' => 4, 'medium' => 8, 'high' => 12];

    /**
     * Si dismiss_count le saca esta diferencia a confirmations_count, el
     * reporte se desactiva de inmediato (remoción rápida por consenso).
     */
    public const DISMISS_THRESHOLD = 2;

    protected $fillable = [
        'reporter_user_id',
        'category',
        'severity',
        'lat',
        'lng',
        'confirmations_count',
        'dismiss_count',
        'expires_at',
        'is_active',
    ];

    protected $casts = [
        'lat' => 'float',
        'lng' => 'float',
        'confirmations_count' => 'integer',
        'dismiss_count' => 'integer',
        'expires_at' => 'datetime',
        'is_active' => 'boolean',
    ];

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }

    public function votes(): HasMany
    {
        return $this->hasMany(CourierHazardReportVote::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true)->where('expires_at', '>', now());
    }

    public function distanceKmTo(float $lat, float $lng): float
    {
        return Haversine::distanceKm($this->lat, $this->lng, $lat, $lng);
    }

    public function voteFrom(int $courierUserId): ?string
    {
        return $this->votes->firstWhere('courier_user_id', $courierUserId)?->vote;
    }
}
