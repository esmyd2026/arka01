<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Flota de confianza de un Negocio (vertical Delivery) — calco exacto de
 * App\Models\Fleet, ver migración create_delivery_fleets_table.
 */
class DeliveryFleet extends Model
{
    use HasFactory;

    protected $fillable = [
        'business_id',
        'name',
        'courier_pay_rate_per_km',
    ];

    protected $casts = [
        'courier_pay_rate_per_km' => 'decimal:2',
    ];

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(DeliveryFleetInvitation::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(DeliveryFleetMember::class);
    }

    public function activeMembers(): HasMany
    {
        return $this->members()->whereNull('left_at');
    }

    public function activeMemberCount(): int
    {
        return $this->activeMembers()->count();
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    public function isActiveMember(int $courierUserId): bool
    {
        return $this->activeMembers()
            ->where('courier_user_id', $courierUserId)
            ->where('requests_disabled', false)
            ->exists();
    }
}
