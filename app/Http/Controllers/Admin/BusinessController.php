<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Services\AdminAuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Mantenimiento admin de Negocios (vertical Delivery) — calco recortado de
 * Admin\CooperativeController: sin cola de documentos (simplificación
 * explícita del plan), sin WhatsApp/anti-captura (no aplican a Delivery).
 */
class BusinessController extends Controller
{
    public function index(Request $request): Response
    {
        $businesses = Business::query()
            ->with('user')
            ->withCount('branches')
            ->when($request->filled('q'), function ($query) use ($request) {
                $term = trim($request->string('q')->toString());
                $query->where(fn ($query) => $query->where('name', 'like', "%{$term}%")
                    ->orWhere('legal_name', 'like', "%{$term}%")
                    ->orWhere('tax_id', 'like', "%{$term}%"));
            })
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->latest('submitted_at')
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('Admin/Businesses/Index', [
            'businesses' => $businesses,
            'filters' => $request->only(['q', 'status']),
        ]);
    }

    public function show(Business $business): Response
    {
        $business->load(['user', 'branches', 'reviewer']);

        return Inertia::render('Admin/Businesses/Show', ['business' => $business]);
    }

    public function approve(Request $request, Business $business): RedirectResponse
    {
        $this->transition($request, $business, 'approved');

        return back()->with('status', 'Negocio aprobado — ya puede operar.');
    }

    public function reject(Request $request, Business $business): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $this->transition($request, $business, 'rejected', $validated['reason']);

        return back()->with('status', 'Negocio rechazado con observación.');
    }

    public function suspend(Request $request, Business $business): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $this->transition($request, $business, 'suspended', $validated['reason']);

        return back()->with('status', 'Negocio suspendido.');
    }

    public function reactivate(Request $request, Business $business): RedirectResponse
    {
        $this->transition($request, $business, 'approved');

        return back()->with('status', 'Negocio reactivado.');
    }

    /**
     * Billetera de pagos Delivery — activa el "fiado": la plataforma le
     * paga al motorizado en cada entrega y este negocio le queda debiendo
     * a ELLA (liquidación periódica), en vez de pagarle directo. Riesgo
     * real de que el negocio no pague después, por eso es un gate manual
     * del admin, no algo que el negocio pueda autoactivarse — ver
     * App\Models\Business::hasPlatformPayout().
     */
    public function enablePayout(Request $request, Business $business): RedirectResponse
    {
        $business->forceFill(['delivery_payout_enabled_at' => now()])->save();

        AdminAuditLogger::log(
            $request->user()->id,
            'business.delivery_payout.enabled',
            'businesses',
            ['business_id' => $business->id, 'delivery_payout_enabled_at' => null],
            ['business_id' => $business->id, 'delivery_payout_enabled_at' => $business->delivery_payout_enabled_at->toIso8601String()],
        );

        return back()->with('status', 'Pago periódico activado — la plataforma le paga al motorizado en cada entrega.');
    }

    public function disablePayout(Request $request, Business $business): RedirectResponse
    {
        $old = $business->delivery_payout_enabled_at?->toIso8601String();
        $business->forceFill(['delivery_payout_enabled_at' => null])->save();

        AdminAuditLogger::log(
            $request->user()->id,
            'business.delivery_payout.disabled',
            'businesses',
            ['business_id' => $business->id, 'delivery_payout_enabled_at' => $old],
            ['business_id' => $business->id, 'delivery_payout_enabled_at' => null],
        );

        return back()->with('status', 'Pago periódico desactivado.');
    }

    public function destroy(Business $business): RedirectResponse
    {
        if ($business->branches()->exists()) {
            throw ValidationException::withMessages([
                'business' => 'Este negocio todavía tiene sucursales cargadas. Elimínelas primero.',
            ]);
        }

        $business->delete();

        return back()->with('status', 'Negocio eliminado.');
    }

    private function transition(Request $request, Business $business, string $status, ?string $reason = null): void
    {
        $old = $business->only(['status', 'rejection_reason', 'suspended_at']);

        $business->forceFill([
            'status' => $status,
            'rejection_reason' => $reason,
            'reviewed_at' => now(),
            'reviewed_by' => $request->user()->id,
            'suspended_at' => $status === 'suspended' ? now() : null,
        ])->save();

        AdminAuditLogger::log(
            $request->user()->id,
            'business.status.'.$status,
            'businesses',
            ['business_id' => $business->id, ...$old],
            ['business_id' => $business->id, ...$business->only(['status', 'rejection_reason', 'suspended_at'])],
        );
    }
}
