<?php

namespace Tests\Unit\Delivery;

use App\Models\Business;
use App\Models\BusinessWalletEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Billetera de pagos Delivery (negocio ↔ plataforma) — cálculo de saldo:
 * positivo significa que el negocio le debe a la plataforma (pago
 * periódico pendiente de liquidar).
 */
class BusinessWalletEntryTest extends TestCase
{
    use RefreshDatabase;

    private function business(): Business
    {
        return Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
    }

    public function test_balance_for_nets_both_directions(): void
    {
        $business = $this->business();

        BusinessWalletEntry::create(['business_id' => $business->id, 'direction' => 'business_owes_platform', 'amount' => 20]);
        BusinessWalletEntry::create(['business_id' => $business->id, 'direction' => 'business_paid_platform', 'amount' => 12]);

        $this->assertSame(8.0, BusinessWalletEntry::balanceFor($business->id));
    }

    public function test_total_balance_sums_across_all_businesses(): void
    {
        $a = $this->business();
        $b = $this->business();

        BusinessWalletEntry::create(['business_id' => $a->id, 'direction' => 'business_owes_platform', 'amount' => 20]);
        BusinessWalletEntry::create(['business_id' => $b->id, 'direction' => 'business_owes_platform', 'amount' => 5]);

        $this->assertSame(25.0, BusinessWalletEntry::totalBalance());
    }

    public function test_balances_for_businesses_returns_one_entry_per_business(): void
    {
        $a = $this->business();
        $b = $this->business();

        BusinessWalletEntry::create(['business_id' => $a->id, 'direction' => 'business_owes_platform', 'amount' => 20]);
        BusinessWalletEntry::create(['business_id' => $b->id, 'direction' => 'business_paid_platform', 'amount' => 5]);

        $balances = BusinessWalletEntry::balancesForBusinesses([$a->id, $b->id]);

        $this->assertSame(20.0, $balances[$a->id]);
        $this->assertSame(-5.0, $balances[$b->id]);
    }
}
