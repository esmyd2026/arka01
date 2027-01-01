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

    private function joinFleet(Business $business, CourierProfile $courier): void
    {
        $fleet = $business->primaryDeliveryFleet();
        DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->user_id,
            'added_by' => $business->user_id, 'joined_at' => now(),
        ]);
    }

    /**
     * Pedido explícito del usuario: "se vean los motorizados que yo tengo
     * en mi flota y que están cercanos a un punto de retiro... y que están
     * disponibles para asignar fácilmente" — ver DeliveryController::fleetMap().
     */
    public function test_the_business_sees_its_fleet_on_the_map_sorted_by_distance(): void
    {
        $business = $this->approvedBusiness();
        $near = $this->courier();
        $near->update(['current_lat' => -0.186, 'current_lng' => -78.466, 'is_available' => true]);
        $far = $this->courier();
        $far->update(['current_lat' => -1.0, 'current_lng' => -79.0, 'is_available' => true]);
        $this->joinFleet($business, $near);
        $this->joinFleet($business, $far);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.185, 'origin_lng' => -78.465,
            'destination_lat' => -0.21, 'destination_lng' => -78.50,
            'recipient_name' => 'Juan Pérez',
        ]);
        $delivery = \App\Models\Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $response = $this->actingAs($business->user)
            ->getJson(route('business.deliveries.fleet-map', $delivery))
            ->assertOk();

        $couriers = $response->json('couriers');
        $this->assertCount(2, $couriers);
        $this->assertSame($near->user_id, $couriers[0]['user_id']);
        $this->assertSame($far->user_id, $couriers[1]['user_id']);
        $this->assertLessThan($couriers[1]['distance_km'], $couriers[0]['distance_km']);
    }

    public function test_a_courier_busy_with_another_delivery_shows_as_busy_on_the_fleet_map(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courier();
        $courier->update(['current_lat' => -0.186, 'current_lng' => -78.466, 'is_available' => true]);
        $this->joinFleet($business, $courier);

        \App\Models\Delivery::factory()->for($business)->create(['courier_user_id' => $courier->user_id, 'status' => 'in_transit']);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.185, 'origin_lng' => -78.465,
            'destination_lat' => -0.21, 'destination_lng' => -78.50,
            'recipient_name' => 'Juan Pérez',
        ]);
        $delivery = \App\Models\Delivery::query()->where('business_id', $business->id)->where('status', 'searching_courier')->firstOrFail();

        $this->actingAs($business->user)
            ->getJson(route('business.deliveries.fleet-map', $delivery))
            ->assertJsonPath('couriers.0.operational_status', 'busy');
    }

    public function test_another_business_cannot_see_someone_elses_fleet_map(): void
    {
        $business = $this->approvedBusiness();
        $otherBusiness = $this->approvedBusiness();

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.185, 'origin_lng' => -78.465,
            'destination_lat' => -0.21, 'destination_lng' => -78.50,
            'recipient_name' => 'Juan Pérez',
        ]);
        $delivery = \App\Models\Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->actingAs($otherBusiness->user)
            ->getJson(route('business.deliveries.fleet-map', $delivery))
            ->assertForbidden();
    }

    /**
     * Pedido explícito del usuario: "asignación automática... pero eso sí,
     * yo lo puedo activar o no" — ver BusinessDeliveryFleetController::updateDispatchSettings().
     */
    public function test_a_business_can_toggle_automatic_reassignment(): void
    {
        $business = $this->approvedBusiness();
        $this->assertFalse($business->auto_reassign_courier);

        $this->actingAs($business->user)
            ->patch(route('business.fleet.dispatch-settings'), ['auto_reassign_courier' => true])
            ->assertRedirect();

        $this->assertTrue($business->fresh()->auto_reassign_courier);

        $this->actingAs($business->user)
            ->patch(route('business.fleet.dispatch-settings'), ['auto_reassign_courier' => false])
            ->assertRedirect();

        $this->assertFalse($business->fresh()->auto_reassign_courier);
    }

    /**
     * Pedido explícito del usuario: "permite que el negocio pueda colocar
     * el tiempo de vencimiento de cada solicitud... 90 segundos o 180
     * segundos, o simplemente no colocarle tiempo" — ver
     * BusinessDeliveryFleetController::updateOfferTimeout().
     */
    public function test_a_business_can_set_a_custom_offer_timeout(): void
    {
        $business = $this->approvedBusiness();
        $this->assertSame(30, $business->offer_timeout_seconds);

        $this->actingAs($business->user)
            ->patch(route('business.fleet.offer-timeout'), ['offer_timeout_seconds' => 180])
            ->assertRedirect();

        $this->assertSame(180, $business->fresh()->offer_timeout_seconds);
    }

    public function test_a_business_can_disable_the_offer_timeout(): void
    {
        $business = $this->approvedBusiness();

        $this->actingAs($business->user)
            ->patch(route('business.fleet.offer-timeout'), ['offer_timeout_seconds' => 0])
            ->assertRedirect();

        $this->assertSame(0, $business->fresh()->offer_timeout_seconds);
        $this->assertNull($business->fresh()->offerTimeoutSeconds());
    }

    public function test_the_offer_timeout_rejects_an_unreasonably_large_value(): void
    {
        $business = $this->approvedBusiness();

        $this->actingAs($business->user)
            ->patch(route('business.fleet.offer-timeout'), ['offer_timeout_seconds' => 999999])
            ->assertSessionHasErrors('offer_timeout_seconds');

        $this->assertSame(30, $business->fresh()->offer_timeout_seconds);
    }
}
