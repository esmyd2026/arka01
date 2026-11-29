<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeliveryCooperative;
use App\Services\AdminAuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Mantenimiento admin de Cooperativas de motorizados (vertical Delivery,
 * Fase 4) — calco recortado de Admin\BusinessController.
 */
class DeliveryCooperativeController extends Controller
{
    public function index(Request $request): Response
    {
        $cooperatives = DeliveryCooperative::query()
            ->with('user')
            ->withCount('activeMemberships')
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

        return Inertia::render('Admin/DeliveryCooperatives/Index', [
            'cooperatives' => $cooperatives,
            'filters' => $request->only(['q', 'status']),
        ]);
    }

    public function show(DeliveryCooperative $cooperative): Response
    {
        $cooperative->load(['user', 'reviewer', 'memberships.courier']);

        return Inertia::render('Admin/DeliveryCooperatives/Show', ['cooperative' => $cooperative]);
    }

    public function approve(Request $request, DeliveryCooperative $cooperative): RedirectResponse
    {
        $this->transition($request, $cooperative, 'approved');

        return back()->with('status', 'Cooperativa aprobada — ya puede operar.');
    }

    public function reject(Request $request, DeliveryCooperative $cooperative): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $this->transition($request, $cooperative, 'rejected', $validated['reason']);

        return back()->with('status', 'Cooperativa rechazada con observación.');
    }

    public function suspend(Request $request, DeliveryCooperative $cooperative): RedirectResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $this->transition($request, $cooperative, 'suspended', $validated['reason']);

        return back()->with('status', 'Cooperativa suspendida.');
    }

    public function reactivate(Request $request, DeliveryCooperative $cooperative): RedirectResponse
    {
        $this->transition($request, $cooperative, 'approved');

        return back()->with('status', 'Cooperativa reactivada.');
    }

    public function destroy(DeliveryCooperative $cooperative): RedirectResponse
    {
        if ($cooperative->activeMemberships()->exists()) {
            throw ValidationException::withMessages([
                'cooperative' => 'Esta cooperativa todavía tiene motorizados vinculados. Retírelos primero.',
            ]);
        }

        $cooperative->delete();

        return back()->with('status', 'Cooperativa eliminada.');
    }

    private function transition(Request $request, DeliveryCooperative $cooperative, string $status, ?string $reason = null): void
    {
        $old = $cooperative->only(['status', 'rejection_reason', 'suspended_at']);

        $cooperative->forceFill([
            'status' => $status,
            'rejection_reason' => $reason,
            'reviewed_at' => now(),
            'reviewed_by' => $request->user()->id,
            'suspended_at' => $status === 'suspended' ? now() : null,
        ])->save();

        AdminAuditLogger::log(
            $request->user()->id,
            'delivery_cooperative.status.'.$status,
            'delivery_cooperatives',
            ['cooperative_id' => $cooperative->id, ...$old],
            ['cooperative_id' => $cooperative->id, ...$cooperative->only(['status', 'rejection_reason', 'suspended_at'])],
        );
    }
}
