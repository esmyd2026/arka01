<?php

namespace App\Policies;

use App\Models\DeliveryFleet;
use App\Models\User;

/**
 * Calco de App\Policies\FleetPolicy — solo el negocio dueño de la flota
 * puede verla y administrarla.
 */
class DeliveryFleetPolicy
{
    public function view(User $user, DeliveryFleet $fleet): bool
    {
        return $user->id === $fleet->business->user_id;
    }

    public function update(User $user, DeliveryFleet $fleet): bool
    {
        return $user->id === $fleet->business->user_id;
    }

    public function delete(User $user, DeliveryFleet $fleet): bool
    {
        return $user->id === $fleet->business->user_id;
    }
}
