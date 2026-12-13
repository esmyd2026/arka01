<?php

namespace App\Http\Controllers;

use App\Models\DeliveryCooperative;
use App\Services\Delivery\DeliveryCooperativeDirectoryFinder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * El negocio elige una cooperativa de motorizados como proveedor externo,
 * alternativa a tener flota propia (vertical Delivery) — reemplaza
 * cualquier elección previa, nunca se acumulan varias.
 */
class BusinessDeliveryCooperativeController extends Controller
{
    public function __construct(private readonly DeliveryCooperativeDirectoryFinder $finder) {}

    public function edit(Request $request): Response
    {
        $business = $request->user()->business()->firstOrFail();

        return Inertia::render('Business/DeliveryCooperative/Edit', [
            'cooperatives' => $this->finder->browse(),
            'current' => $business->deliveryCooperative()->first(['id', 'name']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();

        $validated = $request->validate([
            'delivery_cooperative_id' => ['required', 'integer', 'exists:delivery_cooperatives,id'],
        ]);

        $cooperative = DeliveryCooperative::query()->where('status', 'approved')->whereNull('suspended_at')->findOrFail($validated['delivery_cooperative_id']);
        $this->finder->choose($business, $cooperative);

        return back()->with('status', 'Cooperativa de respaldo actualizada.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();
        $this->finder->clear($business);

        return back()->with('status', 'Dejaste de tener una cooperativa de respaldo.');
    }
}
