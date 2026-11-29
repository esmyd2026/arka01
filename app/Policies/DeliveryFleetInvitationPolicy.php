<?php

namespace App\Policies;

use App\Models\DeliveryFleetInvitation;
use App\Models\User;

/**
 * Calco de App\Policies\FleetInvitationPolicy — ver ahí el porqué completo.
 */
class DeliveryFleetInvitationPolicy
{
    public function respond(User $user, DeliveryFleetInvitation $invitation): bool
    {
        return $user->id === $invitation->respondingPartyId();
    }

    public function cancel(User $user, DeliveryFleetInvitation $invitation): bool
    {
        return $user->id === $invitation->invited_by;
    }
}
