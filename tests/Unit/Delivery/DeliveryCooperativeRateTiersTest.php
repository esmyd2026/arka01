<?php

namespace Tests\Unit\Delivery;

use App\Models\DeliveryCooperative;
use Tests\TestCase;

/**
 * Pedido explícito del usuario: "las cooperativas [puedan] construir su
 * tabla de costos... parametrizados y que no sea directamente el costo
 * por cada km" — DeliveryCooperative::priceForDistance() es el único
 * punto que decide esto, sin tocar la base de datos (modelo sin guardar,
 * el cast `array` alcanza para probarlo).
 */
class DeliveryCooperativeRateTiersTest extends TestCase
{
    private function tiers(): array
    {
        return [
            ['from_km' => 0, 'to_km' => 3, 'price' => 2.5],
            ['from_km' => 3, 'to_km' => 5, 'price' => 3.0],
            ['from_km' => 5, 'to_km' => null, 'price' => 3.5],
        ];
    }

    public function test_it_returns_the_price_of_the_matching_tier(): void
    {
        $cooperative = new DeliveryCooperative(['rate_tiers' => $this->tiers()]);

        $this->assertSame(2.5, $cooperative->priceForDistance(0));
        $this->assertSame(2.5, $cooperative->priceForDistance(2.9));
        $this->assertSame(3.0, $cooperative->priceForDistance(3));
        $this->assertSame(3.0, $cooperative->priceForDistance(4.99));
    }

    public function test_the_last_open_ended_tier_covers_any_distance_beyond_it(): void
    {
        $cooperative = new DeliveryCooperative(['rate_tiers' => $this->tiers()]);

        $this->assertSame(3.5, $cooperative->priceForDistance(5));
        $this->assertSame(3.5, $cooperative->priceForDistance(500));
    }

    public function test_it_falls_back_to_the_flat_rate_per_km_when_there_are_no_tiers(): void
    {
        $cooperative = new DeliveryCooperative(['rate_tiers' => null, 'rate_per_km' => 1.5]);

        $this->assertSame(7.5, $cooperative->priceForDistance(5));
    }

    public function test_it_returns_null_when_the_cooperative_has_no_rate_configured_at_all(): void
    {
        $cooperative = new DeliveryCooperative(['rate_tiers' => null, 'rate_per_km' => null]);

        $this->assertNull($cooperative->priceForDistance(5));
    }

    public function test_tiers_take_priority_over_the_flat_rate_when_both_are_set(): void
    {
        $cooperative = new DeliveryCooperative(['rate_tiers' => $this->tiers(), 'rate_per_km' => 99]);

        $this->assertSame(2.5, $cooperative->priceForDistance(1));
    }
}
