<?php

namespace Tests\Feature\DeliveryCooperative;

use App\Models\DeliveryCooperative;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pedido explícito del usuario: que la cooperativa pueda armar su propia
 * tabla de costos por tramo de distancia desde su panel — ver
 * DeliveryCooperativeProfileController::update().
 */
class DeliveryCooperativeRateTiersTest extends TestCase
{
    use RefreshDatabase;

    private function cooperative(): DeliveryCooperative
    {
        $cooperative = DeliveryCooperative::query()->create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Cooperativa Veloz',
        ]);

        return $cooperative->fresh();
    }

    private function baseFields(): array
    {
        return ['name' => 'Cooperativa Veloz'];
    }

    public function test_a_cooperative_can_save_a_valid_rate_tiers_table(): void
    {
        $cooperative = $this->cooperative();

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.profile.update'), [
                ...$this->baseFields(),
                'rate_tiers' => [
                    ['from_km' => 0, 'to_km' => 3, 'price' => 2.5],
                    ['from_km' => 3, 'to_km' => null, 'price' => 4],
                ],
            ])
            ->assertSessionHasNoErrors();

        $tiers = $cooperative->fresh()->rate_tiers;
        $this->assertCount(2, $tiers);
        $this->assertSame(4.0, (float) $tiers[1]['price']);
        $this->assertNull($tiers[1]['to_km']);
    }

    public function test_it_rejects_a_rate_tiers_table_with_a_gap(): void
    {
        $cooperative = $this->cooperative();

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.profile.update'), [
                ...$this->baseFields(),
                'rate_tiers' => [
                    ['from_km' => 0, 'to_km' => 3, 'price' => 2.5],
                    ['from_km' => 5, 'to_km' => null, 'price' => 4],
                ],
            ])
            ->assertSessionHasErrors('rate_tiers');

        $this->assertNull($cooperative->fresh()->rate_tiers);
    }

    public function test_it_rejects_a_rate_tiers_table_whose_last_tier_is_not_open_ended(): void
    {
        $cooperative = $this->cooperative();

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.profile.update'), [
                ...$this->baseFields(),
                'rate_tiers' => [
                    ['from_km' => 0, 'to_km' => 3, 'price' => 2.5],
                    ['from_km' => 3, 'to_km' => 5, 'price' => 4],
                ],
            ])
            ->assertSessionHasErrors('rate_tiers');
    }

    public function test_it_rejects_a_rate_tiers_table_not_starting_at_zero(): void
    {
        $cooperative = $this->cooperative();

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.profile.update'), [
                ...$this->baseFields(),
                'rate_tiers' => [
                    ['from_km' => 1, 'to_km' => null, 'price' => 4],
                ],
            ])
            ->assertSessionHasErrors('rate_tiers');
    }

    public function test_leaving_rate_tiers_empty_keeps_the_flat_rate_per_km_working(): void
    {
        $cooperative = $this->cooperative();

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.profile.update'), [
                ...$this->baseFields(),
                'rate_per_km' => 1.2,
            ])
            ->assertSessionHasNoErrors();

        $fresh = $cooperative->fresh();
        $this->assertNull($fresh->rate_tiers);
        $this->assertSame(1.2, (float) $fresh->rate_per_km);
    }
}
