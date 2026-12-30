<?php

namespace Tests\Unit\Delivery;

use App\Models\Business;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryPricingSetting;
use App\Models\User;
use App\Services\Delivery\DeliveryPricingResolver;
use App\Services\Delivery\DeliveryQuoteCalculator;
use App\Services\GoogleRoutesService;
use App\Services\Haversine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cotizador de una entrega (vertical Delivery, Fase 7) — mismo criterio de
 * test aislado que tests\Unit\PriceCalculatorTest, pero sobre
 * DeliveryQuoteCalculator::calculate() directamente (sin pasar por HTTP).
 */
class DeliveryQuoteCalculatorTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Pedido explícito del usuario (con evidencia real de un tramo donde la
     * línea recta subestimaba brutalmente el recorrido real): el cotizador
     * ahora pide la distancia de RUTA a GoogleRoutesService, con Haversine
     * solo como respaldo (×1.3) si esa API falla. Estos tests siguen
     * probando la lógica de tarifas/tramos/redondeo, no la API externa —
     * se fakea para que devuelva exactamente la distancia Haversine (sin el
     * colchón del respaldo), así los números históricos de estos tests
     * (≈4.84 km) siguen siendo válidos.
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

        return $business->fresh();
    }

    public function test_it_uses_the_platform_rate_for_the_business_country_by_default(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0.5, 'minimum_fare' => 0, 'night_surcharge_percent' => 0]);

        // -0.1807,-78.4678 a -0.2100,-78.5000 ≈ 4.84 km (Haversine) + colchón
        // fijo de 200 m (DeliveryQuoteCalculator::resolveDistanceKm()) = 5.04.
        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000);

        $this->assertEqualsWithDelta(5.04, $quote['distance_km'], 0.1);
        $this->assertEqualsWithDelta(5.04 * 1.0 + 0.5, $quote['base_price'], 0.05);
        $this->assertSame(0.0, $quote['night_surcharge']);
        $this->assertSame(0.0, $quote['risk_surcharge']);
    }

    public function test_the_minimum_fare_applies_when_the_computed_price_is_lower(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 0.1, 'base_fee' => 0, 'minimum_fare' => 10, 'night_surcharge_percent' => 0]);

        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.1810, -78.4680);

        $this->assertSame(10.0, $quote['base_price']);
    }

    public function test_the_night_surcharge_applies_only_within_the_configured_window(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingResolver::forBusiness($business)->update([
            'rate_per_km' => 1.0, 'base_fee' => 0, 'minimum_fare' => 0,
            'night_surcharge_percent' => 50, 'night_starts_at' => 20, 'night_ends_at' => 6,
        ]);

        $atNight = \Carbon\Carbon::create(2026, 1, 1, 22, 0);
        $quoteNight = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000, $atNight);
        $this->assertTrue($quoteNight['is_night']);
        $this->assertGreaterThan(0, $quoteNight['night_surcharge']);

        $atDay = \Carbon\Carbon::create(2026, 1, 1, 12, 0);
        $quoteDay = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000, $atDay);
        $this->assertFalse($quoteDay['is_night']);
        $this->assertSame(0.0, $quoteDay['night_surcharge']);
    }

    public function test_a_business_specific_rate_overrides_the_country_default(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0]);

        DeliveryPricingSetting::query()->create([
            'business_id' => $business->id,
            'rate_per_km' => 0.05,
            'minimum_fare' => 0,
            'base_fee' => 0,
            'night_surcharge_percent' => 0,
        ]);

        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.1810, -78.4680);

        $this->assertSame(0.05, $quote['rate_per_km']);
    }

    /**
     * Pedido de un integrador externo (dpikeos): "si está fuera de
     * alcance" — antes se cotizaba cualquier distancia sin ningún tope.
     */
    public function test_a_delivery_beyond_the_configured_max_distance_is_rejected(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0, 'minimum_fare' => 0, 'night_surcharge_percent' => 0, 'max_distance_km' => 3]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);

        // -0.1807,-78.4678 a -0.2100,-78.5000 ≈ 4.84 km — supera el máximo de 3.
        DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000);
    }

    public function test_a_delivery_within_the_configured_max_distance_is_allowed(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0, 'minimum_fare' => 0, 'night_surcharge_percent' => 0, 'max_distance_km' => 10]);

        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000);

        // 4.84 km (Haversine, fakeado como ruta) + colchón fijo de 200 m.
        $this->assertEqualsWithDelta(5.04, $quote['distance_km'], 0.1);
    }

    public function test_a_null_max_distance_never_blocks_anything(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0, 'minimum_fare' => 0, 'night_surcharge_percent' => 0, 'max_distance_km' => null]);

        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000);

        $this->assertEqualsWithDelta(5.04, $quote['distance_km'], 0.1);
    }

    /**
     * Pedido explícito del usuario: "las cooperativas [puedan] construir
     * su tabla de costos... parametrizados" — al pasar una cooperativa con
     * tramos configurados, el precio base sale de su tabla, no de la
     * tarifa plana del negocio/país.
     */
    public function test_a_cooperatives_tiered_price_overrides_the_business_rate(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0, 'minimum_fare' => 0, 'night_surcharge_percent' => 0]);

        $cooperative = DeliveryCooperative::query()->create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Cooperativa Norte',
            // Tramo ensanchado a 5.5 (antes 5) para seguir cubriendo los
            // ≈5.04 km que resultan ahora con el colchón fijo de 200 m.
            'rate_tiers' => [
                ['from_km' => 0, 'to_km' => 5.5, 'price' => 2.5],
                ['from_km' => 5.5, 'to_km' => null, 'price' => 6],
            ],
        ]);

        // ≈ 5.04 km (4.84 + colchón de 200 m) — cae en el tramo [0,5.5) =
        // 2.5, no en 5.04 × 1.0 = 5.04.
        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000, cooperative: $cooperative);

        $this->assertSame(2.5, $quote['base_price']);
    }

    public function test_a_cooperatives_flat_rate_overrides_the_business_rate_when_there_are_no_tiers(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0, 'minimum_fare' => 0, 'night_surcharge_percent' => 0]);

        $cooperative = DeliveryCooperative::query()->create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Cooperativa Norte',
            'rate_per_km' => 2.0,
        ]);

        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000, cooperative: $cooperative);

        $this->assertEqualsWithDelta(5.04 * 2.0, $quote['base_price'], 0.2);
    }

    public function test_it_falls_back_to_the_business_rate_when_the_cooperative_has_no_rate_configured(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0, 'minimum_fare' => 0, 'night_surcharge_percent' => 0]);

        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Cooperativa Norte']);

        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000, cooperative: $cooperative);

        $this->assertEqualsWithDelta(5.04 * 1.0, $quote['base_price'], 0.2);
    }

    public function test_total_price_is_rounded_up_to_a_dime_never_down(): void
    {
        $business = $this->approvedBusiness();
        // Mismo criterio que PriceCalculator::roundUpToDime() (pedido
        // explícito del usuario: "redondear siempre hacia arriba, nunca
        // hacia abajo") — tarifa elegida a propósito para que el precio
        // base caiga entre dos decenas de centavo.
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.6538, 'base_fee' => 0, 'minimum_fare' => 0, 'night_surcharge_percent' => 0]);

        $quote = DeliveryQuoteCalculator::calculate($business, -0.1807, -78.4678, -0.2100, -78.5000);

        $this->assertNotEquals(0, fmod(round($quote['base_price'] * 100), 10), 'el precio base debería tener centavos que no sean ya una decena exacta, para que la prueba sea significativa');
        $this->assertSame(\App\Services\PriceCalculator::roundUpToDime($quote['base_price']), $quote['total_price']);
        $this->assertGreaterThanOrEqual($quote['base_price'], $quote['total_price']);
    }
}
