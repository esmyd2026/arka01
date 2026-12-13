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
use Tests\TestCase;

/**
 * Calificación del motorizado por el destinatario (vertical Delivery) — sin
 * cuenta, desde el mismo link firmado de seguimiento, una sola vez por
 * entrega y solo una vez entregada. Ver PublicDeliveryTrackingController::rate().
 */
class DeliveryRatingTest extends TestCase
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

    private function deliveredDelivery(Business $business, CourierProfile $courier): Delivery
    {
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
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

    private function signedRateUrl(Delivery $delivery): string
    {
        return URL::temporarySignedRoute('public.deliveries.rate', now()->addHours(24), ['delivery' => $delivery->public_id]);
    }

    public function test_a_delivery_cannot_be_rated_before_it_is_delivered(): void
    {
        $business = $this->approvedBusiness();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->postJson($this->signedRateUrl($delivery), ['rating' => 5])->assertUnprocessable();

        $this->assertDatabaseCount('delivery_ratings', 0);
    }

    public function test_a_delivered_delivery_can_be_rated_without_an_account(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->deliveredDelivery($business, $courier);

        $this->postJson($this->signedRateUrl($delivery), ['rating' => 5, 'comment' => 'Llegó rapidísimo'])
            ->assertOk()
            ->assertJson(['rating' => 5]);

        $this->assertDatabaseHas('delivery_ratings', [
            'delivery_id' => $delivery->id,
            'rating' => 5,
            'comment' => 'Llegó rapidísimo',
        ]);
    }

    public function test_a_delivery_cannot_be_rated_twice(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->deliveredDelivery($business, $courier);

        $this->postJson($this->signedRateUrl($delivery), ['rating' => 4])->assertOk();
        $this->postJson($this->signedRateUrl($delivery), ['rating' => 1])->assertUnprocessable();

        $this->assertDatabaseCount('delivery_ratings', 1);
        $this->assertSame(4, $delivery->rating()->firstOrFail()->rating);
    }

    public function test_rating_must_be_between_one_and_five(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->deliveredDelivery($business, $courier);

        $this->postJson($this->signedRateUrl($delivery), ['rating' => 6])->assertJsonValidationErrors('rating');
    }

    public function test_the_public_status_endpoint_reflects_the_rating_once_submitted(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->deliveredDelivery($business, $courier);

        $statusUrl = URL::temporarySignedRoute('public.deliveries.track.status', now()->addHours(24), ['delivery' => $delivery->public_id]);
        $this->getJson($statusUrl)->assertJson(['rating' => null]);

        $this->postJson($this->signedRateUrl($delivery), ['rating' => 3]);

        $this->getJson($statusUrl)->assertJson(['rating' => 3]);
    }
}
