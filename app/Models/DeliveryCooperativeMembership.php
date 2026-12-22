<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Calco recortado de App\Models\CooperativeDriverMembership — vínculo entre
 * una cooperativa de motorizados y un courier, en cualquiera de las dos
 * direcciones (ver `initiated_by` indirecto: `invited_by_user_id` es
 * siempre quien inició, igual criterio que DeliveryFleetInvitation).
 */
class DeliveryCooperativeMembership extends Model
{
    use HasFactory;

    protected $fillable = [
        'delivery_cooperative_id',
        'courier_user_id',
        'invited_by_user_id',
        'status',
        'requests_disabled',
        'responded_at',
        'suspended_at',
        'ended_at',
    ];

    protected $casts = [
        'requests_disabled' => 'boolean',
        'responded_at' => 'datetime',
        'suspended_at' => 'datetime',
        'ended_at' => 'datetime',
    ];

    public function deliveryCooperative(): BelongsTo
    {
        return $this->belongsTo(DeliveryCooperative::class);
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_user_id');
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    public function isActive(): bool
    {
        return $this->status === 'accepted' && $this->ended_at === null;
    }

    /**
     * Quien tiene que aceptar/rechazar es siempre la OTRA parte de quien
     * inició — mismo criterio que DeliveryFleetInvitation::respondingPartyId().
     */
    public function respondingPartyId(): int
    {
        return $this->invited_by_user_id === $this->courier_user_id
            ? $this->deliveryCooperative->user_id
            : $this->courier_user_id;
    }
}
