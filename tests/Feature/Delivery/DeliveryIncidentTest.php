<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Reportar un problema en una entrega (vertical Delivery, Fase 6) — calco
 * de App\Services\Express\ExpressIncidentReporter. Solo el negocio dueño
 * o el motorizado asignado de esa entrega puntual pueden reportar.
 */
class DeliveryIncidentTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    private function courierInFleetOf(Business $business): CourierProfile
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

    private function createDelivery(Business $business): Delivery
    {
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);

        return Delivery::query()->where('business_id', $business->id)->firstOrFail();
    }

    public function test_the_owning_business_can_report_an_incident(): void
    {
        $business = $this->approvedBusiness();
        $delivery = $this->createDelivery($business);

        $this->actingAs($business->user)
            ->post(route('business.deliveries.incidents.store', $delivery), [
                'type' => 'direccion_incorrecta', 'description' => 'El destinatario se mudó.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_incidents', [
            'delivery_id' => $delivery->id, 'reported_by_user_id' => $business->user_id, 'type' => 'direccion_incorrecta',
        ]);
    }

    public function test_the_assigned_courier_can_report_an_incident(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createDelivery($business);
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.incidents.store', $delivery), [
                'type' => 'destinatario_no_responde', 'description' => 'Llamé tres veces y nada.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('delivery_incidents', [
            'delivery_id' => $delivery->id, 'reported_by_user_id' => $courier->user_id,
        ]);
    }

    public function test_an_unrelated_business_cannot_report_an_incident(): void
    {
        $business = $this->approvedBusiness();
        $otherBusiness = $this->approvedBusiness();
        $delivery = $this->createDelivery($business);

        $this->actingAs($otherBusiness->user)
            ->post(route('business.deliveries.incidents.store', $delivery), [
                'type' => 'otro', 'description' => 'No es mía.',
            ])
            ->assertSessionHasErrors('delivery');

        $this->assertDatabaseCount('delivery_incidents', 0);
    }

    public function test_an_unassigned_courier_cannot_report_an_incident(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $unrelatedCourier = CourierProfile::factory()->create();
        $delivery = $this->createDelivery($business);
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        $this->actingAs($unrelatedCourier->user)
            ->post(route('courier.deliveries.incidents.store', $delivery), [
                'type' => 'otro', 'description' => 'No es mía.',
            ])
            ->assertSessionHasErrors('delivery');
    }

    public function test_admin_sees_the_incident_in_the_delivery_detail(): void
    {
        $business = $this->approvedBusiness();
        $delivery = $this->createDelivery($business);
        $this->actingAs($business->user)->post(route('business.deliveries.incidents.store', $delivery), [
            'type' => 'paquete_danado', 'description' => 'Llegó la caja aplastada.',
        ]);

        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)
            ->get(route('admin.deliveries.show', $delivery))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('delivery.incidents.0.type', 'paquete_danado'));
    }
}
