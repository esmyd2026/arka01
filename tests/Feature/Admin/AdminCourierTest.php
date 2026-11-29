<?php

namespace Tests\Feature\Admin;

use App\Models\CourierProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminCourierTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_regular_user_cannot_list_couriers(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.couriers.index'))->assertForbidden();
    }

    public function test_an_admin_can_approve_a_pending_courier(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $profile = CourierProfile::factory()->create(['verification_status' => 'pending']);

        $this->actingAs($admin)
            ->post(route('admin.couriers.approve', $profile))
            ->assertRedirect();

        $this->assertSame('approved', $profile->fresh()->verification_status);
        $this->assertNotNull($profile->fresh()->verified_at);
    }

    public function test_an_admin_can_reject_a_courier_with_a_reason(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $profile = CourierProfile::factory()->create(['verification_status' => 'pending', 'is_available' => true]);

        $this->actingAs($admin)
            ->post(route('admin.couriers.reject', $profile), ['reason' => 'Foto de licencia ilegible.'])
            ->assertRedirect();

        $profile->refresh();
        $this->assertSame('rejected', $profile->verification_status);
        $this->assertSame('Foto de licencia ilegible.', $profile->verification_rejection_reason);
        $this->assertFalse($profile->is_available);
    }

    public function test_an_admin_can_suspend_and_reactivate_an_approved_courier(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $profile = CourierProfile::factory()->create(['verification_status' => 'approved']);

        $this->actingAs($admin)->post(route('admin.couriers.suspend', $profile))->assertRedirect();
        $this->assertNotNull($profile->fresh()->suspended_at);

        $this->actingAs($admin)->post(route('admin.couriers.reactivate', $profile))->assertRedirect();
        $this->assertNull($profile->fresh()->suspended_at);
    }
}
