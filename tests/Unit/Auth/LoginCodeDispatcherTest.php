<?php

namespace Tests\Unit\Auth;

use App\Mail\PhoneLoginCodeMail;
use App\Models\LoginCodeSetting;
use App\Models\User;
use App\Services\Auth\LoginCodeDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Despachador de canales del código de login (pedido explícito del
 * usuario: WhatsApp/SMS/email configurables desde el admin) — respeta
 * `channel_priority`, salta los canales deshabilitados, y para en el
 * primero que funciona de verdad.
 */
class LoginCodeDispatcherTest extends TestCase
{
    use RefreshDatabase;

    private function enableWhatsApp(bool $succeeds = true): void
    {
        Config::set('services.whatsapp.token', 'fake-token');
        Config::set('services.whatsapp.phone_number_id', '123456');
        Http::fake(['graph.facebook.com/*' => $succeeds
            ? Http::response(['messages' => [['id' => 'wamid.fake']]], 200)
            : Http::response(['error' => ['message' => 'nope']], 401)]);
    }

    private function enableSms(bool $succeeds = true): void
    {
        LoginCodeSetting::current()->update([
            'sms_enabled' => true,
            'twilio_account_sid' => 'AC_fake',
            'twilio_auth_token' => 'fake-token',
            'twilio_from_number' => '+15017122661',
        ]);
        Http::fake(['api.twilio.com/*' => $succeeds
            ? Http::response(['sid' => 'SM_fake'], 201)
            : Http::response(['message' => 'nope'], 400)]);
    }

    public function test_whatsapp_is_tried_first_by_default(): void
    {
        $this->enableWhatsApp();
        $user = User::factory()->create(['phone' => '+593991234567']);

        $result = LoginCodeDispatcher::dispatch($user);

        $this->assertTrue($result['sent']);
        $this->assertSame(6, strlen($result['code']));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com'));
    }

    public function test_a_disabled_channel_is_skipped_even_if_configured(): void
    {
        $this->enableWhatsApp();
        LoginCodeSetting::current()->update(['whatsapp_enabled' => false]);
        Mail::fake();
        $user = User::factory()->create(['phone' => '+593991234567']);

        $this->assertTrue(LoginCodeDispatcher::dispatch($user)['sent']);

        Http::assertNothingSent();
        Mail::assertSent(PhoneLoginCodeMail::class);
    }

    public function test_sms_is_tried_when_whatsapp_is_not_configured_and_sms_is_enabled(): void
    {
        $this->enableSms();
        Mail::fake();
        $user = User::factory()->create(['phone' => '+593991234567']);

        $this->assertTrue(LoginCodeDispatcher::dispatch($user)['sent']);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.twilio.com'));
        Mail::assertNothingSent();
    }

    public function test_falls_through_to_the_next_enabled_channel_when_one_fails(): void
    {
        $this->enableWhatsApp(succeeds: false);
        $this->enableSms(succeeds: false);
        Mail::fake();
        $user = User::factory()->create(['phone' => '+593991234567']);

        $this->assertTrue(LoginCodeDispatcher::dispatch($user)['sent']);

        Mail::assertSent(PhoneLoginCodeMail::class);
    }

    public function test_returns_false_when_no_channel_is_available(): void
    {
        Config::set('app.debug', false);
        Mail::fake();
        $user = User::factory()->create([
            'phone' => '+593991234567',
            'email' => 'whatsapp+abc123@guest.arka01.local',
        ]);

        $result = LoginCodeDispatcher::dispatch($user);

        $this->assertFalse($result['sent']);
        // Pedido explícito del usuario: el código siempre viaja, aunque
        // ningún canal haya podido mandarlo — es lo que permite probar el
        // login sin un proveedor todavía conectado.
        $this->assertSame(6, strlen($result['code']));
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_uses_a_fixed_default_code_in_debug_when_no_channel_is_available(): void
    {
        Config::set('app.debug', true);
        $user = User::factory()->create([
            'phone' => '+593991234567',
            'email' => 'whatsapp+abc123@guest.arka01.local',
        ]);

        $result = LoginCodeDispatcher::dispatch($user);

        $this->assertFalse($result['sent']);
        $this->assertSame(LoginCodeDispatcher::DEFAULT_TEST_CODE, $result['code']);
        $this->assertTrue($user->fresh()->verifyLoginCode(LoginCodeDispatcher::DEFAULT_TEST_CODE));
    }

    public function test_does_not_use_the_fixed_code_when_a_channel_actually_sends_it(): void
    {
        Config::set('app.debug', true);
        $this->enableWhatsApp();
        $user = User::factory()->create(['phone' => '+593991234567']);

        $result = LoginCodeDispatcher::dispatch($user);

        $this->assertTrue($result['sent']);
        $this->assertNotSame(LoginCodeDispatcher::DEFAULT_TEST_CODE, $result['code']);
    }

    public function test_respects_a_custom_channel_priority(): void
    {
        $this->enableWhatsApp();
        $this->enableSms();
        LoginCodeSetting::current()->update(['channel_priority' => ['sms', 'whatsapp', 'email']]);
        $user = User::factory()->create(['phone' => '+593991234567']);

        $this->assertTrue(LoginCodeDispatcher::dispatch($user)['sent']);

        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.twilio.com'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com'));
    }
}
