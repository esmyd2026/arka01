<?php

namespace App\Services\Delivery;

use App\Models\DeliveryCooperative;
use App\Models\DeliveryCooperativeMembership;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Ciclo de vida de un vínculo cooperativa-courier — calco recortado de
 * App\Services\Delivery\DeliveryFleetInvitationManager, adaptado a una sola
 * tabla (acá el estado de la invitación ES el estado del vínculo, ver
 * create_delivery_cooperative_memberships_table).
 */
class DeliveryCooperativeMembershipManager
{
    public function invite(DeliveryCooperative $cooperative, int $courierUserId, int $invitedByUserId): DeliveryCooperativeMembership
    {
        $existing = DeliveryCooperativeMembership::query()
            ->where('delivery_cooperative_id', $cooperative->id)
            ->where('courier_user_id', $courierUserId)
            ->first();

        if ($existing && $existing->isActive()) {
            throw ValidationException::withMessages(['courier_user_id' => 'Ya es parte de esta cooperativa.']);
        }

        if ($existing && $existing->status === 'pending') {
            throw ValidationException::withMessages(['courier_user_id' => 'Ya hay una invitación pendiente entre estas dos cuentas.']);
        }

        return DeliveryCooperativeMembership::query()->updateOrCreate(
            ['delivery_cooperative_id' => $cooperative->id, 'courier_user_id' => $courierUserId],
            [
                'invited_by_user_id' => $invitedByUserId,
                'status' => 'pending',
                'responded_at' => null,
                'suspended_at' => null,
                'ended_at' => null,
            ],
        );
    }

    public function requestToJoin(User $courier, int $cooperativeId): DeliveryCooperativeMembership
    {
        $cooperative = DeliveryCooperative::findOrFail($cooperativeId);

        return $this->invite($cooperative, $courier->id, $courier->id);
    }

    public function accept(DeliveryCooperativeMembership $membership): void
    {
        if ($membership->status !== 'pending') {
            throw ValidationException::withMessages(['membership' => 'Esa invitación ya no está pendiente.']);
        }

        $membership->update(['status' => 'accepted', 'responded_at' => now()]);
    }

    public function reject(DeliveryCooperativeMembership $membership): void
    {
        if ($membership->status !== 'pending') {
            throw ValidationException::withMessages(['membership' => 'Esa invitación ya no está pendiente.']);
        }

        $membership->update(['status' => 'rejected', 'responded_at' => now()]);
    }

    public function cancel(DeliveryCooperativeMembership $membership): void
    {
        if ($membership->status !== 'pending') {
            throw ValidationException::withMessages(['membership' => 'Esa invitación ya fue respondida, no se puede cancelar.']);
        }

        $membership->update(['status' => 'cancelled', 'responded_at' => now()]);
    }

    public function leave(DeliveryCooperativeMembership $membership, User $actingUser): void
    {
        abort_unless($membership->courier_user_id === $actingUser->id, 403);

        if (! $membership->isActive()) {
            throw ValidationException::withMessages(['membership' => 'Ya no forma parte de esa cooperativa.']);
        }

        $membership->update(['status' => 'removed', 'ended_at' => now()]);
    }

    /**
     * Pausar/reanudar ofertas de ESTA cooperativa puntual sin salir de ella
     * — pedido explícito del usuario ("un motorizado puede pertenecer a
     * varias cooperativas... si pone las de una, le va a llegar solo las de
     * una"). Calco exacto de DeliveryFleetInvitationManager::toggleRequests().
     */
    public function toggleRequests(DeliveryCooperativeMembership $membership, User $actingUser): void
    {
        abort_unless($membership->courier_user_id === $actingUser->id, 403);

        $membership->update(['requests_disabled' => ! $membership->requests_disabled]);
    }

    public function suspend(DeliveryCooperativeMembership $membership): void
    {
        $membership->forceFill(['status' => 'suspended', 'suspended_at' => now()])->save();
    }

    public function reactivate(DeliveryCooperativeMembership $membership): void
    {
        $membership->forceFill(['status' => 'accepted', 'suspended_at' => null])->save();
    }

    public function remove(DeliveryCooperativeMembership $membership): void
    {
        $membership->forceFill(['status' => 'removed', 'ended_at' => now(), 'suspended_at' => null])->save();
    }
}
