<?php

namespace App\Models;

use App\Services\Geo\PointInPolygon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Zona personal de un motorizado (vertical Delivery) — pedido explícito
 * del usuario: "que los motorizados creen sus propias zonas de riesgo".
 * A diferencia de App\Models\DeliveryZone (negocio/cooperativa/admin), acá
 * NO hay risk_level/blocks_delivery/surcharge_percent: es un filtro
 * personal, nunca cambia el precio ni bloquea la entrega para nadie más —
 * ver App\Services\Delivery\DeliveryDispatchCandidates, que la usa para no
 * ofrecerle a este motorizado puntual una entrega cuyo origen o destino
 * caiga en su propia zona.
 */
class CourierRiskZone extends Model
{
    protected $fillable = [
        'courier_user_id',
        'name',
        'polygon',
        'is_active',
    ];

    protected $casts = [
        'polygon' => 'array',
        'is_active' => 'boolean',
    ];

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_user_id');
    }

    public function containsPoint(float $lat, float $lng): bool
    {
        return PointInPolygon::contains($lat, $lng, $this->polygon);
    }

    /** @param  array{lat: float, lng: float}[]  $points  puntos origen/destino a evaluar */
    public static function excludesCourier(int $courierUserId, array $points): bool
    {
        $zones = static::query()
            ->where('courier_user_id', $courierUserId)
            ->where('is_active', true)
            ->get();

        if ($zones->isEmpty()) {
            return false;
        }

        foreach ($points as $point) {
            foreach ($zones as $zone) {
                if ($zone->containsPoint($point['lat'], $point['lng'])) {
                    return true;
                }
            }
        }

        return false;
    }
}
