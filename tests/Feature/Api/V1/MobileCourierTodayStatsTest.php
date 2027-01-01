<?php

namespace Tests\Feature\Api\V1;

use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryFleetInvitation;
use App\Models\DeliveryFleetMember;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Indicador flotante de Inicio en la app móvil (pedido explícito del
 * usuario: "la cantidad de carreras que hemos realizado y el monto de los
 * totales de envío") — confirmado con pregunta directa: de HOY, no de
 * siempre, y lo que de verdad ganó el motorizado (ver
 * Api\V1\CourierController::todayStats()), no el valor del envío que pagó
 * el negocio ni el saldo neto de la billetera (que puede quedar en cero por
 * la reconciliación de efectivo aunque sí haya ganado esa plata).
 */
class MobileCourierTodayStatsTest extends TestCase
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

    private function deliverNow(Business $business, CourierProfile $courier, string $paymentMethod = 'facturado'): Delivery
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

        $this->actingAs($courier->user)->post(route('courier.deliveries.advance', [$delivery, 'delivered']), [
            'payment_method' => $paymentMethod,
            'code' => $delivery->delivery_code,
        ]);

        return $delivery->fresh();
    }

    public function test_today_stats_counts_deliveries_and_sums_courier_pay(): void
    {
        $business = $this->approvedBusiness(payoutEnabled: true, courierPayRate: 0.30);
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->deliverNow($business, $courier);

        $response = $this->actingAs($courier->user)->getJson('/api/v1/courier/status');

        $expectedPay = round((float) $delivery->distance_km * 0.30, 2);
        $response->assertOk();
        $this->assertSame(1, $response->json('today_stats.deliveries_count'));
        $this->assertSame($expectedPay, $response->json('today_stats.earnings'));
    }

    /**
     * El caso que motivó este test: cuando el efectivo cobrado supera el
     * pago por km, `courier_wallet_entries` solo guarda la DIFERENCIA (ver
     * DeliveryWalletTest) — nunca el pago en sí. El indicador tiene que
     * seguir mostrando lo que de verdad ganó, no esa diferencia.
     */
    public function test_today_stats_earnings_are_not_affected_by_the_cash_reconciliation_diff(): void
    {
        $business = $this->approvedBusiness(payoutEnabled: true, courierPayRate: 0.05);
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->deliverNow($business, $courier, paymentMethod: 'efectivo');

        $response = $this->actingAs($courier->user)->getJson('/api/v1/courier/status');

        $expectedPay = round((float) $delivery->distance_km * 0.05, 2);
        $this->assertSame($expectedPay, $response->json('today_stats.earnings'));
    }

    public function test_today_stats_earnings_are_zero_without_platform_payout_but_the_delivery_still_counts(): void
    {
        $business = $this->approvedBusiness(payoutEnabled: false, courierPayRate: 0.30);
        $courier = $this->courierInFleetOf($business);
        $this->deliverNow($business, $courier);

        $response = $this->actingAs($courier->user)->getJson('/api/v1/courier/status');

        $this->assertSame(1, $response->json('today_stats.deliveries_count'));
        // Laravel redondea 0 a (float) 0.0, pero un 0 entero se ve igual que
        // un 0 entero al volver de JSON — assertEquals (no assertSame) para
        // no pelear con ese detalle de tipos que no tiene que ver con lo
        // que este test de verdad cubre.
        $this->assertEquals(0, $response->json('today_stats.earnings'));
    }

    public function test_a_delivery_delivered_yesterday_does_not_count_today(): void
    {
        $business = $this->approvedBusiness(payoutEnabled: true, courierPayRate: 0.30);
        $courier = $this->courierInFleetOf($business);
        $delivery = $this->deliverNow($business, $courier);
        $delivery->update(['delivered_at' => now()->subDay()]);

        $response = $this->actingAs($courier->user)->getJson('/api/v1/courier/status');

        $this->assertSame(0, $response->json('today_stats.deliveries_count'));
        $this->assertEquals(0, $response->json('today_stats.earnings'));
    }
}
