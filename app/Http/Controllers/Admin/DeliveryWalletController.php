<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\BusinessWalletEntry;
use App\Models\Country;
use App\Models\CourierWalletEntry;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Billetera de pagos Delivery, vista de la plataforma entera — cuánto le
 * debe la plataforma a cada motorizado (o al revés) y cuánto le debe cada
 * negocio a la plataforma, con las acciones para registrar que un pago
 * efectivamente ya se hizo fuera del sistema (transferencia real, esto
 * nunca mueve plata por sí solo, solo deja la traza — mismo criterio que
 * App\Http\Controllers\CooperativeWalletController, pero acá a nivel
 * global en vez de una sola cooperativa).
 */
class DeliveryWalletController extends Controller
{
    public function index(): Response
    {
        $businesses = Business::query()->whereNotNull('delivery_payout_enabled_at')->with('user')->get();
        $businessBalances = BusinessWalletEntry::balancesForBusinesses($businesses->pluck('id'));

        $courierIds = CourierWalletEntry::query()->distinct()->pluck('courier_user_id');
        $couriers = User::query()->whereIn('id', $courierIds)->get()->keyBy('id');
        $courierBalances = CourierWalletEntry::balancesForCouriers($courierIds);

        return Inertia::render('Admin/DeliveryWallets/Index', [
            'totalOwedToCouriers' => max(0, -CourierWalletEntry::totalBalance()),
            'totalOwedByBusinesses' => max(0, BusinessWalletEntry::totalBalance()),
            // País POR FILA (pedido explícito del usuario: "arka01 debe
            // funcionar en cualquier país") — un mismo overview admin puede
            // mezclar negocios/motorizados de distintos países.
            'businesses' => $businesses->map(fn (Business $business) => [
                'id' => $business->id,
                'name' => $business->name,
                'balance' => $businessBalances[$business->id] ?? 0.0,
                'country' => ($business->user?->country() ?? Country::default())->publicPayload(),
            ])->sortByDesc(fn ($row) => abs($row['balance']))->values(),
            'couriers' => $courierIds->map(fn (int $courierId) => [
                'id' => $courierId,
                'name' => $couriers[$courierId]?->name ?? 'Motorizado',
                'balance' => $courierBalances[$courierId] ?? 0.0,
                'country' => ($couriers[$courierId]?->country() ?? Country::default())->publicPayload(),
            ])->sortByDesc(fn ($row) => abs($row['balance']))->values(),
        ]);
    }

    /** Admin registra que efectivamente ya le transfirió a este motorizado (fuera del sistema). */
    public function settleCourier(Request $request, User $courier): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        CourierWalletEntry::create([
            'courier_user_id' => $courier->id,
            'direction' => 'courier_owes_platform',
            'amount' => $validated['amount'],
            'note' => $validated['note'] ?? 'Pago registrado por el admin.',
            'created_by_user_id' => $request->user()->id,
        ]);

        return back()->with('status', 'Pago al motorizado registrado.');
    }

    /** Admin registra que este negocio efectivamente ya le pagó a la plataforma (fuera del sistema). */
    public function settleBusiness(Request $request, Business $business): RedirectResponse
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        BusinessWalletEntry::create([
            'business_id' => $business->id,
            'direction' => 'business_paid_platform',
            'amount' => $validated['amount'],
            'note' => $validated['note'] ?? 'Cobro registrado por el admin.',
            'created_by_user_id' => $request->user()->id,
        ]);

        return back()->with('status', 'Cobro al negocio registrado.');
    }
}
