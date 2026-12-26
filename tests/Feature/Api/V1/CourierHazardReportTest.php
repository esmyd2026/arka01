<?php

namespace Tests\Feature\Api\V1;

use App\Models\CourierHazardReport;
use App\Models\CourierProfile;
use App\Models\User;
use App\Services\Delivery\CourierHazardReportRegistrar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Zonas de riesgo colaborativas (vertical Delivery) — pedido explícito del
 * usuario: "así como hace Waze con los radares o choques", un motorizado
 * reporta un punto con categoría/severidad y, si otro reporta cerca, cuenta
 * como confirmación en vez de duplicarse (ver
 * App\Services\Delivery\CourierHazardReportRegistrar). Mismo estilo que
 * MobileCourierLocationTest: Bearer token por motorizado, nunca actingAs()
 * mezclado con Bearer en el mismo método (ver feedback_sanctum_guard_test_caching).
 */
class CourierHazardReportTest extends TestCase
{
    use RefreshDatabase;

    private const BASE_LAT = -0.1900;

    private const BASE_LNG = -78.4700;

    private function tokenFor(User $user): string
    {
        return $user->createToken('test')->plainTextToken;
    }

    public function test_a_courier_can_report_a_hazard(): void
    {
        $courier = CourierProfile::factory()->create();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->postJson('/api/v1/courier/hazard-reports', [
                'lat' => self::BASE_LAT,
                'lng' => self::BASE_LNG,
                'category' => 'robbery',
                'severity' => 'high',
            ]);

        $response->assertCreated()
            ->assertJsonPath('report.category', 'robbery')
            ->assertJsonPath('report.severity', 'high')
            ->assertJsonPath('report.confirmations_count', 1)
            ->assertJsonPath('report.my_vote', 'confirm');

        $this->assertDatabaseHas('courier_hazard_reports', [
            'reporter_user_id' => $courier->user_id,
            'category' => 'robbery',
            'confirmations_count' => 1,
        ]);
    }

    /**
     * El "arrange" del primer reporte se hace con el servicio directo, no
     * con un segundo Bearer token por HTTP: dos usuarios distintos
     * autenticados por Bearer en el mismo método de test rompen el guard de
     * Sanctum (ver feedback_sanctum_guard_test_caching) — la única llamada
     * HTTP de este test es la que realmente se está probando.
     */
    public function test_reporting_near_an_existing_one_confirms_instead_of_duplicating(): void
    {
        $first = CourierProfile::factory()->create();
        $second = CourierProfile::factory()->create();

        app(CourierHazardReportRegistrar::class)->report($first->user, self::BASE_LAT, self::BASE_LNG, 'danger_zone', 'medium');

        // ~150m del primero, misma categoría: cuenta como confirmación.
        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($second->user))
            ->postJson('/api/v1/courier/hazard-reports', [
                'lat' => self::BASE_LAT + 0.0013, 'lng' => self::BASE_LNG, 'category' => 'danger_zone', 'severity' => 'medium',
            ]);

        $response->assertCreated()->assertJsonPath('report.confirmations_count', 2);
        $this->assertSame(1, CourierHazardReport::query()->count());
    }

    public function test_reporting_near_an_existing_one_with_a_different_category_creates_a_new_report(): void
    {
        $first = CourierProfile::factory()->create();
        $second = CourierProfile::factory()->create();

        app(CourierHazardReportRegistrar::class)->report($first->user, self::BASE_LAT, self::BASE_LNG, 'robbery', 'high');

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($second->user))
            ->postJson('/api/v1/courier/hazard-reports', [
                'lat' => self::BASE_LAT + 0.0013, 'lng' => self::BASE_LNG, 'category' => 'accident', 'severity' => 'low',
            ])->assertCreated();

        $this->assertSame(2, CourierHazardReport::query()->count());
    }

    public function test_reporting_far_away_creates_a_separate_report(): void
    {
        $first = CourierProfile::factory()->create();
        $second = CourierProfile::factory()->create();

        app(CourierHazardReportRegistrar::class)->report($first->user, self::BASE_LAT, self::BASE_LNG, 'accident', 'low');

        // ~2.2km, misma categoría pero lejos del primero.
        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($second->user))
            ->postJson('/api/v1/courier/hazard-reports', [
                'lat' => self::BASE_LAT + 0.02, 'lng' => self::BASE_LNG, 'category' => 'accident', 'severity' => 'low',
            ])->assertCreated();

        $this->assertSame(2, CourierHazardReport::query()->count());
    }

    public function test_confirming_twice_from_the_same_courier_only_counts_once(): void
    {
        $reporter = CourierProfile::factory()->create();
        $confirmer = CourierProfile::factory()->create();

        $report = CourierHazardReport::query()->create([
            'reporter_user_id' => $reporter->user_id,
            'category' => 'robbery', 'severity' => 'high',
            'lat' => self::BASE_LAT, 'lng' => self::BASE_LNG,
            'confirmations_count' => 1, 'dismiss_count' => 0,
            'expires_at' => now()->addHours(12), 'is_active' => true,
        ]);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($confirmer->user))
            ->postJson("/api/v1/courier/hazard-reports/{$report->id}/confirm")
            ->assertOk()->assertJsonPath('report.confirmations_count', 2);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($confirmer->user))
            ->postJson("/api/v1/courier/hazard-reports/{$report->id}/confirm")
            ->assertOk()->assertJsonPath('report.confirmations_count', 2);
    }

    /**
     * Los primeros dos "ya no está" se arman con el servicio directo (no
     * por HTTP): tres Bearer tokens de usuarios distintos en el mismo
     * método rompen el guard de Sanctum (ver
     * feedback_sanctum_guard_test_caching). La única llamada HTTP real es
     * la del tercer motorizado, la que cruza el umbral — así se prueba el
     * endpoint de verdad sin pisarle la autenticación a los anteriores.
     */
    public function test_enough_dismissals_deactivate_the_report(): void
    {
        $reporter = CourierProfile::factory()->create();
        [$dismisserA, $dismisserB, $dismisserC] = CourierProfile::factory()->count(3)->create();

        $report = CourierHazardReport::query()->create([
            'reporter_user_id' => $reporter->user_id,
            'category' => 'road_closed', 'severity' => 'low',
            'lat' => self::BASE_LAT, 'lng' => self::BASE_LNG,
            'confirmations_count' => 1, 'dismiss_count' => 0,
            'expires_at' => now()->addHours(4), 'is_active' => true,
        ]);

        $registrar = app(CourierHazardReportRegistrar::class);

        // Con 1 confirmación inicial del reportero, hacen falta 3 "ya no
        // está" para llegar a la diferencia de 2 (umbral) y desactivarlo.
        $registrar->dismiss($report, $dismisserA->user);
        $this->assertTrue($report->fresh()->is_active);

        $registrar->dismiss($report, $dismisserB->user);
        $this->assertTrue($report->fresh()->is_active);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($dismisserC->user))
            ->postJson("/api/v1/courier/hazard-reports/{$report->id}/dismiss");

        $response->assertOk()->assertJsonPath('report.my_vote', 'dismiss');
        $this->assertFalse($report->fresh()->is_active);
    }

    public function test_the_location_endpoint_includes_nearby_hazard_reports(): void
    {
        $courier = CourierProfile::factory()->create(['is_available' => false, 'verification_status' => 'approved']);

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->postJson('/api/v1/courier/hazard-reports', [
                'lat' => self::BASE_LAT, 'lng' => self::BASE_LNG, 'category' => 'police_control', 'severity' => 'medium',
            ])->assertCreated();

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->putJson('/api/v1/courier/location', ['lat' => self::BASE_LAT, 'lng' => self::BASE_LNG, 'is_available' => true]);

        $response->assertOk()
            ->assertJsonCount(1, 'hazard_reports')
            ->assertJsonPath('hazard_reports.0.category', 'police_control');
    }

    public function test_a_hazard_report_too_far_away_is_not_included(): void
    {
        $courier = CourierProfile::factory()->create(['is_available' => false, 'verification_status' => 'approved']);

        // ~16km de distancia, fuera del radio de "cerca" (8km por defecto).
        CourierHazardReport::query()->create([
            'reporter_user_id' => $courier->user_id,
            'category' => 'other', 'severity' => 'low',
            'lat' => self::BASE_LAT + 0.15, 'lng' => self::BASE_LNG,
            'confirmations_count' => 1, 'dismiss_count' => 0,
            'expires_at' => now()->addHours(4), 'is_active' => true,
        ]);

        $response = $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->putJson('/api/v1/courier/location', ['lat' => self::BASE_LAT, 'lng' => self::BASE_LNG, 'is_available' => true]);

        $response->assertOk()->assertJsonCount(0, 'hazard_reports');
    }

    public function test_validation_rejects_an_unknown_category_or_severity(): void
    {
        $courier = CourierProfile::factory()->create();

        $this->withHeader('Authorization', 'Bearer '.$this->tokenFor($courier->user))
            ->postJson('/api/v1/courier/hazard-reports', [
                'lat' => self::BASE_LAT, 'lng' => self::BASE_LNG, 'category' => 'invented', 'severity' => 'high',
            ])->assertInvalid(['category']);
    }

    public function test_it_requires_a_token(): void
    {
        $this->postJson('/api/v1/courier/hazard-reports', [])->assertUnauthorized();
        $this->postJson('/api/v1/courier/hazard-reports/1/confirm')->assertUnauthorized();
        $this->postJson('/api/v1/courier/hazard-reports/1/dismiss')->assertUnauthorized();
    }
}
