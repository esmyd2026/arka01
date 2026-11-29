<?php

namespace Tests\Feature\Admin;

use App\Models\Business;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminBusinessTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_regular_user_cannot_list_businesses(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.businesses.index'))->assertForbidden();
    }

    public function test_an_admin_can_approve_a_pending_business(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $businessUser = User::factory()->create();
        $business = Business::query()->create(['user_id' => $businessUser->id, 'name' => 'Farmacia Central']);

        $this->actingAs($admin)
            ->post(route('admin.businesses.approve', $business))
            ->assertRedirect();

        $this->assertSame('approved', $business->fresh()->status);
        $this->assertTrue($business->fresh()->isApproved());
    }

    public function test_an_admin_can_reject_a_business_with_a_reason(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $businessUser = User::factory()->create();
        $business = Business::query()->create(['user_id' => $businessUser->id, 'name' => 'Farmacia Central']);

        $this->actingAs($admin)
            ->post(route('admin.businesses.reject', $business), ['reason' => 'Faltan datos de contacto.'])
            ->assertRedirect();

        $business->refresh();
        $this->assertSame('rejected', $business->status);
        $this->assertSame('Faltan datos de contacto.', $business->rejection_reason);
    }

    public function test_an_admin_can_suspend_and_reactivate_an_approved_business(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $businessUser = User::factory()->create();
        $business = Business::query()->create(['user_id' => $businessUser->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        $this->actingAs($admin)
            ->post(route('admin.businesses.suspend', $business), ['reason' => 'Reporte de abuso.'])
            ->assertRedirect();
        $this->assertSame('suspended', $business->fresh()->status);

        $this->actingAs($admin)
            ->post(route('admin.businesses.reactivate', $business))
            ->assertRedirect();
        $this->assertSame('approved', $business->fresh()->status);
    }

    /**
     * Billetera de pagos Delivery (pedido explícito del usuario) — es un
     * fiado real (la plataforma le paga al motorizado, el negocio liquida
     * después), por eso solo el admin lo activa/desactiva a mano.
     */
    public function test_an_admin_can_enable_and_disable_platform_payout_for_a_business(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $businessUser = User::factory()->create();
        $business = Business::query()->create(['user_id' => $businessUser->id, 'name' => 'Farmacia Central']);
        $this->assertFalse($business->hasPlatformPayout());

        $this->actingAs($admin)->post(route('admin.businesses.payout.enable', $business))->assertRedirect();
        $this->assertTrue($business->fresh()->hasPlatformPayout());

        $this->actingAs($admin)->post(route('admin.businesses.payout.disable', $business))->assertRedirect();
        $this->assertFalse($business->fresh()->hasPlatformPayout());
    }

    public function test_a_regular_user_cannot_toggle_platform_payout(): void
    {
        $user = User::factory()->create();
        $businessUser = User::factory()->create();
        $business = Business::query()->create(['user_id' => $businessUser->id, 'name' => 'Farmacia Central']);

        $this->actingAs($user)->post(route('admin.businesses.payout.enable', $business))->assertForbidden();
        $this->assertFalse($business->fresh()->hasPlatformPayout());
    }

    /**
     * Creando el Negocio desde el registro normal, el rol del usuario debe
     * quedar forzado — y al borrarlo, debe volver a 'cliente' (mismo
     * criterio que Cooperative::booted()).
     */
    public function test_deleting_a_business_restores_the_owners_role(): void
    {
        $businessUser = User::factory()->create();
        $business = Business::query()->create(['user_id' => $businessUser->id, 'name' => 'Farmacia Central']);

        $this->assertSame('negocio', $businessUser->fresh()->role);

        $business->delete();

        $this->assertSame('cliente', $businessUser->fresh()->role);
    }
}
