<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\BusinessApiKey;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * API-key por negocio (vertical Delivery, API externa) — panel del
 * negocio para crear/revocar sus propias keys. La key en texto plano
 * nunca se persiste ni se puede recuperar después de la creación.
 */
class BusinessApiKeyTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    public function test_a_business_can_create_an_api_key_and_sees_the_plain_text_key_once(): void
    {
        $business = $this->approvedBusiness();

        $response = $this->actingAs($business->user)
            ->post(route('business.api-keys.store'), ['name' => 'Integración ERP'])
            ->assertOk();

        $response->assertInertia(fn ($page) => $page->has('newPlainTextKey'));

        $apiKey = BusinessApiKey::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('Integración ERP', $apiKey->name);
        $this->assertNull($apiKey->revoked_at);
        $this->assertSame(12, strlen($apiKey->key_prefix));
    }

    public function test_a_pending_business_cannot_create_an_api_key(): void
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Sin aprobar']);

        $this->actingAs($business->user)
            ->post(route('business.api-keys.store'), ['name' => 'Integración'])
            ->assertRedirect(route('business.profile.edit'));

        $this->assertDatabaseCount('business_api_keys', 0);
    }

    public function test_a_business_can_revoke_its_own_key(): void
    {
        $business = $this->approvedBusiness();
        ['model' => $apiKey] = BusinessApiKey::generate($business->id, 'Integración');

        $this->actingAs($business->user)
            ->delete(route('business.api-keys.revoke', $apiKey))
            ->assertRedirect();

        $this->assertNotNull($apiKey->fresh()->revoked_at);
    }

    public function test_a_business_cannot_revoke_another_businesss_key(): void
    {
        $business = $this->approvedBusiness();
        $otherBusiness = $this->approvedBusiness();
        ['model' => $apiKey] = BusinessApiKey::generate($otherBusiness->id, 'Ajena');

        $this->actingAs($business->user)
            ->delete(route('business.api-keys.revoke', $apiKey))
            ->assertForbidden();
    }

    public function test_find_valid_by_plain_text_key_ignores_revoked_keys(): void
    {
        $business = $this->approvedBusiness();
        ['model' => $apiKey, 'plainTextKey' => $plainTextKey] = BusinessApiKey::generate($business->id, 'Integración');

        $this->assertNotNull(BusinessApiKey::findValidByPlainTextKey($plainTextKey));

        $apiKey->forceFill(['revoked_at' => now()])->save();

        $this->assertNull(BusinessApiKey::findValidByPlainTextKey($plainTextKey));
    }

    public function test_find_valid_by_plain_text_key_rejects_a_wrong_key(): void
    {
        $business = $this->approvedBusiness();
        BusinessApiKey::generate($business->id, 'Integración');

        $this->assertNull(BusinessApiKey::findValidByPlainTextKey('ak_live_esto-no-existe'));
    }
}
