<?php

namespace Tests\Feature\Api\V1;

use App\Models\Country;
use App\Models\CourierProfile;
use App\Models\DeliveryZone;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Conectarse/desconectarse y publicar ubicación desde la app Flutter
 * (vertical Delivery) — reusa App\Services\Delivery\CourierAvailabilityUpdater,
 * el mismo servicio que ya usa la web (App\Http\Controllers\CourierLocationController).
 */
class MobileCourierLocationTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    public function test_an_approved_courier_can_connect(): void
    {
        $courier = CourierProfile::factory()->create(['is_available' => false, 'verification_status' => 'approved']);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->putJson('/api/v1/courier/location', ['lat' => -2.19, 'lng' => -79.89, 'is_available' => true]);

        $response->assertOk()->assertJsonPath('courier.is_available', true);
        $this->assertDatabaseHas('courier_profiles', ['user_id' => $courier->user_id, 'is_available' => true]);
    }

    public function test_an_unverified_courier_cannot_connect(): void
    {
        $courier = CourierProfile::factory()->create(['is_available' => false, 'verification_status' => 'pending']);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->putJson('/api/v1/courier/location', ['lat' => -2.19, 'lng' => -79.89, 'is_available' => true]);

        $response->assertForbidden();
        $this->assertDatabaseHas('courier_profiles', ['user_id' => $courier->user_id, 'is_available' => false]);
    }

    public function test_an_unverified_courier_can_still_disconnect(): void
    {
        $courier = CourierProfile::factory()->create(['is_available' => true, 'verification_status' => 'pending']);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->putJson('/api/v1/courier/location', ['lat' => -2.19, 'lng' => -79.89, 'is_available' => false]);

        $response->assertOk();
    }

    public function test_a_user_without_a_courier_profile_cannot_update_location(): void
    {
        $user = User::factory()->create();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($user))
            ->putJson('/api/v1/courier/location', ['lat' => -2.19, 'lng' => -79.89, 'is_available' => true]);

        $response->assertForbidden();
    }

    public function test_the_status_endpoint_reports_whether_the_courier_can_connect(): void
    {
        $courier = CourierProfile::factory()->create(['verification_status' => 'pending']);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->getJson('/api/v1/courier/status');

        $response->assertOk()->assertJsonPath('courier.can_connect', false);
    }

    /**
     * Pedido explícito del usuario: "que se pueda ver en un mapa trazado
     * las zonas de riesgo... al motorizado también en su mapa" — ver
     * Api\V1\CourierController::riskZonesFor().
     */
    public function test_the_status_endpoint_includes_active_risk_zones_for_the_couriers_country(): void
    {
        $courier = CourierProfile::factory()->create();

        $active = DeliveryZone::query()->create([
            'country_id' => Country::default()->id,
            'name' => 'Zona activa',
            'risk_level' => 'high',
            'polygon' => [['lat' => -0.19, 'lng' => -78.47], ['lat' => -0.19, 'lng' => -78.46], ['lat' => -0.18, 'lng' => -78.46]],
            'is_active' => true,
        ]);
        DeliveryZone::query()->create([
            'country_id' => Country::default()->id,
            'name' => 'Zona inactiva',
            'risk_level' => 'low',
            'polygon' => [['lat' => -0.19, 'lng' => -78.47], ['lat' => -0.19, 'lng' => -78.46], ['lat' => -0.18, 'lng' => -78.46]],
            'is_active' => false,
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->getJson('/api/v1/courier/status');

        $response->assertOk()
            ->assertJsonCount(1, 'risk_zones')
            ->assertJsonPath('risk_zones.0.id', $active->id)
            ->assertJsonPath('risk_zones.0.points.0.lat', -0.19);
    }

    /**
     * Pedido explícito del usuario: "colocar en el mapa las sucursales o
     * los negocios al cual está afiliado y indicarle de dónde están
     * saliendo más pedidos ahora mismo... y con eso se acerca" — ver
     * Api\V1\CourierController::affiliatedPointsFor().
     */
    public function test_the_status_endpoint_includes_affiliated_branches_with_their_open_order_count(): void
    {
        $courier = \App\Models\CourierProfile::factory()->create();
        $business = \App\Models\Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Panadería Demo']);
        $business->forceFill(['status' => 'approved'])->save();
        $fleet = $business->primaryDeliveryFleet();
        \App\Models\DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->user_id,
            'added_by' => $business->user_id, 'joined_at' => now(),
        ]);
        $branch = \App\Models\BusinessBranch::query()->create([
            'business_id' => $business->id, 'name' => 'Sucursal Norte',
            'lat' => -2.15, 'lng' => -79.90, 'is_active' => true,
        ]);
        \App\Models\BusinessBranch::query()->create([
            'business_id' => $business->id, 'name' => 'Sucursal pausada',
            'lat' => -2.20, 'lng' => -79.95, 'is_active' => false,
        ]);

        // Dos pedidos abiertos (sin motorizado) de este negocio, y uno YA
        // asignado (no debería contar) — y uno de OTRO negocio ajeno
        // (tampoco debería aparecer acá).
        \App\Models\Delivery::factory()->for($business)->create(['delivery_fleet_id' => $fleet->id, 'status' => 'searching_courier', 'courier_user_id' => null]);
        \App\Models\Delivery::factory()->for($business)->create(['delivery_fleet_id' => $fleet->id, 'status' => 'searching_courier', 'courier_user_id' => null]);
        \App\Models\Delivery::factory()->for($business)->create(['delivery_fleet_id' => $fleet->id, 'status' => 'courier_assigned', 'courier_user_id' => $courier->user_id]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->getJson('/api/v1/courier/status');

        $response->assertOk()->assertJsonCount(1, 'affiliated_points');
        $response->assertJsonPath('affiliated_points.0.id', "branch-{$branch->id}");
        $response->assertJsonPath('affiliated_points.0.business_name', 'Panadería Demo');
        $response->assertJsonPath('affiliated_points.0.open_orders_count', 2);
    }

    public function test_affiliated_points_is_empty_when_the_courier_belongs_to_no_fleet(): void
    {
        $courier = \App\Models\CourierProfile::factory()->create();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->getJson('/api/v1/courier/status');

        $response->assertOk()->assertJsonCount(0, 'affiliated_points');
    }

    public function test_it_requires_a_token(): void
    {
        $this->putJson('/api/v1/courier/location', [])->assertUnauthorized();
        $this->getJson('/api/v1/courier/status')->assertUnauthorized();
    }
}
