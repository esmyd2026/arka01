<?php

namespace Tests\Feature\Admin;

use App\Models\LoginCodeSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Configuración de canales del login por código (pedido explícito del
 * usuario: que sea configurable desde el admin).
 */
class LoginCodeSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_can_toggle_channels_and_reorder_priority(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->patch(route('admin.integrations.login-code.update'), [
                'whatsapp_enabled' => true,
                'sms_enabled' => true,
                'email_enabled' => false,
                'channel_priority' => ['sms', 'whatsapp', 'email'],
                'twilio_account_sid' => 'AC_fake',
                'twilio_auth_token' => 'fake-token',
                'twilio_from_number' => '+15017122661',
            ])
            ->assertRedirect();

        $settings = LoginCodeSetting::current();
        $this->assertTrue($settings->sms_enabled);
        $this->assertFalse($settings->email_enabled);
        $this->assertSame(['sms', 'whatsapp', 'email'], $settings->channel_priority);
        $this->assertNotNull($settings->twilio_account_sid);
    }

    public function test_leaving_sensitive_fields_blank_does_not_clear_them(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        LoginCodeSetting::current()->update(['twilio_account_sid' => 'AC_existing', 'twilio_auth_token' => 'existing-token']);

        $this->actingAs($admin)
            ->patch(route('admin.integrations.login-code.update'), ['whatsapp_enabled' => false])
            ->assertRedirect();

        $settings = LoginCodeSetting::current();
        $this->assertSame('AC_existing', $settings->twilio_account_sid);
        $this->assertFalse($settings->whatsapp_enabled);
    }

    public function test_a_regular_user_cannot_edit_the_settings(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.integrations.login-code.edit'))->assertForbidden();
    }
}
