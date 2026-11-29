<?php

namespace App\Http\Controllers;

use App\Models\Country;
use App\Models\CourierWalletEntry;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Billetera de pagos Delivery, lado del motorizado — cuánto le debe la
 * plataforma (o cuánto debe él) y el detalle por entrega. Solo lectura:
 * el admin es quien registra la liquidación real cuando efectivamente le
 * transfiere (Admin\DeliveryWalletController::settleCourier()).
 */
class CourierWalletController extends Controller
{
    public function index(Request $request): Response
    {
        $courierId = $request->user()->id;

        $entries = CourierWalletEntry::query()
            ->where('courier_user_id', $courierId)
            ->with(['delivery:id,public_id,recipient_name,distance_km,delivered_at', 'business:id,name'])
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Courier/Wallet/Index', [
            'balance' => CourierWalletEntry::balanceFor($courierId),
            'entries' => $entries,
            'country' => ($request->user()->country() ?? Country::default())->publicPayload(),
        ]);
    }
}
