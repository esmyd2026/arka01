<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Seguimiento en vivo compartible de una entrega (vertical Delivery, Fase
 * 9) — calco de App\Http\Controllers\PublicRideTrackingController: enlace
 * de solo lectura, protegido por firma temporal, nunca por login.
 */
class DeliveryTrackingTest extends TestCase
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
        $courier = CourierProfile::factory()->create(['current_lat' => -0.19, 'current_lng' => -78.48]);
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

    private function createDelivery(Business $business): Delivery
    {
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);

        return Delivery::query()->where('business_id', $business->id)->firstOrFail();
    }

    public function test_a_business_can_generate_a_tracking_link_for_its_own_delivery(): void
    {
        $business = $this->approvedBusiness();
        $delivery = $this->createDelivery($business);

        $response = $this->actingAs($business->user)
            ->get(route('business.deliveries.tracking-link', $delivery))
            ->assertOk();

        $this->assertStringContainsString('/entregas/seguir/'.$delivery->public_id, $response->json('url'));
    }

    public function test_a_business_cannot_generate_a_tracking_link_for_someone_elses_delivery(): void
    {
        $business = $this->approvedBusiness();
        $otherBusiness = $this->approvedBusiness();
        $delivery = $this->createDelivery($business);

        $this->actingAs($otherBusiness->user)
            ->get(route('business.deliveries.tracking-link', $delivery))
            ->assertForbidden();
    }

    public function test_the_public_tracking_page_rejects_an_unsigned_request(): void
    {
        $business = $this->approvedBusiness();
        $delivery = $this->createDelivery($business);

        $this->get(route('public.deliveries.track', $delivery->public_id, false))->assertForbidden();
    }

    public function test_the_public_tracking_page_works_with_a_valid_signature_and_hides_location_before_pickup(): void
    {
        $business = $this->approvedBusiness();
        $delivery = $this->createDelivery($business);

        $url = URL::temporarySignedRoute('public.deliveries.track', now()->addHours(24), ['delivery' => $delivery->public_id]);

        $this->get($url)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Public/DeliveryTracking')
                ->where('delivery.courier_lat', null)
                ->where('delivery.status', 'searching_courier')
            );
    }

    public function test_the_public_status_endpoint_exposes_courier_location_while_in_transit(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createDelivery($business);
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));
        foreach (['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit'] as $step) {
            $payload = $step === 'picked_up' ? ['code' => $delivery->pickup_code] : [];
            $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, $step]), $payload);
        }

        $statusUrl = URL::temporarySignedRoute('public.deliveries.track.status', now()->addHours(24), ['delivery' => $delivery->public_id]);

        $response = $this->getJson($statusUrl)->assertOk();
        $this->assertSame('in_transit', $response->json('status'));
        $this->assertNotNull($response->json('courier_lat'));
    }

    public function test_the_public_payload_never_exposes_price(): void
    {
        $business = $this->approvedBusiness();
        $delivery = $this->createDelivery($business);

        $statusUrl = URL::temporarySignedRoute('public.deliveries.track.status', now()->addHours(24), ['delivery' => $delivery->public_id]);

        $response = $this->getJson($statusUrl)->assertOk();
        $response->assertJsonMissing(['price']);
        $response->assertJsonMissing(['recipient_phone']);
    }
}
