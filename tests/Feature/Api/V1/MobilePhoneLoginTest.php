<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Login por teléfono + código desde la app móvil (pedido explícito del
 * usuario: "que el inicio de sesión sea con solo el número de teléfono")
 * — misma lógica que el lado web
 * (tests/Feature/Auth/PhoneLoginTest.php), reusando
 * App\Services\Auth\LoginCodeDispatcher. Estos casos se enfocan en el
 * contrato JSON del canal móvil y en que el token nunca vence.
 */
class MobilePhoneLoginTest extends TestCase
{
    use RefreshDatabase;

    private function enableWhatsApp(): void
    {
        Config::set('services.whatsapp.token', 'fake-token');
        Config::set('services.whatsapp.phone_number_id', '123456');
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.fake']]], 200)]);
    }

    private function deviceData(): array
    {
        return ['device_id' => 'device-123', 'device_name' => 'Pixel de prueba', 'platform' => 'android'];
    }

    public function test_requesting_a_code_for_an_unrecognizable_login_gives_a_generic_response_and_sends_nothing(): void
    {
        $this->enableWhatsApp();

        // "unrecognizable" acá = ni tiene forma de teléfono ni de correo,
        // así que no dispara la creación de cuenta nueva (ver sendCode()).
        $this->postJson('/api/v1/auth/phone/send-code', ['login' => 'nobody-registered'])->assertOk();

        Http::assertNothingSent();
    }

    public function test_requesting_a_code_sends_it_by_whatsapp(): void
    {
        $this->enableWhatsApp();
        $user = User::factory()->create(['phone' => '+593991234567']);

        $this->postJson('/api/v1/auth/phone/send-code', ['login' => $user->phone])->assertOk();

        Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com'));
        $this->assertNotNull($user->fresh()->login_code);
    }

    public function test_requesting_a_code_for_a_brand_new_phone_creates_a_pending_account_and_sends_it_the_same_way(): void
    {
        $this->enableWhatsApp();

        $this->postJson('/api/v1/auth/phone/send-code', ['login' => '+593999999999'])->assertOk();

        $user = User::where('phone', '+593999999999')->first();
        $this->assertNotNull($user);
        $this->assertNull($user->profile_name_completed_at);
        $this->assertNotNull($user->login_code);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'graph.facebook.com'));
    }

    public function test_requesting_a_code_for_a_non_phone_login_never_creates_an_account(): void
    {
        $this->postJson('/api/v1/auth/phone/send-code', ['login' => 'correo@sinregistrar.com'])->assertOk();

        $this->assertSame(0, User::count());
    }

    public function test_the_debug_code_is_exposed_only_when_app_debug_is_enabled(): void
    {
        $this->enableWhatsApp();
        $user = User::factory()->create(['phone' => '+593991234567']);

        Config::set('app.debug', true);
        $response = $this->postJson('/api/v1/auth/phone/send-code', ['login' => $user->phone]);
        $response->assertOk();
        $this->assertSame(6, strlen($response->json('debug_code')));

        Config::set('app.debug', false);
        $response = $this->postJson('/api/v1/auth/phone/send-code', ['login' => $user->phone]);
        $response->assertOk();
        $this->assertNull($response->json('debug_code'));
    }

    public function test_the_correct_code_logs_in_and_returns_a_token_that_never_expires(): void
    {
        $user = User::factory()->create(['phone' => '+593991234567']);
        $code = $user->issueLoginCode();

        $response = $this->postJson('/api/v1/auth/phone/login', [
            'login' => $user->phone,
            'code' => $code,
            ...$this->deviceData(),
        ]);

        $response->assertOk()
            ->assertJsonStructure(['token', 'token_type', 'user'])
            ->assertJsonPath('expires_at', null)
            ->assertJsonPath('user.needs_profile_completion', false);

        $this->assertNull($user->fresh()->login_code);
        $this->assertNotNull($user->fresh()->phone_verified_at);
    }

    public function test_a_brand_new_account_needs_profile_completion_after_logging_in(): void
    {
        $user = User::firstOrCreatePendingPhoneAccount('+593999999999');
        $code = $user->issueLoginCode();

        $response = $this->postJson('/api/v1/auth/phone/login', [
            'login' => $user->phone,
            'code' => $code,
            ...$this->deviceData(),
        ]);

        $response->assertOk()->assertJsonPath('user.needs_profile_completion', true);
    }

    public function test_an_incorrect_code_is_rejected(): void
    {
        $user = User::factory()->create(['phone' => '+593991234567']);
        $user->issueLoginCode();

        $response = $this->postJson('/api/v1/auth/phone/login', [
            'login' => $user->phone,
            'code' => '000000',
            ...$this->deviceData(),
        ]);

        $response->assertStatus(422);
    }

    public function test_an_expired_code_is_rejected(): void
    {
        $user = User::factory()->create(['phone' => '+593991234567']);
        $code = $user->issueLoginCode();
        $user->forceFill(['login_code_expires_at' => now()->subMinute()])->save();

        $response = $this->postJson('/api/v1/auth/phone/login', [
            'login' => $user->phone,
            'code' => $code,
            ...$this->deviceData(),
        ]);

        $response->assertStatus(422);
    }

    public function test_a_locked_account_cannot_log_in_even_with_a_previously_issued_code(): void
    {
        $user = User::factory()->create(['phone' => '+593991234567']);
        $code = $user->issueLoginCode();
        $user->forceFill(['locked_at' => now()])->save();

        $response = $this->postJson('/api/v1/auth/phone/login', [
            'login' => $user->phone,
            'code' => $code,
            ...$this->deviceData(),
        ]);

        $response->assertStatus(422);
    }
}
