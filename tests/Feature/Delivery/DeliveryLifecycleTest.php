<?php

namespace Tests\Feature\Delivery;

use App\Jobs\ResolveDeliverySector;
use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

/**
 * Entrega (vertical Delivery, Fase 5) — ciclo de vida completo con
 * asignación manual (el motorizado se autoasigna desde su panel, sin motor
 * de despacho automático todavía — eso es la Fase 6).
 */
class DeliveryLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    /** Motorizado activo en la flota del negocio (listo para reclamar). */
    private function courierInFleetOf(Business $business): CourierProfile
    {
        $courier = CourierProfile::factory()->create();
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
            'package_description' => 'Caja mediana',
        ];
    }

    public function test_a_business_can_create_a_delivery_and_it_lands_in_searching_courier(): void
    {
        $business = $this->approvedBusiness();

        $response = $this->actingAs($business->user)
            ->post(route('business.deliveries.store'), $this->deliveryPayload());

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $response->assertRedirect(route('business.deliveries.show', $delivery));
        $this->assertSame('searching_courier', $delivery->status);
        $this->assertSame($business->primaryDeliveryFleet()->id, $delivery->delivery_fleet_id);
        $this->assertDatabaseHas('delivery_events', ['delivery_id' => $delivery->id, 'event' => 'created']);
        $this->assertDatabaseHas('delivery_events', ['delivery_id' => $delivery->id, 'event' => 'searching_courier']);
    }

    /**
     * Pedido explícito del usuario: que la dirección sea más descriptiva
     * para el motorizado (ej. "Mapasingue") — cuando AddressAutocomplete.vue
     * ya lo sacó de Google Places, se guarda tal cual y no hace falta
     * resolverlo de nuevo.
     */
    public function test_a_delivery_created_with_a_sector_saves_it_and_skips_the_nominatim_fallback(): void
    {
        Config::set('services.nominatim.enabled', true);
        Bus::fake();
        $business = $this->approvedBusiness();

        $payload = $this->deliveryPayload();
        $payload['origin_sector'] = 'Mapasingue';
        $payload['destination_sector'] = 'Alborada';

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $payload);

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('Mapasingue', $delivery->origin_sector);
        $this->assertSame('Alborada', $delivery->destination_sector);
        Bus::assertNotDispatched(ResolveDeliverySector::class);
    }

    /**
     * Cuando Google Places no trajo sector (pasa seguido en Ecuador), se
     * encola el respaldo gratis por OpenStreetMap — ver
     * App\Jobs\ResolveDeliverySector. Config::set() de acá reactiva el
     * respaldo solo para este test (phpunit.xml lo apaga globalmente para
     * que ningún otro test de Delivery dispare una llamada de red real).
     */
    public function test_a_delivery_created_without_a_sector_queues_the_nominatim_fallback_for_both_points(): void
    {
        Config::set('services.nominatim.enabled', true);
        Bus::fake();
        $business = $this->approvedBusiness();

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        Bus::assertDispatched(ResolveDeliverySector::class, fn ($job) => $job->deliveryId === $delivery->id && $job->column === 'origin_sector');
        Bus::assertDispatched(ResolveDeliverySector::class, fn ($job) => $job->deliveryId === $delivery->id && $job->column === 'destination_sector');
    }

    /** Apagado en phpunit.xml: ningún test de Delivery dispara una llamada de red real solo por crear una entrega. */
    public function test_the_nominatim_fallback_is_disabled_in_tests_by_default(): void
    {
        Bus::fake();
        $business = $this->approvedBusiness();

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());

        Bus::assertNotDispatched(ResolveDeliverySector::class);
    }

    public function test_a_pending_business_cannot_create_a_delivery(): void
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Sin aprobar']);

        $this->actingAs($business->user)
            ->post(route('business.deliveries.store'), $this->deliveryPayload())
            ->assertRedirect(route('business.profile.edit'));

        $this->assertDatabaseCount('deliveries', 0);
    }

    public function test_a_business_can_use_a_branch_as_the_pickup_point(): void
    {
        $business = $this->approvedBusiness();
        $branch = $business->branches()->create(['name' => 'Sucursal Norte', 'address' => 'Norte 123', 'lat' => -0.15, 'lng' => -78.45, 'is_active' => true]);

        $payload = $this->deliveryPayload();
        unset($payload['origin_lat'], $payload['origin_lng'], $payload['origin_address']);
        $payload['business_branch_id'] = $branch->id;

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $payload)->assertRedirect();

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertEquals(-0.15, (float) $delivery->origin_lat);
        $this->assertEquals(-78.45, (float) $delivery->origin_lng);
        $this->assertSame('Norte 123', $delivery->origin_address);
    }

    public function test_a_courier_in_the_fleet_can_claim_a_pending_delivery(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.claim', $delivery))
            ->assertRedirect(route('courier.deliveries.show', $delivery));

        $delivery->refresh();
        $this->assertSame('courier_assigned', $delivery->status);
        $this->assertSame($courier->user_id, $delivery->courier_user_id);
        $this->assertNotNull($delivery->assigned_at);
    }

    /**
     * Bug real reportado por el usuario (captura: "Tu perfil está en
     * revisión" y aun así le llegaban entregas para reclamar) — ser
     * miembro de una flota no implica estar aprobado.
     */
    public function test_an_unapproved_courier_in_the_fleet_cannot_claim_a_delivery(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $courier->forceFill(['verification_status' => 'pending'])->save();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.claim', $delivery))
            ->assertForbidden();

        $this->assertNull($delivery->fresh()->courier_user_id);
    }

    /**
     * Bug real reportado por el usuario (captura): el mismo perfil en
     * revisión seguía viendo la entrega en su lista de "disponibles" para
     * reclamar, no solo el botón de reclamar fallaba.
     */
    public function test_an_unapproved_courier_does_not_see_available_deliveries(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $courier->forceFill(['verification_status' => 'pending'])->save();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());

        $response = $this->actingAs($courier->user)->get(route('courier.deliveries.index'));

        $response->assertInertia(fn ($page) => $page->where('available', []));
    }

    public function test_a_courier_outside_the_fleet_cannot_claim_a_delivery(): void
    {
        $business = $this->approvedBusiness();
        $outsider = CourierProfile::factory()->create();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->actingAs($outsider->user)
            ->post(route('courier.deliveries.claim', $delivery))
            ->assertForbidden();
    }

    public function test_two_couriers_cannot_claim_the_same_delivery(): void
    {
        $business = $this->approvedBusiness();
        $courierA = $this->courierInFleetOf($business);
        $courierB = $this->courierInFleetOf($business);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->actingAs($courierA->user)->post(route('courier.deliveries.claim', $delivery))->assertRedirect();

        $this->actingAs($courierB->user)
            ->post(route('courier.deliveries.claim', $delivery))
            ->assertSessionHasErrors('delivery');

        $this->assertSame($courierA->user_id, $delivery->fresh()->courier_user_id);
    }

    public function test_the_assigned_courier_can_walk_the_delivery_through_every_milestone(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        $steps = ['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination', 'delivered'];
        $codeFor = ['picked_up' => $delivery->pickup_code, 'delivered' => $delivery->delivery_code];

        foreach ($steps as $step) {
            $this->actingAs($courier->user)
                ->post(route('courier.deliveries.advance', [$delivery, $step]), array_filter(['code' => $codeFor[$step] ?? null]))
                ->assertRedirect();
        }

        $delivery->refresh();
        $this->assertSame('delivered', $delivery->status);
        $this->assertNotNull($delivery->delivered_at);
        $this->assertNotNull($delivery->picked_up_at);

        foreach (['created', 'searching_courier', 'courier_assigned', ...$steps] as $event) {
            $this->assertDatabaseHas('delivery_events', ['delivery_id' => $delivery->id, 'event' => $event]);
        }
    }

    public function test_a_courier_cannot_skip_a_milestone(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'picked_up']), ['code' => $delivery->pickup_code])
            ->assertSessionHasErrors('delivery');

        $this->assertSame('courier_assigned', $delivery->fresh()->status);
    }

    public function test_another_courier_cannot_advance_someone_elses_delivery(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $otherCourier = $this->courierInFleetOf($business);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        $this->actingAs($otherCourier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'to_pickup']))
            ->assertForbidden();
    }

    public function test_a_business_can_cancel_a_delivery_before_pickup(): void
    {
        $business = $this->approvedBusiness();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->actingAs($business->user)
            ->post(route('business.deliveries.cancel', $delivery), ['reason' => 'Cliente se arrepintió'])
            ->assertRedirect();

        $delivery->refresh();
        $this->assertSame('cancelled', $delivery->status);
        $this->assertSame('business', $delivery->cancelled_by);
        $this->assertSame('Cliente se arrepintió', $delivery->cancellation_reason);
    }

    public function test_a_business_cannot_cancel_a_delivery_already_picked_up(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));
        foreach (['to_pickup', 'arrived_pickup', 'picked_up'] as $step) {
            $payload = $step === 'picked_up' ? ['code' => $delivery->pickup_code] : [];
            $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, $step]), $payload);
        }

        $this->actingAs($business->user)
            ->post(route('business.deliveries.cancel', $delivery))
            ->assertSessionHasErrors('delivery');

        $this->assertSame('picked_up', $delivery->fresh()->status);
    }

    public function test_the_courier_can_mark_a_delivery_as_failed_while_in_transit(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));
        foreach (['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit'] as $step) {
            $payload = $step === 'picked_up' ? ['code' => $delivery->pickup_code] : [];
            $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, $step]), $payload);
        }

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.fail', $delivery), ['reason' => 'Destinatario no respondió'])
            ->assertRedirect();

        $delivery->refresh();
        $this->assertSame('delivery_failed', $delivery->status);
        $this->assertSame('Destinatario no respondió', $delivery->failure_reason);
    }

    /**
     * Pedido explícito del usuario: "que si fue asignado un pedido para él
     * también pueda rechazar ese pedido... y que en la parte del negocio
     * aparezca como que no tiene motorizado asignado".
     */
    public function test_a_courier_can_release_an_assigned_delivery_before_pickup(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.release', $delivery))
            ->assertRedirect(route('courier.deliveries.index'));

        $delivery->refresh();
        $this->assertSame('searching_courier', $delivery->status);
        $this->assertNull($delivery->courier_user_id);
        $this->assertNull($delivery->assigned_at);
    }

    public function test_a_courier_cannot_release_a_delivery_already_picked_up(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));
        foreach (['to_pickup', 'arrived_pickup', 'picked_up'] as $step) {
            $payload = $step === 'picked_up' ? ['code' => $delivery->pickup_code] : [];
            $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, $step]), $payload);
        }

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.release', $delivery))
            ->assertSessionHasErrors('delivery');

        $this->assertSame('picked_up', $delivery->fresh()->status);
        $this->assertSame($courier->user_id, $delivery->fresh()->courier_user_id);
    }

    public function test_another_courier_cannot_release_someone_elses_delivery(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $otherCourier = $this->courierInFleetOf($business);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        $this->actingAs($otherCourier->user)
            ->post(route('courier.deliveries.release', $delivery))
            ->assertSessionHasErrors('delivery');

        $this->assertSame($courier->user_id, $delivery->fresh()->courier_user_id);
    }

    public function test_another_business_cannot_see_someone_elses_delivery(): void
    {
        $business = $this->approvedBusiness();
        $otherBusiness = $this->approvedBusiness();
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->actingAs($otherBusiness->user)
            ->get(route('business.deliveries.show', $delivery))
            ->assertForbidden();
    }
}
