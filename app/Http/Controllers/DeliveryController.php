<?php

namespace App\Http\Controllers;

use App\Models\Country;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Models\DeliveryZone;
use App\Services\Delivery\DeliveryDispatchAdvancer;
use App\Services\Delivery\DeliveryIncidentReporter;
use App\Services\Delivery\DeliveryLifecycle;
use App\Services\Delivery\DeliveryQuoteCalculator;
use App\Services\Delivery\DeliveryStatusBucket;
use App\Services\Haversine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Entregas del lado del negocio (vertical Delivery, Fase 5/7) — crear y
 * seguir, asignación todavía manual (el motorizado se autoasigna, ver
 * CourierDeliveryController::claim()). El precio se calcula con
 * DeliveryQuoteCalculator al confirmar — ver DeliveryQuoteController para
 * el preview aparte, sin crear la entrega todavía.
 */
class DeliveryController extends Controller
{
    public function __construct(private readonly DeliveryLifecycle $lifecycle) {}

    public function index(Request $request): Response
    {
        $business = $request->user()->business()->firstOrFail();

        // Reporte dividido (pedido explícito del usuario: "las entregas
        // debería existir un reporte dividido por lo entregado, lo que
        // está en gestión y las nuevas solicitudes") — ver
        // App\Services\Delivery\DeliveryStatusBucket, compartido con
        // admin/cooperativa/motorizado.
        $bucket = $request->string('bucket')->toString();
        if (! DeliveryStatusBucket::isValid($bucket)) {
            $bucket = DeliveryStatusBucket::NEW;
        }

        $bucketCounts = collect(DeliveryStatusBucket::STATUSES)
            ->map(fn (array $statuses) => $business->deliveries()->whereIn('status', $statuses)->count());

        $deliveries = $business->deliveries()
            ->whereIn('status', DeliveryStatusBucket::statusesFor($bucket))
            ->with('courier', 'branch')
            ->latest()
            ->paginate(20)
            ->withQueryString();

        $country = $business->user->country() ?? Country::default();

        // Pedido explícito del usuario: que el campo de dirección también
        // ofrezca "lugares ya usados antes" (como AddressAutocomplete ya
        // hace del lado cliente) — últimos destinos distintos de este
        // negocio, sin repetir el mismo texto dos veces. Se limita la
        // consulta a las últimas 50 entregas antes de deduplicar para no
        // traer el historial completo de un negocio con miles de pedidos.
        $recentDestinations = $business->deliveries()
            ->whereNotNull('destination_address')
            ->latest()
            ->limit(50)
            ->get(['destination_address', 'destination_lat', 'destination_lng'])
            ->unique('destination_address')
            ->take(8)
            ->map(fn (Delivery $delivery) => [
                'address' => $delivery->destination_address,
                'lat' => $delivery->destination_lat,
                'lng' => $delivery->destination_lng,
            ])
            ->values();

        return Inertia::render('Business/Deliveries/Index', [
            'deliveries' => $deliveries,
            'bucket' => $bucket,
            'bucketCounts' => $bucketCounts,
            'bucketLabels' => DeliveryStatusBucket::LABELS,
            'branches' => $business->activeBranches()->get(['id', 'name', 'address', 'lat', 'lng']),
            'recentDestinations' => $recentDestinations,
            // Moneda del negocio (pedido explícito del usuario: "arka01 debe
            // funcionar en cualquier país") — mismo criterio que
            // Admin\UserProfileController::show(), nunca "$" a mano.
            'country' => $country->publicPayload(),
            // Zonas de riesgo (pedido explícito del usuario: "que se pueda
            // ver en un mapa trazado las zonas de riesgo... al negocio
            // igualmente") — para que vea de un vistazo, al crear una
            // entrega, si el origen/destino cae cerca de una zona que
            // bloquea o recarga (ver App\Services\Delivery\DeliveryQuoteCalculator,
            // que ya aplica esta misma regla al cotizar).
            'riskZones' => DeliveryZone::query()
                ->where('country_id', $country->id)
                ->where('is_active', true)
                ->get(['id', 'polygon', 'risk_level'])
                ->map(fn (DeliveryZone $zone) => [
                    'id' => "zone-{$zone->id}",
                    'polygon' => $zone->polygon,
                    'color' => match ($zone->risk_level) {
                        'high' => '#ef4444',
                        'medium' => '#f97316',
                        default => '#fbbf24',
                    },
                ])
                ->values(),
        ]);
    }

    public function show(Request $request, Delivery $delivery): Response
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($delivery->business_id === $business->id, 403);

        // 'rating' (pedido explícito del usuario: "las entregas no me
        // muestras la calificación y el comentario del cliente") — ver
        // Business/Deliveries/Show.vue.
        $delivery->load('courier.courierProfile', 'branch', 'events.causedBy', 'incidents.reportedBy', 'returnDelivery', 'businessWalletEntry', 'rating');
        $delivery->can_request_return = $delivery->canRequestReturn();
        // El negocio es quien opera la caja — necesita ver el código de
        // recogida para dictárselo al motorizado. Pedido explícito del
        // usuario: el código de entrega (el que pide el destinatario) ya se
        // lo mostramos a él desde el inicio en el seguimiento público
        // (Public/DeliveryTracking.vue) — el negocio también lo ve acá por
        // si el cliente lo pierde o llama preguntando, no porque el
        // motorizado deba conocerlo de antemano (eso no cambia).
        $delivery->makeVisible(['pickup_code', 'delivery_code']);
        // Desglose del precio (pedido explícito del usuario: "tanto el
        // cliente, la cooperativa, el motorizado y las empresas" deben
        // poder ver cuánto es el envío normal y cuánto cada recargo).
        $delivery->price_breakdown = $delivery->priceBreakdown();
        $delivery->risk_zones = $delivery->riskZonesForMap();

        return Inertia::render('Business/Deliveries/Show', [
            'delivery' => $delivery,
            'country' => ($business->user->country() ?? Country::default())->publicPayload(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($business->isApproved(), 403, 'El negocio debe estar aprobado para crear entregas.');

        $validated = $request->validate([
            'business_branch_id' => ['nullable', 'integer', Rule::exists('business_branches', 'id')->where('business_id', $business->id)],
            'origin_lat' => ['required_without:business_branch_id', 'numeric', 'between:-90,90'],
            'origin_lng' => ['required_without:business_branch_id', 'numeric', 'between:-180,180'],
            'origin_address' => ['nullable', 'string', 'max:255'],
            // Sector/barrio (ej. "Mapasingue") que AddressAutocomplete.vue ya
            // saca de Google Places al elegir la sugerencia — pedido
            // explícito del usuario para que el motorizado ubique mejor la
            // dirección. Cuando Google no lo trae, queda null y lo completa
            // después un job en segundo plano — ver App\Jobs\ResolveDeliverySector.
            'origin_sector' => ['nullable', 'string', 'max:150'],
            'destination_lat' => ['required', 'numeric', 'between:-90,90'],
            'destination_lng' => ['required', 'numeric', 'between:-180,180'],
            'destination_address' => ['nullable', 'string', 'max:255'],
            'destination_sector' => ['nullable', 'string', 'max:150'],
            'recipient_name' => ['required', 'string', 'max:150'],
            'recipient_phone' => ['nullable', 'string', 'max:30'],
            // Respaldo cuando el pedido es "para otra persona" y el
            // destinatario no contesta (mismo campo que ya expone la API
            // externa — ver Api\External\DeliveryController::store()).
            'secondary_contact_name' => ['nullable', 'string', 'max:150'],
            'secondary_contact_phone' => ['nullable', 'string', 'max:30'],
            'package_description' => ['nullable', 'string', 'max:2000'],
            'package_weight_kg' => ['nullable', 'numeric', 'min:0'],
            // Cobro contra entrega (pedido explícito del usuario): mismos
            // campos que ya acepta la API externa — ver
            // Api\External\DeliveryController::store().
            'order_payment_method' => ['nullable', 'string', Rule::in(['transfer', 'cash'])],
            'cash_to_collect' => ['nullable', 'numeric', 'min:0'],
        ]);

        $fleet = $business->primaryDeliveryFleet();

        if ($validated['business_branch_id'] ?? null) {
            $branch = $business->branches()->findOrFail($validated['business_branch_id']);
            $validated['origin_lat'] = $branch->lat;
            $validated['origin_lng'] = $branch->lng;
            $validated['origin_address'] = $branch->address;
            // La sucursal no trae sector propio — se resuelve igual que
            // cualquier otro origen sin Google Places de por medio, ver
            // DeliveryLifecycle::create().
            $validated['origin_sector'] = null;
        }

        $quote = DeliveryQuoteCalculator::calculate(
            $business, (float) $validated['origin_lat'], (float) $validated['origin_lng'],
            (float) $validated['destination_lat'], (float) $validated['destination_lng'],
        );

        $delivery = $this->lifecycle->create([
            ...$validated,
            'business_id' => $business->id,
            'delivery_fleet_id' => $fleet->id,
            'distance_km' => $quote['distance_km'],
            'rate_per_km_snapshot' => $quote['rate_per_km'],
            'price' => $quote['total_price'],
            // Desglose (pedido explícito del usuario: "tanto el cliente, la
            // cooperativa, el motorizado y las empresas" deben poder ver
            // cuánto es el envío normal y cuánto cada recargo) — antes se
            // calculaba acá mismo y se descartaba, solo quedaba el total.
            'base_price' => $quote['base_price'],
            'night_surcharge' => $quote['night_surcharge'],
            'night_surcharge_percent' => $quote['night_surcharge_percent'],
            'is_night' => $quote['is_night'],
            'risk_surcharge' => $quote['risk_surcharge'],
            'risk_surcharge_percent' => $quote['risk_surcharge_percent'],
            'risk_zone_name' => $quote['risk_zone_name'],
            'risk_zones_snapshot' => $quote['risk_zones_snapshot'],
        ], $request->user());

        return redirect()->route('business.deliveries.show', $delivery)->with('status', 'Entrega creada — ya está disponible para los motorizados de su flota.');
    }

    /**
     * El negocio amplía la búsqueda a cooperativa o público tras agotarse
     * su flota — pedido explícito del usuario ("que no deje de buscar...
     * quiere buscar en público o en cooperativa"), nunca automático (ver
     * DeliveryDispatchAdvancer).
     */
    public function expandSearch(Request $request, Delivery $delivery): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($delivery->business_id === $business->id, 403);

        if ($delivery->status !== 'searching_courier' || $delivery->pool_exhausted_at === null) {
            return back()->with('status', 'Esta entrega ya no está esperando motorizado.');
        }

        $validated = $request->validate(['pool' => ['required', 'string', Rule::in(['cooperative', 'public'])]]);

        DeliveryDispatchAdvancer::expandSearch($delivery, $validated['pool']);

        return back()->with('status', 'Ampliando la búsqueda…');
    }

    /**
     * El negocio elige a mano un motorizado puntual desde el buscador de la
     * entrega — pedido explícito del usuario ("no debería poner para...
     * enviar a un motorizado en específico el delivery"), para no tener que
     * esperar a que se agote toda la cola automática del despacho
     * secuencial. Es una oferta, no una asignación forzada: el motorizado
     * todavía debe aceptarla (ver DeliveryDispatchAdvancer::offerToSpecificCourier()).
     */
    public function assignCourier(Request $request, Delivery $delivery): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($delivery->business_id === $business->id, 403);

        if ($delivery->status !== 'searching_courier') {
            return back()->with('status', 'Esta entrega ya no admite asignación manual.');
        }

        $validated = $request->validate(['courier_user_id' => ['required', 'integer', 'exists:users,id']]);

        $courier = CourierProfile::query()
            ->where('user_id', $validated['courier_user_id'])
            ->where('verification_status', 'approved')
            ->whereNull('deactivated_at')
            ->where('is_available', true)
            ->with('user')
            ->first();

        if (! $courier) {
            throw ValidationException::withMessages(['courier_user_id' => 'Elegí un motorizado aprobado y disponible.']);
        }

        DeliveryDispatchAdvancer::offerToSpecificCourier($delivery, $courier->user_id);

        return back()->with('status', 'Oferta enviada a '.$courier->user->full_name.'. Debe aceptarla antes de que venza.');
    }

    /**
     * Pedido explícito del usuario: "necesito que se vea el tema del mapa,
     * se vean los motorizados que yo tengo en mi flota y que están
     * cercanos a un punto de retiro... y que están disponibles para
     * asignar fácilmente" — antes la única forma de asignar a mano era
     * escribir un nombre a ciegas (ver assignCourier()); esto le da al
     * negocio el roster completo de SU flota, ordenado por cercanía real al
     * punto de recogida, con su estado (disponible/ocupado/desconectado)
     * para decidir de un vistazo. Mismo criterio de "ocupado le gana a
     * disponible" que DeliveryCooperativeDashboardController::operationalStatus().
     */
    public function fleetMap(Request $request, Delivery $delivery): JsonResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($delivery->business_id === $business->id, 403);

        // Pedido explícito del usuario: "un motorizado se puede llevar
        // varios pedidos... solo tengo ese motorizado disponible y
        // necesito sacar el pedido" — "ocupado" ya NO bloquea la
        // asignación manual (nunca lo hizo del lado del backend, ver
        // DeliveryController::assignCourier()), acá solo faltaba
        // mostrarle al negocio CUÁNTOS pedidos ya lleva ese motorizado
        // para que decida con esa información, en vez de ocultársela.
        $activeDeliveriesCountByCourier = Delivery::query()
            ->whereNotIn('status', ['delivered', 'cancelled', 'delivery_failed'])
            ->where('id', '!=', $delivery->id)
            ->whereNotNull('courier_user_id')
            ->selectRaw('courier_user_id, count(*) as total')
            ->groupBy('courier_user_id')
            ->pluck('total', 'courier_user_id');

        $couriers = $business->primaryDeliveryFleet()->activeMembers()
            ->with('courier.courierProfile')
            ->get()
            ->filter(fn ($member) => $member->courier?->courierProfile)
            ->map(function ($member) use ($activeDeliveriesCountByCourier, $delivery) {
                $profile = $member->courier->courierProfile;
                $hasPosition = $profile->current_lat !== null && $profile->current_lng !== null;
                $activeCount = (int) ($activeDeliveriesCountByCourier[$member->courier_user_id] ?? 0);

                return [
                    'user_id' => $member->courier_user_id,
                    'name' => $member->courier->full_name,
                    'lat' => $hasPosition ? (float) $profile->current_lat : null,
                    'lng' => $hasPosition ? (float) $profile->current_lng : null,
                    'distance_km' => $hasPosition ? round(Haversine::distanceKm(
                        (float) $delivery->origin_lat, (float) $delivery->origin_lng,
                        (float) $profile->current_lat, (float) $profile->current_lng,
                    ), 2) : null,
                    'active_deliveries_count' => $activeCount,
                    'operational_status' => match (true) {
                        $activeCount > 0 => 'busy',
                        $profile->is_available && ! $profile->isStale() => 'available',
                        default => 'offline',
                    },
                ];
            })
            ->sortBy('distance_km')
            ->values();

        return response()->json(['couriers' => $couriers]);
    }

    public function cancel(Request $request, Delivery $delivery): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($delivery->business_id === $business->id, 403);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $this->lifecycle->cancel($delivery, $request->user(), 'business', $validated['reason'] ?? null);

        return back()->with('status', 'Entrega cancelada.');
    }

    /**
     * Enlace de seguimiento en vivo compartible (vertical Delivery, Fase 9)
     * — calco de RideController::trackingLink(). Solo el negocio dueño de
     * la entrega puede generarlo.
     */
    public function trackingLink(Request $request, Delivery $delivery): JsonResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($delivery->business_id === $business->id, 403);

        $url = URL::temporarySignedRoute('public.deliveries.track', now()->addHours(24), ['delivery' => $delivery->public_id]);

        return response()->json(['url' => $url]);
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

    /**
     * Foto de evidencia (vertical Delivery, Fase 6) — mismo criterio que
     * RidePaymentController::proof(): nunca una URL pública directa, se
     * sirve a través de una ruta protegida que verifica dueño.
     */
    public function proofPhoto(Request $request, Delivery $delivery): StreamedResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($delivery->business_id === $business->id, 403);
        abort_if(blank($delivery->proof_photo_path), 404);

        return Storage::disk('local')->response($delivery->proof_photo_path);
    }

    /**
     * Foto del pedido en el local al recogerlo (pedido explícito del
     * usuario) — mismo criterio que proofPhoto(), nunca una URL pública.
     */
    public function pickupPhoto(Request $request, Delivery $delivery): StreamedResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($delivery->business_id === $business->id, 403);
        abort_if(blank($delivery->pickup_photo_path), 404);

        return Storage::disk('local')->response($delivery->pickup_photo_path);
    }

    /**
     * El negocio confirma que de verdad recibió el efectivo que el
     * motorizado cobró contra entrega — pedido explícito del usuario: "no
     * es limitante que el motorizado sea quien solicite... lo puede hacer
     * de una vez el local y se le actualiza al motorizado". Funciona haya
     * o no haya avisado antes el motorizado (ver
     * DeliveryLifecycle::confirmCashSettlement(), que no depende de
     * `cash_settlement_requested_at`).
     */
    public function confirmCashSettlement(Request $request, Delivery $delivery): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($delivery->business_id === $business->id, 403);

        $this->lifecycle->confirmCashSettlement($delivery, $request->user());

        return back()->with('status', 'Confirmado — el motorizado ya ve que quedó al día.');
    }

    /**
     * Devolución (vertical Delivery, Fase 6) — una Delivery nueva con
     * origen/destino invertidos, ver DeliveryLifecycle::createReturn().
     */
    public function requestReturn(Request $request, Delivery $delivery): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        abort_unless($delivery->business_id === $business->id, 403);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $return = $this->lifecycle->createReturn($delivery, $request->user(), $validated['reason'] ?? null);

        return redirect()->route('business.deliveries.show', $return)->with('status', 'Devolución creada — ya está disponible para los motorizados de su flota.');
    }
}
