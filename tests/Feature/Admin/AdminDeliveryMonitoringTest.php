<?php

namespace Tests\Feature\Admin;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Monitoreo operativo de entregas (vertical Delivery, Fase 9) — solo
 * lectura, mismo criterio que el resto de las pantallas admin.
 */
class AdminDeliveryMonitoringTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusinessWithDelivery(): Delivery
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);

        return Delivery::query()->where('business_id', $business->id)->firstOrFail();
    }

    public function test_a_regular_user_cannot_access_delivery_monitoring(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('admin.deliveries.index'))
            ->assertForbidden();
    }

    public function test_an_admin_can_list_deliveries(): void
    {
        $delivery = $this->approvedBusinessWithDelivery();
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.deliveries.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('deliveries.data.0.recipient_name', $delivery->recipient_name));
    }

    public function test_an_admin_can_view_a_delivery_with_its_event_trail(): void
    {
        $delivery = $this->approvedBusinessWithDelivery();
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.deliveries.show', $delivery))
            ->assertOk();

        $this->assertDatabaseHas('delivery_events', ['delivery_id' => $delivery->id, 'event' => 'created']);
    }

    /**
     * Reporte dividido (pedido explícito del usuario: "las entregas debería
     * existir un reporte dividido por lo entregado, lo que está en gestión
     * y las nuevas solicitudes") — reemplaza el viejo filtro libre de
     * estado por las 4 categorías de DeliveryStatusBucket.
     */
    public function test_admin_can_filter_deliveries_by_bucket(): void
    {
        $delivery = $this->approvedBusinessWithDelivery();
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.deliveries.index', ['bucket' => 'new']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('deliveries.data.0.id', $delivery->id)
                ->where('bucket', 'new')
                ->where('bucketCounts.new', 1)
                ->where('bucketCounts.delivered', 0));

        $this->actingAs($admin)
            ->get(route('admin.deliveries.index', ['bucket' => 'delivered']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('deliveries.data', []));

        // Un valor inválido no rompe la pantalla — cae al bucket por defecto.
        $this->actingAs($admin)
            ->get(route('admin.deliveries.index', ['bucket' => 'algo-inventado']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('bucket', 'new'));
    }

    /**
     * Reasignar a mano (pedido explícito del usuario: "el panel admin se
     * siente corto") — mismo guard que business.deliveries.assign-courier
     * (ver tests\Feature\Delivery\DeliveryDispatchTest), sin el chequeo de
     * dueño: cualquier motorizado aprobado y disponible sirve, sin importar
     * su flota o cooperativa.
     */
    public function test_an_admin_can_reassign_a_delivery_still_searching_for_a_courier(): void
    {
        Queue::fake();

        $delivery = $this->approvedBusinessWithDelivery();
        $admin = User::factory()->create(['is_admin' => true]);
        $chosen = CourierProfile::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.deliveries.reassign', $delivery), ['courier_user_id' => $chosen->user_id])
            ->assertRedirect();

        $delivery->refresh();
        $this->assertSame($chosen->user_id, $delivery->courier_user_id);
        $this->assertSame('searching_courier', $delivery->status);
    }

    public function test_reassigning_an_unavailable_courier_is_rejected(): void
    {
        $delivery = $this->approvedBusinessWithDelivery();
        $admin = User::factory()->create(['is_admin' => true]);
        $offline = CourierProfile::factory()->create(['is_available' => false]);

        $this->actingAs($admin)
            ->post(route('admin.deliveries.reassign', $delivery), ['courier_user_id' => $offline->user_id])
            ->assertSessionHasErrors('courier_user_id');
    }

    public function test_a_delivery_no_longer_searching_cannot_be_reassigned(): void
    {
        $delivery = $this->approvedBusinessWithDelivery();
        $delivery->update(['status' => 'delivered']);
        $admin = User::factory()->create(['is_admin' => true]);
        $chosen = CourierProfile::factory()->create();

        $this->actingAs($admin)
            ->post(route('admin.deliveries.reassign', $delivery), ['courier_user_id' => $chosen->user_id]);

        $this->assertSame('delivered', $delivery->fresh()->status);
    }

    public function test_a_regular_user_cannot_reassign_or_search_couriers(): void
    {
        $delivery = $this->approvedBusinessWithDelivery();
        $chosen = CourierProfile::factory()->create();

        $this->actingAs(User::factory()->create())
            ->post(route('admin.deliveries.reassign', $delivery), ['courier_user_id' => $chosen->user_id])
            ->assertForbidden();

        $this->actingAs(User::factory()->create())
            ->get(route('admin.deliveries.search-couriers', ['q' => 'x']))
            ->assertForbidden();
    }

    /**
     * Sin restricción de flota (a diferencia de la búsqueda del negocio) —
     * el admin tiene que poder encontrar a CUALQUIER motorizado aprobado.
     */
    public function test_admin_courier_search_is_not_scoped_to_any_fleet(): void
    {
        $this->approvedBusinessWithDelivery();
        $admin = User::factory()->create(['is_admin' => true]);
        $courier = CourierProfile::factory()->create();
        $courier->user()->update(['name' => 'Zoilo Buscable']);

        $this->actingAs($admin)
            ->get(route('admin.deliveries.search-couriers', ['q' => 'Zoilo']))
            ->assertOk()
            ->assertJsonFragment(['user_id' => $courier->user_id]);
    }
}
