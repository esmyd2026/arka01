<?php

namespace App\Http\Controllers;

use App\Models\City;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Perfil de una Cooperativa de motorizados (vertical Delivery, Fase 4) —
 * calco recortado de BusinessProfileController.
 */
class DeliveryCooperativeProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        $cooperative = $request->user()->deliveryCooperative()->firstOrFail();

        return Inertia::render('DeliveryCooperative/Profile', [
            'cooperative' => $cooperative,
            'cities' => City::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $cooperative = $request->user()->deliveryCooperative()->firstOrFail();

        if ($cooperative->status === 'suspended') {
            throw ValidationException::withMessages([
                'cooperative' => 'Esta cuenta está suspendida. Contacte a soporte.',
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'legal_name' => ['nullable', 'string', 'max:200'],
            'tax_id' => ['nullable', 'string', 'max:20', Rule::unique('delivery_cooperatives', 'tax_id')->ignore($cooperative->id)],
            'main_address' => ['nullable', 'string', 'max:255'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'stand_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'stand_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'max_request_distance_km' => ['nullable', 'integer', 'min:1', 'max:500'],
            'rate_per_km' => ['nullable', 'numeric', 'min:0'],
            'courier_pay_rate_per_km' => ['nullable', 'numeric', 'min:0'],
            'logo' => ['nullable', 'image', 'max:4096'],
        ]);

        $data = collect($validated)->except('logo')->all();

        if ($request->hasFile('logo')) {
            if ($cooperative->logo_path) {
                Storage::disk('public')->delete($cooperative->logo_path);
            }
            $data['logo_path'] = $request->file('logo')->store('delivery-cooperatives/logos', 'public');
        }

        $cooperative->forceFill($data)->save();

        if ($cooperative->status === 'pending' && $cooperative->submitted_at === null) {
            $cooperative->forceFill(['submitted_at' => now()])->save();
        }

        return back()->with('status', 'Datos de la cooperativa guardados.');
    }
}
