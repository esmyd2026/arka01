<?php

namespace Tests\Feature\Admin;

use App\Models\Business;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_admin_can_filter_deliveries_by_status(): void
    {
        $delivery = $this->approvedBusinessWithDelivery();
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.deliveries.index', ['status' => 'searching_courier']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('deliveries.data.0.id', $delivery->id));

        $this->actingAs($admin)
            ->get(route('admin.deliveries.index', ['status' => 'delivered']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('deliveries.data', []));
    }
}
