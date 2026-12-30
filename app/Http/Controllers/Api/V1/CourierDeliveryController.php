<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\DeliveryResource;
use App\Models\Delivery;
use App\Models\DeliveryFleetMember;
use App\Services\Delivery\CourierActiveRunResolver;
use App\Services\Delivery\DeliveryDispatchAdvancer;
use App\Services\Delivery\DeliveryIncidentReporter;
use App\Services\Delivery\DeliveryLifecycle;
use App\Services\PrivateImageOptimizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Entregas del lado del motorizado para la app Flutter (vertical Delivery)
 * — mismos métodos y mismas reglas que App\Http\Controllers\CourierDeliveryController
 * (web), solo que devuelve JSON en vez de Inertia. Reusa exactamente los
 * mismos servicios (DeliveryLifecycle, DeliveryDispatchAdvancer,
 * DeliveryIncidentReporter, PrivateImageOptimizer) — ninguna regla de
 * negocio se duplica entre web y móvil.
 *
 * El backend ya transmite en vivo (app/Events/DeliveryOfferCreated.php,
 * DeliveryStatusUpdated.php, ver routes/channels.php) — la app Flutter
 * todavía consume por sondeo periódico de index() mientras se conecta un
 * cliente WebSocket (Reverb) del lado móvil.
 */
class CourierDeliveryController extends Controller
{
    public function __construct(
        private readonly DeliveryLifecycle $lifecycle,
        private readonly PrivateImageOptimizer $imageOptimizer,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $courierId = $request->user()->id;

        // Bug real reportado por el usuario (captura: "Tu perfil está en
        // revisión" y aun así le llegaban entregas para reclamar) — ser
        // miembro de una flota no implica estar aprobado; el despacho
        // automático (ver DeliveryDispatchCandidates::isConnected()) ya
        // exige aprobado, pero el reclamo manual nunca lo chequeaba.
        $isApproved = $request->user()->courierProfile?->verification_status === 'approved';

        $fleetIds = $isApproved
            ? DeliveryFleetMember::query()
                ->where('courier_user_id', $courierId)
                ->whereNull('left_at')
                ->where('requests_disabled', false)
                ->pluck('delivery_fleet_id')
            : collect();

        // Bug real: una oferta puntual (courier_user_id = yo, con cronómetro
        // propio) aparecía acá Y en $assigned al mismo tiempo — la misma
        // entrega duplicada con dos tratamientos distintos en la pantalla.
        // Esa oferta ya tiene su lugar propio en $assigned (ver
        // DeliveryResource::current_offer_expires_at); acá solo van las que
        // de verdad están abiertas para cualquiera de la flota.
        $available = Delivery::query()
            ->whereIn('delivery_fleet_id', $fleetIds)
            ->where('status', 'searching_courier')
            ->whereNull('courier_user_id')
            ->with('business', 'branch')
            ->latest()
            ->get();

        $assigned = CourierActiveRunResolver::annotate(
            Delivery::query()
                ->where('courier_user_id', $courierId)
                ->whereNotIn('status', ['delivered', 'cancelled', 'delivery_failed'])
                ->with('business', 'branch')
                ->latest()
                ->get(),
            $request->user(),
        );

        // Reporte dividido (pedido explícito del usuario: "las entregas
        // debería existir un reporte dividido por lo entregado, lo que
        // está en gestión y las nuevas solicitudes... hasta en la del
        // motorizado en la app") — las últimas, no todo el histórico, para
        // no mandar una respuesta cada vez más pesada con el tiempo (mismo
        // criterio simple que $available/$assigned, sin paginar).
        $delivered = Delivery::query()
            ->where('courier_user_id', $courierId)
            ->where('status', 'delivered')
            ->with('business', 'branch')
            ->latest()
            ->limit(30)
            ->get();

        return response()->json([
            'available' => DeliveryResource::collection($available),
            'assigned' => DeliveryResource::collection($assigned),
            'delivered' => DeliveryResource::collection($delivered),
        ]);
    }

    public function show(Request $request, Delivery $delivery): JsonResponse
    {
        $this->assertVisible($request, $delivery);

        // 'rating' (pedido explícito del usuario: "las entregas no me
        // muestras la calificación y el comentario del cliente").
        $delivery->load('business', 'branch', 'events.causedBy', 'incidents.reportedBy', 'courierWalletEntry', 'rating');
        CourierActiveRunResolver::annotate(collect([$delivery]), $request->user());

        return response()->json(['delivery' => new DeliveryResource($delivery)]);
    }

    public function claim(Request $request, Delivery $delivery): JsonResponse
    {
        $courier = $request->user();
        abort_unless($courier->courierProfile?->verification_status === 'approved', 403);
        abort_unless($delivery->deliveryFleet && $delivery->deliveryFleet->isActiveMember($courier->id), 403);

        $this->lifecycle->claim($delivery, $courier);

        return response()->json(['delivery' => new DeliveryResource($delivery->fresh(['business', 'branch']))]);
    }

    /**
     * Pedido explícito del usuario: "que si fue asignado un pedido para él
     * también pueda rechazar ese pedido" — a diferencia de rejectOffer()
     * (solo durante la ventana de 30s de una oferta automática), esto suelta
     * una entrega YA aceptada, mientras todavía no se recogió el paquete.
     */
    public function release(Request $request, Delivery $delivery): JsonResponse
    {
        $this->lifecycle->releaseByCourier($delivery, $request->user());

        return response()->json(['message' => 'Entrega soltada.']);
    }

    public function rejectOffer(Request $request, Delivery $delivery): JsonResponse
    {
        $courier = $request->user();
        abort_unless($delivery->courier_user_id === $courier->id && $delivery->status === 'searching_courier', 403);

        DeliveryDispatchAdvancer::advanceOrExpire($delivery->id, $courier->id, 'rejected');

        return response()->json(['message' => 'Oferta rechazada.']);
    }

    public function advance(Request $request, Delivery $delivery, string $status): JsonResponse
    {
        $this->assertOwned($request, $delivery);

        $validated = $request->validate([
            'proof_photo' => ['nullable', 'image', 'max:8192'],
            'payment_method' => [
                $status === 'delivered' && $delivery->business?->hasPlatformPayout() ? 'required' : 'nullable',
                'in:efectivo,facturado',
            ],
            'code' => [in_array($status, ['picked_up', 'delivered'], true) ? 'required' : 'nullable', 'digits:4'],
        ]);
        $proofPhoto = $request->hasFile('proof_photo')
            ? $this->imageOptimizer->store($request->file('proof_photo'), 'delivery-proofs', 'delivery-'.$delivery->public_id)
            : null;

        $this->lifecycle->advance($delivery, $status, $request->user(), $proofPhoto, $validated['payment_method'] ?? null, $validated['code'] ?? null);

        return response()->json(['delivery' => new DeliveryResource($delivery->fresh(['business', 'branch', 'courierWalletEntry']))]);
    }

    public function fail(Request $request, Delivery $delivery): JsonResponse
    {
        $this->assertOwned($request, $delivery);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'proof_photo' => ['nullable', 'image', 'max:8192'],
        ]);
        $proofPhoto = $request->hasFile('proof_photo')
            ? $this->imageOptimizer->store($request->file('proof_photo'), 'delivery-proofs', 'delivery-'.$delivery->public_id)
            : null;

        $this->lifecycle->fail($delivery, $request->user(), $validated['reason'], $proofPhoto);

        return response()->json(['delivery' => new DeliveryResource($delivery->fresh(['business', 'branch']))]);
    }

    /** Ver CourierDeliveryController::settleCash() (web) — misma acción, JSON. */
    public function settleCash(Request $request, Delivery $delivery): JsonResponse
    {
        $this->assertOwned($request, $delivery);

        $this->lifecycle->requestCashSettlement($delivery, $request->user());

        return response()->json(['delivery' => new DeliveryResource($delivery->fresh(['business', 'branch']))]);
    }

    public function reportIncident(Request $request, Delivery $delivery, DeliveryIncidentReporter $reporter): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'in:paquete_danado,direccion_incorrecta,destinatario_no_responde,otro'],
            'description' => ['required', 'string', 'max:1000'],
        ]);

        $reporter->report($delivery, $request->user(), $validated);

        return response()->json(['message' => 'Problema reportado.']);
    }

    private function assertOwned(Request $request, Delivery $delivery): void
    {
        abort_unless($delivery->courier_user_id === $request->user()->id, 403);
    }

    private function assertVisible(Request $request, Delivery $delivery): void
    {
        $courier = $request->user();

        if ($delivery->courier_user_id === $courier->id) {
            return;
        }

        abort_unless($delivery->deliveryFleet && $delivery->deliveryFleet->isActiveMember($courier->id), 403);
    }
}
