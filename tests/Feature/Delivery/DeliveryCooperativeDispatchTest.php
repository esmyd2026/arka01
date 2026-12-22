<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryCooperativeMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Cooperativa de motorizados como proveedor específico de un negocio
 * (vertical Delivery) — antes `forCooperativePool()` barría motorizados de
 * TODAS las cooperativas aprobadas, sin que el negocio pudiera elegir con
 * cuál trabajar. Ver App\Services\Delivery\DeliveryDispatchCandidates::forCooperativePool()
 * y DeliveryDispatchAdvancer::expandSearch().
 */
class DeliveryCooperativeDispatchTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    private function approvedCooperative(string $name): DeliveryCooperative
    {
        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => $name]);
        $cooperative->forceFill(['status' => 'approved'])->save();

        return $cooperative->fresh();
    }

    private function courierInCooperative(DeliveryCooperative $cooperative, float $lat, float $lng): CourierProfile
    {
        $courier = CourierProfile::factory()->create(['current_lat' => $lat, 'current_lng' => $lng]);
        DeliveryCooperativeMembership::query()->create([
            'delivery_cooperative_id' => $cooperative->id,
            'courier_user_id' => $courier->user_id,
            'invited_by_user_id' => $cooperative->user_id,
            'status' => 'accepted',
            'responded_at' => now(),
        ]);

        return $courier;
    }

    private function openDelivery(Business $business): Delivery
    {
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);

        return Delivery::query()->where('business_id', $business->id)->firstOrFail();
    }

    public function test_a_business_without_a_chosen_cooperative_cannot_expand_search_to_cooperative(): void
    {
        Queue::fake();
        $business = $this->approvedBusiness();
        $this->approvedCooperative('Cooperativa Sur'); // existe, pero el negocio no la eligió
        $delivery = $this->openDelivery($business);
        $delivery->forceFill(['pool_exhausted_at' => now()])->save();

        $this->actingAs($business->user)
            ->post(route('business.deliveries.expand-search', $delivery), ['pool' => 'cooperative'])
            ->assertSessionHasErrors('pool');

        $this->assertNull($delivery->fresh()->delivery_cooperative_id);
    }

    public function test_expanding_to_cooperative_only_offers_couriers_from_the_chosen_cooperative(): void
    {
        Queue::fake();
        $business = $this->approvedBusiness();

        $chosen = $this->approvedCooperative('Cooperativa Norte');
        $other = $this->approvedCooperative('Cooperativa Sur');
        $courierInChosen = $this->courierInCooperative($chosen, -0.1810, -78.4680);
        $courierInOther = $this->courierInCooperative($other, -0.1811, -78.4681);

        $business->update(['delivery_cooperative_id' => $chosen->id]);

        $delivery = $this->openDelivery($business);
        $delivery->forceFill(['pool_exhausted_at' => now()])->save();

        $this->actingAs($business->user)
            ->post(route('business.deliveries.expand-search', $delivery), ['pool' => 'cooperative'])
            ->assertRedirect();

        $delivery->refresh();
        $this->assertSame($chosen->id, $delivery->delivery_cooperative_id);
        $this->assertSame($courierInChosen->user_id, $delivery->courier_user_id);
        $this->assertNotSame($courierInOther->user_id, $delivery->courier_user_id);
    }

    /**
     * Pedido explícito del usuario: "un motorizado puede pertenecer a
     * varias cooperativas... si pone las de una, le va a llegar solo las de
     * una" — un motorizado que pausó las ofertas de ESTA cooperativa no
     * debe recibir nada de su pool, aunque siga siendo miembro activo.
     */
    public function test_a_courier_who_paused_requests_from_a_cooperative_is_not_offered_its_deliveries(): void
    {
        Queue::fake();
        $business = $this->approvedBusiness();
        $cooperative = $this->approvedCooperative('Cooperativa Norte');
        $paused = $this->courierInCooperative($cooperative, -0.1810, -78.4680);
        $available = $this->courierInCooperative($cooperative, -0.1811, -78.4681);

        DeliveryCooperativeMembership::query()
            ->where('courier_user_id', $paused->user_id)
            ->update(['requests_disabled' => true]);

        $business->update(['delivery_cooperative_id' => $cooperative->id]);

        $delivery = $this->openDelivery($business);
        $delivery->forceFill(['pool_exhausted_at' => now()])->save();

        $this->actingAs($business->user)
            ->post(route('business.deliveries.expand-search', $delivery), ['pool' => 'cooperative'])
            ->assertRedirect();

        $this->assertSame($available->user_id, $delivery->fresh()->courier_user_id);
    }

    public function test_the_business_can_choose_and_clear_a_cooperative(): void
    {
        $business = $this->approvedBusiness();
        $cooperative = $this->approvedCooperative('Cooperativa Norte');

        $this->actingAs($business->user)
            ->post(route('business.delivery-cooperative.update'), ['delivery_cooperative_id' => $cooperative->id])
            ->assertRedirect();
        $this->assertSame($cooperative->id, $business->fresh()->delivery_cooperative_id);

        $this->actingAs($business->user)
            ->delete(route('business.delivery-cooperative.destroy'))
            ->assertRedirect();
        $this->assertNull($business->fresh()->delivery_cooperative_id);
    }

    public function test_the_cooperative_dashboard_lists_its_own_roster_and_unassigned_deliveries(): void
    {
        Queue::fake();
        $business = $this->approvedBusiness();
        $cooperative = $this->approvedCooperative('Cooperativa Norte');
        $courier = $this->courierInCooperative($cooperative, -0.1810, -78.4680);
        $business->update(['delivery_cooperative_id' => $cooperative->id]);

        $delivery = $this->openDelivery($business);
        $delivery->forceFill(['pool_exhausted_at' => now()])->save();
        $this->actingAs($business->user)->post(route('business.deliveries.expand-search', $delivery), ['pool' => 'cooperative']);

        // El motorizado rechaza — la entrega vuelve a quedar sin candidato
        // dentro del mismo pool de cooperativa, ahora sí "sin asignar".
        $this->actingAs($courier->user)->post(route('courier.deliveries.reject-offer', $delivery->fresh()));

        $response = $this->actingAs($cooperative->user)->get(route('delivery-cooperative.deliveries.index'));

        $response->assertOk()->assertInertia(fn ($page) => $page
            ->component('Cooperative/Delivery/Dashboard')
            ->has('couriers', 1)
            ->where('couriers.0.user_id', $courier->user_id)
            ->has('needsAssignment', 1));
    }

    /**
     * Reporte dividido (pedido explícito del usuario: "las entregas
     * debería existir un reporte dividido por lo entregado, lo que está en
     * gestión y las nuevas solicitudes... en todas [las pantallas]").
     */
    public function test_the_cooperative_dashboard_reports_managing_and_delivered_buckets(): void
    {
        Queue::fake();
        $cooperative = $this->approvedCooperative('Cooperativa Norte');
        $courier = $this->courierInCooperative($cooperative, -0.1810, -78.4680);

        // Cada entrega de una business DISTINTA — openDelivery() busca la
        // primera entrega de la business por id, no la última creada, así
        // que reusar la misma business para varias entregas en un mismo
        // test mezclaría las filas entre sí.
        $managingBusiness = $this->approvedBusiness();
        $managingBusiness->update(['delivery_cooperative_id' => $cooperative->id]);
        $managingDelivery = $this->openDelivery($managingBusiness);
        $managingDelivery->forceFill([
            'delivery_cooperative_id' => $cooperative->id,
            'courier_user_id' => $courier->user_id,
            'status' => 'in_transit',
        ])->save();

        $deliveredBusiness = $this->approvedBusiness();
        $deliveredBusiness->update(['delivery_cooperative_id' => $cooperative->id]);
        $deliveredDelivery = $this->openDelivery($deliveredBusiness);
        $deliveredDelivery->forceFill([
            'delivery_cooperative_id' => $cooperative->id,
            'courier_user_id' => $courier->user_id,
            'status' => 'delivered',
        ])->save();

        // De otra cooperativa — no debe contarse acá.
        $otherCooperative = $this->approvedCooperative('Cooperativa Sur');
        $otherBusiness = $this->approvedBusiness();
        $otherBusiness->update(['delivery_cooperative_id' => $otherCooperative->id]);
        $otherDelivery = $this->openDelivery($otherBusiness);
        $otherDelivery->forceFill(['delivery_cooperative_id' => $otherCooperative->id, 'status' => 'delivered'])->save();

        $response = $this->actingAs($cooperative->user)->get(route('delivery-cooperative.deliveries.index'));

        $response->assertOk()->assertInertia(fn ($page) => $page
            ->where('stats.managing', 1)
            ->where('stats.delivered', 1)
            ->has('managing', 1)
            ->where('managing.0.id', $managingDelivery->id)
            ->has('delivered.data', 1)
            ->where('delivered.data.0.id', $deliveredDelivery->id));
    }

    public function test_the_cooperative_can_manually_assign_an_unassigned_delivery_to_its_own_courier(): void
    {
        Queue::fake();
        $business = $this->approvedBusiness();
        $cooperative = $this->approvedCooperative('Cooperativa Norte');
        $courier = $this->courierInCooperative($cooperative, -0.1810, -78.4680);
        $business->update(['delivery_cooperative_id' => $cooperative->id]);

        $delivery = $this->openDelivery($business);
        $delivery->forceFill(['delivery_cooperative_id' => $cooperative->id, 'pool_exhausted_at' => now()])->save();

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.deliveries.assign', $delivery), ['courier_user_id' => $courier->user_id])
            ->assertRedirect();

        $this->assertSame($courier->user_id, $delivery->fresh()->courier_user_id);
        $this->assertSame('searching_courier', $delivery->fresh()->status);
    }

    public function test_the_cooperative_cannot_assign_a_delivery_to_a_courier_outside_its_own_roster(): void
    {
        Queue::fake();
        $business = $this->approvedBusiness();
        $cooperative = $this->approvedCooperative('Cooperativa Norte');
        $outsider = CourierProfile::factory()->create();
        $business->update(['delivery_cooperative_id' => $cooperative->id]);

        $delivery = $this->openDelivery($business);
        $delivery->forceFill(['delivery_cooperative_id' => $cooperative->id, 'pool_exhausted_at' => now()])->save();

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.deliveries.assign', $delivery), ['courier_user_id' => $outsider->user_id])
            ->assertSessionHasErrors('courier_user_id');

        $this->assertNull($delivery->fresh()->courier_user_id);
    }

    public function test_a_cooperative_cannot_assign_a_delivery_belonging_to_another_cooperatives_pool(): void
    {
        Queue::fake();
        $business = $this->approvedBusiness();
        $mine = $this->approvedCooperative('Cooperativa Norte');
        $someoneElses = $this->approvedCooperative('Cooperativa Sur');
        $courier = $this->courierInCooperative($mine, -0.1810, -78.4680);

        $delivery = $this->openDelivery($business);
        $delivery->forceFill(['delivery_cooperative_id' => $someoneElses->id, 'pool_exhausted_at' => now()])->save();

        $this->actingAs($mine->user)
            ->post(route('delivery-cooperative.deliveries.assign', $delivery), ['courier_user_id' => $courier->user_id])
            ->assertForbidden();
    }
}
