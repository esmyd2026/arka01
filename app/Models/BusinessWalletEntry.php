<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Billetera de pagos Delivery (negocio ↔ plataforma) — calco directo de
 * App\Models\CooperativeWalletEntry. Una fila por entrega facturada (ver
 * App\Services\Delivery\DeliveryLifecycle::recordWalletEntries()), más las
 * filas que registra el admin cuando el negocio efectivamente le paga a la
 * plataforma (delivery_id null). El saldo nunca se guarda aparte, se
 * calcula sumando estas filas.
 */
class BusinessWalletEntry extends Model
{
    use HasFactory;

    protected $fillable = [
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
     * Saldo neto de un negocio con la plataforma — positivo significa que
     * el negocio le debe a la plataforma (pago periódico pendiente),
     * negativo no debería darse en la práctica (sería un pago registrado
     * de más), pero se calcula igual de simple por consistencia.
     */
    public static function balanceFor(int $businessId): float
    {
        $query = self::query()->where('business_id', $businessId);

        $businessOwes = (clone $query)->where('direction', 'business_owes_platform')->sum('amount');
        $businessPaid = (clone $query)->where('direction', 'business_paid_platform')->sum('amount');

        return round((float) $businessOwes - (float) $businessPaid, 2);
    }

    /** Saldo neto de TODOS los negocios de la plataforma de una sola vez (overview admin). */
    public static function totalBalance(): float
    {
        $businessOwes = self::query()->where('direction', 'business_owes_platform')->sum('amount');
        $businessPaid = self::query()->where('direction', 'business_paid_platform')->sum('amount');

        return round((float) $businessOwes - (float) $businessPaid, 2);
    }

    /**
     * @return array<int, float> business_id => balance
     */
    public static function balancesForBusinesses(Collection|array $businessIds): array
    {
        $businessIds = collect($businessIds)->unique()->values();
        if ($businessIds->isEmpty()) {
            return [];
        }

        $sums = self::query()
            ->whereIn('business_id', $businessIds)
            ->selectRaw('business_id, direction, SUM(amount) as total')
            ->groupBy('business_id', 'direction')
            ->get();

        return $businessIds->mapWithKeys(function (int $businessId) use ($sums) {
            $owes = (float) $sums->first(fn ($row) => (int) $row->business_id === $businessId && $row->direction === 'business_owes_platform')?->total;
            $paid = (float) $sums->first(fn ($row) => (int) $row->business_id === $businessId && $row->direction === 'business_paid_platform')?->total;

            return [$businessId => round($owes - $paid, 2)];
        })->all();
    }
}
