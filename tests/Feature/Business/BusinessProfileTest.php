<?php

namespace Tests\Feature\Business;

use App\Models\Business;
use App\Models\BusinessBranch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessProfileTest extends TestCase
{
    use RefreshDatabase;

    private function business(array $overrides = []): Business
    {
        $user = User::factory()->create();

        $business = Business::query()->create([
            'user_id' => $user->id,
            'name' => 'Farmacia Central',
        ]);

        // 'status' y afines no son mass-assignable a propósito (mismo
        // criterio que Cooperative — se setean con forceFill desde el
        // controller admin, nunca desde un formulario del propio negocio).
        if ($overrides) {
            $business->forceFill($overrides)->save();
        }

        return $business->fresh();
    }

    public function test_a_non_business_user_cannot_reach_the_business_profile(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('business.profile.edit'))->assertForbidden();
    }

    /**
     * Bug real reportado por el usuario ("no tengo el módulo importante
     * aquí al iniciar"): sin este redirect, Inicio (/dashboard) le
     * renderizaba el Dashboard genérico de pasajeros/conductor, que para
     * una cuenta negocio queda completamente vacío — el panel real
     * (Entregas, Flota, Billetera…) solo vive en esta página de perfil.
     */
    public function test_a_business_account_landing_on_dashboard_is_redirected_to_its_profile(): void
    {
        $business = $this->business(['status' => 'approved']);

        $this->actingAs($business->user)
            ->get(route('dashboard'))
            ->assertRedirect(route('business.profile.edit'));
    }

    public function test_a_pending_business_can_still_complete_its_own_profile(): void
    {
        $business = $this->business();

        $this->actingAs($business->user)
            ->post(route('business.profile.update'), [
                'name' => 'Farmacia Central S.A.',
                'phone' => '+593991234567',
                'email' => 'contacto@farmaciacentral.test',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('businesses', [
            'id' => $business->id,
            'name' => 'Farmacia Central S.A.',
        ]);
    }

    /**
     * Pedido explícito del usuario (decisión ya confirmada del plan): un
     * negocio pendiente puede completar su perfil, pero no operar todavía
     * — ver App\Http\Middleware\EnsureBusinessIsApproved.
     */
    public function test_a_pending_business_cannot_create_a_branch(): void
    {
        $business = $this->business();

        $this->actingAs($business->user)
            ->post(route('business.branches.store'), [
                'name' => 'Sucursal Norte', 'lat' => -0.18, 'lng' => -78.46,
            ])
            ->assertRedirect(route('business.profile.edit'));

        $this->assertDatabaseCount('business_branches', 0);
    }

    public function test_an_approved_business_can_manage_its_branches(): void
    {
        $business = $this->business(['status' => 'approved']);

        $this->actingAs($business->user)
            ->post(route('business.branches.store'), [
                'name' => 'Sucursal Norte', 'lat' => -0.18, 'lng' => -78.46,
            ])
            ->assertRedirect();

        $branch = BusinessBranch::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('Sucursal Norte', $branch->name);

        $this->actingAs($business->user)
            ->patch(route('business.branches.update', $branch), [
                'name' => 'Sucursal Norte Renombrada', 'lat' => -0.18, 'lng' => -78.46, 'is_active' => true,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('business_branches', ['id' => $branch->id, 'name' => 'Sucursal Norte Renombrada']);

        $this->actingAs($business->user)
            ->delete(route('business.branches.destroy', $branch))
            ->assertRedirect();

        $this->assertDatabaseMissing('business_branches', ['id' => $branch->id]);
    }

    public function test_a_business_cannot_modify_another_businesss_branch(): void
    {
        $businessA = $this->business(['status' => 'approved']);
        $businessB = $this->business(['status' => 'approved']);
        $branch = $businessB->branches()->create(['name' => 'Ajena', 'lat' => -0.18, 'lng' => -78.46, 'is_active' => true]);

        $this->actingAs($businessA->user)
            ->patch(route('business.branches.update', $branch), [
                'name' => 'Intento', 'lat' => -0.18, 'lng' => -78.46, 'is_active' => true,
            ])
            ->assertForbidden();
    }
}
