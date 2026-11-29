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
 * Perfil de un Negocio (vertical Delivery) — calco recortado de
 * CooperativeProfileController: sin flujo de documentos legales separado
 * (simplificación explícita del plan — un admin aprueba revisando los
 * datos del perfil directamente, sin cola de documentos).
 */
class BusinessProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        $business = $request->user()->business()->with('branches')->firstOrFail();

        return Inertia::render('Business/Profile', [
            'business' => $business,
            'cities' => City::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $business = $request->user()->business()->firstOrFail();

        if ($business->status === 'suspended') {
            throw ValidationException::withMessages([
                'business' => 'Esta cuenta está suspendida. Contacte a soporte.',
            ]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'legal_name' => ['nullable', 'string', 'max:200'],
            'tax_id' => ['nullable', 'string', 'max:20', Rule::unique('businesses', 'tax_id')->ignore($business->id)],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
            'logo' => ['nullable', 'image', 'max:4096'],
        ]);

        $data = collect($validated)->except('logo')->all();

        if ($request->hasFile('logo')) {
            if ($business->logo_path) {
                Storage::disk('public')->delete($business->logo_path);
            }
            $data['logo_path'] = $request->file('logo')->store('businesses/logos', 'public');
        }

        $business->forceFill($data)->save();

        // Mismo criterio que Cooperative: completar el perfil lo vuelve a
        // mandar a revisión si todavía no fue aprobado (nunca si ya lo
        // estaba — editar el nombre no debería tumbar la aprobación).
        if ($business->status === 'pending' && $business->submitted_at === null) {
            $business->forceFill(['submitted_at' => now()])->save();
        }

        return back()->with('status', 'Datos del negocio guardados.');
    }
}
