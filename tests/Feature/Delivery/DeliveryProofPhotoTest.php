<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Evidencia fotográfica de una entrega (vertical Delivery, Fase 6) — calco
 * de las columnas payment_proof_* de `rides`: disco privado, optimizada,
 * nunca una URL pública directa.
 */
class DeliveryProofPhotoTest extends TestCase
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

    private function createAssignedDelivery(Business $business, CourierProfile $courier): Delivery
    {
        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        foreach (['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination'] as $step) {
            $payload = $step === 'picked_up' ? ['code' => $delivery->pickup_code] : [];
            $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, $step]), $payload);
        }

        return $delivery->fresh();
    }

    public function test_the_courier_can_attach_a_proof_photo_when_marking_delivered(): void
    {
        Storage::fake('local');

        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'delivered']), [
                'proof_photo' => UploadedFile::fake()->image('entrega.jpg', 800, 600),
                'code' => $delivery->delivery_code,
            ])
            ->assertRedirect();

        $delivery->refresh();
        $this->assertSame('delivered', $delivery->status);
        $this->assertNotNull($delivery->proof_photo_path);
        Storage::disk('local')->assertExists($delivery->proof_photo_path);
    }

    public function test_delivering_without_a_photo_still_works(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'delivered']), ['code' => $delivery->delivery_code])
            ->assertRedirect();

        $this->assertSame('delivered', $delivery->fresh()->status);
        $this->assertNull($delivery->fresh()->proof_photo_path);
    }

    public function test_the_courier_can_attach_a_photo_when_marking_a_delivery_failed(): void
    {
        Storage::fake('local');

        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.fail', $delivery), [
                'reason' => 'Dirección inexistente',
                'proof_photo' => UploadedFile::fake()->image('calle.jpg'),
            ])
            ->assertRedirect();

        $delivery->refresh();
        $this->assertSame('delivery_failed', $delivery->status);
        $this->assertNotNull($delivery->proof_photo_path);
    }

    public function test_the_owning_business_can_view_the_proof_photo(): void
    {
        Storage::fake('local');

        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'delivered']), [
            'proof_photo' => UploadedFile::fake()->image('entrega.jpg'),
            'code' => $delivery->delivery_code,
        ]);

        $this->actingAs($business->user)
            ->get(route('business.deliveries.proof-photo', $delivery->fresh()))
            ->assertOk();
    }

    public function test_another_business_cannot_view_the_proof_photo(): void
    {
        Storage::fake('local');

        $business = $this->approvedBusiness();
        $otherBusiness = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'delivered']), [
            'proof_photo' => UploadedFile::fake()->image('entrega.jpg'),
            'code' => $delivery->delivery_code,
        ]);

        $this->actingAs($otherBusiness->user)
            ->get(route('business.deliveries.proof-photo', $delivery->fresh()))
            ->assertForbidden();
    }

    public function test_viewing_a_delivery_without_a_photo_returns_404(): void
    {
        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'delivered']), ['code' => $delivery->delivery_code]);

        $this->actingAs($business->user)
            ->get(route('business.deliveries.proof-photo', $delivery->fresh()))
            ->assertNotFound();
    }

    /**
     * Pedido explícito del usuario: "que el motorizado pueda tomar una
     * foto cuando vaya a retirar el pedido al local" — antes el backend
     * solo guardaba foto al ENTREGAR, nunca al RECOGER (la columna
     * `pickup_photo_path` ni existía).
     */
    public function test_the_courier_can_attach_a_photo_when_picking_up(): void
    {
        Storage::fake('local');

        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'to_pickup']));
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'arrived_pickup']));

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'picked_up']), [
                'proof_photo' => UploadedFile::fake()->image('local.jpg'),
                'code' => $delivery->pickup_code,
            ])
            ->assertRedirect();

        $delivery->refresh();
        $this->assertSame('picked_up', $delivery->status);
        $this->assertNotNull($delivery->pickup_photo_path);
        $this->assertNull($delivery->proof_photo_path);
        Storage::disk('local')->assertExists($delivery->pickup_photo_path);
    }

    public function test_the_owning_business_can_view_the_pickup_photo(): void
    {
        Storage::fake('local');

        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);
        $delivery = Delivery::query()->where('business_id', $business->id)->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'to_pickup']));
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'arrived_pickup']));
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'picked_up']), [
            'proof_photo' => UploadedFile::fake()->image('local.jpg'),
            'code' => $delivery->pickup_code,
        ]);

        $this->actingAs($business->user)
            ->get(route('business.deliveries.pickup-photo', $delivery->fresh()))
            ->assertOk();
    }

    public function test_deleting_a_delivery_removes_its_proof_photo_from_disk(): void
    {
        Storage::fake('local');

        $business = $this->approvedBusiness();
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);
        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'delivered']), [
            'proof_photo' => UploadedFile::fake()->image('entrega.jpg'),
            'code' => $delivery->delivery_code,
        ]);
        $path = $delivery->fresh()->proof_photo_path;

        $delivery->fresh()->delete();

        Storage::disk('local')->assertMissing($path);
    }
}
