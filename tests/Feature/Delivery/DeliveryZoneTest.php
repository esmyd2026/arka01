<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\Country;
use App\Models\Delivery;
use App\Models\DeliveryZone;
use App\Models\User;
use App\Services\Delivery\DeliveryPricingResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Zona de riesgo (vertical Delivery, Fase 8) — bloqueo duro o recargo según
 * dónde caiga el origen/destino, integrado a DeliveryQuoteCalculator.
 */
class DeliveryZoneTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0, 'minimum_fare' => 0, 'night_surcharge_percent' => 0]);

        return $business->fresh();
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

    public function test_a_delivery_through_a_blocking_zone_cannot_be_created(): void
    {
        $business = $this->approvedBusiness();
        $this->squareZone(['blocks_delivery' => true]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            // Dentro del cuadrado de la zona.
            'origin_lat' => -0.185, 'origin_lng' => -78.465,
            'destination_lat' => -0.21, 'destination_lng' => -78.50,
            'recipient_name' => 'Juan Pérez',
        ])->assertSessionHasErrors('destination_lat');

        $this->assertDatabaseCount('deliveries', 0);
    }

    /**
     * Pedido explícito del usuario: "que se pueda ver en un mapa trazado
     * las zonas de riesgo... al negocio igualmente" — ver
     * DeliveryController::index(), prop `riskZones`.
     */
    public function test_the_business_deliveries_index_exposes_active_risk_zones_for_the_map(): void
    {
        $business = $this->approvedBusiness();
        $active = $this->squareZone(['blocks_delivery' => true]);
        $this->squareZone(['is_active' => false]);

        $response = $this->actingAs($business->user)->get(route('business.deliveries.index'));

        $response->assertInertia(fn ($page) => $page
            ->has('riskZones', 1)
            ->where('riskZones.0.id', "zone-{$active->id}"));
    }

    public function test_a_delivery_outside_any_zone_is_unaffected(): void
    {
        $business = $this->approvedBusiness();
        $this->squareZone(['blocks_delivery' => true]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -10.0, 'origin_lng' => -70.0,
            'destination_lat' => -10.1, 'destination_lng' => -70.1,
            'recipient_name' => 'Juan Pérez',
        ])->assertRedirect();

        $this->assertDatabaseCount('deliveries', 1);
    }

    public function test_a_non_blocking_zone_adds_a_surcharge_instead_of_blocking(): void
    {
        $business = $this->approvedBusiness();
        $this->squareZone(['blocks_delivery' => false, 'surcharge_percent' => 50]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.185, 'origin_lng' => -78.465,
            'destination_lat' => -10.0, 'destination_lng' => -70.0,
            'recipient_name' => 'Juan Pérez',
        ])->assertRedirect();

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        // base = distancia * 1.0 (sin base_fee/mínimo); con 50% de recargo
        // de zona, el precio final debe ser notoriamente mayor que la base
        // sola — alcanza con comparar contra distance_km que ya se guardó.
        $this->assertGreaterThan((float) $delivery->distance_km, (float) $delivery->price);
    }

    public function test_an_inactive_zone_is_ignored(): void
    {
        $business = $this->approvedBusiness();
        $this->squareZone(['blocks_delivery' => true, 'is_active' => false]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.185, 'origin_lng' => -78.465,
            'destination_lat' => -10.0, 'destination_lng' => -70.0,
            'recipient_name' => 'Juan Pérez',
        ])->assertRedirect();

        $this->assertDatabaseCount('deliveries', 1);
    }

    public function test_the_surcharge_is_the_max_between_matching_zones_not_the_sum(): void
    {
        $business = $this->approvedBusiness();
        $this->squareZone(['surcharge_percent' => 20]);
        $this->squareZone(['name' => 'Otra zona superpuesta', 'surcharge_percent' => 50]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.185, 'origin_lng' => -78.465,
            'destination_lat' => -10.0, 'destination_lng' => -70.0,
            'recipient_name' => 'Juan Pérez',
        ]);

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $distanceKm = (float) $delivery->distance_km;
        $expectedWithMax = round($distanceKm * 1.0 * 1.50, 1);
        $expectedWithSum = round($distanceKm * 1.0 * 1.70, 1);

        $this->assertLessThan($expectedWithSum, (float) $delivery->price);
        $this->assertEqualsWithDelta($expectedWithMax, (float) $delivery->price, 0.2);
    }
}
