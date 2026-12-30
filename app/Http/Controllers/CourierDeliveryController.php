<?php

namespace App\Http\Controllers;

use App\Models\Country;
use App\Models\Delivery;
use App\Models\DeliveryFleetMember;
use App\Services\Delivery\CourierActiveRunResolver;
use App\Services\Delivery\DeliveryDispatchAdvancer;
use App\Services\Delivery\DeliveryIncidentReporter;
use App\Services\Delivery\DeliveryLifecycle;
use App\Services\PrivateImageOptimizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Entregas del lado del motorizado (vertical Delivery, Fase 5/6) —
 * reclamar una entrega abierta de cualquier flota a la que pertenezca,
 * aceptar/rechazar una oferta automática que le tocó a él (ver
 * DeliveryDispatchAdvancer), avanzar sus propios hitos, adjuntar evidencia
 * fotográfica al entregar/fallar, y reportar un problema.
 */
class CourierDeliveryController extends Controller
{
    public function __construct(
        private readonly DeliveryLifecycle $lifecycle,
        private readonly PrivateImageOptimizer $imageOptimizer,
    ) {}

    public function index(Request $request): Response
    {
        $courierId = $request->user()->id;

        // Bug real reportado por el usuario (captura: "Tu perfil está en
        // revisión" y aun así le llegaban entregas para reclamar) — ser
        // miembro de una flota no implica estar aprobado (un admin/negocio
        // puede agregarlo antes, o el admin puede revertirle la
        // verificación después); el despacho automático (ver
        // DeliveryDispatchCandidates::isConnected()) ya exige aprobado,
        // pero el reclamo manual nunca lo chequeaba.
        $isApproved = $request->user()->courierProfile?->verification_status === 'approved';

        $fleetIds = $isApproved
            ? DeliveryFleetMember::query()
                ->where('courier_user_id', $courierId)
                ->whereNull('left_at')
                ->where('requests_disabled', false)
                ->pluck('delivery_fleet_id')
            : collect();

        // Varios pedidos a la vez (pedido explícito del usuario: "que el
        // motorizado también tenga presente cuál fue el primer pedido...
        // y cuál le queda más cerca") — ver CourierActiveRunResolver.
        $assigned = CourierActiveRunResolver::annotate(
            Delivery::query()
                ->where('courier_user_id', $courierId)
                ->whereNotIn('status', ['delivered', 'cancelled', 'delivery_failed'])
                ->with('business', 'branch')
                ->latest()
                ->get(),
            $request->user(),
        );

        return Inertia::render('Courier/Deliveries/Index', [
            'available' => Delivery::query()
                ->whereIn('delivery_fleet_id', $fleetIds)
                ->where('status', 'searching_courier')
                // Sin oferta activa (reclamo manual, respaldo de la Fase 5)
                // o con la oferta automática puesta a nombre de este
                // motorizado (ver DeliveryDispatchAdvancer::offerTo()) — una
                // entrega ofrecida a OTRO candidato no se le muestra.
                ->where(fn ($query) => $query->whereNull('courier_user_id')->orWhere('courier_user_id', $courierId))
                ->with('business', 'branch')
                ->latest()
                ->get(),
            'assigned' => $assigned,
            // Reporte dividido (pedido explícito del usuario: "las entregas
            // debería existir un reporte dividido por lo entregado, lo que
            // está en gestión y las nuevas solicitudes... en todas [las
            // pantallas]... hasta en la del motorizado en la app") — el
            // historial de entregadas no existía en ningún lado para el
            // motorizado, ni web ni Flutter.
            'delivered' => Delivery::query()
                ->where('courier_user_id', $courierId)
                ->where('status', 'delivered')
                ->with('business', 'branch')
                ->latest()
                ->paginate(10, pageName: 'delivered_page'),
        ]);
    }

    public function show(Request $request, Delivery $delivery): Response
    {
        $this->assertVisible($request, $delivery);

        // 'rating' (pedido explícito del usuario: "las entregas no me
        // muestras la calificación y el comentario del cliente") — el
        // motorizado también quiere ver cómo lo calificó el destinatario.
        $delivery->load('business', 'branch', 'events.causedBy', 'incidents.reportedBy', 'courierWalletEntry', 'rating');
        // Billetera de pagos Delivery: el select "¿cómo se cobró?" solo
        // tiene sentido mostrarlo si el negocio está en modo pago
        // periódico (ver DeliveryLifecycle::recordWalletEntries()).
        $delivery->business_payout_enabled = $delivery->business?->hasPlatformPayout() ?? false;
        CourierActiveRunResolver::annotate(collect([$delivery]), $request->user());
        // Desglose del precio (pedido explícito del usuario, confirmado con
        // pregunta directa: el motorizado SÍ debe ver el mismo desglose en
        // dólares que el negocio — revierte la regla anterior de nunca
        // mostrarle `price`, ver DeliveryResource para el mismo cambio en
        // la app móvil).
        $delivery->price_breakdown = $delivery->priceBreakdown();
        $delivery->risk_zones = $delivery->riskZonesForMap();

        return Inertia::render('Courier/Deliveries/Show', [
            'delivery' => $delivery,
            'country' => ($request->user()->country() ?? Country::default())->publicPayload(),
        ]);
    }

    public function claim(Request $request, Delivery $delivery): RedirectResponse
    {
        $courier = $request->user();
        abort_unless($courier->courierProfile?->verification_status === 'approved', 403);
        abort_unless($delivery->deliveryFleet && $delivery->deliveryFleet->isActiveMember($courier->id), 403);

        $this->lifecycle->claim($delivery, $courier);

        return redirect()->route('courier.deliveries.show', $delivery)->with('status', 'Entrega asignada.');
    }

    /**
     * Pedido explícito del usuario: "que si fue asignado un pedido para él
     * también pueda rechazar ese pedido" — a diferencia de rejectOffer()
     * (solo durante la ventana de 30s de una oferta automática), esto suelta
     * una entrega YA aceptada, mientras todavía no se recogió el paquete.
     */
    public function release(Request $request, Delivery $delivery): RedirectResponse
    {
        $this->lifecycle->releaseByCourier($delivery, $request->user());

        return redirect()->route('courier.deliveries.index')->with('status', 'Entrega soltada — vuelve a estar disponible para su flota.');
    }

    public function rejectOffer(Request $request, Delivery $delivery): RedirectResponse
    {
        $courier = $request->user();
        abort_unless($delivery->courier_user_id === $courier->id && $delivery->status === 'searching_courier', 403);

        DeliveryDispatchAdvancer::advanceOrExpire($delivery->id, $courier->id, 'rejected');

        return redirect()->route('courier.deliveries.index')->with('status', 'Oferta rechazada.');
    }

    public function advance(Request $request, Delivery $delivery, string $status): RedirectResponse
    {
        $this->assertOwned($request, $delivery);

        // Foto de evidencia opcional (vertical Delivery, Fase 6) — solo
        // tiene efecto cuando $status === 'delivered' (ver
        // DeliveryLifecycle::advance()), nadie está obligado a adjuntarla.
        // "¿Cómo se cobró?" (billetera de pagos Delivery) solo se exige
        // cuando el negocio está en modo pago periódico — si paga directo,
        // el dato no le sirve a nadie dentro de la plataforma.
        $validated = $request->validate([
            'proof_photo' => ['nullable', 'image', 'max:8192'],
            'payment_method' => [
                $status === 'delivered' && $delivery->business?->hasPlatformPayout() ? 'required' : 'nullable',
                'in:efectivo,facturado',
            ],
            // Código de confirmación (pickup_code al recoger, delivery_code
            // al entregar) — obligatorio solo en esos dos hitos, ver
            // DeliveryLifecycle::CODE_REQUIRED_FOR.
            'code' => [in_array($status, ['picked_up', 'delivered'], true) ? 'required' : 'nullable', 'digits:4'],
        ]);
        $proofPhoto = $request->hasFile('proof_photo')
            ? $this->imageOptimizer->store($request->file('proof_photo'), 'delivery-proofs', 'delivery-'.$delivery->public_id)
            : null;

        $this->lifecycle->advance($delivery, $status, $request->user(), $proofPhoto, $validated['payment_method'] ?? null, $validated['code'] ?? null);

        return back()->with('status', 'Entrega actualizada.');
    }

    public function fail(Request $request, Delivery $delivery): RedirectResponse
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

        return back()->with('status', 'Entrega marcada como fallida.');
    }

    /**
     * Pedido explícito del usuario (y de un integrador externo, en la
     * misma consulta): "que el motorizado... guarde esa información" de
     * que ya le pagó al negocio el efectivo cobrado contra entrega. Ya no
     * es la confirmación final — solo un aviso (ver
     * DeliveryLifecycle::requestCashSettlement()); el negocio es quien
     * confirma de verdad desde su propio panel.
     */
    public function settleCash(Request $request, Delivery $delivery): RedirectResponse
    {
        $this->assertOwned($request, $delivery);

        $this->lifecycle->requestCashSettlement($delivery, $request->user());

        return back()->with('status', 'Avisado al negocio — queda pendiente de que confirme.');
    }

    public function reportIncident(Request $request, Delivery $delivery, DeliveryIncidentReporter $reporter): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', 'in:paquete_danado,direccion_incorrecta,destinatario_no_responde,otro'],
            'description' => ['required', 'string', 'max:1000'],
        ]);

        $reporter->report($delivery, $request->user(), $validated);

        return back()->with('status', 'Problema reportado.');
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
