<?php

namespace Tests\Feature\Api\V1;

use App\Models\CourierProfile;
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

    public function test_it_requires_a_token(): void
    {
        $this->putJson('/api/v1/courier/location', [])->assertUnauthorized();
        $this->getJson('/api/v1/courier/status')->assertUnauthorized();
    }
}
