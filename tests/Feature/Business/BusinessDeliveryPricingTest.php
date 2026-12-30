<?php

namespace Tests\Feature\Business;

use App\Models\Business;
use App\Models\Delivery;
use App\Models\DeliveryPricingSetting;
use App\Models\User;
use App\Services\Delivery\DeliveryPricingResolver;
use App\Services\GoogleRoutesService;
use App\Services\Haversine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tarifa de envío propia del negocio (pedido explícito del usuario: "la
 * tabla... los rangos por kilómetro... y el costo por kilómetro
 * adicional") — a diferencia de DeliveryCooperativeRateTiersTest, acá un
 * hueco entre tramos es válido a propósito: cae al `rate_per_km` plano
 * (confirmado explícitamente por el usuario: "si el tramo no existe toma
 * el cálculo por costo por km").
 */
class BusinessDeliveryPricingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * El cotizador ahora pide la distancia de ruta real a
     * GoogleRoutesService (ver DeliveryQuoteCalculator::resolveDistanceKm())
     * — se fakea para que devuelva la distancia Haversine tal cual, así los
     * tramos de este test siguen cayendo donde el test espera.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(GoogleRoutesService::class, function ($mock) {
            $mock->shouldReceive('route')->andReturnUsing(fn (float $oLat, float $oLng, float $dLat, float $dLng) => [
                'encoded_polyline' => '',
                'distance_km' => Haversine::distanceKm($oLat, $oLng, $dLat, $dLng),
                'duration_min' => null,
            ]);
        });
    }

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0, 'minimum_fare' => 0, 'night_surcharge_percent' => 0]);

        return $business->fresh();
    }

    public function test_the_business_has_no_own_pricing_by_default(): void
    {
        $business = $this->approvedBusiness();

        $response = $this->actingAs($business->user)->get(route('business.delivery-pricing.edit'));

        $response->assertInertia(fn ($page) => $page->where('hasOwnPricing', false));
        $this->assertDatabaseMissing('delivery_pricing_settings', ['business_id' => $business->id]);
    }

    public function test_a_business_can_save_its_own_tiered_table(): void
    {
        $business = $this->approvedBusiness();

        $this->actingAs($business->user)
            ->patch(route('business.delivery-pricing.update'), [
                'rate_per_km' => 0.5,
                'coverage_radius_km' => 30,
                'rate_tiers' => [
                    ['from_km' => 0, 'to_km' => 3, 'price' => 2.50],
                    ['from_km' => 3, 'to_km' => 5, 'price' => 3.00],
                ],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_pricing_settings', ['business_id' => $business->id]);
        $own = DeliveryPricingSetting::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertCount(2, $own->rate_tiers);
    }

    /**
     * El corazón de lo que pidió el usuario: un envío que cae DENTRO de un
     * tramo usa su precio plano; uno que cae en un hueco (o más allá de la
     * tabla) usa el "Por km" normal — nunca un error, nunca inventa un
     * tramo.
     */
    public function test_a_distance_inside_a_tier_uses_its_flat_price_and_outside_falls_back_to_rate_per_km(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingSetting::query()->create([
            'business_id' => $business->id,
            'rate_per_km' => 0.5,
            // Sin recargo nocturno acá — el default de la migración es 20%,
            // y este test no controla la hora del reloj real.
            'night_surcharge_percent' => 0,
            'rate_tiers' => [
                ['from_km' => 0, 'to_km' => 3, 'price' => 2.50],
                ['from_km' => 3, 'to_km' => 5, 'price' => 3.00],
            ],
        ]);

        // Dentro del tramo 3-5 (unos 4.4 km en línea recta aprox.) → $3 plano.
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.18, 'origin_lng' => -78.47,
            'destination_lat' => -0.22, 'destination_lng' => -78.47,
            'recipient_name' => 'Juan Pérez',
        ]);
        $insideTier = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertEqualsWithDelta(3.0, (float) $insideTier->price, 0.01);

        // Mucho más lejos que cualquier tramo (hueco) → cae a rate_per_km (0.5/km).
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.18, 'origin_lng' => -78.47,
            'destination_lat' => -1.0, 'destination_lng' => -78.47,
            'recipient_name' => 'Juan Pérez',
        ]);
        $outsideTiers = Delivery::query()->where('business_id', $business->id)->where('id', '!=', $insideTier->id)->firstOrFail();
        // Delta un poco más ancho que antes: a esta distancia tan grande
        // (~91 km), redondear distance_km a 2 decimales para guardarlo
        // acumula un poco más de diferencia contra el precio (calculado con
        // más decimales) que a distancias cortas — no es un error de
        // cálculo, solo de cuánto se redondea cada lado de esta cuenta.
        $this->assertEqualsWithDelta((float) $outsideTiers->distance_km * 0.5, (float) $outsideTiers->price, 0.02);
    }

    public function test_overlapping_tiers_are_rejected(): void
    {
        $business = $this->approvedBusiness();

        $this->actingAs($business->user)
            ->patch(route('business.delivery-pricing.update'), [
                'rate_per_km' => 0.5,
                'coverage_radius_km' => 30,
                'rate_tiers' => [
                    ['from_km' => 0, 'to_km' => 5, 'price' => 2.50],
                    ['from_km' => 3, 'to_km' => 8, 'price' => 3.00],
                ],
            ])
            ->assertSessionHasErrors('rate_tiers');
    }

    /** A diferencia de la cooperativa: un hueco entre tramos es válido, no un error. */
    public function test_a_gap_between_tiers_is_allowed(): void
    {
        $business = $this->approvedBusiness();

        $this->actingAs($business->user)
            ->patch(route('business.delivery-pricing.update'), [
                'rate_per_km' => 0.5,
                'coverage_radius_km' => 30,
                'rate_tiers' => [
                    ['from_km' => 0, 'to_km' => 3, 'price' => 2.50],
                    ['from_km' => 5, 'to_km' => 8, 'price' => 4.00],
                ],
            ])
            ->assertSessionDoesntHaveErrors('rate_tiers');
    }

    public function test_saving_an_empty_tier_table_keeps_the_flat_rate_working(): void
    {
        $business = $this->approvedBusiness();

        $this->actingAs($business->user)->patch(route('business.delivery-pricing.update'), [
            'rate_per_km' => 0.75,
            'coverage_radius_km' => 30,
            'rate_tiers' => [],
        ]);

        $own = DeliveryPricingSetting::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertNull($own->rate_tiers);
        $this->assertSame('0.75', (string) $own->rate_per_km);
    }

    public function test_saving_its_own_pricing_never_touches_the_countrys_shared_row(): void
    {
        $business = $this->approvedBusiness();
        $countrySettings = DeliveryPricingResolver::forBusiness($business);

        $this->actingAs($business->user)->patch(route('business.delivery-pricing.update'), [
            'rate_per_km' => 9.99,
            'coverage_radius_km' => 30,
            'rate_tiers' => [],
        ]);

        $this->assertEqualsWithDelta(1.0, (float) $countrySettings->fresh()->rate_per_km, 0.001);
    }
}
