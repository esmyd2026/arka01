<?php

namespace Tests\Feature\DeliveryCooperative;

use App\Models\DeliveryCooperative;
use App\Models\DeliveryZone;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pedido explícito del usuario: "así mismo como el admin hace las zonas de
 * riesgo, también... las cooperativas... creen sus propias zonas de
 * riesgo" — ver DeliveryCooperativeZoneController.
 */
class DeliveryCooperativeZoneTest extends TestCase
{
    use RefreshDatabase;

    private function approvedCooperative(): DeliveryCooperative
    {
        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Cooperativa Veloz']);
        $cooperative->forceFill(['status' => 'approved'])->save();

        return $cooperative->fresh();
    }

    private function polygonPayload(): array
    {
        return [
            ['lat' => -0.19, 'lng' => -78.47],
            ['lat' => -0.19, 'lng' => -78.46],
            ['lat' => -0.18, 'lng' => -78.46],
        ];
    }

    public function test_a_cooperative_can_create_its_own_zone(): void
    {
        $cooperative = $this->approvedCooperative();

        $this->actingAs($cooperative->user)->post(route('delivery-cooperative.delivery-zones.store'), [
            'name' => 'Zona propia', 'risk_level' => 'high', 'polygon' => $this->polygonPayload(),
            'blocks_delivery' => true, 'surcharge_percent' => 0,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('delivery_zones', [
            'delivery_cooperative_id' => $cooperative->id,
            'business_id' => null,
            'name' => 'Zona propia',
        ]);
    }

    public function test_a_cooperative_cannot_touch_another_cooperatives_zone(): void
    {
        $cooperative = $this->approvedCooperative();
        $other = $this->approvedCooperative();
        $zone = $other->deliveryZones()->create([
            'country_id' => \App\Models\Country::default()->id,
            'name' => 'Ajena', 'risk_level' => 'low', 'polygon' => $this->polygonPayload(), 'surcharge_percent' => 0,
        ]);

        $this->actingAs($cooperative->user)
            ->patch(route('delivery-cooperative.delivery-zones.update', $zone), ['name' => 'Hackeada', 'risk_level' => 'low', 'polygon' => $this->polygonPayload(), 'surcharge_percent' => 0])
            ->assertForbidden();

        $this->actingAs($cooperative->user)
            ->delete(route('delivery-cooperative.delivery-zones.destroy', $zone))
            ->assertForbidden();
    }

    public function test_the_index_only_lists_this_cooperatives_own_zones(): void
    {
        $cooperative = $this->approvedCooperative();
        $own = $cooperative->deliveryZones()->create([
            'country_id' => \App\Models\Country::default()->id,
            'name' => 'Propia', 'risk_level' => 'low', 'polygon' => $this->polygonPayload(), 'surcharge_percent' => 0,
        ]);
        DeliveryZone::query()->create([
            'country_id' => \App\Models\Country::default()->id,
            'name' => 'Del admin', 'risk_level' => 'low', 'polygon' => $this->polygonPayload(), 'surcharge_percent' => 0,
        ]);

        $response = $this->actingAs($cooperative->user)->get(route('delivery-cooperative.delivery-zones.index'));

        $response->assertInertia(fn ($page) => $page->has('zones', 1)->where('zones.0.id', $own->id));
    }
}
