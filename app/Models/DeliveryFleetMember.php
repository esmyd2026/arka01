<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Calco exacto de App\Models\FleetMember — ver migración
 * create_delivery_fleet_members_table.
 */
class DeliveryFleetMember extends Model
{
    use HasFactory;

    protected $fillable = [
        'delivery_fleet_id',
        'courier_user_id',
        'added_by',
        'joined_at',
        'left_at',
        'left_reason',
        'removed_by',
        'requests_disabled',
    ];

    protected $casts = [
        'joined_at' => 'datetime',
        'left_at' => 'datetime',
        'requests_disabled' => 'boolean',
    ];

    public function deliveryFleet(): BelongsTo
    {
        return $this->belongsTo(DeliveryFleet::class);
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_user_id');
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function removedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }

    public function isActive(): bool
    {
        return is_null($this->left_at);
    }
}
