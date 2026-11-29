<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Directorio público de motorizados (pedido explícito del usuario: "lista
 * pública de motorizados, los que tienen mayor puntuación, mayor cantidad
 * de envíos").
 */
class CourierDirectoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_business_sees_approved_couriers_ordered_by_deliveries(): void
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        $busy = CourierProfile::factory()->create();
        Delivery::factory()->count(3)->create(['courier_user_id' => $busy->user_id, 'status' => 'delivered']);
        $quiet = CourierProfile::factory()->create();
        $rejected = CourierProfile::factory()->create(['verification_status' => 'rejected']);

        $response = $this->actingAs($business->user)->get(route('courier-directory.index', ['sort' => 'deliveries']));

        $response->assertOk();
        $ids = collect($response->viewData('page')['props']['couriers']['data'])->pluck('user_id');
        $this->assertTrue($ids->contains($busy->user_id));
        $this->assertTrue($ids->contains($quiet->user_id));
        $this->assertFalse($ids->contains($rejected->user_id));
        $this->assertSame($busy->user_id, $ids->first());
    }

    public function test_couriers_from_another_country_never_appear(): void
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();
        $business->user->update(['phone' => '+593991234567']);

        $foreignCourier = CourierProfile::factory()->create();
        $foreignCourier->user->update(['phone' => '+56991234567']);

        $response = $this->actingAs($business->user)->get(route('courier-directory.index'));

        $ids = collect($response->viewData('page')['props']['couriers']['data'])->pluck('user_id');
        $this->assertFalse($ids->contains($foreignCourier->user_id));
    }
}
