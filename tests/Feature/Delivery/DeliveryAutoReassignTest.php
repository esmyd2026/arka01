<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use App\Services\Delivery\CourierAvailabilityUpdater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Pedido explícito del usuario: "que se puedan también colocar como una
 * asignación automática... que el que esté más cercano, que esté
 * disponible, se le pueda asignar automáticamente si llega. Pero eso sí,
 * yo lo puedo activar o no" — ver DeliveryDispatchAdvancer::offerExhaustedDeliveriesTo(),
 * enganchado desde CourierAvailabilityUpdater::update() solo en la
 * transición desconectado→disponible.
 */
class DeliveryAutoReassignTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(bool $autoReassign = false): Business
    {
        $business = Business::query()->create([
            'user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central',
            'auto_reassign_courier' => $autoReassign,
        ]);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    private function joinFleet(Business $business, CourierProfile $courier): void
    {
        $fleet = $business->primaryDeliveryFleet();
        DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->user_id,
            'added_by' => $business->user_id, 'joined_at' => now(),
        ]);
    }

    /** Entrega con la flota ya agotada (pool_exhausted_at), esperando reclamo manual. */
    private function exhaustedDelivery(Business $business): Delivery
    {
        return Delivery::factory()->for($business)->create([
            'delivery_fleet_id' => $business->primaryDeliveryFleet()->id,
            'status' => 'searching_courier',
            'courier_user_id' => null,
            'pool_exhausted_at' => now()->subMinute(),
            'origin_lat' => -0.185, 'origin_lng' => -78.465,
            'destination_lat' => -0.21, 'destination_lng' => -78.50,
        ]);
    }

    public function test_connecting_offers_the_exhausted_delivery_when_the_toggle_is_on(): void
    {
        Queue::fake();
        $business = $this->approvedBusiness(autoReassign: true);
        $courier = CourierProfile::factory()->create(['is_available' => false]);
        $this->joinFleet($business, $courier);
        $delivery = $this->exhaustedDelivery($business);

        app(CourierAvailabilityUpdater::class)->update($courier, -0.186, -78.466, true);

        $this->assertSame($courier->user_id, $delivery->fresh()->courier_user_id);
        $this->assertNotNull($delivery->fresh()->current_offer_expires_at);
    }

    public function test_connecting_does_not_offer_anything_when_the_toggle_is_off(): void
    {
        $business = $this->approvedBusiness(autoReassign: false);
        $courier = CourierProfile::factory()->create(['is_available' => false]);
        $this->joinFleet($business, $courier);
        $delivery = $this->exhaustedDelivery($business);

        app(CourierAvailabilityUpdater::class)->update($courier, -0.186, -78.466, true);

        $this->assertNull($delivery->fresh()->courier_user_id);
    }

    public function test_an_out_of_range_courier_is_not_offered_the_delivery(): void
    {
        $business = $this->approvedBusiness(autoReassign: true);
        $courier = CourierProfile::factory()->create(['is_available' => false]);
        $this->joinFleet($business, $courier);
        $delivery = $this->exhaustedDelivery($business);

        // Mismo país, pero a cientos de km del punto de recogida.
        app(CourierAvailabilityUpdater::class)->update($courier, -10.0, -70.0, true);

        $this->assertNull($delivery->fresh()->courier_user_id);
    }

    public function test_a_periodic_ping_while_already_available_does_not_retrigger_the_offer(): void
    {
        Queue::fake();
        $business = $this->approvedBusiness(autoReassign: true);
        $courier = CourierProfile::factory()->create(['is_available' => true]);
        $this->joinFleet($business, $courier);
        $delivery = $this->exhaustedDelivery($business);

        // Ya estaba disponible ANTES de este ping (no es una conexión
        // nueva) — no debería haber tocado esta entrega para nada.
        app(CourierAvailabilityUpdater::class)->update($courier, -0.186, -78.466, true);

        $this->assertNull($delivery->fresh()->courier_user_id);
    }
}
