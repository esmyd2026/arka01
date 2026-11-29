<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CourierProfile;
use App\Notifications\CourierVerificationResultPushNotification;
use App\Services\Trust\CourierTrustIndexCalculator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Verificación de motorizados (vertical Delivery) — calco recortado de
 * Admin\DriverVerificationController: sin categorías públicas todavía
 * (simplificación explícita del plan). La notificación push sí se agregó
 * (ver CourierVerificationResultPushNotification) — pedido explícito del
 * usuario.
 */
class CourierController extends Controller
{
    public function index(CourierTrustIndexCalculator $trustIndex): Response
    {
        $approved = CourierProfile::query()
            ->where('verification_status', 'approved')
            ->with('user')
            ->latest('verified_at')
            ->limit(50)
            ->get();

        // Índice de confianza (vertical Delivery, Fase 6) — solo tiene
        // sentido para motorizados ya aprobados, que ya pueden tener
        // entregas en su historial.
        $approved->each(function (CourierProfile $profile) use ($trustIndex) {
            $profile->trust_index = $trustIndex->calculate($profile->user);
        });

        return Inertia::render('Admin/Couriers/Index', [
            'pending' => CourierProfile::query()
                ->where('verification_status', 'pending')
                ->with('user')
                ->latest('updated_at')
                ->limit(250)
                ->get(),
            'approved' => $approved,
            'rejected' => CourierProfile::query()
                ->where('verification_status', 'rejected')
                ->with('user')
                ->latest('updated_at')
                ->limit(50)
                ->get(),
        ]);
    }

    public function approve(Request $request, CourierProfile $courierProfile): RedirectResponse
    {
        $courierProfile->update([
            'verification_status' => 'approved',
            'verification_rejection_reason' => null,
            'verified_at' => now(),
            'verified_by' => $request->user()->id,
        ]);

        $courierProfile->user->notify(new CourierVerificationResultPushNotification($courierProfile, approved: true));

        return back()->with('status', 'Motorizado aprobado.');
    }

    public function reject(Request $request, CourierProfile $courierProfile): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $courierProfile->update([
            'verification_status' => 'rejected',
            'verification_rejection_reason' => $validated['reason'],
            'verified_at' => null,
            'verified_by' => $request->user()->id,
            'is_available' => false,
        ]);

        $courierProfile->user->notify(new CourierVerificationResultPushNotification($courierProfile, approved: false));

        return back()->with('status', 'Verificación de motorizado rechazada.');
    }

    public function suspend(Request $request, CourierProfile $courierProfile): RedirectResponse
    {
        $courierProfile->forceFill(['suspended_at' => now(), 'is_available' => false])->save();

        return back()->with('status', 'Motorizado suspendido.');
    }

    public function reactivate(Request $request, CourierProfile $courierProfile): RedirectResponse
    {
        $courierProfile->forceFill(['suspended_at' => null])->save();

        return back()->with('status', 'Motorizado reactivado.');
    }
}
