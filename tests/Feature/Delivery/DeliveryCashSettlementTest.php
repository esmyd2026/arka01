<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\BusinessApiKey;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use App\Models\WebhookDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Cobro contra entrega (pedido explícito del usuario, y de un integrador
 * externo en la misma consulta): cómo paga el CLIENTE el pedido
 * ('transfer'/'cash'), cuánto cobrar, y si el motorizado ya le entregó ese
 * efectivo al negocio — distinto de `payment_method` (tarifa de envío).
 */
class DeliveryCashSettlementTest extends TestCase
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

    public function test_a_cash_order_without_an_explicit_amount_defaults_to_the_order_total_via_the_external_api(): void
    {
        $business = $this->approvedBusiness();
        ['plainTextKey' => $plainTextKey] = BusinessApiKey::generate($business->id, 'Integración');

        $response = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), [
                'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
                'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
                'recipient_name' => 'Juan Pérez',
                'order_total' => 18.50,
                'order_payment_method' => 'cash',
            ])
            ->assertCreated();

        $this->assertSame('cash', $response->json('order_payment_method'));
        $this->assertSame('18.50', $response->json('cash_to_collect'));
    }

    public function test_a_transfer_order_needs_no_cash_to_collect(): void
    {
        $business = $this->approvedBusiness();
        ['plainTextKey' => $plainTextKey] = BusinessApiKey::generate($business->id, 'Integración');

        $response = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), [
                'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
                'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
                'recipient_name' => 'Juan Pérez',
                'order_total' => 18.50,
                'order_payment_method' => 'transfer',
            ])
            ->assertCreated();

        $this->assertSame('transfer', $response->json('order_payment_method'));
        $this->assertNull($response->json('cash_to_collect'));
    }

    public function test_the_courier_can_settle_the_cash_with_the_business(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
            'order_payment_method' => 'cash',
            'cash_to_collect' => 15,
        ]);
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        $this->assertNull($delivery->fresh()->cash_settled_at);

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.settle-cash', $delivery))
            ->assertRedirect();

        $delivery->refresh();
        $this->assertNotNull($delivery->cash_settled_at);
        $this->assertDatabaseHas('delivery_events', ['delivery_id' => $delivery->id, 'event' => 'cash_settled']);
    }

    public function test_a_stranger_cannot_settle_someone_elses_delivery(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $stranger = CourierProfile::factory()->create();

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
            'order_payment_method' => 'cash',
            'cash_to_collect' => 15,
        ]);
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        $this->actingAs($stranger->user)
            ->post(route('courier.deliveries.settle-cash', $delivery))
            ->assertForbidden();

        $this->assertNull($delivery->fresh()->cash_settled_at);
    }

    public function test_settling_cash_twice_does_not_queue_a_second_webhook(): void
    {
        Http::fake();

        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $business->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => 'un-secret']);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
            'order_payment_method' => 'cash',
            'cash_to_collect' => 15,
        ]);
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        $this->actingAs($courier->user)->post(route('courier.deliveries.settle-cash', $delivery));
        $firstSettledAt = $delivery->fresh()->cash_settled_at;

        $this->actingAs($courier->user)->post(route('courier.deliveries.settle-cash', $delivery));

        $this->assertTrue($firstSettledAt->equalTo($delivery->fresh()->cash_settled_at));
        $this->assertSame(1, WebhookDelivery::query()->where('event', 'cash_settled')->count());
    }
}
