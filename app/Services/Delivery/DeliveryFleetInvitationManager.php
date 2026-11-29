<?php

namespace App\Services\Delivery;

use App\Models\Business;
use App\Models\DeliveryFleet;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use App\Notifications\DeliveryFleetInvitationPushNotification;
use Illuminate\Validation\ValidationException;

/**
 * Ciclo de vida de una invitación/solicitud de flota de delivery — calco
 * recortado de App\Services\Fleet\FleetInvitationCreator +
 * FleetInvitationManager, consolidados en una sola clase porque esta
 * versión no tiene plan de cupos, auto-aceptación, anti-captura de
 * cooperativa ni "recomendar mi flota" (simplificación explícita del plan
 * — ninguna de esas reglas de pasajeros aplica a Delivery en esta ronda).
 */
class DeliveryFleetInvitationManager
{
    public function invite(DeliveryFleet $fleet, int $courierUserId, int $invitedByUserId, string $initiatedBy, ?string $message): DeliveryFleetInvitation
    {
        $alreadyMember = $fleet->activeMembers()->where('courier_user_id', $courierUserId)->exists();

        if ($alreadyMember) {
            throw ValidationException::withMessages(['courier_user_id' => 'Ya es parte de esta flota.']);
        }

        $alreadyInvited = $fleet->invitations()
            ->where('courier_user_id', $courierUserId)
            ->where('status', 'pending')
            ->exists();

        if ($alreadyInvited) {
            throw ValidationException::withMessages(['courier_user_id' => 'Ya hay una invitación pendiente entre estas dos cuentas.']);
        }

        $invitation = DeliveryFleetInvitation::query()->create([
            'delivery_fleet_id' => $fleet->id,
            'courier_user_id' => $courierUserId,
            'invited_by' => $invitedByUserId,
            'initiated_by' => $initiatedBy,
            'message' => $message,
            'status' => 'pending',
        ]);

        // A quién le toca responder es quien se entera — el motorizado si
        // invitó el negocio, o el dueño de la flota si fue el motorizado
        // quien pidió unirse (pedido explícito del usuario: antes esta
        // invitación se creaba sin avisarle a nadie).
        $recipient = $invitation->initiatedByCourier()
            ? $fleet->business->user
            : User::find($courierUserId);

        $recipient?->notify(new DeliveryFleetInvitationPushNotification($invitation));

        return $invitation;
    }

    /**
     * El motorizado le pide unirse a un negocio puntual — misma tabla,
     * misma regla de duplicados, dirección opuesta. Si el negocio todavía
     * no tiene ninguna flota propia, se le crea la primera acá mismo.
     */
    public function requestToJoin(User $courier, int $businessId, ?string $message): DeliveryFleetInvitation
    {
        $fleet = Business::findOrFail($businessId)->primaryDeliveryFleet();

        return $this->invite($fleet, $courier->id, $courier->id, 'courier', $message);
    }

    public function accept(DeliveryFleetInvitation $invitation): void
    {
        if ($invitation->status !== 'pending') {
            throw ValidationException::withMessages(['invitation' => 'Esa invitación ya no está pendiente.']);
        }

        $invitation->update(['status' => 'accepted', 'responded_at' => now()]);

        DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $invitation->delivery_fleet_id,
            'courier_user_id' => $invitation->courier_user_id,
            'added_by' => $invitation->deliveryFleet->business->user_id,
            'joined_at' => now(),
        ]);
    }

    public function reject(DeliveryFleetInvitation $invitation): void
    {
        if ($invitation->status !== 'pending') {
            throw ValidationException::withMessages(['invitation' => 'Esa invitación ya no está pendiente.']);
        }

        $invitation->update(['status' => 'rejected', 'responded_at' => now()]);
    }

    public function cancel(DeliveryFleetInvitation $invitation): void
    {
        if ($invitation->status !== 'pending') {
            throw ValidationException::withMessages(['invitation' => 'Esa invitación ya fue respondida, no se puede cancelar.']);
        }

        $invitation->update(['status' => 'cancelled', 'responded_at' => now()]);
    }

    public function leave(DeliveryFleetMember $member, User $actingUser): void
    {
        abort_unless($member->courier_user_id === $actingUser->id, 403);

        if (! $member->isActive()) {
            throw ValidationException::withMessages(['member' => 'Ya no forma parte de esa flota.']);
        }

        $member->update(['left_at' => now(), 'left_reason' => 'courier_left']);
    }

    public function toggleRequests(DeliveryFleetMember $member, User $actingUser): void
    {
        abort_unless($member->courier_user_id === $actingUser->id, 403);

        $member->update(['requests_disabled' => ! $member->requests_disabled]);
    }
}
