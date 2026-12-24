<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use App\Services\Delivery\DeliveryLifecycle;
use App\Services\Delivery\DeliveryQuoteCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Entregas del lado del motorizado desde la app Flutter (vertical
 * Delivery) — mismas reglas que la web (App\Http\Controllers\CourierDeliveryController),
 * reusando los mismos servicios (DeliveryLifecycle, DeliveryDispatchAdvancer,
 * DeliveryIncidentReporter). Estos casos se enfocan en el contrato JSON del
 * canal móvil, no repiten cada regla de negocio ya cubierta en
 * tests/Feature/Delivery/*.
 */
class MobileCourierDeliveryTest extends TestCase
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

    /**
     * Crea la entrega directo por los servicios (no por HTTP con
     * actingAs()): mezclar actingAs() (sesión) con tokens Bearer Sanctum
     * en el mismo método de test hace que Sanctum autentique la petición
     * siguiente con el usuario de la SESIÓN en vez del Bearer (mismo
     * problema ya documentado — colisión de guards). Evitarlo de raíz en
     * vez de pelear con el orden de los actingAs().
     */
    private function openDelivery(Business $business): Delivery
    {
        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000);

        return app(DeliveryLifecycle::class)->create([
            'business_id' => $business->id,
            'delivery_fleet_id' => $business->primaryDeliveryFleet()->id,
            'origin_lat' => -0.1807,
            'origin_lng' => -78.4678,
            'destination_lat' => -0.2100,
            'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
            'distance_km' => $quote['distance_km'],
            'rate_per_km_snapshot' => $quote['rate_per_km'],
            'price' => $quote['total_price'],
        ], $business->user);
    }

    public function test_the_courier_sees_the_open_delivery_as_available(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $this->openDelivery($business);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->getJson('/api/v1/courier/deliveries');

        $response->assertOk()->assertJsonCount(1, 'available')->assertJsonCount(0, 'assigned');
        $this->assertArrayNotHasKey('price', $response->json('available.0'));
    }

    /**
     * Pedido de un integrador externo (dpikeos): antes `notes` se guardaba
     * pero DeliveryResource nunca lo mandaba a la app del motorizado (solo
     * llegaba al lado web) — y el contacto secundario (respaldo cuando el
     * destinatario no contesta, en un pedido "para otra persona") tiene que
     * llegar también.
     */
    public function test_the_courier_sees_notes_and_the_secondary_contact(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000);

        app(DeliveryLifecycle::class)->create([
            'business_id' => $business->id,
            'delivery_fleet_id' => $business->primaryDeliveryFleet()->id,
            'origin_lat' => -0.1807,
            'origin_lng' => -78.4678,
            'destination_lat' => -0.2100,
            'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
            'recipient_phone' => '0991111111',
            'secondary_contact_name' => 'María (hizo el pedido)',
            'secondary_contact_phone' => '0992222222',
            'notes' => 'Tocar el timbre dos veces',
            // Pedido explícito del usuario: "no veo el número de orden...
            // está muy vago la información del pedido" — mismo gap que
            // notes/secondary_contact tenían antes de arreglarse.
            'external_order_number' => 'PIQ-999',
            'order_total' => 18.5,
            'order_items' => [['name' => 'Hamburguesa', 'quantity' => 2]],
            'order_payment_method' => 'cash',
            'cash_to_collect' => 18.5,
            'distance_km' => $quote['distance_km'],
            'rate_per_km_snapshot' => $quote['rate_per_km'],
            'price' => $quote['total_price'],
        ], $business->user);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->getJson('/api/v1/courier/deliveries');

        $response->assertOk();
        $this->assertSame('Tocar el timbre dos veces', $response->json('available.0.notes'));
        $this->assertSame('María (hizo el pedido)', $response->json('available.0.secondary_contact_name'));
        $this->assertSame('0992222222', $response->json('available.0.secondary_contact_phone'));
        $this->assertSame('PIQ-999', $response->json('available.0.external_order_number'));
        $this->assertSame(18.5, $response->json('available.0.order_total'));
        $this->assertSame('Hamburguesa', $response->json('available.0.order_items.0.name'));
        $this->assertSame('cash', $response->json('available.0.order_payment_method'));
        $this->assertSame(18.5, $response->json('available.0.cash_to_collect'));
    }

    /**
     * Pedido explícito del usuario: "el motorizado... tiene un tiempo" — el
     * cronómetro de la oferta (`current_offer_expires_at`) tiene que llegar
     * a la app, y la oferta puntual NUNCA debe aparecer duplicada (antes
     * salía a la vez en "available" y en "assigned").
     */
    public function test_an_automatic_offer_carries_the_expiry_and_is_never_duplicated(): void
    {
        // Obligatorio: sin esto, bajo QUEUE_CONNECTION=sync (phpunit.xml),
        // ExpireDeliveryOffer corre de inmediato y revierte la oferta antes
        // de que el test pueda observarla (ver tests/Feature/Delivery/
        // DeliveryDispatchTest.php, mismo criterio documentado ahí).
        Queue::fake();

        $business = $this->approvedBusiness();
        $courier = CourierProfile::factory()->create(['current_lat' => -0.1810, 'current_lng' => -78.4680]);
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

        $delivery = $this->openDelivery($business);
        $this->assertSame($courier->user_id, $delivery->fresh()->courier_user_id);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->getJson('/api/v1/courier/deliveries');

        $response->assertOk()->assertJsonCount(0, 'available')->assertJsonCount(1, 'assigned');
        $this->assertNotNull($response->json('assigned.0.current_offer_expires_at'));
    }

    public function test_the_courier_can_claim_an_open_delivery(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->openDelivery($business);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->postJson("/api/v1/courier/deliveries/{$delivery->id}/claim");

        $response->assertOk()->assertJsonPath('delivery.status', 'courier_assigned');
        $this->assertSame($courier->user_id, $delivery->fresh()->courier_user_id);
    }

    public function test_a_courier_outside_the_fleet_cannot_claim(): void
    {
        $business = $this->approvedBusiness();
        $outsider = CourierProfile::factory()->create();
        $delivery = $this->openDelivery($business);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($outsider->user))
            ->postJson("/api/v1/courier/deliveries/{$delivery->id}/claim");

        $response->assertForbidden();
    }

    public function test_the_courier_can_advance_through_the_whole_flow_and_mark_delivered(): void
    {
        Storage::fake('local');

        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->openDelivery($business);
        $token = $this->tokenFor($courier->user);

        $this->withHeader('Authorization', 'Bearer '.$token)->postJson("/api/v1/courier/deliveries/{$delivery->id}/claim")->assertOk();

        foreach (['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination'] as $step) {
            $payload = $step === 'picked_up' ? ['code' => $delivery->pickup_code] : [];
            $this->withHeader('Authorization', 'Bearer '.$token)
                ->postJson("/api/v1/courier/deliveries/{$delivery->id}/advance/{$step}", $payload)
                ->assertOk()
                ->assertJsonPath('delivery.status', $step);
        }

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->post("/api/v1/courier/deliveries/{$delivery->id}/advance/delivered", [
                'proof_photo' => UploadedFile::fake()->image('entrega.jpg'),
                'code' => $delivery->delivery_code,
            ]);

        $response->assertOk()->assertJsonPath('delivery.status', 'delivered');
        $this->assertSame('delivered', $delivery->fresh()->status);
        $this->assertNotNull($delivery->fresh()->proof_photo_path);
    }

    public function test_the_courier_can_mark_a_delivery_failed_with_a_reason(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->openDelivery($business);
        $token = $this->tokenFor($courier->user);

        $this->withHeader('Authorization', 'Bearer '.$token)->postJson("/api/v1/courier/deliveries/{$delivery->id}/claim")->assertOk();
        foreach (['to_pickup', 'arrived_pickup', 'picked_up'] as $step) {
            $payload = $step === 'picked_up' ? ['code' => $delivery->pickup_code] : [];
            $this->withHeader('Authorization', 'Bearer '.$token)->postJson("/api/v1/courier/deliveries/{$delivery->id}/advance/{$step}", $payload)->assertOk();
        }

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/courier/deliveries/{$delivery->id}/fail", ['reason' => 'Dirección inexistente']);

        $response->assertOk()->assertJsonPath('delivery.status', 'delivery_failed');
    }

    public function test_the_courier_can_report_an_incident(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->openDelivery($business);
        $token = $this->tokenFor($courier->user);
        $this->withHeader('Authorization', 'Bearer '.$token)->postJson("/api/v1/courier/deliveries/{$delivery->id}/claim")->assertOk();

        $response = $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson("/api/v1/courier/deliveries/{$delivery->id}/incidents", [
                'type' => 'destinatario_no_responde',
                'description' => 'Nadie contesta en la dirección.',
            ]);

        $response->assertOk();
        $this->assertDatabaseHas('delivery_incidents', ['delivery_id' => $delivery->id, 'type' => 'destinatario_no_responde']);
    }

    public function test_it_requires_a_token(): void
    {
        $this->getJson('/api/v1/courier/deliveries')->assertUnauthorized();
    }
}
