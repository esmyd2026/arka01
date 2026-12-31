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

    /**
     * Pedido explícito del usuario (caso real: el cliente ve al motorizado
     * alejarse hacia otro lado y piensa en cancelar) — un motorizado puede
     * llevar varias entregas a la vez. La que de verdad es la próxima
     * parada no debe mostrar ningún aviso; la que está más atrás en la
     * cola sí, y además no debe traer una ruta trazada (sería un camino
     * que el motorizado todavía no va a tomar).
     */
    public function test_the_public_payload_warns_when_another_delivery_is_ahead_in_the_couriers_run(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $courier->forceFill(['current_lat' => -0.10, 'current_lng' => -78.40])->save();

        // Entrega A: origen muy cerca del motorizado — queda como su próxima parada.
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.101, 'origin_lng' => -78.401,
            'destination_lat' => -0.30, 'destination_lng' => -78.60,
            'recipient_name' => 'Cliente A',
        ]);
        $deliveryA = Delivery::query()->where('business_id', $business->id)->latest('id')->first();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $deliveryA));
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$deliveryA, 'to_pickup']));

        // Entrega B: origen bastante más lejos — queda en segundo lugar.
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.50, 'origin_lng' => -78.90,
            'destination_lat' => -0.60, 'destination_lng' => -79.00,
            'recipient_name' => 'Cliente B',
        ]);
        $deliveryB = Delivery::query()->where('business_id', $business->id)->latest('id')->first();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $deliveryB));
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$deliveryB, 'to_pickup']));

        $statusUrlA = URL::temporarySignedRoute('public.deliveries.track.status', now()->addHours(24), ['delivery' => $deliveryA->public_id]);
        $statusUrlB = URL::temporarySignedRoute('public.deliveries.track.status', now()->addHours(24), ['delivery' => $deliveryB->public_id]);

        $responseA = $this->getJson($statusUrlA)->assertOk();
        $this->assertSame(0, $responseA->json('deliveries_ahead'));

        $responseB = $this->getJson($statusUrlB)->assertOk();
        $this->assertSame(1, $responseB->json('deliveries_ahead'));
        $this->assertNull($responseB->json('route'));
    }

    /**
     * Pedido explícito del usuario: botones de propina ($0.50 a $3) en el
     * seguimiento público — va directo al motorizado en efectivo, nunca
     * requiere cuenta. Tocar el mismo monto otra vez la quita.
     */
    public function test_a_tip_can_be_set_and_toggled_off_from_the_public_tracking_page(): void
    {
        $business = $this->approvedBusiness();
        $delivery = $this->createDelivery($business);
        $tipUrl = URL::temporarySignedRoute('public.deliveries.tip', now()->addHours(24), ['delivery' => $delivery->public_id]);

        $this->postJson($tipUrl, ['amount' => 1.5])
            ->assertOk()
            ->assertJson(['tip_amount' => 1.5]);
        $this->assertSame('1.50', $delivery->fresh()->tip_amount);

        // Tocar el mismo monto otra vez la quita.
        $this->postJson($tipUrl, ['amount' => 1.5])
            ->assertOk()
            ->assertJson(['tip_amount' => null]);
        $this->assertNull($delivery->fresh()->tip_amount);
    }

    public function test_a_tip_must_be_one_of_the_preset_amounts(): void
    {
        $business = $this->approvedBusiness();
        $delivery = $this->createDelivery($business);
        $tipUrl = URL::temporarySignedRoute('public.deliveries.tip', now()->addHours(24), ['delivery' => $delivery->public_id]);

        $this->postJson($tipUrl, ['amount' => 1.37])->assertJsonValidationErrors('amount');
    }

    public function test_a_tip_cannot_be_set_on_a_delivered_delivery(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createDelivery($business);
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));
        foreach (['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination', 'delivered'] as $step) {
            $payload = match ($step) {
                'picked_up' => ['code' => $delivery->pickup_code],
                'delivered' => ['code' => $delivery->delivery_code],
                default => [],
            };
            $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, $step]), $payload);
        }

        $tipUrl = URL::temporarySignedRoute('public.deliveries.tip', now()->addHours(24), ['delivery' => $delivery->public_id]);

        $this->postJson($tipUrl, ['amount' => 1])->assertJsonValidationErrors('tip_amount');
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
