<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Devolución de una entrega (vertical Delivery, Fase 6) — en vez de un
 * sub-sistema paralelo, es una Delivery nueva con origen/destino
 * invertidos (ver DeliveryLifecycle::createReturn()), reusando todo el
 * motor ya construido.
 */
class DeliveryReturnTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    private function courierInFleetOf(Business $business): CourierProfile
    {
        $courier = CourierProfile::factory()->create();
        $fleet = $business->primaryDeliveryFleet();

        $invitation = DeliveryFleetInvitation::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->user_id,
            'invited_by' => $business->user_id, 'initiated_by' => 'business', 'status' => 'pending',
        ]);
        DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->user_id,
            'added_by' => $business->user_id, 'joined_at' => now(),
        ]);
        $invitation->update(['status' => 'accepted', 'responded_at' => now()]);

        return $courier;
    }

    private function createDeliveredDelivery(Business $business, CourierProfile $courier): Delivery
    {
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678, 'origin_address' => 'Av. Amazonas',
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000, 'destination_address' => 'Calle Falsa 123',
            'recipient_name' => 'Juan Pérez',
        ]);
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        $codeFor = ['picked_up' => $delivery->pickup_code, 'delivered' => $delivery->delivery_code];
        foreach (['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination', 'delivered'] as $step) {
            $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, $step]), array_filter(['code' => $codeFor[$step] ?? null]));
        }

        return $delivery->fresh();
    }

    public function test_a_business_can_request_a_return_of_a_delivered_delivery(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createDeliveredDelivery($business, $courier);

        $response = $this->actingAs($business->user)
            ->post(route('business.deliveries.request-return', $delivery), ['reason' => 'Producto equivocado'])
            ->assertRedirect();

        $return = Delivery::query()->where('original_delivery_id', $delivery->id)->firstOrFail();
        $this->assertTrue((bool) $return->is_return);
        $this->assertSame((float) $delivery->destination_lat, (float) $return->origin_lat);
        $this->assertSame((float) $delivery->destination_lng, (float) $return->origin_lng);
        $this->assertSame((float) $delivery->origin_lat, (float) $return->destination_lat);
        $this->assertSame((float) $delivery->origin_lng, (float) $return->destination_lng);
        $response->assertRedirect(route('business.deliveries.show', $return));
    }

    public function test_a_return_cannot_be_requested_twice(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createDeliveredDelivery($business, $courier);

        $this->actingAs($business->user)->post(route('business.deliveries.request-return', $delivery));

        $this->actingAs($business->user)
            ->post(route('business.deliveries.request-return', $delivery))
            ->assertSessionHasErrors('delivery');

        $this->assertSame(1, Delivery::query()->where('original_delivery_id', $delivery->id)->count());
    }

    public function test_a_return_cannot_be_requested_before_the_delivery_is_finished(): void
    {
        $business = $this->approvedBusiness();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->actingAs($business->user)
            ->post(route('business.deliveries.request-return', $delivery))
            ->assertSessionHasErrors('delivery');
    }

    public function test_a_return_of_a_return_is_rejected(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createDeliveredDelivery($business, $courier);
        $this->actingAs($business->user)->post(route('business.deliveries.request-return', $delivery));
        $return = Delivery::query()->where('original_delivery_id', $delivery->id)->firstOrFail();

        $this->actingAs($business->user)
            ->post(route('business.deliveries.request-return', $return))
            ->assertSessionHasErrors('delivery');
    }

    public function test_another_business_cannot_request_a_return(): void
    {
        $business = $this->approvedBusiness();
        $otherBusiness = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createDeliveredDelivery($business, $courier);

        $this->actingAs($otherBusiness->user)
            ->post(route('business.deliveries.request-return', $delivery))
            ->assertForbidden();
    }

    public function test_the_return_goes_through_the_dispatch_engine_like_any_delivery(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createDeliveredDelivery($business, $courier);

        $this->actingAs($business->user)->post(route('business.deliveries.request-return', $delivery));
        $return = Delivery::query()->where('original_delivery_id', $delivery->id)->firstOrFail();

        $this->assertDatabaseHas('delivery_events', ['delivery_id' => $return->id, 'event' => 'created']);
        $this->assertContains($return->status, ['searching_courier', 'courier_assigned']);
    }
}
