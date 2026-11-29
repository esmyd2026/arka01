<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Perfil de motorizado desde la app Flutter (vertical Delivery) — reusa
 * App\Services\Delivery\CourierProfileUpdater, la misma lógica que la web
 * (App\Http\Controllers\CourierProfileController) — estos casos se
 * enfocan en el contrato JSON del canal móvil.
 */
class MobileCourierProfileTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    private function basePayload(): array
    {
        return [
            'vehicle_type' => 'moto',
            'rate_per_km' => 0.30,
            'accepts_cash' => true,
            'accepts_transfer' => false,
        ];
    }

    public function test_a_user_can_activate_a_courier_profile(): void
    {
        $user = User::factory()->create();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($user))
            ->postJson('/api/v1/courier/profile', $this->basePayload());

        $response->assertOk()->assertJsonPath('profile.vehicle_type', 'moto');
        $this->assertDatabaseHas('courier_profiles', ['user_id' => $user->id, 'vehicle_type' => 'moto']);
    }

    public function test_a_business_account_cannot_activate_a_courier_profile(): void
    {
        $businessUser = User::factory()->create();
        Business::query()->create(['user_id' => $businessUser->id, 'name' => 'Farmacia Central']);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($businessUser))
            ->postJson('/api/v1/courier/profile', $this->basePayload());

        $response->assertStatus(422);
        $this->assertDatabaseMissing('courier_profiles', ['user_id' => $businessUser->id]);
    }

    public function test_a_courier_can_edit_their_profile(): void
    {
        $courier = CourierProfile::factory()->create(['rate_per_km' => 0.30]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->postJson('/api/v1/courier/profile', [...$this->basePayload(), 'rate_per_km' => 0.45]);

        $response->assertOk()->assertJsonPath('profile.rate_per_km', 0.45);
    }

    public function test_the_status_endpoint_reports_profile_and_vehicle_types(): void
    {
        $courier = CourierProfile::factory()->create();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->getJson('/api/v1/courier/profile');

        $response->assertOk()
            ->assertJsonPath('profile.vehicle_type', $courier->vehicle_type)
            ->assertJsonStructure(['vehicle_types']);
    }

    public function test_a_courier_can_deactivate_and_reactivate(): void
    {
        $courier = CourierProfile::factory()->create(['is_available' => true]);
        $token = $this->tokenFor($courier->user);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/courier/profile/deactivate')
            ->assertOk();
        $this->assertNotNull($courier->fresh()->deactivated_at);
        $this->assertFalse($courier->fresh()->is_available);

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/v1/courier/profile/reactivate')
            ->assertOk();
        $this->assertNull($courier->fresh()->deactivated_at);
    }

    public function test_it_requires_a_token(): void
    {
        $this->getJson('/api/v1/courier/profile')->assertUnauthorized();
        $this->postJson('/api/v1/courier/profile', [])->assertUnauthorized();
    }
}
