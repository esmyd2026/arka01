<?php

namespace Tests\Feature\DeliveryCooperative;

use App\Models\CourierProfile;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryCooperativeMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cooperativa de motorizados (vertical Delivery, Fase 4) — calco recortado
 * de tests\Feature\Business\DeliveryFleetTest, en las dos direcciones
 * posibles (invita la cooperativa / pide unirse el motorizado), más
 * suspender/reactivar que no existe del lado de Fleet.
 */
class DeliveryCooperativeMembershipTest extends TestCase
{
    use RefreshDatabase;

    private function approvedCooperative(): DeliveryCooperative
    {
        $cooperative = DeliveryCooperative::query()->create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Cooperativa Veloz',
        ]);
        $cooperative->forceFill(['status' => 'approved'])->save();

        return $cooperative->fresh();
    }

    private function courier(): CourierProfile
    {
        return CourierProfile::factory()->create();
    }

    /**
     * Mismo bug y mismo fix que BusinessProfileTest — una cooperativa de
     * motorizados tampoco tiene nada que hacer en el Dashboard genérico.
     */
    public function test_a_delivery_cooperative_landing_on_dashboard_is_redirected_to_its_profile(): void
    {
        $cooperative = $this->approvedCooperative();

        $this->actingAs($cooperative->user)
            ->get(route('dashboard'))
            ->assertRedirect(route('delivery-cooperative.profile.edit'));
    }

    public function test_registering_as_a_delivery_cooperative_creates_the_record_and_sets_the_role(): void
    {
        $response = $this->post('/register', [
            'account_type' => 'cooperativa_delivery',
            'first_name' => 'Cooperativa',
            'last_name' => 'Rayo',
            'email' => 'coop-delivery@example.test',
            'country_code' => '+593',
            'phone_local' => '991234567',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ]);

        $user = User::query()->where('email', 'coop-delivery@example.test')->firstOrFail();

        $this->assertAuthenticatedAs($user);
        $response->assertRedirect(route('delivery-cooperative.profile.edit'));
        $this->assertTrue($user->fresh()->isDeliveryCooperativeOwner());
        $this->assertSame('cooperativa_delivery', $user->fresh()->role);
        $this->assertFalse($user->fresh()->isClient());
        $this->assertDatabaseHas('delivery_cooperatives', ['user_id' => $user->id, 'status' => 'pending']);
    }

    public function test_a_cooperative_can_invite_a_courier_by_invite_code(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code])
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_cooperative_memberships', [
            'courier_user_id' => $courier->user_id,
            'status' => 'pending',
        ]);
    }

    public function test_a_pending_cooperative_cannot_invite_a_courier(): void
    {
        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Sin aprobar']);
        $courier = $this->courier();

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code])
            ->assertRedirect(route('delivery-cooperative.profile.edit'));

        $this->assertDatabaseCount('delivery_cooperative_memberships', 0);
    }

    public function test_a_courier_can_accept_a_cooperative_invitation(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();

        $this->actingAs($cooperative->user)->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code]);
        $membership = DeliveryCooperativeMembership::query()->where('courier_user_id', $courier->user_id)->firstOrFail();

        $this->actingAs($courier->user)
            ->post(route('courier.cooperatives.accept', $membership))
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_cooperative_memberships', ['id' => $membership->id, 'status' => 'accepted']);
    }

    public function test_a_courier_can_reject_a_cooperative_invitation(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();

        $this->actingAs($cooperative->user)->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code]);
        $membership = DeliveryCooperativeMembership::query()->where('courier_user_id', $courier->user_id)->firstOrFail();

        $this->actingAs($courier->user)
            ->post(route('courier.cooperatives.reject', $membership))
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_cooperative_memberships', ['id' => $membership->id, 'status' => 'rejected']);
    }

    public function test_a_courier_cannot_accept_another_couriers_invitation(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();
        $otherCourier = $this->courier();

        $this->actingAs($cooperative->user)->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code]);
        $membership = DeliveryCooperativeMembership::query()->where('courier_user_id', $courier->user_id)->firstOrFail();

        $this->actingAs($otherCourier->user)
            ->post(route('courier.cooperatives.accept', $membership))
            ->assertForbidden();
    }

    public function test_a_courier_can_request_to_join_a_cooperative_and_the_cooperative_can_accept_it(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();

        $this->actingAs($courier->user)
            ->post(route('courier.cooperatives.request-to-join'), ['delivery_cooperative_id' => $cooperative->id])
            ->assertRedirect();

        $membership = DeliveryCooperativeMembership::query()->where('courier_user_id', $courier->user_id)->firstOrFail();
        $this->assertSame($membership->courier_user_id, $membership->invited_by_user_id);

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.couriers.accept', $membership))
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_cooperative_memberships', ['id' => $membership->id, 'status' => 'accepted']);
    }

    public function test_the_cooperative_cannot_cancel_a_join_request_it_did_not_send(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();

        $this->actingAs($courier->user)->post(route('courier.cooperatives.request-to-join'), ['delivery_cooperative_id' => $cooperative->id]);
        $membership = DeliveryCooperativeMembership::query()->where('courier_user_id', $courier->user_id)->firstOrFail();

        $this->actingAs($cooperative->user)
            ->delete(route('delivery-cooperative.couriers.cancel', $membership))
            ->assertForbidden();
    }

    public function test_a_cooperative_cannot_double_invite_the_same_courier(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();

        $this->actingAs($cooperative->user)->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code]);

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code])
            ->assertSessionHasErrors('courier_user_id');
    }

    public function test_a_cooperative_can_suspend_and_reactivate_an_accepted_courier(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();

        $this->actingAs($cooperative->user)->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code]);
        $membership = DeliveryCooperativeMembership::query()->where('courier_user_id', $courier->user_id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.cooperatives.accept', $membership));

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.couriers.suspend', $membership))
            ->assertRedirect();
        $this->assertDatabaseHas('delivery_cooperative_memberships', ['id' => $membership->id, 'status' => 'suspended']);

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.couriers.reactivate', $membership))
            ->assertRedirect();
        $this->assertDatabaseHas('delivery_cooperative_memberships', ['id' => $membership->id, 'status' => 'accepted']);
    }

    public function test_a_cooperative_can_remove_a_courier(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();

        $this->actingAs($cooperative->user)->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code]);
        $membership = DeliveryCooperativeMembership::query()->where('courier_user_id', $courier->user_id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.cooperatives.accept', $membership));

        $this->actingAs($cooperative->user)
            ->delete(route('delivery-cooperative.couriers.remove', $membership))
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_cooperative_memberships', ['id' => $membership->id, 'status' => 'removed']);
    }

    public function test_a_courier_can_leave_a_cooperative(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();

        $this->actingAs($cooperative->user)->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code]);
        $membership = DeliveryCooperativeMembership::query()->where('courier_user_id', $courier->user_id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.cooperatives.accept', $membership));

        $this->actingAs($courier->user)
            ->post(route('courier.cooperatives.leave', $membership))
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_cooperative_memberships', ['id' => $membership->id, 'status' => 'removed']);
    }

    /**
     * Pedido explícito del usuario: "un motorizado puede pertenecer a
     * varias cooperativas... si pone las de una, le va a llegar solo las de
     * una" — calco de test_a_courier_can_leave_a_fleet_and_toggle_its_own_requests
     * (negocios), ahora para cooperativas.
     */
    public function test_a_courier_can_toggle_requests_from_a_specific_cooperative_without_leaving_it(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();

        $this->actingAs($cooperative->user)->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code]);
        $membership = DeliveryCooperativeMembership::query()->where('courier_user_id', $courier->user_id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.cooperatives.accept', $membership));

        $this->actingAs($courier->user)
            ->post(route('courier.cooperatives.toggle-requests', $membership))
            ->assertRedirect();
        $this->assertDatabaseHas('delivery_cooperative_memberships', ['id' => $membership->id, 'requests_disabled' => true]);

        $this->actingAs($courier->user)
            ->post(route('courier.cooperatives.toggle-requests', $membership))
            ->assertRedirect();
        $this->assertDatabaseHas('delivery_cooperative_memberships', ['id' => $membership->id, 'requests_disabled' => false]);
    }

    public function test_a_stranger_cannot_toggle_someone_elses_cooperative_membership(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();
        $this->actingAs($cooperative->user)->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code]);
        $membership = DeliveryCooperativeMembership::query()->where('courier_user_id', $courier->user_id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.cooperatives.accept', $membership));

        $stranger = User::factory()->create();

        $this->actingAs($stranger)
            ->post(route('courier.cooperatives.toggle-requests', $membership))
            ->assertForbidden();
    }

    public function test_a_courier_who_is_also_a_driver_can_still_join_a_delivery_cooperative(): void
    {
        $cooperative = $this->approvedCooperative();
        $courier = $this->courier();
        $courier->user->update(['role' => 'conductor']);

        $this->actingAs($cooperative->user)->post(route('delivery-cooperative.couriers.invite'), ['invite_code' => $courier->invite_code]);
        $membership = DeliveryCooperativeMembership::query()->where('courier_user_id', $courier->user_id)->firstOrFail();

        $this->actingAs($courier->user)
            ->post(route('courier.cooperatives.accept', $membership))
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_cooperative_memberships', ['id' => $membership->id, 'status' => 'accepted']);
    }
}
