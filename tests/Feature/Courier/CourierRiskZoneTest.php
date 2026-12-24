<?php

namespace Tests\Feature\Courier;

use App\Models\CourierProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pedido explícito del usuario: "así mismo... los motorizados creen sus
 * propias zonas de riesgo" — ver CourierRiskZoneController. Filtro
 * personal (ver tests\Feature\Delivery\DeliveryDispatchTest para el efecto
 * en el despacho), acá solo el CRUD y su autorización.
 */
class CourierRiskZoneTest extends TestCase
{
    use RefreshDatabase;

    private function polygonPayload(): array
    {
        return [
            ['lat' => -0.19, 'lng' => -78.47],
            ['lat' => -0.19, 'lng' => -78.46],
            ['lat' => -0.18, 'lng' => -78.46],
        ];
    }

    public function test_a_courier_can_create_update_and_delete_their_own_zone(): void
    {
        $courier = CourierProfile::factory()->create();

        $this->actingAs($courier->user)->post(route('courier.risk-zones.store'), [
            'name' => 'No voy ahí', 'polygon' => $this->polygonPayload(),
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('courier_risk_zones', ['courier_user_id' => $courier->user_id, 'name' => 'No voy ahí']);
        $zone = $courier->user->courierRiskZones()->firstOrFail();

        $this->actingAs($courier->user)
            ->patch(route('courier.risk-zones.update', $zone), ['name' => 'Renombrada', 'polygon' => $this->polygonPayload()])
            ->assertSessionHasNoErrors();
        $this->assertSame('Renombrada', $zone->fresh()->name);

        $this->actingAs($courier->user)->delete(route('courier.risk-zones.destroy', $zone));
        $this->assertDatabaseMissing('courier_risk_zones', ['id' => $zone->id]);
    }

    public function test_a_courier_cannot_touch_another_couriers_zone(): void
    {
        $courier = CourierProfile::factory()->create();
        $other = CourierProfile::factory()->create();
        $zone = $other->user->courierRiskZones()->create(['name' => 'Ajena', 'polygon' => $this->polygonPayload()]);

        $this->actingAs($courier->user)
            ->patch(route('courier.risk-zones.update', $zone), ['name' => 'Hackeada', 'polygon' => $this->polygonPayload()])
            ->assertForbidden();

        $this->actingAs($courier->user)
            ->delete(route('courier.risk-zones.destroy', $zone))
            ->assertForbidden();
    }

    public function test_the_index_only_lists_this_couriers_own_zones(): void
    {
        $courier = CourierProfile::factory()->create();
        $other = CourierProfile::factory()->create();
        $own = $courier->user->courierRiskZones()->create(['name' => 'Propia', 'polygon' => $this->polygonPayload()]);
        $other->user->courierRiskZones()->create(['name' => 'Ajena', 'polygon' => $this->polygonPayload()]);

        $response = $this->actingAs($courier->user)->get(route('courier.risk-zones.index'));

        $response->assertInertia(fn ($page) => $page->has('zones', 1)->where('zones.0.id', $own->id));
    }
}
