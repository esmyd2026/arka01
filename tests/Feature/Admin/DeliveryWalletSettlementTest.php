<?php

namespace Tests\Feature\Admin;

use App\Models\Business;
use App\Models\BusinessWalletEntry;
use App\Models\CourierWalletEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Billetera de pagos Delivery, liquidación manual del admin — registra que
 * efectivamente ya ocurrió una transferencia real fuera del sistema (al
 * motorizado, o del negocio hacia la plataforma). Nunca mueve plata por sí
 * solo, solo deja la traza — ver Admin\DeliveryWalletController.
 */
class DeliveryWalletSettlementTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_can_register_a_payout_to_a_courier_zeroing_the_balance(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $courier = User::factory()->create();

        CourierWalletEntry::create([
            'courier_user_id' => $courier->id,
            'direction' => 'platform_owes_courier',
            'amount' => 15.00,
        ]);
        $this->assertSame(-15.00, CourierWalletEntry::balanceFor($courier->id));

        $this->actingAs($admin)
            ->post(route('admin.delivery-wallets.settle-courier', $courier), ['amount' => 15.00, 'note' => 'Transferencia #123'])
            ->assertRedirect();

        $this->assertSame(0.0, CourierWalletEntry::balanceFor($courier->id));
    }

    public function test_an_admin_can_register_a_payment_received_from_a_business(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $businessUser = User::factory()->create();
        $business = Business::query()->create(['user_id' => $businessUser->id, 'name' => 'Farmacia Central']);

        BusinessWalletEntry::create([
            'business_id' => $business->id,
            'direction' => 'business_owes_platform',
            'amount' => 20.00,
        ]);
        $this->assertSame(20.00, BusinessWalletEntry::balanceFor($business->id));

        $this->actingAs($admin)
            ->post(route('admin.delivery-wallets.settle-business', $business), ['amount' => 20.00])
            ->assertRedirect();

        $this->assertSame(0.0, BusinessWalletEntry::balanceFor($business->id));
    }

    public function test_a_regular_user_cannot_register_a_settlement(): void
    {
        $user = User::factory()->create();
        $courier = User::factory()->create();

        $this->actingAs($user)
            ->post(route('admin.delivery-wallets.settle-courier', $courier), ['amount' => 10])
            ->assertForbidden();
    }
}
