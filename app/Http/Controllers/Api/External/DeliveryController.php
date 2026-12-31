<?php

namespace App\Http\Controllers\Api\External;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Services\Delivery\DeliveryDispatchAdvancer;
use App\Services\Delivery\DeliveryLifecycle;
use App\Services\Delivery\DeliveryQuoteCalculator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * API externa de Delivery (negocios B2B, autenticados por API-key — ver
 * App\Http\Middleware\EnsureValidBusinessApiKey) — mismas reglas de
 * negocio que App\Http\Controllers\DeliveryController (web/Inertia), pero
 * devolviendo JSON y resolviendo el negocio desde los atributos del
 * request en vez de `$request->user()->business()` (acá no hay usuario
 * autenticado, hay un negocio autenticado por key).
 */
class DeliveryController extends Controller
{
    public function __construct(private readonly DeliveryLifecycle $lifecycle) {}

    public function index(Request $request): JsonResponse
    {
        /** @var Business $business */
        $business = $request->attributes->get('business');

        $deliveries = $business->deliveries()
            ->with('courier:id,name,phone', 'branch')
            ->latest()
            ->paginate(20);

        return response()->json($deliveries);
    }

    public function show(Request $request, Delivery $delivery): JsonResponse
    {
        $this->ownedDelivery($request, $delivery);

        $delivery->load('courier:id,name,phone', 'branch', 'events', 'rating');
        // El negocio es quien opera la caja — necesita el código de
        // recogida para dictárselo al motorizado. Pedido explícito del
        // usuario (v1.2, mismo cambio que ya tiene DeliveryController::show()
        // del lado web): delivery_code también se expone acá — por si el
        // destinatario lo pierde y le pregunta al negocio, no porque el
        // motorizado deba conocerlo de antemano (eso no cambia).
        $delivery->makeVisible(['pickup_code', 'delivery_code']);

        return response()->json($this->deliveryPayload($delivery));
    }

    /**
     * Pedido explícito del usuario (integración tipo Piqueo: "recibir el
     * número de orden, nombre y teléfono del cliente, origen y destino con
     * coordenadas, el total del pedido, detalle de productos con notas, el
     * costo de envío, las notas... devolver un enlace para el seguimiento"):
     * el contrato queda deliberadamente parecido al de cualquier plataforma
     * de delivery de comida — el flujo interno (despacho, estados,
     * webhooks) lo sigue decidiendo Arka01, esto solo amplía qué datos
     * puede mandar y recibir un negocio externo.
     */
    public function store(Request $request): JsonResponse
    {
        /** @var Business $business */
        $business = $request->attributes->get('business');
        abort_unless($business->isApproved(), 403, 'El negocio debe estar aprobado para crear entregas.');

        $validated = $request->validate([
            // Número de pedido del SISTEMA EXTERNO (ej. Piqueo) — nunca el
            // id interno de Arka01, es lo que el negocio usa para
            // correlacionar su propio pedido con esta entrega.
            'external_order_number' => ['nullable', 'string', 'max:100'],
            'business_branch_id' => ['nullable', 'integer', Rule::exists('business_branches', 'id')->where('business_id', $business->id)],
            'origin_lat' => ['required_without:business_branch_id', 'numeric', 'between:-90,90'],
            'origin_lng' => ['required_without:business_branch_id', 'numeric', 'between:-180,180'],
            'origin_address' => ['nullable', 'string', 'max:255'],
            // Sector/barrio (ej. "Mapasingue") — opcional, por si el
            // integrador ya lo sabe; si no lo manda, se resuelve solo en
            // segundo plano vía OpenStreetMap — ver App\Jobs\ResolveDeliverySector.
            'origin_sector' => ['nullable', 'string', 'max:150'],
            'destination_lat' => ['required', 'numeric', 'between:-90,90'],
            'destination_lng' => ['required', 'numeric', 'between:-180,180'],
            'destination_address' => ['nullable', 'string', 'max:255'],
            'destination_sector' => ['nullable', 'string', 'max:150'],
            'recipient_name' => ['required', 'string', 'max:150'],
            // Siempre quien RECIBE en la puerta — si el pedido es "para
            // otra persona" (alguien pide y paga por WhatsApp, pero
            // entrega a un tercero), acá va el teléfono de ese tercero,
            // nunca el de quien escribió. Es con quien el motorizado
            // coordina al llegar.
            'recipient_phone' => ['nullable', 'string', 'max:30'],
            // Respaldo cuando el destinatario no contesta — típicamente
            // quien hizo y pagó el pedido (pedido explícito de un
            // integrador externo: "que el motorizado tenga a quién llamar
            // si el destinatario no responde").
            'secondary_contact_name' => ['nullable', 'string', 'max:150'],
            'secondary_contact_phone' => ['nullable', 'string', 'max:30'],
            'package_description' => ['nullable', 'string', 'max:2000'],
            'package_weight_kg' => ['nullable', 'numeric', 'min:0'],
            // Lo que vale el PEDIDO (comida/productos) — informativo, nunca
            // lo que Arka01 cobra (eso sigue siendo `price`, el costo de
            // envío calculado abajo).
            'order_total' => ['nullable', 'numeric', 'min:0'],
            'order_items' => ['nullable', 'array', 'max:50'],
            'order_items.*.name' => ['required_with:order_items', 'string', 'max:150'],
            'order_items.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'order_items.*.notes' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:500'],
            // Cobro contra entrega (pedido explícito del usuario y de un
            // integrador externo, en la misma consulta): cómo paga el
            // CLIENTE el pedido — 'transfer' ya pagado, no se cobra nada;
            // 'cash' el motorizado cobra `cash_to_collect` al entregar (si
            // no se manda, se completa con `order_total`). No tiene nada
            // que ver con `payment_method` (ese es sobre la TARIFA DE
            // ENVÍO, lo decide el motorizado al entregar).
            'order_payment_method' => ['nullable', 'string', Rule::in(['transfer', 'cash'])],
            'cash_to_collect' => ['nullable', 'numeric', 'min:0'],
            // Pedido explícito de un integrador externo: "poder decidir si
            // es una cooperativa o un motorizado en su flota" — ver
            // GET /fleet para consultar antes quiénes están disponibles.
            // Mutuamente excluyentes: uno apunta a UN motorizado puntual de
            // la flota propia, el otro salta directo a la cooperativa de
            // respaldo configurada (ver DeliveryDispatchAdvancer::expandSearch()).
            // Si no se manda ninguno, sigue el despacho automático de
            // siempre (flota → el negocio decide ampliar después).
            'assign_courier_user_id' => ['nullable', 'integer', 'prohibits:dispatch_pool'],
            'dispatch_pool' => ['nullable', 'string', Rule::in(['cooperative']), 'prohibits:assign_courier_user_id'],
        ]);

        $assignCourierId = $validated['assign_courier_user_id'] ?? null;
        $dispatchPool = $validated['dispatch_pool'] ?? null;
        unset($validated['assign_courier_user_id'], $validated['dispatch_pool']);

        $fleet = $business->primaryDeliveryFleet();

        // Se valida la elegibilidad ANTES de crear la entrega — si se
        // dejara para después, un rechazo acá dejaría una entrega ya creada
        // (y ya despachada a la flota por defecto) huérfana en la base,
        // mientras el integrador ve un 422 y probablemente reintenta.
        $targetCooperative = null;
        if ($assignCourierId !== null) {
            $this->ensureCourierIsAssignable($fleet, $assignCourierId);
        } elseif ($dispatchPool === 'cooperative') {
            $targetCooperative = $business->requireDeliveryCooperative();
        }

        if ($validated['business_branch_id'] ?? null) {
            $branch = $business->branches()->findOrFail($validated['business_branch_id']);
            $validated['origin_lat'] = $branch->lat;
            $validated['origin_lng'] = $branch->lng;
            $validated['origin_address'] = $branch->address;
            $validated['origin_sector'] = null;
        }

        if (($validated['order_payment_method'] ?? null) === 'cash' && ! isset($validated['cash_to_collect'])) {
            $validated['cash_to_collect'] = $validated['order_total'] ?? null;
        }

        // Si va directo a la cooperativa de respaldo, la cotización ya
        // toma en cuenta SU tarifa propia (tabla de tramos o tarifa plana
        // por km, si la configuró) — pedido explícito del usuario: "las
        // cooperativas [puedan] construir su tabla de costos... y que no
        // sea directamente el costo por cada km".
        $quote = DeliveryQuoteCalculator::calculate(
            $business, (float) $validated['origin_lat'], (float) $validated['origin_lng'],
            (float) $validated['destination_lat'], (float) $validated['destination_lng'],
            cooperative: $targetCooperative,
        );

        $delivery = $this->lifecycle->create([
            ...$validated,
            'business_id' => $business->id,
            'delivery_fleet_id' => $fleet->id,
            'distance_km' => $quote['distance_km'],
            'rate_per_km_snapshot' => $quote['rate_per_km'],
            'price' => $quote['total_price'],
            // Desglose — ver mismo comentario en DeliveryController::store() (web).
            'base_price' => $quote['base_price'],
            'night_surcharge' => $quote['night_surcharge'],
            'night_surcharge_percent' => $quote['night_surcharge_percent'],
            'is_night' => $quote['is_night'],
            'risk_surcharge' => $quote['risk_surcharge'],
            'risk_surcharge_percent' => $quote['risk_surcharge_percent'],
            'risk_zone_name' => $quote['risk_zone_name'],
            'risk_zones_snapshot' => $quote['risk_zones_snapshot'],
        ], $business->user);

        // Pisa la primera oferta automática (siempre a la flota) con la
        // que pidió el integrador — mismo mecanismo que ya usa el negocio
        // desde el panel web (DeliveryDispatchAdvancer::offerToSpecificCourier()/
        // expandSearch()), solo que invocado de una vez al crear en vez de
        // esperar a que la flota se agote.
        if ($assignCourierId !== null) {
            DeliveryDispatchAdvancer::offerToSpecificCourier($delivery, $assignCourierId);
        } elseif ($dispatchPool === 'cooperative') {
            DeliveryDispatchAdvancer::expandSearch($delivery, 'cooperative');
        }

        $delivery->refresh()->makeVisible(['pickup_code', 'delivery_code']);

        return response()->json($this->deliveryPayload($delivery), 201);
    }

    /**
     * Agrega al JSON crudo del modelo lo que un integrador externo no
     * puede armar solo: el link de seguimiento, y las URLs de las fotos de
     * evidencia (recogida/entrega) cuando existan — pedido explícito de un
     * integrador externo: "¿la expondrían en el webhook o en
     * GET /deliveries/{id} como una URL?".
     */
    private function deliveryPayload(Delivery $delivery): array
    {
        return [
            ...$delivery->toArray(),
            // Desglose con "concepto" en texto (pedido explícito de un
            // integrador externo: saber el % de recargo y el motivo, no
            // solo el monto) — las columnas crudas de arriba (base_price,
            // risk_surcharge...) ya viajan sueltas por compatibilidad, esto
            // es la forma lista para iterar/mostrar.
            'price_breakdown' => $delivery->priceBreakdown(),
            'tracking_url' => $this->trackingUrl($delivery),
            'pickup_photo_url' => $delivery->pickup_photo_path ? URL::temporarySignedRoute(
                'public.deliveries.photo', now()->addHours(24), ['delivery' => $delivery->public_id, 'type' => 'pickup']
            ) : null,
            'proof_photo_url' => $delivery->proof_photo_path ? URL::temporarySignedRoute(
                'public.deliveries.photo', now()->addHours(24), ['delivery' => $delivery->public_id, 'type' => 'proof']
            ) : null,
        ];
    }

    /**
     * Mismas reglas que DeliveryController::assignCourier() del lado web
     * (negocio, panel): el motorizado tiene que ser parte de la flota
     * propia (ni pausado, ver DeliveryFleet::isActiveMember()), aprobado y
     * disponible en este momento.
     */
    private function ensureCourierIsAssignable($fleet, int $courierId): void
    {
        $isEligible = $fleet->isActiveMember($courierId) && CourierProfile::query()
            ->where('user_id', $courierId)
            ->where('verification_status', 'approved')
            ->whereNull('deactivated_at')
            ->where('is_available', true)
            ->exists();

        if (! $isEligible) {
            throw ValidationException::withMessages([
                'assign_courier_user_id' => 'Ese motorizado no pertenece a su flota o no está disponible en este momento — consulte GET /fleet.',
            ]);
        }
    }

    private function trackingUrl(Delivery $delivery): string
    {
        return URL::temporarySignedRoute('public.deliveries.track', now()->addHours(24), ['delivery' => $delivery->public_id]);
    }

    public function cancel(Request $request, Delivery $delivery): JsonResponse
    {
        $business = $this->ownedDelivery($request, $delivery);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $this->lifecycle->cancel($delivery, $business->user, 'business', $validated['reason'] ?? null);

        return response()->json($delivery->fresh());
    }

    private function ownedDelivery(Request $request, Delivery $delivery): Business
    {
        /** @var Business $business */
        $business = $request->attributes->get('business');
        abort_unless($delivery->business_id === $business->id, 404);

        return $business;
    }
}
