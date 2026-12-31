<?php

namespace Tests\Feature\Delivery;

use App\Jobs\DispatchWebhookDelivery;
use App\Models\Business;
use App\Models\BusinessWebhookEndpoint;
use App\Models\Delivery;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Services\Delivery\DeliveryLifecycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Webhooks salientes de una entrega (vertical Delivery, API externa) —
 * se encolan desde DeliveryLifecycle::transition() en cada cambio de
 * estado, firmados con HMAC-SHA256, con log append-only del resultado.
 */
class WebhookDeliveryTest extends TestCase
{
    use RefreshDatabase;

    private function approvedBusiness(): Business
    {
        $business = Business::query()->create(['user_id' => User::factory()->create()->id, 'name' => 'Farmacia Central']);
        $business->forceFill(['status' => 'approved'])->save();

        return $business->fresh();
    }

    public function test_creating_a_delivery_queues_a_webhook_for_an_active_endpoint(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $endpoint = $business->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => BusinessWebhookEndpoint::generateSecret()]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);

        Queue::assertPushed(DispatchWebhookDelivery::class, fn (DispatchWebhookDelivery $job) => $job->endpointId === $endpoint->id
            && in_array($job->event, ['created', 'searching_courier'], true));
    }

    public function test_an_inactive_endpoint_never_gets_queued(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $business->webhookEndpoints()->create([
            'url' => 'https://example.test/hook', 'secret' => BusinessWebhookEndpoint::generateSecret(), 'is_active' => false,
        ]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);

        Queue::assertNotPushed(DispatchWebhookDelivery::class);
    }

    public function test_an_endpoint_only_subscribed_to_specific_events_skips_others(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $business->webhookEndpoints()->create([
            'url' => 'https://example.test/hook', 'secret' => BusinessWebhookEndpoint::generateSecret(), 'events' => ['delivered'],
        ]);

        $this->actingAs($business->user)->post(route('business.deliveries.store'), [
            'origin_lat' => -0.1807, 'origin_lng' => -78.4678,
            'destination_lat' => -0.2100, 'destination_lng' => -78.5000,
            'recipient_name' => 'Juan Pérez',
        ]);

        // 'created'/'searching_courier' no están en la lista de eventos
        // suscritos — no debería haberse encolado nada todavía.
        Queue::assertNotPushed(DispatchWebhookDelivery::class);
    }

    public function test_the_job_signs_the_body_and_logs_a_successful_delivery(): void
    {
        $business = $this->approvedBusiness();
        $endpoint = $business->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => 'un-secret-de-prueba']);
        $delivery = Delivery::factory()->for($business)->create();

        $capturedSignature = null;
        Http::fake(function ($request) use (&$capturedSignature) {
            $capturedSignature = $request->header('X-Webhook-Signature')[0] ?? null;

            return Http::response(['ok' => true], 200);
        });

        $payload = ['event' => 'delivered', 'delivery' => ['public_id' => $delivery->public_id]];
        (new DispatchWebhookDelivery($endpoint->id, $delivery->id, 'delivered', $payload))->handle();

        $expectedSignature = 'sha256='.hash_hmac('sha256', json_encode($payload), 'un-secret-de-prueba');
        $this->assertSame($expectedSignature, $capturedSignature);

        $this->assertDatabaseHas('webhook_deliveries', [
            'business_webhook_endpoint_id' => $endpoint->id,
            'delivery_id' => $delivery->id,
            'event' => 'delivered',
            'response_status' => 200,
        ]);
        $log = WebhookDelivery::query()->firstOrFail();
        $this->assertTrue($log->wasSuccessful());
    }

    public function test_the_job_logs_a_failed_attempt_and_throws_to_trigger_a_retry(): void
    {
        $business = $this->approvedBusiness();
        $endpoint = $business->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => 'un-secret']);
        $delivery = Delivery::factory()->for($business)->create();

        Http::fake(['*' => Http::response('error', 500)]);

        $job = new DispatchWebhookDelivery($endpoint->id, $delivery->id, 'delivered', ['event' => 'delivered']);

        $this->expectException(\RuntimeException::class);
        $job->handle();

        $this->assertDatabaseHas('webhook_deliveries', [
            'business_webhook_endpoint_id' => $endpoint->id,
            'response_status' => 500,
        ]);
        $log = WebhookDelivery::query()->firstOrFail();
        $this->assertFalse($log->wasSuccessful());
    }

    public function test_a_failed_delivery_webhook_carries_the_reason_and_the_couriers_contact(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $endpoint = $business->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => BusinessWebhookEndpoint::generateSecret()]);
        $courier = User::factory()->create(['name' => 'Carlos Andrade', 'phone' => '0991234567']);
        $delivery = Delivery::factory()->for($business)->create(['status' => 'picked_up', 'courier_user_id' => $courier->id]);

        app(DeliveryLifecycle::class)->fail($delivery, $courier, 'No contestó nadie en la dirección.');

        Queue::assertPushed(DispatchWebhookDelivery::class, function (DispatchWebhookDelivery $job) use ($endpoint) {
            if ($job->endpointId !== $endpoint->id || $job->event !== 'delivery_failed') {
                return false;
            }

            $delivery = $job->payload['delivery'];

            return $delivery['failure_reason'] === 'No contestó nadie en la dirección.'
                && $delivery['cancellation_reason'] === null
                && $delivery['courier'] === ['name' => 'Carlos Andrade', 'phone' => '0991234567'];
        });
    }

    public function test_an_inactive_endpoint_is_skipped_by_the_job_without_logging(): void
    {
        $business = $this->approvedBusiness();
        $endpoint = $business->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => 'un-secret', 'is_active' => false]);
        $delivery = Delivery::factory()->for($business)->create();

        Http::fake();

        (new DispatchWebhookDelivery($endpoint->id, $delivery->id, 'delivered', ['event' => 'delivered']))->handle();

        $this->assertDatabaseCount('webhook_deliveries', 0);
        Http::assertNothingSent();
    }

    /**
     * Pedido explícito del usuario: "algo que me diga que si está
     * funcionando" — sin esperar un pedido real, un botón que mande un
     * aviso sintético AL TIRO (no por cola) y confirme en la misma
     * respuesta si el endpoint contestó bien.
     */
    public function test_a_business_can_test_its_webhook_endpoint_and_see_it_succeed(): void
    {
        $business = $this->approvedBusiness();
        $endpoint = $business->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => 'un-secret-de-prueba']);

        $capturedSignature = null;
        $capturedEventHeader = null;
        Http::fake(function ($request) use (&$capturedSignature, &$capturedEventHeader) {
            $capturedSignature = $request->header('X-Webhook-Signature')[0] ?? null;
            $capturedEventHeader = $request->header('X-Webhook-Event')[0] ?? null;

            return Http::response(['ok' => true], 200);
        });

        $response = $this->actingAs($business->user)->post(route('business.webhooks.test', $endpoint->id));

        $response->assertRedirect();
        $this->assertStringContainsString('funciona', session('status'));
        $this->assertSame('test', $capturedEventHeader);
        $this->assertNotNull($capturedSignature);

        $this->assertDatabaseHas('webhook_deliveries', [
            'business_webhook_endpoint_id' => $endpoint->id,
            'delivery_id' => null,
            'event' => 'test',
            'response_status' => 200,
        ]);
    }

    public function test_a_business_can_test_its_webhook_endpoint_and_see_it_fail(): void
    {
        $business = $this->approvedBusiness();
        $endpoint = $business->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => 'un-secret']);

        Http::fake(['*' => Http::response('error', 500)]);

        $response = $this->actingAs($business->user)->post(route('business.webhooks.test', $endpoint->id));

        $response->assertRedirect();
        $this->assertStringContainsString('falló', session('status'));

        $this->assertDatabaseHas('webhook_deliveries', [
            'business_webhook_endpoint_id' => $endpoint->id,
            'event' => 'test',
            'response_status' => 500,
        ]);
    }

    /**
     * Pedido de un integrador externo, en la misma consulta que el
     * usuario: "¿podrían agregar un campo estructurado para método de pago
     * y monto a cobrar... y avisarnos cuando el motorizado confirma que ya
     * entregó el efectivo?" — DeliveryWebhookNotifier ya arma el payload
     * con esos campos en cada cambio de estado.
     */
    public function test_the_webhook_payload_carries_the_cod_fields(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $endpoint = $business->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => BusinessWebhookEndpoint::generateSecret()]);
        $courier = User::factory()->create();
        $delivery = Delivery::factory()->for($business)->create([
            'status' => 'arrived_destination',
            'courier_user_id' => $courier->id,
            'order_payment_method' => 'cash',
            'cash_to_collect' => 15.0,
        ]);

        app(DeliveryLifecycle::class)->advance($delivery, 'delivered', $courier, code: $delivery->delivery_code);

        Queue::assertPushed(DispatchWebhookDelivery::class, function (DispatchWebhookDelivery $job) use ($endpoint) {
            if ($job->endpointId !== $endpoint->id || $job->event !== 'delivered') {
                return false;
            }

            $payload = $job->payload['delivery'];

            return $payload['order_payment_method'] === 'cash'
                && $payload['cash_to_collect'] === 15.0
                && $payload['cash_settled_at'] === null;
        });
    }

    /**
     * Pedido explícito del usuario: botones de propina en el seguimiento
     * público ($0.50 a $3) — el webhook también la tiene que llevar, es
     * parte del mismo payload de "cuánto cobrar/recibir" que ya le importa
     * a un integrador externo.
     */
    public function test_the_webhook_payload_carries_the_tip_amount(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $endpoint = $business->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => BusinessWebhookEndpoint::generateSecret()]);
        $courier = User::factory()->create();
        $delivery = Delivery::factory()->for($business)->create([
            'status' => 'arrived_destination',
            'courier_user_id' => $courier->id,
            'tip_amount' => 2.0,
        ]);

        app(DeliveryLifecycle::class)->advance($delivery, 'delivered', $courier, code: $delivery->delivery_code);

        Queue::assertPushed(DispatchWebhookDelivery::class, function (DispatchWebhookDelivery $job) use ($endpoint) {
            return $job->endpointId === $endpoint->id
                && $job->event === 'delivered'
                && $job->payload['delivery']['tip_amount'] === 2.0;
        });
    }

    /**
     * Pedido explícito de un integrador externo: "avisarnos por webhook
     * cuando el motorizado confirma que ya entregó el efectivo al
     * negocio" — quedó en dos pasos (pedido explícito del usuario: "que
     * quede pendiente por confirmar"): el aviso del motorizado dispara
     * 'cash_settlement_requested', la confirmación del negocio dispara
     * 'cash_settled' — ninguno de los dos es un status de la entrega.
     */
    public function test_requesting_cash_settlement_dispatches_its_own_webhook_event(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $endpoint = $business->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => BusinessWebhookEndpoint::generateSecret()]);
        $courier = User::factory()->create();
        $delivery = Delivery::factory()->for($business)->create([
            'status' => 'picked_up',
            'courier_user_id' => $courier->id,
            'order_payment_method' => 'cash',
            'cash_to_collect' => 15.0,
        ]);

        app(DeliveryLifecycle::class)->requestCashSettlement($delivery, $courier);

        Queue::assertPushed(DispatchWebhookDelivery::class, fn (DispatchWebhookDelivery $job) => $job->endpointId === $endpoint->id && $job->event === 'cash_settlement_requested');
    }

    public function test_confirming_cash_settlement_dispatches_its_own_webhook_event(): void
    {
        Queue::fake();

        $business = $this->approvedBusiness();
        $endpoint = $business->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => BusinessWebhookEndpoint::generateSecret()]);
        $courier = User::factory()->create();
        $delivery = Delivery::factory()->for($business)->create([
            'status' => 'picked_up',
            'courier_user_id' => $courier->id,
            'order_payment_method' => 'cash',
            'cash_to_collect' => 15.0,
        ]);

        app(DeliveryLifecycle::class)->confirmCashSettlement($delivery, $business->user);

        Queue::assertPushed(DispatchWebhookDelivery::class, fn (DispatchWebhookDelivery $job) => $job->endpointId === $endpoint->id && $job->event === 'cash_settled');
    }

    public function test_a_business_cannot_test_another_businesss_webhook_endpoint(): void
    {
        $business = $this->approvedBusiness();
        $otherBusiness = $this->approvedBusiness();
        $endpoint = $otherBusiness->webhookEndpoints()->create(['url' => 'https://example.test/hook', 'secret' => 'un-secret']);

        $this->actingAs($business->user)
            ->post(route('business.webhooks.test', $endpoint->id))
            ->assertForbidden();
    }
}
