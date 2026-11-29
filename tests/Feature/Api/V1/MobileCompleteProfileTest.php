<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Último paso del login unificado por teléfono (ver MobilePhoneLoginTest):
 * una cuenta recién creada solo tiene teléfono, acá completa nombre y
 * apellido — calco de tests/Feature/Auth/CompleteProfileTest.php (web).
 */
class MobileCompleteProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_completing_the_profile_sets_the_name_and_marks_it_done(): void
    {
        $user = User::factory()->create(['profile_name_completed_at' => null, 'name' => 'Nuevo usuario', 'last_name' => null]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/auth/phone/complete-profile', [
            'first_name' => 'Ana',
            'last_name' => 'Pérez',
        ]);

        $response->assertOk()
            ->assertJsonPath('user.needs_profile_completion', false);

        $fresh = $user->fresh();
        $this->assertSame('Ana', $fresh->name);
        $this->assertSame('Pérez', $fresh->last_name);
        $this->assertNotNull($fresh->profile_name_completed_at);
    }

    public function test_last_name_is_optional(): void
    {
        $user = User::factory()->create(['profile_name_completed_at' => null]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/phone/complete-profile', ['first_name' => 'Ana'])->assertOk();

        $this->assertNull($user->fresh()->last_name);
    }

    public function test_first_name_is_required(): void
    {
        $user = User::factory()->create(['profile_name_completed_at' => null]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/auth/phone/complete-profile', [])->assertStatus(422);
    }

    public function test_requires_authentication(): void
    {
        $this->postJson('/api/v1/auth/phone/complete-profile', ['first_name' => 'Ana'])->assertStatus(401);
    }
}
