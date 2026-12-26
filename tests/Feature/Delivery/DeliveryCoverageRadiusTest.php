<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\BusinessBranch;
use App\Models\User;
use App\Services\Delivery\DeliveryPricingResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pedido explícito del usuario: "si no estamos cubriendo Quito porque solo
 * tenemos sucursales en Guayaquil, y un cliente de Quito hace una
 * solicitud... que salga sin cobertura... por default 30 kilómetros a la
 * redonda, por default para cualquier local" — a diferencia de
 * `max_distance_km` (nullable, mide el tramo completo), este mide qué tan
 * lejos cae el ORIGEN de la sucursal activa más cercana, y viene activo
 * desde el día uno (default 30km en la migración).
 */
class DeliveryCoverageRadiusTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0, 'minimum_fare' => 0, 'night_surcharge_percent' => 0]);

        return $business->fresh();
    }

    public function test_the_default_coverage_radius_is_30km(): void
    {
        $business = $this->approvedBusiness();

        $this->assertSame('30.00', (string) DeliveryPricingResolver::forBusiness($business)->coverage_radius_km);
    }

    public function test_an_order_with_no_registered_branch_is_unaffected_by_coverage(): void
    {
        $business = $this->approvedBusiness();

        // Guayaquil (-0.18,-78.47) hasta un punto bien lejos — sin
        // sucursales registradas, no hay nada contra qué medir.
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.18, 'origin_lng' => -78.47,
            'destination_lat' => -0.22, 'destination_lng' => -78.47,
            'recipient_name' => 'Juan Pérez',
        ])->assertRedirect();

        $this->assertDatabaseCount('deliveries', 1);
    }

    public function test_an_origin_far_from_the_nearest_active_branch_is_rejected(): void
    {
        $business = $this->approvedBusiness();
        BusinessBranch::query()->create([
            'business_id' => $business->id, 'name' => 'Sucursal Guayaquil',
            'lat' => -2.1894, 'lng' => -79.8890, 'is_active' => true,
        ]);

        // Quito (~-0.18,-78.47) — a más de 400km de la sucursal de Guayaquil.
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.18, 'origin_lng' => -78.47,
            'destination_lat' => -0.19, 'destination_lng' => -78.48,
            'recipient_name' => 'Juan Pérez',
        ])->assertSessionHasErrors('origin_lat');

        $this->assertDatabaseCount('deliveries', 0);
    }

    public function test_an_origin_within_the_default_radius_of_a_branch_is_accepted(): void
    {
        $business = $this->approvedBusiness();
        BusinessBranch::query()->create([
            'business_id' => $business->id, 'name' => 'Sucursal Guayaquil',
            'lat' => -2.1894, 'lng' => -79.8890, 'is_active' => true,
        ]);

        // A unos 2km de la sucursal.
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -2.20, 'origin_lng' => -79.88,
            'destination_lat' => -2.21, 'destination_lng' => -79.87,
            'recipient_name' => 'Juan Pérez',
        ])->assertRedirect();

        $this->assertDatabaseCount('deliveries', 1);
    }

    public function test_an_inactive_branch_does_not_count_for_coverage(): void
    {
        $business = $this->approvedBusiness();
        BusinessBranch::query()->create([
            'business_id' => $business->id, 'name' => 'Sucursal pausada en Quito',
            'lat' => -0.18, 'lng' => -78.47, 'is_active' => false,
        ]);
        BusinessBranch::query()->create([
            'business_id' => $business->id, 'name' => 'Sucursal Guayaquil',
            'lat' => -2.1894, 'lng' => -79.8890, 'is_active' => true,
        ]);

        // Está cerca de la sucursal PAUSADA de Quito, pero lejos de la
        // única activa (Guayaquil) — debe rechazarse igual.
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.18, 'origin_lng' => -78.47,
            'destination_lat' => -0.19, 'destination_lng' => -78.48,
            'recipient_name' => 'Juan Pérez',
        ])->assertSessionHasErrors('origin_lat');

        $this->assertDatabaseCount('deliveries', 0);
    }

    public function test_a_business_can_widen_its_own_coverage_radius(): void
    {
        $business = $this->approvedBusiness();
        BusinessBranch::query()->create([
            'business_id' => $business->id, 'name' => 'Sucursal Guayaquil',
            'lat' => -2.1894, 'lng' => -79.8890, 'is_active' => true,
        ]);

        $this->actingAs($business->user)->patch(route('business.delivery-pricing.update'), [
            'rate_per_km' => 1.0,
            'coverage_radius_km' => 500,
        ]);

        // Mismo origen lejano del test anterior, ahora sí dentro del radio ampliado.
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.18, 'origin_lng' => -78.47,
            'destination_lat' => -0.19, 'destination_lng' => -78.48,
            'recipient_name' => 'Juan Pérez',
        ])->assertRedirect();

        $this->assertDatabaseCount('deliveries', 1);
    }

    public function test_the_external_api_also_rejects_an_out_of_coverage_origin(): void
    {
        $business = $this->approvedBusiness();
        BusinessBranch::query()->create([
            'business_id' => $business->id, 'name' => 'Sucursal Guayaquil',
            'lat' => -2.1894, 'lng' => -79.8890, 'is_active' => true,
        ]);
        ['plainTextKey' => $plainTextKey] = \App\Models\BusinessApiKey::generate($business->id, 'Integración');

        $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), [
                'origin_lat' => -0.18, 'origin_lng' => -78.47,
                'destination_lat' => -0.19, 'destination_lng' => -78.48,
                'recipient_name' => 'Juan Pérez',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('origin_lat');

        $this->assertDatabaseCount('deliveries', 0);
    }
}
