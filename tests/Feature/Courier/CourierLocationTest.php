<?php

namespace Tests\Feature\Courier;

use App\Models\CourierProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourierLocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_approved_courier_can_update_their_location_and_availability(): void
    {
        $user = User::factory()->create();
        CourierProfile::factory()->for($user)->create(['verification_status' => 'approved', 'is_available' => false]);

        $this->actingAs($user)->postJson(route('courier.location.update'), [
            'lat' => -0.18, 'lng' => -78.46, 'is_available' => true,
        ])->assertOk();

        $profile = $user->courierProfile->fresh();
        $this->assertTrue($profile->is_available);
        $this->assertEquals(-0.18, (float) $profile->current_lat);
    }

    public function test_an_unverified_courier_cannot_connect(): void
    {
        $user = User::factory()->create();
        CourierProfile::factory()->for($user)->create(['verification_status' => 'pending']);

        $this->actingAs($user)->postJson(route('courier.location.update'), [
            'lat' => -0.18, 'lng' => -78.46, 'is_available' => true,
        ])->assertForbidden();
    }

    public function test_a_user_without_a_courier_profile_cannot_ping(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('courier.location.update'), [
            'lat' => -0.18, 'lng' => -78.46, 'is_available' => true,
        ])->assertForbidden();
    }
}
