<?php

namespace Tests\Feature\Delivery;

use App\Events\CourierLocationUpdated;
use App\Events\DeliveryOfferCreated;
use App\Events\DeliveryOfferNotTaken;
use App\Events\DeliveryStatusUpdated;
use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Tiempo real (vertical Delivery) — confirma que los puntos de enganche
 * agregados a DeliveryLifecycle::transition(), DeliveryDispatchAdvancer y
 * CourierAvailabilityUpdater disparan los eventos de broadcasting, mismo
 * criterio que tests\Feature\Ride\SequentialDispatchTest para el lado
 * pasajeros.
 */
class DeliveryBroadcastingTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    private function courierInFleetAt(Business $business, float $lat, float $lng): CourierProfile
    {
        $courier = CourierProfile::factory()->create(['current_lat' => $lat, 'current_lng' => $lng]);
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

    public function test_creating_a_delivery_broadcasts_an_offer_to_the_first_candidate(): void
    {
        Queue::fake();
        Event::fake([DeliveryOfferCreated::class]);

        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetAt($business, -0.1810, -78.4680);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());

        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        Event::assertDispatched(
            DeliveryOfferCreated::class,
            fn (DeliveryOfferCreated $event) => $event->delivery->is($delivery) && $event->delivery->courier_user_id === $courier->user_id
        );
    }

    public function test_advancing_a_delivery_broadcasts_its_status(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetAt($business, -0.1810, -78.4680);
        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        Event::fake([DeliveryStatusUpdated::class]);

        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'to_pickup']));

        Event::assertDispatched(
            DeliveryStatusUpdated::class,
            fn (DeliveryStatusUpdated $event) => $event->delivery->is($delivery) && $event->delivery->status === 'to_pickup'
        );
    }

    public function test_updating_location_broadcasts_courier_location_updated(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetAt($business, -0.1810, -78.4680);

        Event::fake([CourierLocationUpdated::class]);

        $this->actingAs($courier->user)->post(route('courier.location.update'), [
            'lat' => -0.19,
            'lng' => -78.47,
            'is_available' => true,
        ]);

        Event::assertDispatched(
            CourierLocationUpdated::class,
            fn (CourierLocationUpdated $event) => $event->courierProfile->user_id === $courier->user_id
        );
    }

    /**
     * Pedido explícito del usuario: "indicarle al negocio que el
     * motorizado no la tomó" — en vivo, no solo un registro en el
     * historial (ver App\Events\DeliveryOfferNotTaken).
     */
    public function test_rejecting_an_offer_broadcasts_that_it_was_not_taken(): void
    {
        // Obligatorio (ver tests\Feature\Delivery\DeliveryDispatchTest, la
        // misma advertencia aplica acá): sin esto, el ExpireDeliveryOffer
        // que se encola al crear la entrega corre de una bajo
        // QUEUE_CONNECTION=sync, agota la oferta por "timeout" ANTES de
        // que este test llegue a rechazarla a mano.
        Queue::fake();

        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetAt($business, -0.1810, -78.4680);

        Event::fake([DeliveryOfferNotTaken::class]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), $this->deliveryPayload());
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();

        $this->actingAs($courier->user)->post(route('courier.deliveries.reject-offer', $delivery));

        Event::assertDispatched(DeliveryOfferNotTaken::class);

        $event = collect(Event::dispatched(DeliveryOfferNotTaken::class))->first()[0];
        $this->assertTrue($event->delivery->is($delivery));
        $this->assertSame($courier->user_id, $event->previousCourierId);
        $this->assertSame('rejected', $event->reason);
        $this->assertTrue($event->poolExhausted);

        $channelNames = collect($event->broadcastOn())->map->name;
        $this->assertTrue($channelNames->contains("private-App.Models.User.{$delivery->business->user_id}"));
    }

    /**
     * Bug real reportado por el usuario: "esto no se refleja activo si no
     * hasta que recargo la página" — el "Mapa en vivo" de admin
     * (Admin/Couriers/Index.vue) no tenía ningún canal al que suscribirse,
     * porque este evento solo avisaba al negocio/cooperativa dueños de ESE
     * motorizado puntual. Ahora también avisa al canal `admins` (el mismo
     * que ya usan soporte/WhatsApp), sin importar de qué flota/cooperativa
     * sea el motorizado.
     */
    public function test_location_update_broadcasts_to_the_admins_channel(): void
    {
        $courier = CourierProfile::factory()->create();

        $event = new CourierLocationUpdated($courier);

        $channelNames = collect($event->broadcastOn())->map->name;

        $this->assertContains('private-admins', $channelNames);
    }
}
