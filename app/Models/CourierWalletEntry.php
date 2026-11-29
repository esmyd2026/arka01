<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Billetera de pagos Delivery (motorizado ↔ plataforma) — calco directo de
 * App\Models\CooperativeWalletEntry. Una fila por entrega liquidada (ver
 * App\Services\Delivery\DeliveryLifecycle::recordWalletEntries()), más las
 * filas de liquidación manual que registra el admin cuando efectivamente
 * le transfiere al motorizado (delivery_id null). El saldo nunca se guarda
 * aparte, se calcula sumando estas filas — mismo criterio que
 * CooperativeWalletEntry::balanceFor().
 */
class CourierWalletEntry extends Model
{
    use HasFactory;

    protected $fillable = [
        'courier_user_id',
        'business_id',
        'delivery_id',
        'direction',
        'amount',
        'note',
        'created_by_user_id',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
    ];

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_user_id');
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function delivery(): BelongsTo
    {
        return $this->belongsTo(Delivery::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Saldo neto de un motorizado con la plataforma — positivo significa
     * que el motorizado le debe a la plataforma (cobró efectivo de más),
     * negativo significa que la plataforma le debe al motorizado (le falta
     * pagarle). Mismo signo que CooperativeWalletEntry::balanceFor().
     */
    public static function balanceFor(int $courierUserId): float
    {
        $query = self::query()->where('courier_user_id', $courierUserId);

        $courierOwes = (clone $query)->where('direction', 'courier_owes_platform')->sum('amount');
        $platformOwes = (clone $query)->where('direction', 'platform_owes_courier')->sum('amount');

        return round((float) $courierOwes - (float) $platformOwes, 2);
    }

    /** Saldo neto de TODOS los motorizados de la plataforma de una sola vez (overview admin). */
    public static function totalBalance(): float
    {
        $courierOwes = self::query()->where('direction', 'courier_owes_platform')->sum('amount');
        $platformOwes = self::query()->where('direction', 'platform_owes_courier')->sum('amount');

        return round((float) $courierOwes - (float) $platformOwes, 2);
    }

    /**
     * Saldo neto por motorizado, para varios motorizados de una sola vez —
     * mismo motivo que CooperativeWalletEntry::balancesForDrivers() (una
     * pantalla de overview no puede hacer una consulta por fila).
     *
     * @return array<int, float> courier_user_id => balance
     */
    public static function balancesForCouriers(Collection|array $courierUserIds): array
    {
        $courierUserIds = collect($courierUserIds)->unique()->values();
        if ($courierUserIds->isEmpty()) {
            return [];
        }

        $sums = self::query()
            ->whereIn('courier_user_id', $courierUserIds)
            ->selectRaw('courier_user_id, direction, SUM(amount) as total')
            ->groupBy('courier_user_id', 'direction')
            ->get();

        return $courierUserIds->mapWithKeys(function (int $courierId) use ($sums) {
            $owes = (float) $sums->first(fn ($row) => (int) $row->courier_user_id === $courierId && $row->direction === 'courier_owes_platform')?->total;
            $owed = (float) $sums->first(fn ($row) => (int) $row->courier_user_id === $courierId && $row->direction === 'platform_owes_courier')?->total;

            return [$courierId => round($owes - $owed, 2)];
        })->all();
    }
}
