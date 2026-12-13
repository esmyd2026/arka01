<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\DeliveryCooperative;
use Database\Seeders\DeliveryDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Seeder de pruebas del vertical Delivery — confirma que sigue siendo
 * idempotente después de agregarle la cooperativa demo (vertical Delivery,
 * Fase 5).
 */
class DeliveryDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_seeder_creates_a_cooperative_linked_to_the_demo_business(): void
    {
        $this->seed(DeliveryDemoSeeder::class);

        $cooperative = DeliveryCooperative::query()->where('name', 'Cooperativa Demo Arka01')->firstOrFail();
        $this->assertTrue($cooperative->isApproved());
        $this->assertSame(1, $cooperative->activeMemberships()->count());

        $business = Business::query()->where('name', 'Panadería Demo Arka01')->firstOrFail();
        $this->assertSame($cooperative->id, $business->delivery_cooperative_id);
    }

    public function test_the_seeder_is_idempotent(): void
    {
        $this->seed(DeliveryDemoSeeder::class);
        $this->seed(DeliveryDemoSeeder::class);

        $this->assertSame(1, DeliveryCooperative::query()->where('name', 'Cooperativa Demo Arka01')->count());
    }
}
