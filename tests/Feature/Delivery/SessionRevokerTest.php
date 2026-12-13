<?php

namespace Tests\Feature\Delivery;

use App\Models\CourierProfile;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryCooperativeMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cerrar por la fuerza las sesiones activas de un usuario (pedido explícito
 * del usuario) — resuelve "ya tiene una sesión activa en otro dispositivo"
 * (App\Listeners\EnforceSingleActiveSession) desde el panel admin para
 * cualquier cuenta, y desde el panel de cooperativa solo para sus propios
 * motorizados afiliados. Ver App\Services\Auth\SessionRevoker.
 */
class SessionRevokerTest extends TestCase
{
    use RefreshDatabase;

    private function approvedCooperative(string $name): DeliveryCooperative
    {
        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => $name]);
        $cooperative->forceFill(['status' => 'approved'])->save();

        return $cooperative->fresh();
    }

    public function test_an_admin_can_revoke_any_users_sessions(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $target = User::factory()->create();
        $target->createToken('test-device');
        \Illuminate\Support\Facades\DB::table('sessions')->insert([
            'id' => 'fake-session-id', 'user_id' => $target->id, 'ip_address' => '127.0.0.1',
            'user_agent' => 'test', 'payload' => base64_encode(serialize([])), 'last_activity' => now()->getTimestamp(),
        ]);

        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_id' => $target->id]);
        $this->assertDatabaseHas('sessions', ['user_id' => $target->id]);

        $this->actingAs($admin)
            ->post(route('admin.users.revoke-sessions', $target))
            ->assertRedirect();

        // No se cuentan todas las filas de `sessions`: el propio admin
        // autenticado genera su sesión real durante este mismo request, solo
        // debe desaparecer la del usuario objetivo.
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $target->id]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $target->id]);
    }

    public function test_a_regular_user_cannot_revoke_sessions_from_the_admin_route(): void
    {
        $user = User::factory()->create(['is_admin' => false]);
        $target = User::factory()->create();

        $this->actingAs($user)
            ->post(route('admin.users.revoke-sessions', $target))
            ->assertForbidden();
    }

    public function test_a_cooperative_can_revoke_its_own_couriers_sessions(): void
    {
        $cooperative = $this->approvedCooperative('Cooperativa Norte');
        $courier = CourierProfile::factory()->create();
        $membership = DeliveryCooperativeMembership::query()->create([
            'delivery_cooperative_id' => $cooperative->id,
            'courier_user_id' => $courier->user_id,
            'invited_by_user_id' => $cooperative->user_id,
            'status' => 'accepted',
            'responded_at' => now(),
        ]);
        $courier->user->createToken('test-device');

        $this->actingAs($cooperative->user)
            ->post(route('delivery-cooperative.couriers.revoke-sessions', $membership))
            ->assertRedirect();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_a_cooperative_cannot_revoke_sessions_of_a_courier_from_another_cooperative(): void
    {
        $mine = $this->approvedCooperative('Cooperativa Norte');
        $someoneElses = $this->approvedCooperative('Cooperativa Sur');
        $courier = CourierProfile::factory()->create();
        $membership = DeliveryCooperativeMembership::query()->create([
            'delivery_cooperative_id' => $someoneElses->id,
            'courier_user_id' => $courier->user_id,
            'invited_by_user_id' => $someoneElses->user_id,
            'status' => 'accepted',
            'responded_at' => now(),
        ]);
        $courier->user->createToken('test-device');

        $this->actingAs($mine->user)
            ->post(route('delivery-cooperative.couriers.revoke-sessions', $membership))
            ->assertForbidden();

        $this->assertDatabaseCount('personal_access_tokens', 1);
    }
}
