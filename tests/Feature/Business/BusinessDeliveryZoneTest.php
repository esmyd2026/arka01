<?php

namespace Tests\Feature\Business;

use App\Models\Business;
use App\Models\DeliveryZone;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pedido explícito del usuario: "así mismo como el admin hace las zonas de
 * riesgo, también las empresas... creen sus propias zonas de riesgo" — ver
 * BusinessDeliveryZoneController.
 */
class BusinessDeliveryZoneTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    private function polygonPayload(): array
    {
        return [
            ['lat' => -0.19, 'lng' => -78.47],
            ['lat' => -0.19, 'lng' => -78.46],
            ['lat' => -0.18, 'lng' => -78.46],
        ];
    }

    public function test_a_business_can_create_its_own_zone(): void
    {
        $business = $this->approvedBusiness();

        $this->actingAs($business->user)->post(route('business.delivery-zones.store'), [
            'name' => 'Zona propia',
            'risk_level' => 'high',
            'polygon' => $this->polygonPayload(),
            'blocks_delivery' => true,
            'surcharge_percent' => 0,
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('delivery_zones', [
            'business_id' => $business->id,
            'delivery_cooperative_id' => null,
            'name' => 'Zona propia',
        ]);
    }

    public function test_a_business_can_update_and_delete_its_own_zone(): void
    {
        $business = $this->approvedBusiness();
        $zone = $business->deliveryZones()->create([
            'country_id' => \App\Models\Country::default()->id,
            'name' => 'Vieja', 'risk_level' => 'low', 'polygon' => $this->polygonPayload(), 'surcharge_percent' => 0,
        ]);

        $this->actingAs($business->user)
            ->patch(route('business.delivery-zones.update', $zone), [
                'name' => 'Nueva', 'risk_level' => 'medium', 'polygon' => $this->polygonPayload(), 'surcharge_percent' => 10,
            ])
            ->assertSessionHasNoErrors();
        $this->assertSame('Nueva', $zone->fresh()->name);

        $this->actingAs($business->user)->delete(route('business.delivery-zones.destroy', $zone));
        $this->assertDatabaseMissing('delivery_zones', ['id' => $zone->id]);
    }

    public function test_a_business_cannot_touch_another_businesss_zone(): void
    {
        $business = $this->approvedBusiness();
        $otherBusiness = $this->approvedBusiness();
        $zone = $otherBusiness->deliveryZones()->create([
            'country_id' => \App\Models\Country::default()->id,
            'name' => 'Ajena', 'risk_level' => 'low', 'polygon' => $this->polygonPayload(), 'surcharge_percent' => 0,
        ]);

        $this->actingAs($business->user)
            ->patch(route('business.delivery-zones.update', $zone), ['name' => 'Hackeada', 'risk_level' => 'low', 'polygon' => $this->polygonPayload(), 'surcharge_percent' => 0])
            ->assertForbidden();

        $this->actingAs($business->user)
            ->delete(route('business.delivery-zones.destroy', $zone))
            ->assertForbidden();
    }

    public function test_the_index_only_lists_this_businesss_own_zones(): void
    {
        $business = $this->approvedBusiness();
        $otherBusiness = $this->approvedBusiness();
        $own = $business->deliveryZones()->create([
            'country_id' => \App\Models\Country::default()->id,
            'name' => 'Propia', 'risk_level' => 'low', 'polygon' => $this->polygonPayload(), 'surcharge_percent' => 0,
        ]);
        $otherBusiness->deliveryZones()->create([
            'country_id' => \App\Models\Country::default()->id,
            'name' => 'Ajena', 'risk_level' => 'low', 'polygon' => $this->polygonPayload(), 'surcharge_percent' => 0,
        ]);
        DeliveryZone::query()->create([
            'country_id' => \App\Models\Country::default()->id,
            'name' => 'Del admin', 'risk_level' => 'low', 'polygon' => $this->polygonPayload(), 'surcharge_percent' => 0,
        ]);

        $response = $this->actingAs($business->user)->get(route('business.delivery-zones.index'));

        $response->assertInertia(fn ($page) => $page->has('zones', 1)->where('zones.0.id', $own->id));
    }
}
