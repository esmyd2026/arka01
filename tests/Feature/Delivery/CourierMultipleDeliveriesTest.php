<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use App\Services\Delivery\CourierActiveRunResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Pedido explícito del usuario: "un motorizado se puede llevar varios
 * pedidos... va a construir como una ruta de envío... que tenga presente
 * cuál fue el primer pedido que se le asignó y cuál le queda más cerca" —
 * nada en el despacho MANUAL bloqueaba esto antes (solo el despacho
 * AUTOMÁTICO evita ofrecerle más a alguien ocupado, eso sigue igual); lo
 * que faltaba era mostrarlo ordenado — ver CourierActiveRunResolver.
 */
class CourierMultipleDeliveriesTest extends TestCase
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

    public function test_a_business_can_assign_a_second_delivery_to_a_courier_already_busy_with_one(): void
    {
        // Sin esto, el job ExpireDeliveryOffer corre YA MISMO en el driver
        // 'sync' de testing (ignora el delay de 30s) y deshace la oferta
        // recién hecha antes de que el test llegue a comprobarla — un
        // artefacto del entorno de pruebas, no un bug real (en producción
        // sí se respeta la ventana real de 30s).
        Queue::fake();

        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Primer cliente',
        ]);
        $first = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $first));

        // Segunda entrega, mismo motorizado — ya está ocupado con la
        // primera, pero el negocio decide igual asignársela a mano.
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2200, 'destination_lng' => -78.5100,
            'recipient_name' => 'Segundo cliente',
        ]);
        $second = Delivery::query()->where('business_id', $business->id)->where('id', '!=', $first->id)->firstOrFail();

        $this->actingAs($business->user)
            ->post(route('business.deliveries.assign-courier', $second), ['courier_user_id' => $courier->user_id])
            ->assertRedirect();

        $this->assertSame($courier->user_id, $second->fresh()->courier_user_id);

        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $second));

        $this->assertDatabaseHas('deliveries', ['id' => $first->id, 'courier_user_id' => $courier->user_id]);
        $this->assertDatabaseHas('deliveries', ['id' => $second->id, 'courier_user_id' => $courier->user_id]);
    }

    public function test_the_fleet_map_shows_how_many_active_deliveries_a_courier_already_has(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $courier->update(['current_lat' => -0.186, 'current_lng' => -78.466, 'is_available' => true]);

        Delivery::factory()->for($business)->create(['courier_user_id' => $courier->user_id, 'status' => 'in_transit']);
        Delivery::factory()->for($business)->create(['courier_user_id' => $courier->user_id, 'status' => 'picked_up']);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Tercer cliente',
        ]);
        $delivery = Delivery::query()->where('business_id', $business->id)->where('status', 'searching_courier')->firstOrFail();

        $response = $this->actingAs($business->user)
            ->getJson(route('business.deliveries.fleet-map', $delivery))
            ->assertOk();

        $this->assertSame(2, $response->json('couriers.0.active_deliveries_count'));
        $this->assertSame('busy', $response->json('couriers.0.operational_status'));
    }

    public function test_the_active_run_is_ordered_by_distance_to_the_next_stop_nearest_first(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $courier->update(['current_lat' => 0.0, 'current_lng' => 0.0]);

        // Todavía sin recoger — la próxima parada es el ORIGEN de cada una.
        $far = Delivery::factory()->for($business)->create([
            'courier_user_id' => $courier->user_id, 'status' => 'courier_assigned',
            'assigned_at' => now()->subMinutes(10),
            'origin_lat' => 1.0, 'origin_lng' => 1.0,
        ]);
        $near = Delivery::factory()->for($business)->create([
            'courier_user_id' => $courier->user_id, 'status' => 'courier_assigned',
            'assigned_at' => now()->subMinutes(5),
            'origin_lat' => 0.01, 'origin_lng' => 0.01,
        ]);

        $run = CourierActiveRunResolver::forCourier($courier->user);

        // "Cuál fue el primer pedido asignado" — por orden real de
        // asignación, sin importar cuál quede más cerca ahora.
        $this->assertSame(1, $run[$far->id]['assignment_order']);
        $this->assertSame(2, $run[$near->id]['assignment_order']);

        // "Cuál le queda más cerca" — por distancia a la próxima parada,
        // sin importar cuál se asignó primero.
        $this->assertSame(1, $run[$near->id]['route_rank']);
        $this->assertSame(2, $run[$far->id]['route_rank']);
        $this->assertLessThan($run[$far->id]['distance_km'], $run[$near->id]['distance_km']);
    }

    public function test_the_next_stop_is_the_destination_once_already_picked_up(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $courier->update(['current_lat' => 0.0, 'current_lng' => 0.0]);

        $delivery = Delivery::factory()->for($business)->create([
            'courier_user_id' => $courier->user_id, 'status' => 'in_transit',
            'origin_lat' => 5.0, 'origin_lng' => 5.0,
            'destination_lat' => 0.02, 'destination_lng' => 0.02,
        ]);

        $run = CourierActiveRunResolver::forCourier($courier->user);

        $this->assertSame('dropoff', $run[$delivery->id]['next_stop']);
        // Si hubiera usado el origen (a 5 grados) en vez del destino (a
        // 0.02), la distancia sería enorme — confirma que de verdad miró
        // la parada correcta.
        $this->assertLessThan(10, $run[$delivery->id]['distance_km']);
    }

    /**
     * Antes `keyBy('courier_user_id')` pisaba silenciosamente la segunda
     * entrega activa de un mismo motorizado — la cooperativa nunca se
     * enteraba de que llevaba más de una.
     */
    public function test_the_cooperative_dashboard_counts_every_active_delivery_not_just_the_last_one(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);

        $cooperative = \App\Models\DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Cooperativa Norte']);
        $cooperative->forceFill(['status' => 'approved'])->save();
        \App\Models\DeliveryCooperativeMembership::query()->create([
            'delivery_cooperative_id' => $cooperative->id, 'courier_user_id' => $courier->user_id,
            'invited_by_user_id' => $cooperative->user_id, 'status' => 'accepted',
        ]);

        Delivery::factory()->for($business)->create(['courier_user_id' => $courier->user_id, 'status' => 'in_transit']);
        Delivery::factory()->for($business)->create(['courier_user_id' => $courier->user_id, 'status' => 'picked_up']);

        $response = $this->actingAs($cooperative->user)->get(route('delivery-cooperative.deliveries.index'));

        $response->assertInertia(fn ($page) => $page->where('couriers.0.active_deliveries_count', 2));
    }
}
