<?php

namespace Tests\Feature\Jobs;

use App\Jobs\ResolveDeliverySector;
use App\Models\Delivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Respaldo gratis vía OpenStreetMap Nominatim para el sector/barrio que
 * Google Places no haya podido resolver (pedido explícito del usuario: que
 * la dirección sea más descriptiva para el motorizado) — ver
 * App\Services\Delivery\DeliveryLifecycle::create(), mismo criterio de test
 * que ResolveRegistrationNeighborhoodTest.
 */
class ResolveDeliverySectorTest extends TestCase
{
    use RefreshDatabase;

    private function delivery(): Delivery
    {
        return Delivery::factory()->create();
    }

    public function test_it_saves_the_sector_resolved_by_nominatim(): void
    {
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([
                'address' => ['suburb' => 'Mapasingue', 'city' => 'Guayaquil'],
            ], 200),
        ]);

        $delivery = $this->delivery();

        (new ResolveDeliverySector($delivery->id, 'origin_sector', -2.14, -79.92))->handle();

        $this->assertSame('Mapasingue', $delivery->fresh()->origin_sector);
    }

    public function test_it_never_overwrites_a_sector_that_already_got_filled(): void
    {
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([
                'address' => ['suburb' => 'Mapasingue'],
            ], 200),
        ]);

        $delivery = $this->delivery();
        $delivery->update(['origin_sector' => 'Alborada']);

        (new ResolveDeliverySector($delivery->id, 'origin_sector', -2.14, -79.92))->handle();

        $this->assertSame('Alborada', $delivery->fresh()->origin_sector);
    }

    public function test_it_logs_a_system_event_and_does_not_throw_when_nominatim_fails(): void
    {
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([], 503),
        ]);

        $delivery = $this->delivery();

        (new ResolveDeliverySector($delivery->id, 'destination_sector', -2.14, -79.92))->handle();

        $this->assertNull($delivery->fresh()->destination_sector);
        $this->assertDatabaseHas('system_events', [
            'event_type' => 'reverse_geocode_failed',
            'module' => 'delivery',
        ]);
    }
}
