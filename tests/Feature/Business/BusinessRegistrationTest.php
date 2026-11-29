<?php

namespace Tests\Feature\Business;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Vertical Delivery (documento de producto del usuario) — alta de la
 * cuenta Negocio, mismo criterio que CooperativeModuleTest para cooperativa.
 */
class BusinessRegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_business_account_is_created_from_registration(): void
    {
        $response = $this->post('/register', [
            'account_type' => 'negocio',
            'first_name' => 'María',
            'last_name' => 'Pérez',
            'email' => 'negocio@example.com',
            'country_code' => '+593',
            'phone_local' => '997654321',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ]);

        $user = User::query()->where('email', 'negocio@example.com')->firstOrFail();

        $this->assertAuthenticatedAs($user);
        $this->assertTrue($user->fresh()->isBusiness());
        $this->assertSame('negocio', $user->fresh()->role);
        $this->assertDatabaseHas('businesses', ['user_id' => $user->id, 'status' => 'pending']);
        $response->assertRedirect(route('business.profile.edit'));
    }

    /**
     * Pedido explícito del usuario (decisión ya confirmada): un negocio es
     * una cuenta organizacional exclusiva — no es "cliente que también
     * tiene un negocio", así que ya no debe contarse como cliente.
     */
    public function test_a_business_account_is_not_counted_as_a_client(): void
    {
        $this->post('/register', [
            'account_type' => 'negocio',
            'first_name' => 'Juan',
            'last_name' => 'Gómez',
            'email' => 'otro-negocio@example.com',
            'country_code' => '+593',
            'phone_local' => '991111111',
            'password' => 'Password123',
            'password_confirmation' => 'Password123',
        ]);

        $user = User::query()->where('email', 'otro-negocio@example.com')->firstOrFail()->fresh();

        $this->assertFalse($user->isClient());
    }
}
