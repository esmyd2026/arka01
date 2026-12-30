<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\BusinessApiKey;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryCooperative;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use App\Services\GoogleRoutesService;
use App\Services\Haversine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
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

    /**
     * El cotizador ahora pide la distancia de ruta real a
     * GoogleRoutesService (ver DeliveryQuoteCalculator::resolveDistanceKm())
     * — se fakea para que devuelva la distancia Haversine tal cual, así los
     * tramos de cooperativa de este test siguen cayendo donde se espera.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(GoogleRoutesService::class, function ($mock) {
            $mock->shouldReceive('route')->andReturnUsing(fn (float $oLat, float $oLng, float $dLat, float $dLng) => [
                'encoded_polyline' => '',
                'distance_km' => Haversine::distanceKm($oLat, $oLng, $dLat, $dLng),
                'duration_min' => null,
            ]);
        });
    }

    private function approvedBusinessWithKey(): array
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();
        ['plainTextKey' => $plainTextKey] = BusinessApiKey::generate($business->id, 'Integración');

        return [$business->fresh(), $plainTextKey];
    }

    private function addCourierToFleet(Business $business): CourierProfile
    {
        $courier = CourierProfile::factory()->create();
        $fleet = $business->primaryDeliveryFleet();

        $invitation = DeliveryFleetInvitation::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->user_id,
            'invited_by' => $business->user_id, 'initiated_by' => 'business', 'status' => 'pending',
        ]);
        DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $courier->user_id,
            'added_by' => $business->user_id, 'joined_at' => now(),
        ]);
        $invitation->update(['status' => 'accepted', 'responded_at' => now()]);

        return $courier;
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

    /**
     * Pedido explícito del usuario (v1.2): "y lo del código de entrega?" —
     * el negocio externo también necesita delivery_code, no solo
     * pickup_code, por si el destinatario lo pierde y le escribe pidiéndolo.
     */
    public function test_creating_and_showing_a_delivery_exposes_both_codes(): void
    {
        [$business, $plainTextKey] = $this->approvedBusinessWithKey();

        $createResponse = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), $this->deliveryPayload())
            ->assertCreated();

        $this->assertNotEmpty($createResponse->json('pickup_code'));
        $this->assertNotEmpty($createResponse->json('delivery_code'));

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $showResponse = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->getJson(route('api.external.deliveries.show', $delivery->public_id))
            ->assertOk();

        $this->assertSame($delivery->pickup_code, $showResponse->json('pickup_code'));
        $this->assertSame($delivery->delivery_code, $showResponse->json('delivery_code'));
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

    /**
     * Pedido explícito de un integrador externo (dpikeos): "libre esta
     * cotización y retornar los mensajes debidos... si está fuera de
     * alcance, si es una zona peligrosa" — la respuesta tiene que ser un
     * 422 con un mensaje claro bajo una clave previsible (`distance_km`),
     * para que la otra empresa pueda ramificar su propia lógica.
     */
    public function test_a_quote_beyond_the_configured_max_distance_is_rejected_with_a_clear_message(): void
    {
        [$business, $plainTextKey] = $this->approvedBusinessWithKey();
        \App\Services\Delivery\DeliveryPricingResolver::forBusiness($business)->update(['max_distance_km' => 1]);

        $response = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.quotes.store'), $this->deliveryPayload())
            ->assertStatus(422);

        $response->assertJsonValidationErrors('distance_km');
        $this->assertStringContainsString('fuera de alcance', $response->json('errors.distance_km.0'));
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

    /**
     * Pedido de un integrador externo: "saber quiénes son los que van a
     * manejar su pedido" — GET /fleet lista la flota propia (motorizados
     * aprobados y no pausados) y si hay una cooperativa de respaldo
     * configurada, sin exponer el roster de ESA cooperativa (no es del
     * negocio).
     */
    public function test_it_can_list_its_fleet_and_backup_cooperative(): void
    {
        [$business, $plainTextKey] = $this->approvedBusinessWithKey();
        $courier = $this->addCourierToFleet($business);

        $response = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->getJson(route('api.external.fleet.index'))
            ->assertOk();

        $response->assertJsonCount(1, 'fleet_couriers');
        $this->assertSame($courier->user_id, $response->json('fleet_couriers.0.courier_user_id'));
        $this->assertTrue($response->json('fleet_couriers.0.is_available'));
        $this->assertNull($response->json('cooperative'));

        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Cooperativa Norte']);
        $business->update(['delivery_cooperative_id' => $cooperative->id]);

        $response = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->getJson(route('api.external.fleet.index'))
            ->assertOk();

        $this->assertSame('Cooperativa Norte', $response->json('cooperative.name'));
    }

    /**
     * Pregunta explícita de un integrador externo: "¿tiene una limitante
     * para los negocios? ¿se le puede asignar a un motorizado varios
     * pedidos?" — confirmado que no hay límite, pero `is_available` solo
     * decía si estaba conectado, nunca si ya iba cargando otro pedido.
     */
    public function test_the_fleet_endpoint_exposes_how_many_active_deliveries_a_courier_already_has(): void
    {
        [$business, $plainTextKey] = $this->approvedBusinessWithKey();
        $courier = $this->addCourierToFleet($business);

        Delivery::factory()->for($business)->create(['courier_user_id' => $courier->user_id, 'status' => 'in_transit']);
        Delivery::factory()->for($business)->create(['courier_user_id' => $courier->user_id, 'status' => 'picked_up']);

        $response = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->getJson(route('api.external.fleet.index'))
            ->assertOk();

        $this->assertSame(2, $response->json('fleet_couriers.0.active_deliveries_count'));
    }

    /**
     * Pedido de un integrador externo: "poder decidir si es... un
     * motorizado en su flota" — reemplaza el despacho automático (que
     * siempre arranca ofreciéndole al primer candidato de la flota) por
     * una oferta directa al motorizado puntual que eligió.
     */
    public function test_it_can_assign_a_delivery_to_a_specific_fleet_courier(): void
    {
        Queue::fake();
        [$business, $plainTextKey] = $this->approvedBusinessWithKey();
        $courier = $this->addCourierToFleet($business);

        $response = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), [
                ...$this->deliveryPayload(),
                'assign_courier_user_id' => $courier->user_id,
            ])
            ->assertCreated();

        $delivery = Delivery::query()->where('public_id', $response->json('public_id'))->firstOrFail();
        $this->assertSame($courier->user_id, $delivery->courier_user_id);
        $this->assertSame('searching_courier', $delivery->status);
    }

    /**
     * Respuesta a la misma pregunta de arriba, del lado de la creación:
     * no hay ningún tope — se le puede asignar un pedido a un motorizado
     * aunque ya tenga otros en curso, igual que en el panel web.
     */
    public function test_assigning_to_an_already_busy_courier_is_not_blocked(): void
    {
        Queue::fake();
        [$business, $plainTextKey] = $this->approvedBusinessWithKey();
        $courier = $this->addCourierToFleet($business);
        Delivery::factory()->for($business)->create(['courier_user_id' => $courier->user_id, 'status' => 'in_transit']);

        $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), [
                ...$this->deliveryPayload(),
                'assign_courier_user_id' => $courier->user_id,
            ])
            ->assertCreated();

        $this->assertSame(2, Delivery::query()->where('courier_user_id', $courier->user_id)->count());
    }

    public function test_it_rejects_assigning_to_a_courier_outside_the_fleet(): void
    {
        [, $plainTextKey] = $this->approvedBusinessWithKey();
        $outsider = CourierProfile::factory()->create();

        $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), [
                ...$this->deliveryPayload(),
                'assign_courier_user_id' => $outsider->user_id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('assign_courier_user_id');

        $this->assertDatabaseCount('deliveries', 0);
    }

    public function test_it_can_route_a_delivery_directly_to_the_backup_cooperative(): void
    {
        Queue::fake();
        [$business, $plainTextKey] = $this->approvedBusinessWithKey();
        $cooperative = DeliveryCooperative::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Cooperativa Norte']);
        $business->update(['delivery_cooperative_id' => $cooperative->id]);

        $response = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), [
                ...$this->deliveryPayload(),
                'dispatch_pool' => 'cooperative',
            ])
            ->assertCreated();

        $delivery = Delivery::query()->where('public_id', $response->json('public_id'))->firstOrFail();
        $this->assertSame('cooperative', $delivery->dispatch_pool);
        $this->assertSame($cooperative->id, $delivery->delivery_cooperative_id);
    }

    /**
     * Pedido explícito del usuario: "las cooperativas [puedan] construir
     * su tabla de costos... y que no sea directamente el costo por cada
     * km" — tanto al crear como al cotizar, si se dirige a esa cooperativa,
     * el precio tiene que salir de SU tabla, no de la tarifa del negocio.
     */
    public function test_routing_to_a_cooperative_with_its_own_rate_tiers_uses_its_price(): void
    {
        Queue::fake();
        [$business, $plainTextKey] = $this->approvedBusinessWithKey();
        \App\Services\Delivery\DeliveryPricingResolver::forBusiness($business)->update(['rate_per_km' => 1.0, 'base_fee' => 0, 'minimum_fare' => 0, 'night_surcharge_percent' => 0]);

        $cooperative = DeliveryCooperative::query()->create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Cooperativa Norte',
            // Tramo ensanchado a 5.5 (antes 5) para seguir cubriendo los
            // ≈5.04 km que resultan ahora con el colchón fijo de 200 m
            // (DeliveryQuoteCalculator::resolveDistanceKm()).
            'rate_tiers' => [
                ['from_km' => 0, 'to_km' => 5.5, 'price' => 2.5],
                ['from_km' => 5.5, 'to_km' => null, 'price' => 6],
            ],
        ]);
        $business->update(['delivery_cooperative_id' => $cooperative->id]);

        // La distancia de deliveryPayload() es ≈4.84 km + colchón de 200 m
        // = 5.04 — con la tarifa plana del negocio costaría 5.04, pero la
        // tabla de la cooperativa dice 2.5 para ese tramo.
        $quoteResponse = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.quotes.store'), [...$this->deliveryPayload(), 'dispatch_pool' => 'cooperative'])
            ->assertCreated();
        $this->assertSame(2.5, (float) $quoteResponse->json('base_price'));

        $deliveryResponse = $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), [...$this->deliveryPayload(), 'dispatch_pool' => 'cooperative'])
            ->assertCreated();

        $delivery = Delivery::query()->where('public_id', $deliveryResponse->json('public_id'))->firstOrFail();
        $this->assertSame(2.5, (float) $delivery->price);
    }

    public function test_it_rejects_routing_to_a_cooperative_when_none_is_configured(): void
    {
        [, $plainTextKey] = $this->approvedBusinessWithKey();

        $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), [
                ...$this->deliveryPayload(),
                'dispatch_pool' => 'cooperative',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('dispatch_pool');

        $this->assertDatabaseCount('deliveries', 0);
    }

    public function test_it_rejects_sending_both_a_courier_and_a_pool_at_once(): void
    {
        [$business, $plainTextKey] = $this->approvedBusinessWithKey();
        $courier = $this->addCourierToFleet($business);

        $this->withHeaders(['X-Api-Key' => $plainTextKey])
            ->postJson(route('api.external.deliveries.store'), [
                ...$this->deliveryPayload(),
                'assign_courier_user_id' => $courier->user_id,
                'dispatch_pool' => 'cooperative',
            ])
            ->assertStatus(422);
    }
}
