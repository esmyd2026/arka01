<?php

namespace App\Http\Controllers;

use App\Models\Delivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\URL;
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
        $delivery->load(['courier.courierProfile']);

        return Inertia::render('Public/DeliveryTracking', [
            'delivery' => $this->publicPayload($delivery),
            'statusUrl' => URL::temporarySignedRoute(
                'public.deliveries.track.status',
                now()->addHours(24),
                ['delivery' => $delivery->public_id]
            ),
        ]);
    }

    public function status(Delivery $delivery): JsonResponse
    {
        return response()->json($this->publicPayload($delivery));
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
        ];
    }
}
