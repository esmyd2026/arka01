<?php

namespace App\Http\Controllers;

use App\Models\Country;
use App\Models\Delivery;
use App\Models\DeliveryRating;
use App\Services\Delivery\CourierActiveRunResolver;
use App\Services\GoogleRoutesService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
        $delivery->load(['courier.courierProfile', 'rating', 'business.user']);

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
            'tipUrl' => URL::temporarySignedRoute(
                'public.deliveries.tip',
                now()->addHours(24),
                ['delivery' => $delivery->public_id]
            ),
        ]);
    }

    public function status(Delivery $delivery): JsonResponse
    {
        $delivery->loadMissing('rating', 'business.user');

        return response()->json($this->publicPayload($delivery));
    }

    /**
     * Pedido de un integrador externo: "¿expondrían la foto de evidencia
     * como una URL?" — mismo link firmado que el resto del seguimiento,
     * una sola imagen a la vez ('pickup' o 'proof', ver la ruta). 404 si
     * esta entrega no tiene esa foto todavía.
     */
    public function photo(Delivery $delivery, string $type): StreamedResponse
    {
        $path = $type === 'pickup' ? $delivery->pickup_photo_path : $delivery->proof_photo_path;
        abort_if(blank($path), 404);

        return Storage::disk('local')->response($path);
    }

    /**
     * Pedido explícito del usuario: botones de propina ($0.50/$1/$1.50/$2/
     * $3) en el seguimiento público — va directo al motorizado, SUMADA al
     * efectivo que ya cobra en la puerta (nunca pasa por la billetera del
     * negocio/plataforma, no hay nada que reconciliar). Tocar el mismo
     * monto otra vez la quita (pedido explícito: "unos botones", sin una
     * opción aparte de "sin propina"). Se puede elegir/cambiar mientras la
     * entrega siga activa — no tiene sentido una vez cancelada o fallida,
     * y una vez entregada ya no hay motorizado presente para dársela.
     */
    public function tip(Request $request, Delivery $delivery): JsonResponse
    {
        if (in_array($delivery->status, ['delivered', 'cancelled', 'delivery_failed'], true)) {
            throw ValidationException::withMessages(['tip_amount' => 'Esta entrega ya no admite propina.']);
        }

        $validated = $request->validate([
            // Mismos montos que ofrecen los botones — nunca un monto libre
            // escrito a mano, para no abrir la puerta a algo fuera de lo
            // que de verdad se mostró en pantalla.
            'amount' => ['required', 'numeric', 'in:0.5,1,1.5,2,3'],
        ]);

        // Tocar el botón ya elegido lo quita — toggle, no un formulario aparte.
        $delivery->update([
            'tip_amount' => (float) $delivery->tip_amount === (float) $validated['amount'] ? null : $validated['amount'],
        ]);

        // Bug real reportado por el usuario: "TypeError: o.toFixed is not a
        // function" al tocar un botón de propina — `tip_amount` tiene cast
        // `decimal:2`, que Eloquent devuelve como STRING al leerlo directo
        // (un detalle conocido de Laravel), mientras que publicPayload() de
        // abajo sí lo castea a (float). El frontend (formatTipAmount) asume
        // número en los dos casos — acá también hace falta castearlo.
        $fresh = $delivery->fresh();

        return response()->json(['tip_amount' => $fresh->tip_amount !== null ? (float) $fresh->tip_amount : null]);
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
     * Lo mínimo para pintar el mapa y el estado — nunca teléfono ni nada
     * que no haga falta (mismo criterio que
     * PublicRideTrackingController::publicPayload()). SÍ incluye el precio
     * desglosado (pedido explícito del usuario: "tanto que lo tenga el
     * cliente, la cooperativa, el motorizado y las empresas" vean cuánto es
     * el envío normal y cuánto cada recargo, con su concepto).
     *
     * @return array<string, mixed>
     */
    private function publicPayload(Delivery $delivery): array
    {
        $profile = $delivery->courier?->courierProfile;
        $isLive = in_array($delivery->status, self::LIVE_STATUSES, true);

        // Pedido explícito del usuario (caso real: el cliente ve al
        // motorizado alejarse hacia otro lado y entra en ansiedad, piensa
        // en cancelar) — un motorizado puede llevar varias entregas a la
        // vez (ver CourierActiveRunResolver). Si ESTA no es la próxima
        // parada de su recorrido, se le avisa con todas las letras en vez
        // de dejar que el mapa sugiera un camino directo que no es real
        // — nunca se revela CUÁL es la otra entrega ni hacia dónde va
        // (sería filtrar la dirección de otro cliente), solo que existe.
        $deliveriesAhead = 0;
        if ($isLive && $delivery->courier) {
            $runEntry = CourierActiveRunResolver::forCourier($delivery->courier)->get($delivery->id);
            $deliveriesAhead = max(0, ($runEntry['route_rank'] ?? 1) - 1);
        }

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
            // Propina elegida (pedido explícito del usuario) — se puede
            // mostrar/elegir mientras la entrega siga activa, no solo "en
            // vivo" (puede elegirla desde antes de que acepte un
            // motorizado), así que no depende de $isLive. Una vez
            // `delivered` ya no tiene caso: es en EFECTIVO, directo al
            // motorizado al momento de entregar — si ya se fue, no hay
            // quién la reciba.
            'tip_amount' => $delivery->tip_amount !== null ? (float) $delivery->tip_amount : null,
            'can_tip' => ! in_array($delivery->status, ['delivered', 'cancelled', 'delivery_failed'], true),
            'courier_lat' => $isLive ? $profile?->current_lat : null,
            'courier_lng' => $isLive ? $profile?->current_lng : null,
            // Cuántas entregas tiene el motorizado por delante de esta en
            // su recorrido ahora mismo (0 = esta es la próxima parada) —
            // el frontend lo usa para explicar por qué el punto en el mapa
            // se mueve en otra dirección, en vez de dejarlo sin contexto.
            'deliveries_ahead' => $deliveriesAhead,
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
            'price_breakdown' => $delivery->priceBreakdown(),
            // Trazado de la(s) zona(s) de riesgo que aplicaron al crearse
            // (origen y/o destino) — mismo esquema de color que el mapa de
            // "Nueva entrega" del negocio. Vacío si no cayó en ninguna.
            'risk_zones' => $delivery->riskZonesForMap(),
            'country' => ($delivery->business->user->country() ?? Country::default())->publicPayload(),
            // Trazado del recorrido + tiempo estimado (pedido explícito
            // del usuario: "siempre un poquito más por arriba, por el
            // tema del tráfico") — null si Google Routes no está
            // configurado, la entrega ya terminó, o el motorizado todavía
            // tiene otra entrega antes que esta (ver $deliveriesAhead):
            // trazar "desde su posición hasta acá" ahí sería un camino que
            // en realidad no va a tomar todavía.
            'route' => $deliveriesAhead > 0 ? null : $this->routeInfo($delivery),
        ];
    }

    /** @return array{coords: array<int, array{lat: float, lng: float}>, eta_minutes: int|null}|null */
    private function routeInfo(Delivery $delivery): ?array
    {
        if (in_array($delivery->status, ['delivered', 'cancelled', 'delivery_failed'], true)) {
            return null;
        }

        [$fromLat, $fromLng, $toLat, $toLng] = $this->routeEndpoints($delivery);

        $route = app(GoogleRoutesService::class)->route($fromLat, $fromLng, $toLat, $toLng);
        if (! $route) {
            return null;
        }

        return [
            'coords' => GoogleRoutesService::decodePolyline($route['encoded_polyline']),
            // Google ya devuelve una duración consciente del tráfico actual
            // (routingPreference: TRAFFIC_AWARE, ver GoogleRoutesService),
            // pero igual se infla un 25% y se redondea hacia ARRIBA — nunca
            // mostrar un tiempo más optimista de lo real.
            'eta_minutes' => $route['duration_min'] !== null ? (int) ceil($route['duration_min'] * 1.25) : null,
        ];
    }

    /**
     * Desde dónde hasta dónde trazar: si el motorizado ya va en camino, el
     * tramo que falta (desde SU posición en vivo); si todavía no hay nadie
     * moviéndose, el recorrido completo origen→destino como referencia.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    private function routeEndpoints(Delivery $delivery): array
    {
        $profile = $delivery->courier?->courierProfile;
        $courierKnown = in_array($delivery->status, self::LIVE_STATUSES, true)
            && $profile?->current_lat !== null && $profile?->current_lng !== null;

        if ($courierKnown && in_array($delivery->status, ['to_pickup', 'arrived_pickup'], true)) {
            return [(float) $profile->current_lat, (float) $profile->current_lng, (float) $delivery->origin_lat, (float) $delivery->origin_lng];
        }

        if ($courierKnown) {
            return [(float) $profile->current_lat, (float) $profile->current_lng, (float) $delivery->destination_lat, (float) $delivery->destination_lng];
        }

        return [(float) $delivery->origin_lat, (float) $delivery->origin_lng, (float) $delivery->destination_lat, (float) $delivery->destination_lng];
    }
}
