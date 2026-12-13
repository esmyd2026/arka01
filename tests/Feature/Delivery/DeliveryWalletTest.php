<?php

namespace Tests\Feature\Delivery;

use App\Models\Business;
use App\Models\BusinessWalletEntry;
use App\Models\CourierProfile;
use App\Models\CourierWalletEntry;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Billetera de pagos Delivery (pedido explícito del usuario) — la
 * plataforma le paga al motorizado cuando el negocio tiene el pago
 * periódico activado, y el negocio le queda debiendo esa misma plata a la
 * plataforma (pass-through, sin comisión), salvo que el motorizado ya
 * haya cobrado el valor completo en efectivo del cliente — ver
 * App\Services\Delivery\DeliveryLifecycle::recordWalletEntries().
 */
class DeliveryWalletTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(bool $payoutEnabled = false, ?float $courierPayRate = null): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill([
            'status' => 'approved',
            'delivery_payout_enabled_at' => $payoutEnabled ? now() : null,
        ])->save();

        if ($courierPayRate !== null) {
            $business->primaryDeliveryFleet()->update(['courier_pay_rate_per_km' => $courierPayRate]);
        }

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
        $delivery = Delivery::query()->where('business_id', $business->id)->latest('id')->firstOrFail();
        $this->actingAs($courier->user)->post(route('courier.deliveries.claim', $delivery));

        foreach (['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination'] as $step) {
            $payload = $step === 'picked_up' ? ['code' => $delivery->pickup_code] : [];
            $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, $step]), $payload);
        }

        return $delivery->fresh();
    }

    public function test_no_wallet_entries_when_the_business_does_not_have_platform_payout_enabled(): void
    {
        $business = $this->approvedBusiness(payoutEnabled: false, courierPayRate: 0.30);
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);

        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'delivered']), ['code' => $delivery->delivery_code])->assertRedirect();

        $this->assertSame(0, CourierWalletEntry::query()->count());
        $this->assertSame(0, BusinessWalletEntry::query()->count());
    }

    public function test_no_wallet_entries_when_the_fleet_has_not_configured_a_pay_rate(): void
    {
        $business = $this->approvedBusiness(payoutEnabled: true, courierPayRate: null);
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'delivered']), ['payment_method' => 'facturado', 'code' => $delivery->delivery_code])
            ->assertRedirect();

        $this->assertSame(0, CourierWalletEntry::query()->count());
        $this->assertSame(0, BusinessWalletEntry::query()->count());
    }

    public function test_payment_method_is_required_when_the_business_has_platform_payout_enabled(): void
    {
        $business = $this->approvedBusiness(payoutEnabled: true, courierPayRate: 0.30);
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'delivered']))
            ->assertSessionHasErrors('payment_method');

        $this->assertSame('arrived_destination', $delivery->fresh()->status);
    }

    public function test_an_invoiced_delivery_makes_the_platform_owe_the_courier_and_the_business_owe_the_platform(): void
    {
        $business = $this->approvedBusiness(payoutEnabled: true, courierPayRate: 0.30);
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'delivered']), ['payment_method' => 'facturado', 'code' => $delivery->delivery_code])
            ->assertRedirect();

        $delivery->refresh();
        $expectedPay = round((float) $delivery->distance_km * 0.30, 2);

        $courierEntry = CourierWalletEntry::query()->where('delivery_id', $delivery->id)->firstOrFail();
        $this->assertSame('platform_owes_courier', $courierEntry->direction);
        $this->assertSame($expectedPay, (float) $courierEntry->amount);

        $businessEntry = BusinessWalletEntry::query()->where('delivery_id', $delivery->id)->firstOrFail();
        $this->assertSame('business_owes_platform', $businessEntry->direction);
        $this->assertSame($expectedPay, (float) $businessEntry->amount);
    }

    public function test_a_cash_delivery_never_creates_a_business_wallet_entry(): void
    {
        $business = $this->approvedBusiness(payoutEnabled: true, courierPayRate: 0.30);
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'delivered']), ['payment_method' => 'efectivo', 'code' => $delivery->delivery_code])
            ->assertRedirect();

        $this->assertSame(0, BusinessWalletEntry::query()->count());
    }

    public function test_a_cash_delivery_makes_the_courier_owe_the_platform_when_cash_collected_exceeds_their_pay(): void
    {
        // Tarifa de pago baja (0.05/km): lo que cobra en efectivo el cliente
        // (delivery.price, con rate_per_km de 0.50/km de la tarifa del país)
        // es mayor a lo que le correspondía quedarse al motorizado.
        $business = $this->approvedBusiness(payoutEnabled: true, courierPayRate: 0.05);
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'delivered']), ['payment_method' => 'efectivo', 'code' => $delivery->delivery_code])
            ->assertRedirect();

        $delivery->refresh();
        $expectedPay = round((float) $delivery->distance_km * 0.05, 2);
        $expectedDiff = round((float) $delivery->price - $expectedPay, 2);

        $entry = CourierWalletEntry::query()->where('delivery_id', $delivery->id)->firstOrFail();
        $this->assertSame('courier_owes_platform', $entry->direction);
        $this->assertSame($expectedDiff, (float) $entry->amount);
    }

    public function test_a_cash_delivery_makes_the_platform_owe_the_courier_when_cash_collected_is_less_than_their_pay(): void
    {
        // Tarifa de pago alta (5.00/km): el efectivo que cobra el cliente
        // (delivery.price, a 0.50/km) no le alcanza a cubrir lo que le
        // corresponde cobrar al motorizado — la plataforma le completa.
        $business = $this->approvedBusiness(payoutEnabled: true, courierPayRate: 5.00);
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->createAssignedDelivery($business, $courier);

        $this->actingAs($courier->user)
            ->post(route('courier.deliveries.advance', [$delivery, 'delivered']), ['payment_method' => 'efectivo', 'code' => $delivery->delivery_code])
            ->assertRedirect();

        $delivery->refresh();
        $expectedPay = round((float) $delivery->distance_km * 5.00, 2);
        $expectedDiff = round($expectedPay - (float) $delivery->price, 2);

        $entry = CourierWalletEntry::query()->where('delivery_id', $delivery->id)->firstOrFail();
        $this->assertSame('platform_owes_courier', $entry->direction);
        $this->assertSame($expectedDiff, (float) $entry->amount);
    }
}
