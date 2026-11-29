<?php

namespace App\Http\Controllers;

use App\Models\BusinessWalletEntry;
use App\Models\Country;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Billetera de pagos Delivery, lado del negocio — cuánto le debe a la
 * plataforma por el pago periódico (ver Business::hasPlatformPayout()) y
 * el detalle de qué entregas generaron esa deuda. Solo lectura: el negocio
 * no puede registrar sus propios pagos, eso lo hace el admin cuando
 * efectivamente recibe la transferencia (Admin\DeliveryWalletController).
 */
class BusinessWalletController extends Controller
{
    public function index(Request $request): Response
    {
        $business = $request->user()->business()->firstOrFail();

        $entries = BusinessWalletEntry::query()
            ->where('business_id', $business->id)
            ->with('delivery:id,public_id,recipient_name,distance_km,delivered_at')
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Business/Wallet/Index', [
            'payoutEnabled' => $business->hasPlatformPayout(),
            'balance' => BusinessWalletEntry::balanceFor($business->id),
            'entries' => $entries,
            'country' => ($business->user->country() ?? Country::default())->publicPayload(),
        ]);
    }
}
