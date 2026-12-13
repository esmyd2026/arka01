<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use App\Models\DeliveryRating;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Seguimiento en vivo compartible de una entrega (vertical Delivery, Fase
 * 9) — calco literal de App\Http\Controllers\PublicRideTrackingController:
 * enlace de solo lectura, sin cuenta ni instalación, protegido por firma
 * temporal de Laravel (middleware 'signed'), no por autenticación.
 */
class PublicDeliveryTrackingController extends Controller
{
    /** Estados en los que el motorizado ya está en movimiento con el paquete. */
    private const LIVE_STATUSES = ['to_pickup', 'arrived_pickup', 'picked_up', 'in_transit', 'arrived_destination'];

    public function show(Delivery $delivery): Response
    {
        $delivery->load(['courier.courierProfile', 'rating']);

        return Inertia::render('Public/DeliveryTracking', [
            'delivery' => $this->publicPayload($delivery),
            'statusUrl' => URL::temporarySignedRoute(
                'public.deliveries.track.status',
                now()->addHours(24),
                ['delivery' => $delivery->public_id]
            ),
            'rateUrl' => URL::temporarySignedRoute(
                'public.deliveries.rate',
                now()->addHours(24),
                ['delivery' => $delivery->public_id]
            ),
        ]);
    }

    public function status(Delivery $delivery): JsonResponse
    {
        $delivery->loadMissing('rating');

        return response()->json($this->publicPayload($delivery));
    }

    /**
     * Calificación del motorizado por el destinatario — sin cuenta, desde
     * el mismo link firmado, una sola vez por entrega y solo cuando ya se
     * entregó. El cliente la ve generada "automáticamente" en la misma
     * pantalla de seguimiento, sin que nadie tenga que avisarle por otro
     * canal (pedido explícito del usuario).
     */
    public function rate(Request $request, Delivery $delivery): JsonResponse
    {
        if ($delivery->status !== 'delivered') {
            throw ValidationException::withMessages(['rating' => 'Todavía no se puede calificar esta entrega.']);
        }

        if ($delivery->rating()->exists()) {
            throw ValidationException::withMessages(['rating' => 'Esta entrega ya fue calificada.']);
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $rating = DeliveryRating::query()->create([
            'delivery_id' => $delivery->id,
            'rating' => $validated['rating'],
            'comment' => $validated['comment'] ?? null,
        ]);

        return response()->json(['rating' => $rating->rating]);
    }

    /**
     * Solo lo mínimo para pintar el mapa y el estado — nunca precio, ni
     * teléfono, ni nada que no haga falta (mismo criterio que
     * PublicRideTrackingController::publicPayload()).
     *
     * @return array<string, mixed>
     */
    private function publicPayload(Delivery $delivery): array
    {
        $profile = $delivery->courier?->courierProfile;
        $isLive = in_array($delivery->status, self::LIVE_STATUSES, true);

        return [
            'public_id' => $delivery->public_id,
            'status' => $delivery->status,
            'courier_name' => $delivery->courier?->full_name,
            'vehicle_type' => $profile?->vehicle_type,
            'vehicle_plate' => $profile?->maskedPlate(),
            'origin_lat' => $delivery->origin_lat,
            'origin_lng' => $delivery->origin_lng,
            'origin_address' => $delivery->origin_address,
            'destination_lat' => $delivery->destination_lat,
            'destination_lng' => $delivery->destination_lng,
            'destination_address' => $delivery->destination_address,
            'courier_lat' => $isLive ? $profile?->current_lat : null,
            'courier_lng' => $isLive ? $profile?->current_lng : null,
            'assigned_at' => $delivery->assigned_at,
            'delivered_at' => $delivery->delivered_at,
            // Respaldo si WhatsApp no está configurado o el mensaje falla
            // (ver App\Services\WhatsAppDeliveryCodeSender): el destinatario
            // también puede ver su código acá, mientras la entrega está en
            // vivo — nunca antes (no hace falta) ni después de entregada
            // (ya no sirve para nada).
            'delivery_code' => $isLive ? $delivery->delivery_code : null,
            // Para que el frontend sepa si ya se calificó y no muestre el
            // formulario dos veces (ver rate() más abajo).
            'rating' => $delivery->rating?->rating,
        ];
    }
}
