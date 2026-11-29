<?php

namespace App\Policies;

use App\Models\DeliveryCooperativeMembership;
use App\Models\User;

/**
 * Calco de App\Policies\DeliveryFleetInvitationPolicy — ver ahí el porqué
 * completo. Misma regla en ambas direcciones (la cooperativa invita al
 * courier, o el courier le pide unirse).
 */
class DeliveryCooperativeMembershipPolicy
{
    public function respond(User $user, DeliveryCooperativeMembership $membership): bool
    {
        return $user->id === $membership->respondingPartyId();
    }

    public function cancel(User $user, DeliveryCooperativeMembership $membership): bool
    {
        return $user->id === $membership->invited_by_user_id;
    }

    public function manage(User $user, DeliveryCooperativeMembership $membership): bool
    {
        return $user->id === $membership->deliveryCooperative->user_id;
    }
}
