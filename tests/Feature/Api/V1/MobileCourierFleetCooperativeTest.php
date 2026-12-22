<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use App\Services\Delivery\DeliveryCooperativeMembershipManager;
use App\Services\Delivery\DeliveryLifecycle;
use App\Services\Delivery\DeliveryQuoteCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Flotas y cooperativas del motorizado desde la app Flutter — pedido
 * explícito del usuario: "la app no tiene un módulo que diga de quién es
 * parte, de qué flota, cuántas solicitudes ha tenido de ese negocio".
 * Mismas reglas que el lado web (CourierFleetController/CourierCooperativeController),
 * acá solo se cubre el contrato JSON del canal móvil.
 */
class MobileCourierFleetCooperativeTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    public function test_the_courier_sees_their_active_fleet_membership_with_a_delivery_count(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $courier = CourierProfile::factory()->create();
        $fleet = $business->primaryDeliveryFleet();
        DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->user_id,
            'added_by' => $business->user_id, 'joined_at' => now(),
        ]);

        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000);
        $delivery = app(DeliveryLifecycle::class)->create([
            'business_id' => $business->id,
            'delivery_fleet_id' => $fleet->id,
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
            'distance_km' => $quote['distance_km'],
            'rate_per_km_snapshot' => $quote['rate_per_km'],
            'price' => $quote['total_price'],
        ], $business->user);
        $delivery->forceFill(['courier_user_id' => $courier->user_id, 'status' => 'delivered'])->save();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->getJson('/api/v1/courier/fleets');

        $response->assertOk()
            ->assertJsonCount(1, 'active_memberships')
            ->assertJsonPath('active_memberships.0.business_name', 'Farmacia Central')
            ->assertJsonPath('active_memberships.0.deliveries_count', 1);
    }

    public function test_the_courier_can_request_to_join_a_business_and_the_business_sees_it_pending(): void
    {
        $business = $this->approvedBusiness();
        $courier = CourierProfile::factory()->create();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->postJson('/api/v1/courier/fleets/request-to-join', ['business_id' => $business->id])
            ->assertOk();

        $this->assertDatabaseHas('delivery_fleet_invitations', [
            'courier_user_id' => $courier->user_id,
            'initiated_by' => 'courier',
            'status' => 'pending',
        ]);
    }

    public function test_the_courier_can_accept_a_pending_fleet_invitation(): void
    {
        $business = $this->approvedBusiness();
        $courier = CourierProfile::factory()->create();
        $fleet = $business->primaryDeliveryFleet();
        $invitation = DeliveryFleetInvitation::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->user_id,
            'invited_by' => $business->user_id, 'initiated_by' => 'business', 'status' => 'pending',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->postJson("/api/v1/courier/fleets/invitations/{$invitation->id}/accept")
            ->assertOk();

        $this->assertDatabaseHas('delivery_fleet_invitations', ['id' => $invitation->id, 'status' => 'accepted']);
        $this->assertDatabaseHas('delivery_fleet_members', ['delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->user_id]);
    }

    public function test_a_courier_cannot_accept_another_couriers_invitation(): void
    {
        $business = $this->approvedBusiness();
        $courier = CourierProfile::factory()->create();
        $outsider = CourierProfile::factory()->create();
        $fleet = $business->primaryDeliveryFleet();
        $invitation = DeliveryFleetInvitation::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->user_id,
            'invited_by' => $business->user_id, 'initiated_by' => 'business', 'status' => 'pending',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($outsider->user))
            ->postJson("/api/v1/courier/fleets/invitations/{$invitation->id}/accept")
            ->assertForbidden();
    }

    public function test_the_courier_can_leave_a_fleet(): void
    {
        $business = $this->approvedBusiness();
        $courier = CourierProfile::factory()->create();
        $fleet = $business->primaryDeliveryFleet();
        $member = DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->user_id,
            'added_by' => $business->user_id, 'joined_at' => now(),
        ]);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->postJson("/api/v1/courier/fleets/members/{$member->id}/leave")
            ->assertOk();

        $this->assertNotNull($member->fresh()->left_at);
    }

    public function test_the_courier_sees_their_active_cooperative_membership(): void
    {
        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Cooperativa Veloz']);
        $cooperative->forceFill(['status' => 'approved'])->save();
        $courier = CourierProfile::factory()->create();

        app(DeliveryCooperativeMembershipManager::class)->invite($cooperative, $courier->user_id, $cooperative->user_id);
        $membership = $cooperative->memberships()->where('courier_user_id', $courier->user_id)->firstOrFail();
        $membership->update(['status' => 'accepted', 'responded_at' => now()]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->getJson('/api/v1/courier/cooperatives');

        $response->assertOk()
            ->assertJsonCount(1, 'active_memberships')
            ->assertJsonPath('active_memberships.0.cooperative_name', 'Cooperativa Veloz');
    }

    /** Pedido explícito del usuario: "que vea también asimismo los reportes". */
    public function test_the_courier_sees_a_delivery_count_per_cooperative(): void
    {
        $business = $this->approvedBusiness();
        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Cooperativa Veloz']);
        $cooperative->forceFill(['status' => 'approved'])->save();
        $courier = CourierProfile::factory()->create();

        app(DeliveryCooperativeMembershipManager::class)->invite($cooperative, $courier->user_id, $cooperative->user_id);
        $membership = $cooperative->memberships()->where('courier_user_id', $courier->user_id)->firstOrFail();
        $membership->update(['status' => 'accepted', 'responded_at' => now()]);

        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000);
        $delivery = app(DeliveryLifecycle::class)->create([
            'business_id' => $business->id,
            'delivery_fleet_id' => $business->primaryDeliveryFleet()->id,
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
            'distance_km' => $quote['distance_km'],
            'rate_per_km_snapshot' => $quote['rate_per_km'],
            'price' => $quote['total_price'],
        ], $business->user);
        $delivery->forceFill([
            'courier_user_id' => $courier->user_id,
            'delivery_cooperative_id' => $cooperative->id,
            'status' => 'delivered',
        ])->save();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->getJson('/api/v1/courier/cooperatives');

        $response->assertOk()->assertJsonPath('active_memberships.0.deliveries_count', 1);
    }

    /**
     * Pedido explícito del usuario: "un motorizado puede pertenecer a
     * varias cooperativas... si pone las de una, le va a llegar solo las de
     * una" — desde la app Flutter.
     */
    public function test_the_courier_can_toggle_requests_from_a_cooperative(): void
    {
        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Cooperativa Veloz']);
        $cooperative->forceFill(['status' => 'approved'])->save();
        $courier = CourierProfile::factory()->create();

        app(DeliveryCooperativeMembershipManager::class)->invite($cooperative, $courier->user_id, $cooperative->user_id);
        $membership = $cooperative->memberships()->where('courier_user_id', $courier->user_id)->firstOrFail();
        $membership->update(['status' => 'accepted', 'responded_at' => now()]);

        $token = $this->tokenFor($courier->user);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/courier/cooperatives/memberships/{$membership->id}/toggle-requests")
            ->assertOk();
        $this->assertTrue($membership->fresh()->requests_disabled);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/courier/cooperatives/memberships/{$membership->id}/toggle-requests")
            ->assertOk();
        $this->assertFalse($membership->fresh()->requests_disabled);
    }

    public function test_it_requires_a_token(): void
    {
        $this->getJson('/api/v1/courier/fleets')->assertUnauthorized();
        $this->getJson('/api/v1/courier/cooperatives')->assertUnauthorized();
    }
}
