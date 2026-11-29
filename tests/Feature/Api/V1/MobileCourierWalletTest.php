<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\CourierWalletEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Billetera de pagos Delivery, lado del motorizado, desde la app Flutter —
 * solo lectura, mismo query que la web
 * (App\Http\Controllers\CourierWalletController). El cálculo del saldo ya
 * está cubierto por tests/Unit/Delivery/CourierWalletEntryTest.php, acá
 * solo se prueba el contrato JSON.
 */
class MobileCourierWalletTest extends TestCase
{
    use RefreshDatabase;

    private function tokenFor(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    public function test_the_courier_sees_their_balance_and_entries(): void
    {
        $courier = User::factory()->create();
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);

        CourierWalletEntry::create([
            'courier_user_id' => $courier->id,
            'business_id' => $business->id,
            'direction' => 'platform_owes_courier',
            'amount' => 12.5,
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier))
            ->getJson('/api/v1/courier/wallet');

        $response->assertOk()
            ->assertJsonPath('balance', -12.5)
            ->assertJsonPath('entries.data.0.direction', 'platform_owes_courier')
            ->assertJsonPath('entries.data.0.amount', 12.5)
            ->assertJsonPath('entries.data.0.business', 'Farmacia Central');
    }

    public function test_a_courier_with_no_entries_has_a_zero_balance(): void
    {
        $courier = User::factory()->create();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier))
            ->getJson('/api/v1/courier/wallet');

        $response->assertOk()->assertJsonPath('balance', 0)->assertJsonCount(0, 'entries.data');
    }

    public function test_it_requires_a_token(): void
    {
        $this->getJson('/api/v1/courier/wallet')->assertUnauthorized();
    }
}
