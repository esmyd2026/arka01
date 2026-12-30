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
 * Códigos de confirmación (vertical Delivery) — pickup_code lo tiene el
 * negocio (se lo dicta al motorizado al llegar al local), delivery_code lo
 * tiene el destinatario (se lo da al motorizado al recibir el pedido). Ver
 * DeliveryLifecycle::advance() y App\Models\Delivery::$hidden.
 */
class DeliveryConfirmationCodeTest extends TestCase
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
            'delivery_fleet_id' => $fleet->id,
            'courier_user_id' => $courier->user_id,
            'invited_by' => $business->user_id,
            'initiated_by' => 'business',
            'status' => 'pending',
        ]);
        DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $fleet->id,
            'courier_user_id' => $courier->user_id,
            'added_by' => $business->user_id,
            'joined_at' => now(),
        ]);
        $invitation->update(['status' => 'accepted', 'responded_at' => now()]);

        return $courier;
    }

    private function deliveryPayload(): array
    {
        return [
            'origin_lat' => -0.1807,
            'origin_lng' => -78.4678,
            'origin_address' => 'Av. Amazonas',
            'destination_lat' => -0.2100,
            'destination_lng' => -78.5000,
            'destination_address' => 'Calle Falsa 123',
            'recipient_name' => 'Juan Pérez',
            'recipient_phone' => '0991234567',
        ];
    }

    private function claimedDelivery(Business $business, CourierProfile $courier): Delivery
    {
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        return $delivery->fresh();
    }

    public function test_a_delivery_is_created_with_two_different_four_digit_codes(): void
    {
        $business = $this->approvedBusiness();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->assertMatchesRegularExpression('/^\d{4}$/', $delivery->pickup_code);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $delivery->delivery_code);
        $this->assertNotSame($delivery->pickup_code, $delivery->delivery_code);
    }

    public function test_picking_up_is_rejected_without_the_correct_pickup_code(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->claimedDelivery($business, $courier);
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'to_pickup']));
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'arrived_pickup']));

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'picked_up']), ['code' => '0000'])
            ->assertSessionHasErrors('code');

        $this->assertSame('arrived_pickup', $delivery->fresh()->status);
    }

    public function test_picking_up_works_with_the_correct_pickup_code(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->claimedDelivery($business, $courier);
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'to_pickup']));
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'arrived_pickup']));

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'picked_up']), ['code' => $delivery->pickup_code])
            ->assertRedirect();

        $this->assertSame('picked_up', $delivery->fresh()->status);
    }

    public function test_delivering_is_rejected_without_the_correct_delivery_code(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->claimedDelivery($business, $courier);
        foreach (['to_pickup', 'arrived_pickup'] as $step) {
            $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, $step]));
        }
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'picked_up']), ['code' => $delivery->fresh()->pickup_code]);
        foreach (['in_transit', 'arrived_destination'] as $step) {
            $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, $step]));
        }

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'delivered']), ['code' => '0000'])
            ->assertSessionHasErrors('code');

        $this->assertSame('arrived_destination', $delivery->fresh()->status);
    }

    public function test_delivering_works_with_the_correct_delivery_code(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->claimedDelivery($business, $courier);
        foreach (['to_pickup', 'arrived_pickup'] as $step) {
            $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, $step]));
        }
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'picked_up']), ['code' => $delivery->fresh()->pickup_code]);
        foreach (['in_transit', 'arrived_destination'] as $step) {
            $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, $step]));
        }

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'delivered']), ['code' => $delivery->fresh()->delivery_code])
            ->assertRedirect();

        $this->assertSame('delivered', $delivery->fresh()->status);
    }

    /**
     * Pedido explícito del usuario: el negocio ahora también ve el código
     * de entrega (antes solo el pickup_code) — por si el cliente lo pierde
     * y llama preguntando. El motorizado sigue sin ver ninguno de los dos,
     * ver el test de abajo.
     */
    public function test_the_business_can_see_both_the_pickup_and_the_delivery_code(): void
    {
        $business = $this->approvedBusiness();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $response = $this->actingAs($business->user)->get(route('business.deliveries.show', $delivery));

        $response->assertInertia(fn ($page) => $page
            ->where('delivery.pickup_code', $delivery->pickup_code)
            ->where('delivery.delivery_code', $delivery->delivery_code));
    }

    public function test_the_courier_never_sees_either_code_on_the_web_detail_page(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->claimedDelivery($business, $courier);

        $response = $this->actingAs($courier->user)->get(route('courier.deliveries.show', $delivery));

        $response->assertInertia(fn ($page) => $page
            ->missing('delivery.pickup_code')
            ->missing('delivery.delivery_code'));
    }

    public function test_the_courier_api_resource_never_exposes_either_code(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->claimedDelivery($business, $courier);

        $response = $this->actingAs($courier->user, 'sanctum')->getJson("/api/v1/courier/deliveries/{$delivery->id}");

        $response->assertJsonMissingPath('delivery.pickup_code')->assertJsonMissingPath('delivery.delivery_code');
    }

    /**
     * Con 4 dígitos el espacio se reduce a 9000 combinaciones (antes
     * 900000 con 6) — la garantía real ya no puede depender solo de la
     * suerte. Prueba la condición de exclusión directamente (es un método
     * privado, vía Reflection), sin pasar por el azar del generador: un
     * código en uso por una entrega todavía abierta cuenta como ocupado...
     */
    public function test_a_code_from_a_delivery_still_open_counts_as_taken(): void
    {
        $business = $this->approvedBusiness();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $open = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $open->forceFill(['pickup_code' => '1234'])->save();

        $method = new \ReflectionMethod(Delivery::class, 'confirmationCodeIsTaken');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke(null, '1234'));
    }

    /** ...pero una vez que esa entrega se cierra, su código deja de contar y puede reutilizarse. */
    public function test_a_code_from_a_closed_delivery_no_longer_counts_as_taken(): void
    {
        $business = $this->approvedBusiness();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $closed = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $closed->forceFill(['pickup_code' => '1234', 'status' => 'cancelled'])->save();

        $method = new \ReflectionMethod(Delivery::class, 'confirmationCodeIsTaken');
        $method->setAccessible(true);

        $this->assertFalse($method->invoke(null, '1234'));
    }

    /**
     * `resyncStaleConfirmationCodes()` (pedido explícito del usuario: "los
     * códigos ahora son de 4 y no coinciden con la demo de los
     * motorizados") — corrige entregas sembradas antes del cambio a 4
     * dígitos, sin tocar las que ya están bien ni las ya cerradas.
     */
    public function test_resync_fixes_only_open_deliveries_with_the_wrong_code_length(): void
    {
        $business = $this->approvedBusiness();

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $stale = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $stale->forceFill(['pickup_code' => '123456', 'delivery_code' => '654321'])->save();

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $already4 = Delivery::query()->where('business_id', $business->id)->where('id', '!=', $stale->id)->firstOrFail();
        $originalPickup = $already4->pickup_code;
        $originalDelivery = $already4->delivery_code;

        $closedStale = Delivery::factory()->for($business)->create([
            'pickup_code' => '999999', 'delivery_code' => '888888', 'status' => 'delivered',
        ]);

        $fixed = Delivery::resyncStaleConfirmationCodes();

        $this->assertSame(1, $fixed);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $stale->fresh()->pickup_code);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $stale->fresh()->delivery_code);
        $this->assertNotSame($stale->fresh()->pickup_code, $stale->fresh()->delivery_code);
        $this->assertSame($originalPickup, $already4->fresh()->pickup_code);
        $this->assertSame($originalDelivery, $already4->fresh()->delivery_code);
        $this->assertSame('999999', $closedStale->fresh()->pickup_code);
    }

    public function test_the_public_tracking_page_exposes_the_delivery_code_only_while_live(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->claimedDelivery($business, $courier);

        $url = URL::temporarySignedRoute('public.deliveries.track.status', now()->addHours(24), ['delivery' => $delivery->public_id]);
        $this->get($url)->assertJson(['delivery_code' => null]);

        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'to_pickup']));

        $this->get($url)->assertJson(['delivery_code' => $delivery->fresh()->delivery_code]);
    }
}
