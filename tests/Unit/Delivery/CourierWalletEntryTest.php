<?php

namespace Tests\Unit\Delivery;

use App\Models\CourierWalletEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Billetera de pagos Delivery (motorizado ↔ plataforma) — cálculo de
 * saldo, calco del criterio de App\Models\CooperativeWalletEntry: positivo
 * significa que el motorizado le debe a la plataforma, negativo que la
 * plataforma le debe a él.
 */
class CourierWalletEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_balance_for_nets_both_directions(): void
    {
        $courier = User::factory()->create();

        CourierWalletEntry::create(['courier_user_id' => $courier->id, 'direction' => 'courier_owes_platform', 'amount' => 10]);
        CourierWalletEntry::create(['courier_user_id' => $courier->id, 'direction' => 'platform_owes_courier', 'amount' => 4]);

        $this->assertSame(6.0, CourierWalletEntry::balanceFor($courier->id));
    }

    public function test_total_balance_sums_across_all_couriers(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();

        CourierWalletEntry::create(['courier_user_id' => $a->id, 'direction' => 'courier_owes_platform', 'amount' => 10]);
        CourierWalletEntry::create(['courier_user_id' => $b->id, 'direction' => 'platform_owes_courier', 'amount' => 15]);

        $this->assertSame(-5.0, CourierWalletEntry::totalBalance());
    }

    public function test_balances_for_couriers_returns_one_entry_per_courier(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();

        CourierWalletEntry::create(['courier_user_id' => $a->id, 'direction' => 'courier_owes_platform', 'amount' => 10]);
        CourierWalletEntry::create(['courier_user_id' => $b->id, 'direction' => 'platform_owes_courier', 'amount' => 15]);

        $balances = CourierWalletEntry::balancesForCouriers([$a->id, $b->id]);

        $this->assertSame(10.0, $balances[$a->id]);
        $this->assertSame(-15.0, $balances[$b->id]);
    }

    public function test_a_courier_with_no_entries_has_a_zero_balance(): void
    {
        $courier = User::factory()->create();

        $this->assertSame(0.0, CourierWalletEntry::balanceFor($courier->id));
    }
}
