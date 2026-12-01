<?php

namespace Tests\Feature\Courier;

use App\Models\Business;
use App\Models\Cooperative;
use App\Models\CourierProfile;
use App\Models\DriverProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Vertical Delivery — ser motorizado es una CAPACIDAD compatible con
 * cliente o conductor (decisión ya confirmada por el usuario), no una
 * cuenta organizacional exclusiva como Negocio/Cooperativa.
 */
class CourierProfileTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Pedido explícito del usuario: "si acepta transferencia hay que
     * pedirle el banco, tipo de cuenta, número de cuenta, nombres" — mismo
     * User::bankAccounts()/DriverBankAccountController que ya usa el
     * conductor, solo expuesto bajo una ruta propia de motorizado.
     */
    public function test_a_courier_can_declare_a_bank_account(): void
    {
        $user = User::factory()->create();
        CourierProfile::factory()->for($user)->create();

        $this->actingAs($user)->post(route('courier.bank-accounts.store'), [
            'identity_number' => '1234567890',
            'bank_name' => 'Banco Pichincha',
            'account_type' => 'ahorros',
            'account_number' => '2200123456',
        ])->assertRedirect();

        $this->assertDatabaseHas('driver_bank_accounts', [
            'user_id' => $user->id,
            'bank_name' => 'Banco Pichincha',
            'account_number' => '2200123456',
            'is_favorite' => true,
        ]);
    }

    public function test_a_plain_client_can_activate_a_courier_profile_and_remains_a_client(): void
    {
        $user = User::factory()->create();
        $this->assertTrue($user->isClient());

        $this->actingAs($user)->post(route('courier.profile.update'), [
            'vehicle_type' => 'moto',
            'rate_per_km' => 0.4,
        ])->assertRedirect(route('courier.profile.edit'));

        $user->refresh();
        $this->assertTrue($user->isCourier());
        $this->assertTrue($user->isClient());
        $this->assertDatabaseHas('courier_profiles', ['user_id' => $user->id, 'verification_status' => 'pending']);
    }

    /**
     * Checkpoint clave del plan: un conductor de pasajeros existente puede
     * activar courier SIN que isDriver() cambie.
     */
    public function test_an_existing_driver_can_also_become_a_courier(): void
    {
        $driver = User::factory()->create();
        DriverProfile::factory()->for($driver)->create();
        $this->assertTrue($driver->isDriver());

        $this->actingAs($driver)->post(route('courier.profile.update'), [
            'vehicle_type' => 'moto',
            'rate_per_km' => 0.4,
        ])->assertRedirect();

        $driver->refresh();
        $this->assertTrue($driver->isDriver());
        $this->assertTrue($driver->isCourier());
    }

    public function test_a_business_account_cannot_activate_a_courier_profile(): void
    {
        $businessUser = User::factory()->create();
        Business::query()->create(['user_id' => $businessUser->id, 'name' => 'Farmacia Central']);

        $this->actingAs($businessUser)->post(route('courier.profile.update'), [
            'vehicle_type' => 'moto',
            'rate_per_km' => 0.4,
        ])->assertSessionHasErrors('courier');

        $this->assertDatabaseCount('courier_profiles', 0);
    }

    public function test_a_cooperative_account_cannot_activate_a_courier_profile(): void
    {
        $coopUser = User::factory()->create();
        Cooperative::query()->create(['user_id' => $coopUser->id, 'name' => 'Coop Norte']);

        $this->actingAs($coopUser)->post(route('courier.profile.update'), [
            'vehicle_type' => 'moto',
            'rate_per_km' => 0.4,
        ])->assertSessionHasErrors('courier');
    }

    public function test_updating_an_existing_courier_profile_does_not_create_a_duplicate(): void
    {
        $user = User::factory()->create();
        CourierProfile::factory()->for($user)->create(['vehicle_type' => 'moto']);

        $this->actingAs($user)->post(route('courier.profile.update'), [
            'vehicle_type' => 'bici',
            'rate_per_km' => 0.3,
        ])->assertRedirect();

        $this->assertDatabaseCount('courier_profiles', 1);
        $this->assertDatabaseHas('courier_profiles', ['user_id' => $user->id, 'vehicle_type' => 'bici']);
    }

    public function test_a_courier_can_pause_and_reactivate_their_own_profile(): void
    {
        $user = User::factory()->create();
        $profile = CourierProfile::factory()->for($user)->create();
        $this->assertTrue($user->isCourier());

        $this->actingAs($user)->post(route('courier.profile.deactivate'))->assertRedirect();
        $this->assertFalse($user->fresh()->isCourier());
        $this->assertFalse($profile->fresh()->is_available);

        $this->actingAs($user)->post(route('courier.profile.reactivate'))->assertRedirect();
        $this->assertTrue($user->fresh()->isCourier());
    }

    /**
     * Pedido explícito del usuario: "que las personas no puedan ver
     * conductores a mas de 50 km... y menos de otros paises" — mismo
     * criterio para delivery, con su propio tope global.
     */
    public function test_is_within_range_of_respects_the_delivery_wide_cap_independently_of_rides(): void
    {
        \App\Models\SiteSetting::current()->update(['max_delivery_request_distance_km' => 10]);

        $user = User::factory()->create();
        // ~58 km de diferencia de latitud respecto al origen.
        $profile = CourierProfile::factory()->for($user)->create(['current_lat' => -0.70, 'current_lng' => -78.4678]);

        $this->assertFalse($profile->isWithinRangeOf(-0.1807, -78.4678));
    }

    public function test_a_couriers_own_narrower_limit_still_applies(): void
    {
        $user = User::factory()->create();
        // ~5 km de diferencia de latitud (0.045° ≈ 5 km).
        $profile = CourierProfile::factory()->for($user)->create([
            'current_lat' => -0.2257, 'current_lng' => -78.4678, 'max_request_distance_km' => 1,
        ]);

        $this->assertFalse($profile->isWithinRangeOf(-0.1807, -78.4678));
    }
}
