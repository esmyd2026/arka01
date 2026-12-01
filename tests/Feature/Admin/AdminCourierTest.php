<?php

namespace Tests\Feature\Admin;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminCourierTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    private function approvedCooperative(): DeliveryCooperative
    {
        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Cooperativa Veloz']);
        $cooperative->forceFill(['status' => 'approved'])->save();

        return $cooperative->fresh();
    }

    public function test_a_regular_user_cannot_list_couriers(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.couriers.index'))->assertForbidden();
    }

    public function test_an_admin_can_approve_a_pending_courier(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $profile = CourierProfile::factory()->create(['verification_status' => 'pending']);

        $this->actingAs($admin)
            ->post(route('admin.couriers.approve', $profile))
            ->assertRedirect();

        $this->assertSame('approved', $profile->fresh()->verification_status);
        $this->assertNotNull($profile->fresh()->verified_at);
    }

    public function test_an_admin_can_reject_a_courier_with_a_reason(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $profile = CourierProfile::factory()->create(['verification_status' => 'pending', 'is_available' => true]);

        $this->actingAs($admin)
            ->post(route('admin.couriers.reject', $profile), ['reason' => 'Foto de licencia ilegible.'])
            ->assertRedirect();

        $profile->refresh();
        $this->assertSame('rejected', $profile->verification_status);
        $this->assertSame('Foto de licencia ilegible.', $profile->verification_rejection_reason);
        $this->assertFalse($profile->is_available);
    }

    public function test_an_admin_can_suspend_and_reactivate_an_approved_courier(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $profile = CourierProfile::factory()->create(['verification_status' => 'approved']);

        $this->actingAs($admin)->post(route('admin.couriers.suspend', $profile))->assertRedirect();
        $this->assertNotNull($profile->fresh()->suspended_at);

        $this->actingAs($admin)->post(route('admin.couriers.reactivate', $profile))->assertRedirect();
        $this->assertNull($profile->fresh()->suspended_at);
    }

    /**
     * Pedido explícito del usuario (fase 3): "quiero ver dónde están sus
     * motorizados" — mapa en vivo con color por estado, calcado de
     * CooperativeDashboardController.
     */
    public function test_the_live_map_marks_a_courier_with_an_active_delivery_as_in_delivery(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $business = $this->approvedBusiness();
        $profile = CourierProfile::factory()->create([
            'verification_status' => 'approved',
            'current_lat' => -0.18, 'current_lng' => -78.46,
        ]);
        Delivery::factory()->for($business)->create([
            'courier_user_id' => $profile->user_id,
            'status' => 'in_transit',
        ]);

        $this->actingAs($admin)->get(route('admin.couriers.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('mapMarkers.0.id', $profile->user_id)
                ->where('mapMarkers.0.operational_status', 'in_delivery')
            );
    }

    public function test_an_admin_can_add_a_courier_directly_to_a_business_fleet(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $business = $this->approvedBusiness();
        $profile = CourierProfile::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.couriers.fleets.add', $profile), ['business_id' => $business->id])
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_fleet_members', [
            'delivery_fleet_id' => $business->primaryDeliveryFleet()->id,
            'courier_user_id' => $profile->user_id,
            'left_at' => null,
        ]);
    }

    public function test_an_admin_can_remove_a_courier_from_a_fleet(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $business = $this->approvedBusiness();
        $profile = CourierProfile::factory()->create();
        $member = DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $business->primaryDeliveryFleet()->id,
            'courier_user_id' => $profile->user_id,
            'added_by' => $admin->id,
            'joined_at' => now(),
        ]);

        $this->actingAs($admin)
            ->delete(route('admin.couriers.fleets.remove', $member))
            ->assertRedirect();

        $this->assertNotNull($member->fresh()->left_at);
    }

    public function test_an_admin_can_add_a_courier_directly_to_a_cooperative(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $cooperative = $this->approvedCooperative();
        $profile = CourierProfile::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.couriers.cooperatives.add', $profile), ['delivery_cooperative_id' => $cooperative->id])
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_cooperative_memberships', [
            'delivery_cooperative_id' => $cooperative->id,
            'courier_user_id' => $profile->user_id,
            'status' => 'accepted',
        ]);
    }

    public function test_an_admin_can_re_add_a_courier_to_a_cooperative_after_removing_them(): void
    {
        // Regresión: delivery_cooperative_memberships tiene un unique
        // (delivery_cooperative_id, courier_user_id) — a diferencia de
        // delivery_fleet_members, acá solo existe UNA fila por par que se
        // revive al volver a agregar. Un create() crudo (en vez de revivir
        // vía el manager) chocaba con esa constraint apenas había una fila
        // previa terminada, y tiraba un 500 silencioso para el admin.
        $admin = User::factory()->create(['is_admin' => true]);
        $cooperative = $this->approvedCooperative();
        $profile = CourierProfile::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.couriers.cooperatives.add', $profile), ['delivery_cooperative_id' => $cooperative->id])
            ->assertRedirect();

        $membership = \App\Models\DeliveryCooperativeMembership::where('delivery_cooperative_id', $cooperative->id)
            ->where('courier_user_id', $profile->user_id)
            ->firstOrFail();

        $this->actingAs($admin)
            ->delete(route('admin.couriers.cooperatives.remove', $membership))
            ->assertRedirect();

        $this->actingAs($admin)
            ->post(route('admin.couriers.cooperatives.add', $profile), ['delivery_cooperative_id' => $cooperative->id])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('delivery_cooperative_memberships', [
            'id' => $membership->id,
            'delivery_cooperative_id' => $cooperative->id,
            'courier_user_id' => $profile->user_id,
            'status' => 'accepted',
            'ended_at' => null,
        ]);
    }

    public function test_a_regular_user_cannot_add_a_courier_to_a_fleet(): void
    {
        $user = User::factory()->create();
        $business = $this->approvedBusiness();
        $profile = CourierProfile::factory()->create();

        $this->actingAs($user)
            ->post(route('admin.couriers.fleets.add', $profile), ['business_id' => $business->id])
            ->assertForbidden();
    }
}
