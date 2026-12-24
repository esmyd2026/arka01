<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Country;
use App\Models\CourierProfile;
use App\Models\Delivery;
use App\Services\Delivery\CourierSearch;
use App\Services\Delivery\DeliveryDispatchAdvancer;
use App\Services\Delivery\DeliveryStatusBucket;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Monitoreo operativo de entregas (vertical Delivery, Fase 9) — calco
 * recortado de Admin\RideController. Solo lectura salvo `reassign()`
 * (pedido explícito del usuario: "el panel admin se siente corto" —
 * soporte necesita poder mover una entrega trabada a otro motorizado sin
 * depender del negocio o la cooperativa).
 */
class DeliveryController extends Controller
{
    public function __construct(private readonly CourierSearch $courierSearch) {}

    public function index(Request $request): Response
    {
        // Reporte dividido (pedido explícito del usuario: "las entregas
        // debería existir un reporte dividido por lo entregado, lo que
        // está en gestión y las nuevas solicitudes") — reemplaza el filtro
        // libre de estado por las 4 categorías de DeliveryStatusBucket,
        // compartidas con negocio/cooperativa/motorizado.
        $bucket = $request->string('bucket')->toString();
        if (! DeliveryStatusBucket::isValid($bucket)) {
            $bucket = DeliveryStatusBucket::NEW;
        }

        $bucketCounts = collect(DeliveryStatusBucket::STATUSES)
            ->map(fn (array $statuses) => Delivery::query()->whereIn('status', $statuses)->count());

        $deliveries = Delivery::query()
            ->whereIn('status', DeliveryStatusBucket::statusesFor($bucket))
            ->with(['business:id,name,user_id', 'business.user:id,phone', 'courier:id,name,phone'])
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = $request->string('q');
                $query->where(function ($query) use ($term) {
                    $query->where('recipient_name', 'like', "%{$term}%")
                        ->orWhereHas('business', fn ($query) => $query->where('name', 'like', "%{$term}%"))
                        ->orWhereHas('courier', fn ($query) => $query->where('name', 'like', "%{$term}%"));
                });
            })
            ->latest()
            ->paginate(20)
            ->withQueryString();

        // País POR ENTREGA (pedido explícito del usuario: "arka01 debe
        // funcionar en cualquier país") — un mismo listado admin puede
        // mezclar negocios de distintos países, mismo criterio que
        // Admin\RideController::index().
        $deliveries->getCollection()->each(function (Delivery $delivery) {
            $delivery->country = ($delivery->business?->user?->country() ?? Country::default())->publicPayload();
        });

        return Inertia::render('Admin/Deliveries/Index', [
            'deliveries' => $deliveries,
            'filters' => $request->only(['q', 'bucket']),
            'bucket' => $bucket,
            'bucketCounts' => $bucketCounts,
            'bucketLabels' => DeliveryStatusBucket::LABELS,
        ]);
    }

    public function show(Delivery $delivery): Response
    {
        $delivery->load([
            'business:id,name,user_id', 'business.user:id,phone', 'branch:id,name', 'courier:id,name,phone',
            'courier.courierProfile:user_id,current_lat,current_lng',
            'events.causedBy:id,name', 'incidents.reportedBy:id,name', 'originalDelivery:id,public_id', 'returnDelivery:id,public_id,original_delivery_id',
            // Billetera de pagos Delivery — para que el admin vea, ante una
            // disputa, cómo se cobró esta entrega y qué movimiento generó.
            'courierWalletEntry', 'businessWalletEntry',
            // Calificación que dejó el destinatario desde el link público
            // (pedido explícito del usuario: panel admin "se siente corto").
            'rating',
        ]);
        $delivery->country = ($delivery->business?->user?->country() ?? Country::default())->publicPayload();
        // El admin sí puede ver ambos códigos — hace falta para resolver
        // disputas (ver App\Models\Delivery::$hidden).
        $delivery->makeVisible(['pickup_code', 'delivery_code']);
        // Desglose del precio — mismo criterio que Business/Deliveries/Show.vue.
        $delivery->price_breakdown = $delivery->priceBreakdown();
        $delivery->risk_zones = $delivery->riskZonesForMap();

        // Mapa (pedido explícito del usuario: "el panel admin se siente
        // corto") — origen, destino y el motorizado si ya tiene posición,
        // mismas convenciones que Admin/Couriers/Index.vue (FleetMap.vue).
        $mapMarkers = array_values(array_filter([
            ['id' => 'origin', 'type' => 'origin', 'lat' => (float) $delivery->origin_lat, 'lng' => (float) $delivery->origin_lng],
            ['id' => 'destination', 'type' => 'destination', 'lat' => (float) $delivery->destination_lat, 'lng' => (float) $delivery->destination_lng],
            $delivery->courier?->courierProfile?->current_lat !== null ? [
                'id' => $delivery->courier->id,
                'type' => 'car',
                'lat' => (float) $delivery->courier->courierProfile->current_lat,
                'lng' => (float) $delivery->courier->courierProfile->current_lng,
                'label' => $delivery->courier->name,
                'color' => '#38bdf8',
            ] : null,
        ]));

        return Inertia::render('Admin/Deliveries/Show', ['delivery' => $delivery, 'mapMarkers' => $mapMarkers]);
    }

    /**
     * Buscar entre TODOS los motorizados aprobados (sin restringir a una
     * flota/cooperativa) — pedido explícito del usuario: soporte necesita
     * poder reasignar una entrega trabada a cualquiera, no solo a los de
     * la flota del negocio. Mismo contrato que
     * BusinessDeliveryFleetController::searchCouriers().
     */
    public function searchCouriers(Request $request): JsonResponse
    {
        $validated = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);

        $results = $this->courierSearch->search(null, $validated['q'], $request->user());

        return response()->json(['couriers' => $results]);
    }

    /**
     * Reasignar a mano un motorizado puntual — mismo guard que
     * DeliveryController::assignCourier() (lado negocio), sin el chequeo de
     * dueño: un admin puede reasignar cualquier entrega.
     */
    public function reassign(Request $request, Delivery $delivery): RedirectResponse
    {
        if ($delivery->status !== 'searching_courier') {
            return back()->with('status', 'Esta entrega ya no admite reasignación manual.');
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

    /** Mismo criterio que DeliveryController::proofPhoto() (negocio): el admin puede ver cualquiera, sin chequeo de dueño. */
    public function proofPhoto(Delivery $delivery): StreamedResponse
    {
        abort_if(blank($delivery->proof_photo_path), 404);

        return Storage::disk('local')->response($delivery->proof_photo_path);
    }

    public function pickupPhoto(Delivery $delivery): StreamedResponse
    {
        abort_if(blank($delivery->pickup_photo_path), 404);

        return Storage::disk('local')->response($delivery->pickup_photo_path);
    }
}
