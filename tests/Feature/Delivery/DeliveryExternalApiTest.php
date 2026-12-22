<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\BusinessApiKey;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * API externa de Delivery (negocios B2B) — autenticación por API-key
 * (header X-Api-Key), nunca Sanctum. Mismas reglas de negocio que el
 * panel web (DeliveryController/DeliveryQuoteController), solo que acá
 * responde JSON y resuelve el negocio por key en vez de por sesión.
 */
class DeliveryExternalApiTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusinessWithKey(): array
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();
        ['plainTextKey' => $plainTextKey] = BusinessApiKey::generate($business->id, 'Integración');

        return [$business->fresh(), $plainTextKey];
    }

    private function deliveryPayload(): array
    {
        return [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ];
    }

    public function test_a_request_without_a_key_is_rejected(): void
    {
        $this->postJson(route('api.external.deliveries.store'), $this->deliveryPayload())
            ->assertUnauthorized();
    }

    public function test_a_request_with_an_invalid_key_is_rejected(): void
    {
        $this->withHeaders(['X-Api-Key' => 'ak_live_no-existe'])
            ->postJson(route('api.external.deliveries.store'), $this->deliveryPayload())
            ->assertUnauthorized();
    }

    public function test_a_request_with_a_revoked_key_is_rejected(): void
    {
        [$business, $plainTextKey] = $this->approvedBusinessWithKey();
        BusinessApiKey::query()->where('business_id', $business->id)->firstOrFail()->forceFill(['revoked_at' => now()])->save();

        $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), $this->deliveryPayload())
            ->assertUnauthorized();
    }

    public function test_a_valid_key_can_create_a_delivery(): void
    {
        [, $plainTextKey] = $this->approvedBusinessWithKey();

        $response = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), $this->deliveryPayload())
            ->assertCreated();

        $this->assertDatabaseHas('deliveries', ['public_id' => $response->json('public_id'), 'status' => 'searching_courier']);
    }

    public function test_it_can_list_only_its_own_deliveries(): void
    {
        [$business, $plainTextKey] = $this->approvedBusinessWithKey();
        [$otherBusiness, $otherKey] = $this->approvedBusinessWithKey();

        $this->withHeaders(['X-Api-Key' => $plainTextKey])->postJson(route('api.external.deliveries.store'), $this->deliveryPayload());
        $this->withHeaders(['X-Api-Key' => $otherKey])->postJson(route('api.external.deliveries.store'), $this->deliveryPayload());

        $response = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->getJson(route('api.external.deliveries.index'))
            ->assertOk();

        $this->assertCount(1, $response->json('data'));
    }

    public function test_it_cannot_view_another_businesss_delivery(): void
    {
        [$business, $plainTextKey] = $this->approvedBusinessWithKey();
        [, $otherKey] = $this->approvedBusinessWithKey();

        $this->withHeaders(['X-Api-Key' => $plainTextKey])->postJson(route('api.external.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->withHeaders(['X-Api-Key' => $otherKey])
            ->getJson(route('api.external.deliveries.show', $delivery->public_id))
            ->assertNotFound();
    }

    public function test_it_can_cancel_its_own_delivery(): void
    {
        [, $plainTextKey] = $this->approvedBusinessWithKey();
        $this->withHeaders(['X-Api-Key' => $plainTextKey])->postJson(route('api.external.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->firstOrFail();

        $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.cancel', $delivery->public_id), ['reason' => 'Cliente se arrepintió'])
            ->assertOk();

        $this->assertSame('cancelled', $delivery->fresh()->status);
    }

    public function test_it_can_request_a_quote_without_creating_a_delivery(): void
    {
        [, $plainTextKey] = $this->approvedBusinessWithKey();

        $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.quotes.store'), $this->deliveryPayload())
            ->assertCreated()
            ->assertJsonStructure(['distance_km', 'base_price', 'total_price']);

        $this->assertDatabaseCount('deliveries', 0);
    }

    public function test_a_valid_key_can_create_a_delivery_with_order_details_and_gets_a_tracking_url(): void
    {
        [, $plainTextKey] = $this->approvedBusinessWithKey();

        $response = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), [
                ...$this->deliveryPayload(),
                'external_order_number' => 'PIQ-10293',
                'order_total' => 18.50,
                'order_items' => [
                    ['name' => 'Hamburguesa doble', 'quantity' => 2, 'notes' => 'Sin cebolla'],
                    ['name' => 'Coca-Cola 500ml', 'quantity' => 1],
                ],
                'notes' => 'Tocar el timbre dos veces',
            ])
            ->assertCreated();

        $response->assertJsonPath('external_order_number', 'PIQ-10293');
        $response->assertJsonPath('order_total', '18.50');
        $response->assertJsonCount(2, 'order_items');
        $this->assertNotEmpty($response->json('tracking_url'));

        $delivery = Delivery::query()->where('public_id', $response->json('public_id'))->firstOrFail();
        $this->assertSame('PIQ-10293', $delivery->external_order_number);
        $this->assertSame('Tocar el timbre dos veces', $delivery->notes);
        $this->assertCount(2, $delivery->order_items);
    }

    /**
     * Pedido de un integrador externo (dpikeos, bot de pedidos por
     * WhatsApp): cuando el pedido es "para otra persona", recipient_phone
     * debe seguir siendo de quien recibe (con quien el motorizado
     * coordina), y secondary_contact_phone queda de respaldo (típicamente
     * quien hizo y pagó el pedido) para cuando el destinatario no contesta.
     */
    public function test_a_valid_key_can_create_a_delivery_with_a_secondary_contact(): void
    {
        [, $plainTextKey] = $this->approvedBusinessWithKey();

        $response = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), [
                ...$this->deliveryPayload(),
                'recipient_phone' => '0991111111',
                'secondary_contact_name' => 'María (hizo el pedido)',
                'secondary_contact_phone' => '0992222222',
            ])
            ->assertCreated();

        $response->assertJsonPath('secondary_contact_name', 'María (hizo el pedido)');
        $response->assertJsonPath('secondary_contact_phone', '0992222222');

        $delivery = Delivery::query()->where('public_id', $response->json('public_id'))->firstOrFail();
        $this->assertSame('0991111111', $delivery->recipient_phone);
        $this->assertSame('María (hizo el pedido)', $delivery->secondary_contact_name);
        $this->assertSame('0992222222', $delivery->secondary_contact_phone);
    }

    public function test_showing_a_delivery_includes_a_tracking_url(): void
    {
        [, $plainTextKey] = $this->approvedBusinessWithKey();
        $this->withHeaders(['X-Api-Key' => $plainTextKey])->postJson(route('api.external.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->firstOrFail();

        $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->getJson(route('api.external.deliveries.show', $delivery->public_id))
            ->assertOk()
            ->assertJsonStructure(['tracking_url']);
    }

    public function test_a_pending_business_cannot_create_a_delivery_via_api(): void
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Sin aprobar']);
        ['plainTextKey' => $plainTextKey] = BusinessApiKey::generate($business->id, 'Integración');

        $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), $this->deliveryPayload())
            ->assertForbidden();
    }
}
