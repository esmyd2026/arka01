<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\Delivery;
use App\Models\User;
use App\Services\Delivery\DeliveryPricingResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Cotizador de una entrega (vertical Delivery, Fase 7) — el endpoint HTTP
 * de preview (DeliveryQuoteController), y que DeliveryController::store()
 * ya deja el precio real cargado en la entrega (cierra el hueco que dejaba
 * la Fase 5, que lo dejaba en null).
 */
class DeliveryQuoteTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    public function test_a_business_can_preview_a_quote_without_creating_a_delivery(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0, 'minimum_fare' => 0, 'night_surcharge_percent' => 0]);

        $response = $this->actingAs($business->user)->postJson(route('business.deliveries.quote'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
        ])->assertOk();

        $this->assertDatabaseCount('deliveries', 0);
        $this->assertDatabaseCount('delivery_quotes', 1);
        // Contrato documentado (docs/openapi/delivery-api.yaml, schema
        // Quote) — antes esto devolvía el modelo Eloquent crudo
        // (business_id, id, expires_at...), nunca estos 11 campos limpios;
        // un integrador externo ya construyó su UI contra este esquema
        // exacto (ver Arka01_Delivery_Integracion_Piqueos.md).
        $response->assertJsonStructure([
            'distance_km', 'rate_per_km', 'base_price', 'night_surcharge', 'night_surcharge_percent',
            'is_night', 'risk_surcharge', 'risk_surcharge_percent', 'risk_zone_name', 'total_price', 'surcharges',
        ]);
        $this->assertArrayNotHasKey('expires_at', $response->json());
        $this->assertArrayNotHasKey('business_id', $response->json());
        $this->assertArrayNotHasKey('id', $response->json());
    }

    public function test_a_pending_business_cannot_request_a_quote(): void
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Sin aprobar']);

        $this->actingAs($business->user)->post(route('business.deliveries.quote'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
        ])->assertRedirect(route('business.profile.edit'));

        $this->assertDatabaseCount('delivery_quotes', 0);
    }

    public function test_creating_a_delivery_fills_in_the_real_price(): void
    {
        $business = $this->approvedBusiness();
        DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0.5, 'minimum_fare' => 0, 'night_surcharge_percent' => 0]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertNotNull($delivery->price);
        $this->assertSame(1.0, (float) $delivery->rate_per_km_snapshot);
        $this->assertGreaterThan(0, (float) $delivery->price);
    }
}
