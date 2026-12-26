<?php

namespace Tests\Feature\Admin;

use App\Models\Business;
use App\Models\Country;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryZone;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pantalla admin de zonas de riesgo — pedido explícito del usuario: "¿son
 * por negocio o todos ven todas? porque veo que en el admin estoy viendo
 * repetidos". La causa real era que esta pantalla listaba TODA la tabla
 * `delivery_zones` sin filtrar por dueño (mezclaba las globales del admin
 * con las propias de cada negocio y cada cooperativa) — acotada a propósito
 * a las globales, las de cada quien se administran desde su propia
 * pantalla (BusinessDeliveryZoneTest/DeliveryCooperativeZoneTest).
 */
class DeliveryZoneTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function squareZone(array $overrides = []): DeliveryZone
    {
        return DeliveryZone::query()->create([
            'country_id' => Country::default()->id,
            'name' => 'Zona de prueba',
            'risk_level' => 'high',
            'polygon' => [
                ['lat' => -0.19, 'lng' => -78.47],
                ['lat' => -0.19, 'lng' => -78.46],
                ['lat' => -0.18, 'lng' => -78.46],
                ['lat' => -0.18, 'lng' => -78.47],
            ],
            ...$overrides,
        ]);
    }

    public function test_the_index_only_lists_global_zones_never_a_businesss_or_cooperatives_own(): void
    {
        $global = $this->squareZone(['name' => 'Global']);
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $this->squareZone(['name' => 'Propia del negocio', 'business_id' => $business->id]);
        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Cooperativa Norte']);
        $this->squareZone(['name' => 'Propia de la cooperativa', 'delivery_cooperative_id' => $cooperative->id]);

        $response = $this->actingAs($this->admin())->get(route('admin.delivery-zones.index'));

        $response->assertInertia(fn ($page) => $page
            ->has('zones', 1)
            ->where('zones.0.id', $global->id));
    }

    public function test_the_admin_cannot_edit_a_businesss_own_zone_through_this_screen(): void
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $zone = $this->squareZone(['business_id' => $business->id]);

        $this->actingAs($this->admin())
            ->patch(route('admin.delivery-zones.update', $zone), [
                'country_id' => Country::default()->id,
                'name' => 'Intento de edición',
                'risk_level' => 'high',
                'polygon' => $zone->polygon,
                'surcharge_percent' => 99,
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('delivery_zones', ['id' => $zone->id, 'name' => 'Zona de prueba']);
    }

    public function test_the_admin_cannot_delete_a_cooperatives_own_zone_through_this_screen(): void
    {
        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Cooperativa Norte']);
        $zone = $this->squareZone(['delivery_cooperative_id' => $cooperative->id]);

        $this->actingAs($this->admin())
            ->delete(route('admin.delivery-zones.destroy', $zone))
            ->assertNotFound();

        $this->assertDatabaseHas('delivery_zones', ['id' => $zone->id]);
    }

    public function test_a_zone_created_by_the_admin_is_global_and_editable(): void
    {
        $this->actingAs($this->admin())->post(route('admin.delivery-zones.store'), [
            'country_id' => Country::default()->id,
            'name' => 'Zona global nueva',
            'risk_level' => 'medium',
            'polygon' => [
                ['lat' => -0.19, 'lng' => -78.47],
                ['lat' => -0.19, 'lng' => -78.46],
                ['lat' => -0.18, 'lng' => -78.46],
            ],
            'surcharge_percent' => 30,
        ]);

        $zone = DeliveryZone::query()->where('name', 'Zona global nueva')->firstOrFail();
        $this->assertNull($zone->business_id);
        $this->assertNull($zone->delivery_cooperative_id);

        $this->actingAs($this->admin())
            ->patch(route('admin.delivery-zones.update', $zone), [
                'country_id' => Country::default()->id,
                'name' => 'Zona global editada',
                'risk_level' => 'medium',
                'polygon' => $zone->polygon,
                'surcharge_percent' => 40,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_zones', ['id' => $zone->id, 'name' => 'Zona global editada']);
    }
}
