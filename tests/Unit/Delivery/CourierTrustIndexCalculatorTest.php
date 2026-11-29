<?php

namespace Tests\Unit\Delivery;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryIncident;
use App\Models\User;
use App\Services\Trust\CourierTrustIndexCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Índice de confianza del motorizado (vertical Delivery, Fase 6) — calco
 * conceptual de TrustIndexCalculator, siempre explicable por componentes.
 */
class CourierTrustIndexCalculatorTest extends TestCase
{
    use RefreshDatabase;

    private function businessWithDeliveryFor(CourierProfile $courier, string $status): Delivery
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Negocio']);

        return Delivery::factory()->for($business)->create([
            'courier_user_id' => $courier->user_id,
            'status' => $status,
        ]);
    }

    public function test_a_courier_with_no_history_gets_a_floor_reliability_score(): void
    {
        $courier = CourierProfile::factory()->create();

        $result = (new CourierTrustIndexCalculator())->calculate($courier->user);

        $this->assertSame(0, $result['delivered_count']);
        $this->assertSame(0, $result['incident_count']);
        $this->assertGreaterThan(0, $result['score']);
    }

    public function test_a_perfect_record_scores_higher_than_a_record_with_failures(): void
    {
        $goodCourier = CourierProfile::factory()->create();
        $badCourier = CourierProfile::factory()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->businessWithDeliveryFor($goodCourier, 'delivered');
        }
        $this->businessWithDeliveryFor($badCourier, 'delivered');
        for ($i = 0; $i < 4; $i++) {
            $this->businessWithDeliveryFor($badCourier, 'delivery_failed');
        }

        $goodScore = (new CourierTrustIndexCalculator())->calculate($goodCourier->user)['score'];
        $badScore = (new CourierTrustIndexCalculator())->calculate($badCourier->user)['score'];

        $this->assertGreaterThan($badScore, $goodScore);
    }

    public function test_recent_incidents_lower_the_score_but_never_below_zero_for_that_component(): void
    {
        $courier = CourierProfile::factory()->create();
        $delivery = $this->businessWithDeliveryFor($courier, 'delivered');

        for ($i = 0; $i < 10; $i++) {
            DeliveryIncident::query()->create([
                'delivery_id' => $delivery->id,
                'reported_by_user_id' => $delivery->business->user_id,
                'type' => 'otro',
                'description' => "Incidencia $i",
            ]);
        }

        $result = (new CourierTrustIndexCalculator())->calculate($courier->user);
        $incidentFreeComponent = collect($result['components'])->firstWhere('key', 'incident_free');

        $this->assertSame(10, $result['incident_count']);
        $this->assertSame(0, $incidentFreeComponent['points']);
        $this->assertGreaterThanOrEqual(0, $result['score']);
    }

    public function test_old_incidents_outside_the_lookback_window_are_ignored(): void
    {
        $courier = CourierProfile::factory()->create();
        $delivery = $this->businessWithDeliveryFor($courier, 'delivered');

        $incident = DeliveryIncident::query()->create([
            'delivery_id' => $delivery->id,
            'reported_by_user_id' => $delivery->business->user_id,
            'type' => 'otro',
            'description' => 'Hace mucho tiempo',
        ]);
        $incident->forceFill(['created_at' => now()->subDays(200)])->save();

        $result = (new CourierTrustIndexCalculator())->calculate($courier->user);

        $this->assertSame(0, $result['incident_count']);
    }

    public function test_the_components_always_sum_to_the_total_score(): void
    {
        $courier = CourierProfile::factory()->create();
        $this->businessWithDeliveryFor($courier, 'delivered');
        $this->businessWithDeliveryFor($courier, 'cancelled');

        $result = (new CourierTrustIndexCalculator())->calculate($courier->user);
        $sum = collect($result['components'])->sum('points');

        $this->assertSame($sum, $result['score']);
    }
}
