<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Country;
use App\Models\Delivery;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Monitoreo operativo de entregas (vertical Delivery, Fase 9) — calco
 * recortado de Admin\RideController, solo lectura (nadie pidió poder
 * borrar entregas de prueba todavía, a diferencia de las carreras).
 */
class DeliveryController extends Controller
{
    public function index(Request $request): Response
    {
        $deliveries = Delivery::query()
            ->with(['business:id,name,user_id', 'business.user:id,phone', 'courier:id,name,phone'])
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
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
            'filters' => $request->only(['q', 'status']),
        ]);
    }

    public function show(Delivery $delivery): Response
    {
        $delivery->load([
            'business:id,name,user_id', 'business.user:id,phone', 'branch:id,name', 'courier:id,name,phone',
            'events.causedBy:id,name', 'incidents.reportedBy:id,name', 'originalDelivery:id,public_id', 'returnDelivery:id,public_id,original_delivery_id',
            // Billetera de pagos Delivery — para que el admin vea, ante una
            // disputa, cómo se cobró esta entrega y qué movimiento generó.
            'courierWalletEntry', 'businessWalletEntry',
        ]);
        $delivery->country = ($delivery->business?->user?->country() ?? Country::default())->publicPayload();
        // El admin sí puede ver ambos códigos — hace falta para resolver
        // disputas (ver App\Models\Delivery::$hidden).
        $delivery->makeVisible(['pickup_code', 'delivery_code']);

        return Inertia::render('Admin/Deliveries/Show', ['delivery' => $delivery]);
    }
}
