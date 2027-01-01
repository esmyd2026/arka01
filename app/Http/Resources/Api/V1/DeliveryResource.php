<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * Entrega para la app móvil del motorizado (API Flutter) — reemplaza
 * devolver el modelo Eloquent crudo (aceptable en Inertia, no en un
 * contrato de API versionado).
 *
 * `price_breakdown` SÍ incluye el precio del envío (pedido explícito del
 * usuario: "el cliente, la cooperativa, el motorizado y las empresas"
 * deben ver el mismo desglose) — esto revierte una decisión anterior de
 * nunca mandarle `price` al motorizado por ser "la ganancia del negocio,
 * no la suya". Lo que el motorizado GANA por esta entrega sigue siendo un
 * dato aparte, sin relación con este desglose: está en
 * `courier_wallet_entry` (pago plano por km, nunca un % de este precio).
 */
class DeliveryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'public_id' => $this->public_id,
            'status' => $this->status,
            'business' => $this->whenLoaded('business', fn () => [
                'name' => $this->business->name,
                'phone' => $this->business->phone,
            ]),
            'branch' => $this->whenLoaded('branch', fn () => $this->branch ? [
                'name' => $this->branch->name,
                'address' => $this->branch->address,
            ] : null),
            'origin_lat' => (float) $this->origin_lat,
            'origin_lng' => (float) $this->origin_lng,
            'origin_address' => $this->origin_address,
            // Sector/barrio (ej. "Mapasingue") — pedido explícito del
            // usuario para que la dirección sea más descriptiva en la app;
            // null hasta que Google Places o el job de respaldo lo resuelvan
            // (ver App\Jobs\ResolveDeliverySector), nunca bloquea nada.
            'origin_sector' => $this->origin_sector,
            'destination_lat' => (float) $this->destination_lat,
            'destination_lng' => (float) $this->destination_lng,
            'destination_address' => $this->destination_address,
            'destination_sector' => $this->destination_sector,
            'recipient_name' => $this->recipient_name,
            'recipient_phone' => $this->recipient_phone,
            // Respaldo cuando el destinatario no contesta — típicamente
            // quien hizo y pagó el pedido en un pedido "para otra persona"
            // (pedido de un integrador externo). Antes este Resource no
            // mandaba ni siquiera `notes` a la app del motorizado — se
            // armaba y se guardaba, pero nunca llegaba al Dart.
            'secondary_contact_name' => $this->secondary_contact_name,
            'secondary_contact_phone' => $this->secondary_contact_phone,
            'notes' => $this->notes,
            // Pedido explícito del usuario ("no veo el número de orden...
            // está muy vago la información del pedido") — el Resource
            // nunca mandaba esto, aunque ya se guardaba desde que se crea
            // la entrega (API externa).
            'external_order_number' => $this->external_order_number,
            'order_total' => $this->order_total !== null ? (float) $this->order_total : null,
            'order_items' => $this->order_items,
            'package_description' => $this->package_description,
            'package_weight_kg' => $this->package_weight_kg !== null ? (float) $this->package_weight_kg : null,
            'distance_km' => $this->distance_km !== null ? (float) $this->distance_km : null,
            // Desglose completo del costo del envío (pedido explícito del
            // usuario, ver comentario de clase arriba) — null si la entrega
            // es anterior a este desglose (nunca se guardó por partes).
            'price_breakdown' => $this->priceBreakdown(),
            // Cuándo vence esta oferta puntual — solo tiene valor mientras
            // 'status' sigue en 'searching_courier' y la oferta es la de
            // ESTE motorizado (ver DeliveryDispatchAdvancer::offerTo()).
            // Pedido explícito del usuario: antes la app no sabía que una
            // oferta tenía tiempo límite, se veía igual que una ya aceptada.
            //
            // Pedido explícito del usuario ("o simplemente no colocarle
            // tiempo"): ahora una oferta puntual puede no tener vencimiento
            // (el negocio eligió "sin límite", ver
            // Business::offerTimeoutSeconds()) — en ese caso esta columna
            // queda NULL igual que en una entrega del pool general, así
            // que ya no alcanza por sí sola para distinguir "me están
            // ofreciendo esto puntual, tengo que responder" de "esto es
            // del pool, cualquiera la puede tomar". `is_assigned_offer` es
            // esa señal, independiente de si hay cronómetro o no.
            'is_assigned_offer' => $this->status === 'searching_courier' && $this->courier_user_id !== null,
            'current_offer_expires_at' => $this->current_offer_expires_at,
            // Billetera de pagos Delivery — solo tiene sentido mostrarlo si el
            // negocio está en modo pago periódico, ver
            // DeliveryLifecycle::recordWalletEntries().
            'business_payout_enabled' => $this->business?->hasPlatformPayout() ?? false,
            // Varios pedidos a la vez (pedido explícito del usuario: "que
            // el motorizado también tenga presente cuál fue el primer
            // pedido... y cuál le queda más cerca") — null si esta entrega
            // ni siquiera está en la "corrida activa" (ver
            // CourierActiveRunResolver::ACTIVE_STATUSES), por ejemplo
            // mientras sigue como oferta sin aceptar.
            'assignment_order' => $this->assignment_order ?? null,
            'route_rank' => $this->route_rank ?? null,
            'next_stop_distance_km' => $this->next_stop_distance_km ?? null,
            'next_stop' => $this->next_stop ?? null,
            'payment_method' => $this->payment_method,
            // Cobro contra entrega (pedido explícito del usuario): cómo
            // paga el CLIENTE el pedido — distinto de `payment_method`
            // (ese es la tarifa de envío). 'transfer' = ya pagado, no
            // cobrar nada; 'cash' = cobrar `cash_to_collect` al entregar.
            'order_payment_method' => $this->order_payment_method,
            'cash_to_collect' => $this->cash_to_collect !== null ? (float) $this->cash_to_collect : null,
            // Propina que el destinatario eligió (pedido explícito del
            // usuario) — va directo al motorizado, SUMADA al efectivo que
            // ya cobra en la puerta; nunca pasa por la billetera del
            // negocio/plataforma, no hay nada que reconciliar acá.
            'tip_amount' => $this->tip_amount !== null ? (float) $this->tip_amount : null,
            // `cash_settled_at` ya solo lo pone el NEGOCIO al confirmar
            // (ver DeliveryLifecycle::confirmCashSettlement()) — esto de
            // acá es el aviso previo del motorizado, pendiente de esa
            // confirmación (pedido explícito del usuario: "que quede
            // pendiente por confirmar").
            'cash_settlement_requested_at' => $this->cash_settlement_requested_at,
            'cash_settled_at' => $this->cash_settled_at,
            // Foto de evidencia — ahora en dos momentos (recogida y
            // entrega, pedido explícito del usuario), nunca la ruta cruda
            // del disco: un link firmado que el motorizado puede abrir
            // directo para confirmar que su propia foto se guardó bien.
            // Link público de seguimiento en vivo — pedido explícito del
            // usuario: el motorizado se lo manda al destinatario por
            // WhatsApp junto con el aviso de "ya voy en camino" (ver
            // `_ContactRow.onWhatsapp` en delivery_detail_screen.dart), en
            // vez de un mensaje sin nada para abrir.
            'tracking_url' => URL::temporarySignedRoute(
                'public.deliveries.track', now()->addHours(24), ['delivery' => $this->public_id]
            ),
            'pickup_photo_url' => $this->pickup_photo_path ? URL::temporarySignedRoute(
                'public.deliveries.photo', now()->addHours(24), ['delivery' => $this->public_id, 'type' => 'pickup']
            ) : null,
            'proof_photo_url' => $this->proof_photo_path ? URL::temporarySignedRoute(
                'public.deliveries.photo', now()->addHours(24), ['delivery' => $this->public_id, 'type' => 'proof']
            ) : null,
            'courier_wallet_entry' => $this->whenLoaded('courierWalletEntry', fn () => $this->courierWalletEntry ? [
                'direction' => $this->courierWalletEntry->direction,
                'amount' => (float) $this->courierWalletEntry->amount,
            ] : null),
            // Calificación del destinatario (pedido explícito del usuario:
            // "las entregas no me muestras la calificación y el comentario
            // del cliente") — null hasta que se envía desde el link público.
            'rating' => $this->whenLoaded('rating', fn () => $this->rating ? [
                'rating' => $this->rating->rating,
                'comment' => $this->rating->comment,
            ] : null),
            'is_return' => (bool) $this->is_return,
            'cancellation_reason' => $this->cancellation_reason,
            'failure_reason' => $this->failure_reason,
            'proof_photo_uploaded_at' => $this->proof_photo_uploaded_at,
            'assigned_at' => $this->assigned_at,
            'delivered_at' => $this->delivered_at,
            'created_at' => $this->created_at,
            'incidents' => $this->whenLoaded('incidents', fn () => $this->incidents->map(fn ($incident) => [
                'id' => $incident->id,
                'type' => $incident->type,
                'description' => $incident->description,
                'reported_by' => $incident->reportedBy?->name,
                'created_at' => $incident->created_at,
            ])),
            'events' => $this->whenLoaded('events', fn () => $this->events->map(fn ($event) => [
                'event' => $event->event,
                'caused_by' => $event->causedBy?->name,
                'created_at' => $event->created_at,
                // Pedido explícito del usuario ("mejora esas etiquetas y ese
                // historial, esos nombres no suenan bien") — hace falta para
                // distinguir "rechazó" de "no respondió a tiempo" en los
                // eventos de despacho automático (ver DeliveryEventLabels en
                // el lado Dart).
                'meta' => $event->meta,
            ])),
        ];
    }
}
