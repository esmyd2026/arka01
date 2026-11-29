<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Calco de App\Models\FleetInvitation — ver migración
 * create_delivery_fleet_invitations_table. Sin la dirección 'referral' de
 * pasajeros (simplificación explícita del plan).
 */
class DeliveryFleetInvitation extends Model
{
    use HasFactory;

    protected $fillable = [
        'delivery_fleet_id',
        'courier_user_id',
        'invited_by',
        'initiated_by',
        'status',
        'message',
        'responded_at',
    ];

    protected $casts = [
        'responded_at' => 'datetime',
    ];

    public function deliveryFleet(): BelongsTo
    {
        return $this->belongsTo(DeliveryFleet::class);
    }

    public function courier(): BelongsTo
    {
        return $this->belongsTo(User::class, 'courier_user_id');
    }

    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }

    public function initiatedByCourier(): bool
    {
        return $this->initiated_by === 'courier';
    }

    /**
     * A quién le toca responder — el motorizado si fue el negocio quien
     * invitó, o el negocio (dueño de la flota) si fue el motorizado quien
     * pidió unirse. Ver App\Policies\DeliveryFleetInvitationPolicy::respond().
     */
    public function respondingPartyId(): int
    {
        return $this->initiatedByCourier() ? $this->deliveryFleet->business->user_id : $this->courier_user_id;
    }
}
