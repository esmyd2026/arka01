<?php

namespace Tests\Feature\Business;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\DeliveryFleet;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use App\Notifications\DeliveryFleetInvitationPushNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Flota de confianza de un negocio (vertical Delivery, Fase 3) — calco
 * recortado de los tests de FleetInvitationController del lado de pasajeros,
 * en las dos direcciones posibles (invita el negocio / pide unirse el
 * motorizado).
 */
class DeliveryFleetTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Farmacia Central',
        ]);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    private function courier(): CourierProfile
    {
        return CourierProfile::factory()->create();
    }

    public function test_a_business_can_invite_a_courier_by_invite_code(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courier();

        $this->actingAs($business->user)
            ->post(route('business.fleet.invite'), ['invite_code' => $courier->invite_code])
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_fleet_invitations', [
            'courier_user_id' => $courier->user_id,
            'initiated_by' => 'business',
            'status' => 'pending',
        ]);
    }

    public function test_inviting_a_courier_notifies_them(): void
    {
        Notification::fake();

        $business = $this->approvedBusiness();
        $courier = $this->courier();

        $this->actingAs($business->user)->post(route('business.fleet.invite'), ['invite_code' => $courier->invite_code]);

        Notification::assertSentTo($courier->user, DeliveryFleetInvitationPushNotification::class);
    }

    public function test_a_courier_requesting_to_join_notifies_the_business(): void
    {
        Notification::fake();

        $business = $this->approvedBusiness();
        $courier = $this->courier();

        $this->actingAs($courier->user)->post(route('courier.fleets.request-to-join'), ['business_id' => $business->id]);

        Notification::assertSentTo($business->user, DeliveryFleetInvitationPushNotification::class);
    }

    public function test_inviting_an_unknown_invite_code_fails_validation(): void
    {
        $business = $this->approvedBusiness();

        $this->actingAs($business->user)
            ->post(route('business.fleet.invite'), ['invite_code' => 'NOEXISTE'])
            ->assertSessionHasErrors('invite_code');
    }

    public function test_a_courier_can_accept_a_business_invitation_and_join_the_fleet(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courier();

        $this->actingAs($business->user)->post(route('business.fleet.invite'), ['invite_code' => $courier->invite_code]);
        $invitation = DeliveryFleetInvitation::query()->where('courier_user_id', $courier->user_id)->firstOrFail();

        $this->actingAs($courier->user)
            ->post(route('courier.fleets.invitations.accept', $invitation))
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_fleet_members', [
            'delivery_fleet_id' => $invitation->delivery_fleet_id,
            'courier_user_id' => $courier->user_id,
            'left_at' => null,
        ]);
    }

    public function test_a_courier_can_reject_a_business_invitation(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courier();

        $this->actingAs($business->user)->post(route('business.fleet.invite'), ['invite_code' => $courier->invite_code]);
        $invitation = DeliveryFleetInvitation::query()->where('courier_user_id', $courier->user_id)->firstOrFail();

        $this->actingAs($courier->user)
            ->post(route('courier.fleets.invitations.reject', $invitation))
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_fleet_invitations', ['id' => $invitation->id, 'status' => 'rejected']);
        $this->assertDatabaseCount('delivery_fleet_members', 0);
    }

    public function test_a_courier_cannot_accept_another_couriers_invitation(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courier();
        $otherCourier = $this->courier();

        $this->actingAs($business->user)->post(route('business.fleet.invite'), ['invite_code' => $courier->invite_code]);
        $invitation = DeliveryFleetInvitation::query()->where('courier_user_id', $courier->user_id)->firstOrFail();

        $this->actingAs($otherCourier->user)
            ->post(route('courier.fleets.invitations.accept', $invitation))
            ->assertForbidden();
    }

    public function test_a_business_can_cancel_a_pending_invitation_it_sent(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courier();

        $this->actingAs($business->user)->post(route('business.fleet.invite'), ['invite_code' => $courier->invite_code]);
        $invitation = DeliveryFleetInvitation::query()->where('courier_user_id', $courier->user_id)->firstOrFail();

        $this->actingAs($business->user)
            ->delete(route('business.fleet.invitations.cancel', $invitation))
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_fleet_invitations', ['id' => $invitation->id, 'status' => 'cancelled']);
    }

    public function test_a_courier_can_request_to_join_a_business_and_the_business_can_accept_it(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courier();

        $this->actingAs($courier->user)
            ->post(route('courier.fleets.request-to-join'), ['business_id' => $business->id])
            ->assertRedirect();

        $invitation = DeliveryFleetInvitation::query()->where('courier_user_id', $courier->user_id)->firstOrFail();
        $this->assertSame('courier', $invitation->initiated_by);

        $this->actingAs($business->user)
            ->post(route('business.fleet.requests.accept', $invitation))
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_fleet_members', [
            'courier_user_id' => $courier->user_id,
            'left_at' => null,
        ]);
    }

    public function test_the_business_cannot_cancel_a_join_request_it_did_not_send(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courier();

        $this->actingAs($courier->user)->post(route('courier.fleets.request-to-join'), ['business_id' => $business->id]);
        $invitation = DeliveryFleetInvitation::query()->where('courier_user_id', $courier->user_id)->firstOrFail();

        $this->actingAs($business->user)
            ->delete(route('business.fleet.invitations.cancel', $invitation))
            ->assertForbidden();
    }

    public function test_a_business_cannot_double_invite_the_same_courier(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courier();

        $this->actingAs($business->user)->post(route('business.fleet.invite'), ['invite_code' => $courier->invite_code]);

        $this->actingAs($business->user)
            ->post(route('business.fleet.invite'), ['invite_code' => $courier->invite_code])
            ->assertSessionHasErrors('courier_user_id');
    }

    public function test_a_business_can_remove_a_member_from_its_fleet(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courier();

        $this->actingAs($business->user)->post(route('business.fleet.invite'), ['invite_code' => $courier->invite_code]);
        $invitation = DeliveryFleetInvitation::query()->where('courier_user_id', $courier->user_id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.fleets.invitations.accept', $invitation));

        $member = DeliveryFleetMember::query()->where('courier_user_id', $courier->user_id)->firstOrFail();

        $this->actingAs($business->user)
            ->delete(route('business.fleet.members.remove', $member))
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_fleet_members', ['id' => $member->id, 'left_reason' => 'removed_by_business']);
    }

    public function test_a_courier_can_leave_a_fleet_and_toggle_its_own_requests(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courier();

        $this->actingAs($business->user)->post(route('business.fleet.invite'), ['invite_code' => $courier->invite_code]);
        $invitation = DeliveryFleetInvitation::query()->where('courier_user_id', $courier->user_id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.fleets.invitations.accept', $invitation));

        $member = DeliveryFleetMember::query()->where('courier_user_id', $courier->user_id)->firstOrFail();

        $this->actingAs($courier->user)
            ->post(route('courier.fleets.members.toggle-requests', $member))
            ->assertRedirect();
        $this->assertDatabaseHas('delivery_fleet_members', ['id' => $member->id, 'requests_disabled' => true]);

        $this->actingAs($courier->user)
            ->post(route('courier.fleets.members.leave', $member))
            ->assertRedirect();
        $this->assertDatabaseHas('delivery_fleet_members', ['id' => $member->id, 'left_reason' => 'courier_left']);
    }

    public function test_a_pending_business_cannot_invite_a_courier(): void
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Sin aprobar']);
        $courier = $this->courier();

        $this->actingAs($business->user)
            ->post(route('business.fleet.invite'), ['invite_code' => $courier->invite_code])
            ->assertRedirect(route('business.profile.edit'));

        $this->assertDatabaseCount('delivery_fleet_invitations', 0);
    }

    public function test_only_one_delivery_fleet_is_created_per_business(): void
    {
        $business = $this->approvedBusiness();

        $this->actingAs($business->user)->get(route('business.fleet.index'));
        $this->actingAs($business->user)->get(route('business.fleet.index'));

        $this->assertSame(1, DeliveryFleet::query()->where('business_id', $business->id)->count());
    }
}
