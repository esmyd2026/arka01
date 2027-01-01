<?php

namespace Tests\Feature\Delivery;

use App\Jobs\ExpireDeliveryOffer;
use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use App\Services\Delivery\DeliveryDispatchAdvancer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Motor de despacho automático de una entrega (vertical Delivery, Fase 6) —
 * calco recortado de tests\Feature\Ride\SequentialDispatchTest: se le
 * ofrece la entrega a un candidato por vez, el más cercano primero, con 30
 * segundos para responder antes de pasar al siguiente.
 *
 * `Queue::fake()` es obligatorio en casi todos estos tests — sin eso,
 * App\Jobs\ExpireDeliveryOffer corre de una bajo QUEUE_CONNECTION=sync
 * (ver phpunit.xml) y la cascada completa (ofrece → vence → ofrece al
 * siguiente → vence...) se ejecuta entera dentro del mismo request, antes
 * de que el test pueda observar el paso intermedio.
 */
class DeliveryDispatchTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    private function courierInFleetAt(Business $business, float $lat, float $lng, array $overrides = []): CourierProfile
    {
        $courier = CourierProfile::factory()->create([
            'current_lat' => $lat,
            'current_lng' => $lng,
            ...$overrides,
        ]);
        $fleet = $business->primaryDeliveryFleet();

        $invitation = DeliveryFleetInvitation::query()->create([
            'delivery_fleet_id' => $fleet->id,
            'courier_user_id' => $courier->user_id,
            'invited_by' => $business->user_id,
            'initiated_by' => 'business',
            'status' => 'pending',
        ]);
        DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $fleet->id,
            'courier_user_id' => $courier->user_id,
            'added_by' => $business->user_id,
            'joined_at' => now(),
        ]);
        $invitation->update(['status' => 'accepted', 'responded_at' => now()]);

        return $courier;
    }

    private function deliveryPayload(): array
    {
        return [
            'origin_lat' => -0.1807,
            'origin_lng' => -78.4678,
            'origin_address' => 'Av. Amazonas',
            'destination_lat' => -0.2100,
            'destination_lng' => -78.5000,
            'destination_address' => 'Calle Falsa 123',
            'recipient_name' => 'Juan Pérez',
            'recipient_phone' => '0991234567',
        ];
    }

    public function test_creating_a_delivery_offers_it_to_the_closest_eligible_courier_first(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $near = $this->courierInFleetAt($business, -0.1810, -78.4680);
        $far = $this->courierInFleetAt($business, -0.3500, -78.5500);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame($near->user_id, $delivery->courier_user_id);
        $this->assertSame([$far->user_id], $delivery->offer_candidate_ids);
        $this->assertNotNull($delivery->current_offer_expires_at);
        $this->assertSame('searching_courier', $delivery->status);

        Queue::assertPushed(ExpireDeliveryOffer::class, fn (ExpireDeliveryOffer $job) => $job->deliveryId === $delivery->id
            && $job->expectedCurrentCourierId === $near->user_id);
    }

    public function test_rejecting_an_offer_advances_to_the_next_candidate(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $near = $this->courierInFleetAt($business, -0.1810, -78.4680);
        $far = $this->courierInFleetAt($business, -0.3500, -78.5500);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->actingAs($near->user)
            ->post(route('courier.deliveries.reject-offer', $delivery))
            ->assertRedirect(route('courier.deliveries.index'));

        $delivery->refresh();
        $this->assertSame($far->user_id, $delivery->courier_user_id);
        $this->assertNull($delivery->offer_candidate_ids);
        $this->assertDatabaseHas('delivery_events', ['delivery_id' => $delivery->id, 'event' => 'offer_advanced']);
    }

    public function test_rejecting_the_last_candidate_leaves_the_delivery_open(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $onlyCourier = $this->courierInFleetAt($business, -0.1810, -78.4680);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame($onlyCourier->user_id, $delivery->courier_user_id);

        $this->actingAs($onlyCourier->user)->post(route('courier.deliveries.reject-offer', $delivery))->assertRedirect();

        $delivery->refresh();
        $this->assertNull($delivery->courier_user_id);
        $this->assertSame('searching_courier', $delivery->status);
        $this->assertDatabaseHas('delivery_events', ['delivery_id' => $delivery->id, 'event' => 'offer_exhausted']);
    }

    public function test_a_simulated_timeout_advances_the_offer_like_a_rejection(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $near = $this->courierInFleetAt($business, -0.1810, -78.4680);
        $far = $this->courierInFleetAt($business, -0.3500, -78.5500);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        DeliveryDispatchAdvancer::advanceOrExpire($delivery->id, $near->user_id, 'timeout');

        $delivery->refresh();
        $this->assertSame($far->user_id, $delivery->courier_user_id);
    }

    public function test_a_stale_expiry_check_does_nothing_if_the_offer_already_moved_on(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $near = $this->courierInFleetAt($business, -0.1810, -78.4680);
        $this->courierInFleetAt($business, -0.3500, -78.5500);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        // El motorizado ya aceptó la oferta antes de que corriera el job de
        // vencimiento retrasado — mismo chequeo de carrera que ya tiene
        // RideDispatchAdvancer (expectedCurrentDriverId).
        $this->actingAs($near->user)->post(route('courier.deliveries.claim', $delivery));

        DeliveryDispatchAdvancer::advanceOrExpire($delivery->id, $near->user_id, 'timeout');

        $delivery->refresh();
        $this->assertSame('courier_assigned', $delivery->status);
        $this->assertSame($near->user_id, $delivery->courier_user_id);
    }

    /**
     * Bug real reportado por el usuario ("el negocio le siguió enviando
     * [la oferta] pero al motorizado no le siguió saliendo"): reenviar la
     * MISMA entrega al MISMO motorizado (ej. tras perder la primera
     * ventana de 30s) encola un ExpireDeliveryOffer nuevo sin invalidar el
     * del intento anterior — los dos apuntan al mismo motorizado, así que
     * el chequeo de "¿sigue siendo el mismo?" no bastaba para distinguirlos.
     */
    public function test_a_stale_expiry_job_does_not_cancel_a_freshly_resent_offer_to_the_same_courier(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $near = $this->courierInFleetAt($business, -0.1810, -78.4680);
        $this->courierInFleetAt($business, -0.3500, -78.5500);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $staleExpiresAt = $delivery->fresh()->current_offer_expires_at;

        // El negocio reenvía la oferta a mano al mismo motorizado — pisa el
        // vencimiento con uno nuevo, 5s más tarde.
        $this->travel(5)->seconds();
        DeliveryDispatchAdvancer::offerToSpecificCourier($delivery, $near->user_id);
        $freshExpiresAt = $delivery->fresh()->current_offer_expires_at;
        $this->assertFalse($staleExpiresAt->equalTo($freshExpiresAt));

        // El job del PRIMER intento corre con el vencimiento viejo — no debe
        // tocar la oferta fresca que ya está vigente.
        DeliveryDispatchAdvancer::advanceOrExpire($delivery->id, $near->user_id, 'timeout', $staleExpiresAt);

        $delivery->refresh();
        $this->assertSame('searching_courier', $delivery->status);
        $this->assertSame($near->user_id, $delivery->courier_user_id);
        $this->assertTrue($delivery->current_offer_expires_at->equalTo($freshExpiresAt));

        // El job del SEGUNDO intento (el de verdad vigente) sí debe
        // expirarla — una oferta puntual no tiene a quién más ofrecérsela.
        DeliveryDispatchAdvancer::advanceOrExpire($delivery->id, $near->user_id, 'timeout', $freshExpiresAt);

        $delivery->refresh();
        $this->assertNull($delivery->courier_user_id);
        $this->assertNotNull($delivery->pool_exhausted_at);
    }

    public function test_with_no_eligible_couriers_the_delivery_stays_open_for_manual_claim(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertNull($delivery->courier_user_id);
        $this->assertSame('searching_courier', $delivery->status);
        // Pedido explícito del usuario ("que no deje de buscar... que diga
        // no conseguimos"): queda marcado para que la pantalla del negocio
        // ofrezca ampliar la búsqueda, en vez de quedar en silencio.
        $this->assertNotNull($delivery->fresh()->pool_exhausted_at);
        Queue::assertNotPushed(ExpireDeliveryOffer::class);
    }

    public function test_rejecting_the_last_candidate_marks_the_pool_as_exhausted(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $onlyCourier = $this->courierInFleetAt($business, -0.1810, -78.4680);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->actingAs($onlyCourier->user)->post(route('courier.deliveries.reject-offer', $delivery))->assertRedirect();

        $this->assertNotNull($delivery->fresh()->pool_exhausted_at);
    }

    public function test_business_can_assign_a_specific_courier_right_away_without_waiting_for_the_pool_to_exhaust(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $near = $this->courierInFleetAt($business, -0.1810, -78.4680);
        // Motorizado elegido a mano, aprobado y disponible, pero fuera de
        // la flota del negocio — la asignación manual no exige pertenecer
        // a la flota, a diferencia de la cola automática.
        $chosen = CourierProfile::factory()->create(['current_lat' => -5.0, 'current_lng' => -80.0]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame($near->user_id, $delivery->courier_user_id);
        $this->assertNull($delivery->pool_exhausted_at);

        $this->actingAs($business->user)
            ->post(route('business.deliveries.assign-courier', $delivery), ['courier_user_id' => $chosen->user_id])
            ->assertRedirect();

        $delivery->refresh();
        $this->assertSame($chosen->user_id, $delivery->courier_user_id);
        $this->assertSame('searching_courier', $delivery->status);
        $this->assertNull($delivery->offer_candidate_ids);
    }

    public function test_assigning_an_unavailable_courier_is_rejected(): void
    {
        $business = $this->approvedBusiness();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $offline = CourierProfile::factory()->create(['is_available' => false]);

        $this->actingAs($business->user)
            ->post(route('business.deliveries.assign-courier', $delivery), ['courier_user_id' => $offline->user_id])
            ->assertSessionHasErrors('courier_user_id');
    }

    public function test_business_can_expand_search_to_public_pool_after_fleet_is_exhausted(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertNull($delivery->courier_user_id);
        $this->assertNotNull($delivery->pool_exhausted_at);

        // Motorizado aprobado, mismo país, SIN pertenecer a la flota del
        // negocio — solo "Buscar en motorizados públicos" debería ofrecerle.
        $publicCourier = CourierProfile::factory()->create(['current_lat' => -0.1810, 'current_lng' => -78.4680]);

        $this->actingAs($business->user)
            ->post(route('business.deliveries.expand-search', $delivery), ['pool' => 'public'])
            ->assertRedirect();

        $delivery->refresh();
        $this->assertSame($publicCourier->user_id, $delivery->courier_user_id);
        $this->assertSame('public', $delivery->dispatch_pool);
        $this->assertNull($delivery->pool_exhausted_at);
    }

    public function test_business_can_expand_search_to_cooperative_pool_after_fleet_is_exhausted(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $cooperative = \App\Models\DeliveryCooperative::query()->create([
            'user_id' => User::factory()->create()->id,
            'name' => 'Cooperativa Centro',
        ]);
        $cooperative->forceFill(['status' => 'approved'])->save();
        $cooperativeCourier = CourierProfile::factory()->create(['current_lat' => -0.1810, 'current_lng' => -78.4680]);
        \App\Models\DeliveryCooperativeMembership::query()->create([
            'delivery_cooperative_id' => $cooperative->id,
            'courier_user_id' => $cooperativeCourier->user_id,
            'status' => 'accepted',
            'invited_by_user_id' => $cooperative->user_id,
            'responded_at' => now(),
        ]);
        // El negocio tiene que haber elegido esta cooperativa como
        // proveedor de respaldo (vertical Delivery, Fase 5) — ampliar la
        // búsqueda ya no barre cualquier cooperativa aprobada de la
        // plataforma, ver DeliveryDispatchCandidates::forCooperativePool().
        $business->update(['delivery_cooperative_id' => $cooperative->id]);

        $this->actingAs($business->user)
            ->post(route('business.deliveries.expand-search', $delivery), ['pool' => 'cooperative'])
            ->assertRedirect();

        $delivery->refresh();
        $this->assertSame($cooperativeCourier->user_id, $delivery->courier_user_id);
        $this->assertSame('cooperative', $delivery->dispatch_pool);
    }

    public function test_a_courier_out_of_range_is_not_offered_automatically(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $farCourier = $this->courierInFleetAt($business, -40.0, -70.0, ['max_request_distance_km' => 5]);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertNull($delivery->courier_user_id);

        // Fuera de rango para el motor automático, pero sigue pudiendo
        // reclamarla a mano (la Fase 5 sigue siendo el respaldo).
        $this->actingAs($farCourier->user)->post(route('courier.deliveries.claim', $delivery))->assertRedirect();
    }

    public function test_a_courier_from_a_different_country_is_never_offered(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $business->user->update(['phone' => '+593991234567']);

        $foreignCourier = CourierProfile::factory()->create(['current_lat' => -0.1810, 'current_lng' => -78.4680]);
        $foreignCourier->user->update(['phone' => '+56991234567']);
        $fleet = $business->primaryDeliveryFleet();
        DeliveryFleetInvitation::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $foreignCourier->user_id,
            'invited_by' => $business->user_id, 'initiated_by' => 'business', 'status' => 'accepted', 'responded_at' => now(),
        ]);
        DeliveryFleetMember::query()->create([
            'delivery_fleet_id' => $fleet->id, 'courier_user_id' => $foreignCourier->user_id,
            'added_by' => $business->user_id, 'joined_at' => now(),
        ]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertNull($delivery->courier_user_id);
    }

    /**
     * Pedido explícito del usuario: "los motorizados creen sus propias
     * zonas de riesgo" — confirmado que es un filtro PERSONAL: no bloquea
     * la entrega para nadie más, solo hace que el despacho automático se
     * lo salte a ÉL si el destino cae en su propia zona, aunque sea el
     * candidato más cercano.
     */
    public function test_a_courier_is_never_offered_a_delivery_inside_their_own_personal_risk_zone(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        // El más cercano al origen, pero marcó esta zona (cubre el
        // destino de deliveryPayload(), -0.21,-78.50) como propia.
        $closest = $this->courierInFleetAt($business, -0.1808, -78.4679);
        $closest->user->courierRiskZones()->create([
            'name' => 'No voy ahí',
            'polygon' => [
                ['lat' => -0.22, 'lng' => -78.51], ['lat' => -0.22, 'lng' => -78.49],
                ['lat' => -0.20, 'lng' => -78.49], ['lat' => -0.20, 'lng' => -78.51],
            ],
        ]);
        $other = $this->courierInFleetAt($business, -0.19, -78.49);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame($other->user_id, $delivery->courier_user_id);
    }

    public function test_a_courier_with_an_inactive_risk_zone_is_still_offered_normally(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $closest = $this->courierInFleetAt($business, -0.1808, -78.4679);
        $closest->user->courierRiskZones()->create([
            'name' => 'No voy ahí',
            'is_active' => false,
            'polygon' => [
                ['lat' => -0.22, 'lng' => -78.51], ['lat' => -0.22, 'lng' => -78.49],
                ['lat' => -0.20, 'lng' => -78.49], ['lat' => -0.20, 'lng' => -78.51],
            ],
        ]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame($closest->user_id, $delivery->courier_user_id);
    }

    /**
     * Pedido explícito del usuario: "el negocio pueda colocar el tiempo de
     * vencimiento de cada solicitud... 90 segundos o 180 segundos" — ver
     * Business::offerTimeoutSeconds()/DeliveryDispatchAdvancer::offerTo().
     */
    public function test_a_business_can_configure_a_custom_offer_timeout(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $business->update(['offer_timeout_seconds' => 90]);
        $courier = $this->courierInFleetAt($business, -0.1810, -78.4680);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertNotNull($delivery->current_offer_expires_at);
        $this->assertTrue(
            $delivery->current_offer_expires_at->betweenIncluded(now()->addSeconds(85), now()->addSeconds(95)),
        );

        Queue::assertPushed(ExpireDeliveryOffer::class, fn (ExpireDeliveryOffer $job) => $job->deliveryId === $delivery->id
            && $job->expectedCurrentCourierId === $courier->user_id);
    }

    /**
     * Pedido explícito del usuario: "simplemente no colocarle tiempo" — la
     * oferta queda asignada sin cronómetro: nunca se encola
     * ExpireDeliveryOffer, y current_offer_expires_at queda null (igual
     * que en una entrega del pool general) — is_assigned_offer es la señal
     * que de verdad distingue "me están ofreciendo esto puntual" en ese caso.
     */
    public function test_a_business_can_disable_the_offer_timeout_entirely(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $business->update(['offer_timeout_seconds' => 0]);
        $courier = $this->courierInFleetAt($business, -0.1810, -78.4680);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame($courier->user_id, $delivery->courier_user_id);
        $this->assertNull($delivery->current_offer_expires_at);

        Queue::assertNotPushed(ExpireDeliveryOffer::class);
    }

    /**
     * El endpoint móvil es el que de verdad consume is_assigned_offer (ver
     * la auditoría que motivó este campo) — confirma que distingue
     * correctamente una oferta puntual sin cronómetro de una del pool
     * general, ambas con current_offer_expires_at en null.
     */
    public function test_is_assigned_offer_distinguishes_a_no_timeout_pointed_offer_from_the_pool(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $business->update(['offer_timeout_seconds' => 0]);
        $pointedCourier = $this->courierInFleetAt($business, -0.1810, -78.4680);
        // Fuera de rango para el motor automático (mismo truco que
        // test_a_courier_out_of_range_is_not_offered_automatically): nunca
        // entra a la cola de candidatos, así que al rechazar el único
        // candidato real la entrega se agota de verdad hacia el pool en
        // vez de ofrecérsela a este — pero al ser parte de la MISMA flota,
        // igual la ve en "disponibles" (esa lista no filtra por distancia).
        $poolCourier = $this->courierInFleetAt($business, -40.0, -70.0, ['max_request_distance_km' => 5]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $pointed = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $response = $this->actingAs($pointedCourier->user)->getJson('/api/v1/courier/deliveries');
        $assignedRow = collect($response->json('assigned'))->firstOrFail(fn ($row) => $row['id'] === $pointed->id);
        $this->assertTrue($assignedRow['is_assigned_offer']);
        $this->assertNull($assignedRow['current_offer_expires_at']);

        // Agotar la única candidata deja la entrega abierta para el pool —
        // ahí is_assigned_offer tiene que pasar a false para cualquiera
        // que la mire, aunque el cronómetro ya era null desde el principio.
        DeliveryDispatchAdvancer::advanceOrExpire($pointed->id, $pointedCourier->user_id, 'rejected');

        $poolResponse = $this->actingAs($poolCourier->user)->getJson('/api/v1/courier/deliveries');
        $availableRow = collect($poolResponse->json('available'))->firstOrFail(fn ($row) => $row['id'] === $pointed->id);
        $this->assertFalse($availableRow['is_assigned_offer']);
    }
}
