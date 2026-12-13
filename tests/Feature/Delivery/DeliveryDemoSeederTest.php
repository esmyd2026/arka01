<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\Delivery;
use App\Models\DeliveryCooperative;
use Database\Seeders\DeliveryDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Seeder de pruebas del vertical Delivery — confirma que sigue siendo
 * idempotente después de ampliarlo a 3 cooperativas / 4 motorizados / 4
 * entregas (pedido explícito del usuario: "créame 3 cooperativas, 4
 * motorizados... para poder hacer el flujo completo").
 */
class DeliveryDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeder_creates_three_cooperatives_each_with_its_own_courier(): void
    {
        $this->seed(DeliveryDemoSeeder::class);

        $cooperatives = DeliveryCooperative::query()->where('name', 'like', '%Demo')->get();
        $this->assertCount(3, $cooperatives);

        foreach ($cooperatives as $cooperative) {
            $this->assertTrue($cooperative->isApproved());
            $this->assertSame(1, $cooperative->activeMemberships()->count());
        }
    }

    public function test_the_business_has_the_first_cooperative_as_its_backup(): void
    {
        $this->seed(DeliveryDemoSeeder::class);

        $business = Business::query()->where('name', 'Panadería Demo Arka01')->firstOrFail();
        $backup = DeliveryCooperative::query()->where('name', 'Cooperativa Norte Demo')->firstOrFail();

        $this->assertSame($backup->id, $business->delivery_cooperative_id);
    }

    public function test_the_seeder_creates_four_deliveries_covering_the_whole_flow(): void
    {
        $this->seed(DeliveryDemoSeeder::class);

        $deliveries = Delivery::query()->where('recipient_name', 'like', '[DEMO]%')->get();
        $this->assertCount(4, $deliveries);

        $this->assertTrue($deliveries->contains(fn (Delivery $d) => $d->status === 'searching_courier' && $d->courier_user_id === null && $d->delivery_cooperative_id === null));
        $this->assertTrue($deliveries->contains(fn (Delivery $d) => $d->status === 'searching_courier' && $d->courier_user_id === null && $d->delivery_cooperative_id !== null));
        $this->assertTrue($deliveries->contains(fn (Delivery $d) => $d->status === 'in_transit'));
        $this->assertTrue($deliveries->contains(fn (Delivery $d) => $d->status === 'delivered'));
    }

    public function test_the_seeder_is_idempotent(): void
    {
        $this->seed(DeliveryDemoSeeder::class);
        $this->seed(DeliveryDemoSeeder::class);

        $this->assertCount(3, DeliveryCooperative::query()->where('name', 'like', '%Demo')->get());
    }
}
